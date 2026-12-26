<?php

namespace CorpWalletManager\Tests\Unit;

use Carbon\Carbon;
use CorpWalletManager\Services\ContributionService;
use CorpWalletManager\Services\DirectorAttributionService;
use CorpWalletManager\Services\RattingIncomeService;
use CorpWalletManager\Support\JournalFilters;
use CorpWalletManager\Tests\Journal;
use CorpWalletManager\Tests\NoLog;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The reads of a pilot's or a corporation's last months. They skip the old
 * journal by internal_id, so what matters is that no row of the window is ever
 * skipped with it, in whatever order SeAT stored the rows.
 */
final class JournalWindowTest extends TestCase
{
    private const CORP = 98000001;
    private const OTHER_CORP = 98000002;
    private const PILOT = 90000001;
    private const OTHER_PILOT = 90000002;

    private Journal $journal;

    protected function setUp(): void
    {
        Carbon::setTestNow('2026-12-26 19:00:00');
        NoLog::$lines = [];
        $this->journal = new Journal();
    }

    protected function tearDown(): void
    {
        // A service that catches its own failure answers with an empty shape,
        // which could pass for "nothing found".
        $lines = NoLog::$lines;
        $this->journal->close();
        Carbon::setTestNow();
        $this->assertSame([], $lines);
    }

    public function test_a_row_stored_late_is_kept(): void
    {
        $this->journal->store(['date' => '2026-09-01 10:00:00', 'second_party_id' => self::PILOT]);
        $this->journal->store(['date' => '2026-12-20 10:00:00', 'second_party_id' => self::PILOT]);
        // Three weeks late: the oldest row of the window, stored after the rest.
        $late = $this->journal->store(['date' => '2026-11-27 10:00:00', 'second_party_id' => self::PILOT]);

        $this->assertSame([2, $late], $this->entryIds(1));
    }

    public function test_a_row_from_before_the_window_stays_out_however_late_it_was_stored(): void
    {
        $this->journal->store(['date' => '2026-12-20 10:00:00', 'second_party_id' => self::PILOT]);
        $this->journal->store(['date' => '2026-11-25 10:00:00', 'second_party_id' => self::PILOT]);

        $this->assertSame([1], $this->entryIds(1));
    }

    public function test_the_window_starts_on_the_second(): void
    {
        $this->journal->store(['date' => '2026-11-26 18:59:59', 'second_party_id' => self::PILOT]);
        $this->journal->store(['date' => '2026-11-26 19:00:00', 'second_party_id' => self::PILOT]);

        $this->assertSame([2], $this->entryIds(1));
    }

    public function test_a_window_with_nothing_in_it_is_empty(): void
    {
        $this->journal->store(['date' => '2024-05-01 10:00:00', 'second_party_id' => self::PILOT, 'amount' => -5.0]);

        $this->assertSame([], $this->entryIds(1));
        $this->assertSame(0, (new ContributionService())->getCorpOutflows(self::CORP, 1)['unattributed_count']);
        $this->assertSame(0, (int) (new RattingIncomeService())->getCharacterIncome(self::PILOT, self::CORP, 1)->transaction_count);
    }

    public function test_entries_name_the_pilot_on_either_side_of_the_row(): void
    {
        $this->journal->store(['date' => '2026-12-01 10:00:00', 'ref_type' => 'player_donation', 'first_party_id' => self::PILOT, 'second_party_id' => self::CORP]);
        $this->journal->store(['date' => '2026-12-02 10:00:00', 'second_party_id' => self::PILOT]);
        $this->journal->store(['date' => '2026-12-03 10:00:00', 'second_party_id' => self::OTHER_PILOT]);
        $this->journal->store(['date' => '2026-12-04 10:00:00', 'second_party_id' => self::PILOT, 'corporation_id' => self::OTHER_CORP]);

        $this->assertSame([2, 1], $this->entryIds(1));
    }

    /**
     * Every read against the same question asked of the rows in plain PHP, on
     * a journal of two corporations where many rows were stored late.
     */
    #[DataProvider('windows')]
    public function test_every_read_answers_what_the_rows_hold(int $months): void
    {
        $this->busyJournal();
        $from = Carbon::now()->subMonthsNoOverflow($months)->toDateTimeString();
        $window = array_filter($this->journal->rows, fn (array $r) => $r['corporation_id'] === self::CORP && $r['date'] >= $from);
        $this->assertNotEmpty($window);

        $mine = array_filter($window, fn (array $r) => in_array(self::PILOT, [$r['first_party_id'], $r['second_party_id']], true));
        $ids = $this->entryIds($months);
        $dates = array_map(fn (int $id) => $this->journal->rows[$id - 1]['date'], $ids);
        $newestFirst = $dates;
        rsort($newestFirst);
        $this->assertSame($newestFirst, $dates);
        $this->assertEqualsCanonicalizing(array_column($mine, 'internal_id'), $ids);

        $out = array_filter($window, fn (array $r) => $r['amount'] < 0);
        $outflows = (new ContributionService())->getCorpOutflows(self::CORP, $months);
        $this->assertSame(count($out), $outflows['unattributed_count'] + array_sum(array_column($outflows['by_recipient'], 'count')));
        $this->assertSame((float) -array_sum(array_column($out, 'amount')), $outflows['unattributed_amount'] + array_sum(array_column($outflows['by_recipient'], 'amount')));

        $withdrawn = array_filter($out, fn (array $r) => $r['ref_type'] === 'corporation_account_withdrawal' && $r['amount'] <= -100.0);
        $directors = (new DirectorAttributionService())->getDirectorAttribution(self::CORP, $months, 100);
        $this->assertSame(count($withdrawn), $directors['unattributable']['count']);
        $this->assertSame((float) -array_sum(array_column($withdrawn, 'amount')), $directors['unattributable']['total_amount']);

        $ratted = array_filter($window, fn (array $r) => $r['ref_type'] === 'bounty_prizes' && $r['second_party_id'] === self::PILOT);
        $service = new RattingIncomeService();
        $income = $service->getCharacterIncome(self::PILOT, self::CORP, $months);
        $this->assertSame(count($ratted), (int) $income->transaction_count);
        $this->assertSame((float) array_sum(array_column($ratted, 'amount')), (float) $income->total_income);
        $this->assertSame(min(array_column($ratted, 'date')), $income->first_activity);
        $this->assertSame(count($ratted), (int) $service->getCharacterMonthly(self::PILOT, self::CORP, $months)->sum('transaction_count'));
        $this->assertSame(count($ratted), (int) $service->getCharacterBreakdown(self::PILOT, self::CORP, $months)->sum('count'));
    }

    public static function windows(): array
    {
        return ['one month' => [1], 'three months' => [3], 'six months' => [6], 'longer than the journal' => [60]];
    }

    public function test_corp_monthly_counts_calendar_months_and_zero_is_everything(): void
    {
        $this->busyJournal();
        $ratted = array_filter($this->journal->rows, fn (array $r) => $r['corporation_id'] === self::CORP && $r['ref_type'] === 'bounty_prizes');

        foreach ([0 => '', 1 => '2026-12-01 00:00:00', 3 => '2026-10-01 00:00:00'] as $months => $from) {
            $expected = [];
            foreach ($ratted as $row) {
                if ($row['date'] >= $from) {
                    $month = substr($row['date'], 0, 7);
                    $expected[$row['second_party_id']][$month] = ($expected[$row['second_party_id']][$month] ?? 0.0) + $row['amount'];
                }
            }
            $answer = array_map(
                fn (array $character) => array_map(fn (array $month) => $month['bounty'], $character['months']),
                (new RattingIncomeService())->getCorpMonthly(self::CORP, $months)['characters']
            );
            $this->assertEquals($expected, $answer, "$months months");
        }
    }

    /**
     * The point of the change: the rows are asked for from the lowest
     * internal_id in the window up, whichever corporation that row is of. It
     * has to reach the database as a value, since MariaDB scans the whole
     * table when it is a subquery.
     */
    #[DataProvider('windowedReads')]
    public function test_a_read_starts_at_the_first_row_stored_in_its_window(callable $read, string $from): void
    {
        $this->busyJournal();
        $floor = min(array_column(array_filter($this->journal->rows, fn (array $r) => $r['date'] >= $from), 'internal_id'));
        $this->assertGreaterThan(1, $floor);

        [$lookup, $rows] = $this->journal->readsOf($read);

        $this->assertStringContainsString('min("internal_id")', $lookup['query']);
        $this->assertStringContainsString('"internal_id" >= ?', $rows['query']);
        $this->assertContains($floor, $rows['bindings']);
        $this->assertStringContainsString('"date" >= ?', $rows['query']);
        $this->assertStringNotContainsString('min("internal_id")', $rows['query']);
    }

    public static function windowedReads(): array
    {
        $threeMonths = '2026-09-26 19:00:00';

        return [
            'entries'            => [fn () => (new ContributionService())->getCharacterEntries(self::PILOT, self::CORP, 3), $threeMonths],
            'outflows'           => [fn () => (new ContributionService())->getCorpOutflows(self::CORP, 3), $threeMonths],
            'directors'          => [fn () => (new DirectorAttributionService())->getDirectorAttribution(self::CORP, 3, 100), $threeMonths],
            'ratting income'     => [fn () => (new RattingIncomeService())->getCharacterIncome(self::PILOT, self::CORP, 3), $threeMonths],
            'ratting monthly'    => [fn () => (new RattingIncomeService())->getCharacterMonthly(self::PILOT, self::CORP, 3), $threeMonths],
            'ratting breakdown'  => [fn () => (new RattingIncomeService())->getCharacterBreakdown(self::PILOT, self::CORP, 3), $threeMonths],
            'corp monthly'       => [fn () => (new RattingIncomeService())->getCorpMonthly(self::CORP, 3), '2026-10-01 00:00:00'],
        ];
    }

    public function test_reading_the_whole_journal_looks_for_no_start(): void
    {
        $this->busyJournal();

        $reads = $this->journal->readsOf(fn () => (new RattingIncomeService())->getCorpMonthly(self::CORP, 0));

        $this->assertCount(1, $reads);
        $this->assertStringNotContainsString('internal_id', $reads[0]['query']);
    }

    public function test_the_filter_leaves_the_rest_of_the_query_alone(): void
    {
        $this->journal->store(['date' => '2026-12-20 10:00:00', 'second_party_id' => self::PILOT]);
        $this->journal->store(['date' => '2026-12-21 10:00:00', 'second_party_id' => self::OTHER_PILOT]);

        $query = DB::table('corporation_wallet_journals')
            ->where(fn ($q) => $q->where('second_party_id', self::PILOT)->orWhere('second_party_id', self::OTHER_PILOT))
            ->where('division', 1);

        $this->assertSame([1, 2], JournalFilters::datedFrom($query, '2026-12-01 00:00:00')->orderBy('internal_id')->pluck('internal_id')->all());
    }

    /** The internal_ids getCharacterEntries answers with, in its order. */
    private function entryIds(int $months): array
    {
        return array_column((new ContributionService())->getCharacterEntries(self::PILOT, self::CORP, $months)['entries'], 'internal_id');
    }

    /**
     * Two years of two corporations' rows. They are stored in the order SeAT
     * would: mostly soon after their date, one in five up to 30 days late,
     * which is as far back as ESI hands out a journal.
     */
    private function busyJournal(): void
    {
        mt_srand(20261226);
        $now = Carbon::now()->getTimestamp();
        $rows = [];
        for ($i = 0; $i < 600; $i++) {
            $date = $now - mt_rand(0, 730 * 86400);
            $stored = min($now, $date + (mt_rand(1, 5) === 1 ? mt_rand(1, 30 * 86400) : mt_rand(1, 3600)));
            $pilot = mt_rand(0, 1) ? self::PILOT : self::OTHER_PILOT;
            $corp = mt_rand(1, 3) === 1 ? self::OTHER_CORP : self::CORP;
            $rows[] = [$stored, ['corporation_id' => $corp, 'date' => Carbon::createFromTimestamp($date)->toDateTimeString()] + match (mt_rand(0, 3)) {
                0       => ['ref_type' => 'corporation_account_withdrawal', 'first_party_id' => $corp, 'second_party_id' => $pilot, 'amount' => (float) -mt_rand(1, 500)],
                1       => ['ref_type' => 'player_donation', 'first_party_id' => $pilot, 'second_party_id' => $corp, 'amount' => (float) mt_rand(1, 500)],
                default => ['second_party_id' => $pilot, 'amount' => (float) mt_rand(1, 500)],
            }];
        }
        usort($rows, fn (array $a, array $b) => $a[0] <=> $b[0]);
        foreach ($rows as [, $row]) {
            $this->journal->store($row);
        }
        $this->journal->name(self::PILOT, 'Pilot One');
    }
}
