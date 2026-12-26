<?php

namespace CorpWalletManager\Tests\Unit;

use Carbon\Carbon;
use CorpWalletManager\Models\Settings;
use CorpWalletManager\Services\AllianceTaxService;
use CorpWalletManager\Services\ContributionService;
use CorpWalletManager\Services\DataExportService;
use CorpWalletManager\Tests\Journal;
use CorpWalletManager\Tests\NoLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What CCP pays the corporation when a member completes a daily goal: who it is
 * counted for, from when, and that every total has it.
 */
final class DailyGoalsTest extends TestCase
{
    private const CORP = 98000001;
    private const PILOT = 90000001;
    private const PAYER = 1000413;

    private Journal $journal;

    protected function setUp(): void
    {
        Carbon::setTestNow('2026-12-26 19:00:00');
        NoLog::$lines = [];
        $this->journal = new Journal();
        $this->journal->contributions();
        $this->journal->name(self::PILOT, 'Test Pilot');
    }

    protected function tearDown(): void
    {
        $lines = NoLog::$lines;
        $this->journal->close();
        Carbon::setTestNow();
        $this->assertSame([], $lines);
    }

    #[DataProvider('payouts')]
    public function test_a_payout_is_the_members_own(array $row, ?array $expected): void
    {
        $this->journal->store($row + ['date' => '2026-12-20 10:00:00', 'ref_type' => 'daily_goal_payouts', 'first_party_id' => self::PAYER, 'amount' => 75000.0]);

        $this->assertSame($expected, (new ContributionService())->classify($this->rows()->first()));
    }

    public static function payouts(): array
    {
        $member = ['character_id' => self::PILOT, 'bucket' => 'daily_goal'];

        return [
            'a goal'                     => [['second_party_id' => self::PILOT], $member],
            'a bonus'                    => [['second_party_id' => self::PILOT, 'amount' => 1200000.0], $member],
            'nobody named'               => [['second_party_id' => null], null],
            'an NPC named'               => [['second_party_id' => 1000125], null],
            'the corporation named'      => [['second_party_id' => self::CORP], null],
            'the corporation as context' => [['second_party_id' => self::PILOT, 'context_id' => self::CORP, 'context_id_type' => 'corporation_id'], $member],
        ];
    }

    public function test_only_payouts_from_the_update_on_are_counted(): void
    {
        $this->payout('2026-11-10');
        $this->payout('2026-12-02');
        // 3.0.3 had read those two.
        Settings::setSetting('contributions_last_internal_id', 2);
        Settings::setSetting('contributions_second_party_from_internal_id', 0);
        // Stored between its last scan and the update.
        $this->payout('2026-12-03');

        $this->scan();
        $this->payout('2026-12-04');
        $this->scan();

        $this->assertSame(['2026-12' => [150000.0, 2, 150000.0]], $this->counted());
    }

    public function test_a_backfill_leaves_the_months_before_the_update_as_they_were(): void
    {
        $this->journal->store(['date' => '2026-11-10 10:00:00', 'second_party_id' => self::PILOT, 'amount' => 500.0]);
        // The last row 3.0.3 read.
        $this->payout('2026-11-11');
        Settings::setSetting('contributions_last_internal_id', 2);
        Settings::setSetting('contributions_second_party_from_internal_id', 0);
        $this->payout('2026-12-04');

        // Run before the hourly scan had the chance to.
        $this->backfill();

        $this->assertSame(['2026-11' => [0.0, 0, 500.0], '2026-12' => [75000.0, 1, 75000.0]], $this->counted());
    }

    public function test_a_first_install_counts_its_whole_history(): void
    {
        $this->payout('2026-11-10');
        $this->payout('2026-12-04');

        (new ContributionService())->setWatermark(2);
        $this->backfill();

        $this->assertSame(['2026-11' => [75000.0, 1, 75000.0], '2026-12' => [75000.0, 1, 75000.0]], $this->counted());
    }

    public function test_every_total_has_them(): void
    {
        $this->accounts();
        foreach (['alliance_tax_ratting_pct' => 10, 'alliance_tax_daily_goal_pct' => 50] as $key => $rate) {
            Settings::setSetting($key, $rate);
        }
        $this->journal->store(['date' => '2026-12-01 10:00:00', 'second_party_id' => self::PILOT, 'amount' => 1000.0]);
        $this->payout('2026-12-02');
        $this->payout('2026-12-03');
        Settings::setSetting('contributions_last_internal_id', 0);
        $this->scan();

        $service = new ContributionService();

        $summary = $service->getCharacterSummary(self::PILOT, self::CORP, 1);
        $this->assertSame([150000.0, 151000.0, 3], [$summary['daily_goal_amount'], $summary['total_contribution_amount'], $summary['contribution_count']]);
        $this->assertSame(['amount' => 150000.0, 'count' => 2], $service->getCharacterByCategory(self::PILOT, self::CORP, 1)['by_period'][0]['daily_goal']);
        $this->assertSame(151000.0, $service->getCorpMemberSummary(self::CORP, 1)['members'][0]['lifetime_contribution']);

        [$top] = $service->getTopContributors(self::CORP, '2026-12')['contributors'];
        $this->assertSame([150000.0, 151000.0, 75100.0, 75900.0], [$top['daily_goal_amount'], $top['total_contribution_amount'], $top['alliance_tax_amount'], $top['net_to_corp_amount']]);
        $this->assertSame(150000.0, $top['alts'][0]['daily_goal_amount']);

        $attribution = $service->getProfitAttribution(self::CORP, '2026-12');
        $this->assertSame(151000.0, $attribution['total_contribution']);
        $this->assertSame(['daily_goal', 150000.0, 1], [$attribution['by_activity'][0]['activity'], $attribution['by_activity'][0]['total'], $attribution['by_activity'][0]['member_count']]);

        $trend = array_column($service->getProfitAttributionTrend(self::CORP, 1)['categories'], null, 'category');
        $this->assertSame(150000.0, $trend['daily_goal']['total']);

        [$month] = (new AllianceTaxService())->getReconciliation(self::CORP, 1)['periods'];
        $this->assertSame([150000.0, 75000.0, 75100.0], [$month['income']['daily_goal'], $month['expected']['per_bucket']['daily_goal'], $month['expected']['total']]);
        $this->assertSame(75100.0, (new AllianceTaxService())->getExpectedAllianceTaxForRange(self::CORP, '2026-12-01', '2026-12-31')['total_expected']);

        $build = new \ReflectionMethod(DataExportService::class, 'buildContributions');
        [$header, $row] = $build->invoke(new DataExportService(), self::CORP, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
        $export = array_combine($header, $row);
        $this->assertSame(['150000', '2', '151000'], [$export['daily_goal_amount'], $export['daily_goal_count'], $export['total_amount']]);
    }

    public function test_the_migration_adds_to_what_is_there_and_can_run_twice(): void
    {
        $migration = new \AddDailyGoalsToCorpwalletmanagerContributions();
        $migration->down();
        $this->assertFalse((new ContributionService())->cacheIsReady());
        DB::table('corpwalletmanager_character_contributions')->insert(['corporation_id' => self::CORP, 'character_id' => self::PILOT, 'period' => '2026-11', 'ratting_amount' => 5]);

        $migration->up();
        $migration->up();

        $this->assertTrue((new ContributionService())->cacheIsReady());
        $row = DB::table('corpwalletmanager_character_contributions')->first();
        $this->assertSame([5.0, 0.0, 0], [(float) $row->ratting_amount, (float) $row->daily_goal_amount, (int) $row->daily_goal_count]);
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('corpwalletmanager_character_contributions', 'daily_goal_amount'));
    }

    private function payout(string $day): void
    {
        $this->journal->store(['date' => $day . ' 10:00:00', 'ref_type' => 'daily_goal_payouts', 'first_party_id' => self::PAYER, 'second_party_id' => self::PILOT, 'amount' => 75000.0]);
    }

    /** What the hourly job does with the rows since its last run. */
    private function scan(): void
    {
        $service = new ContributionService();
        $rows = $this->rows()->where('internal_id', '>', $service->getWatermark());
        $service->applyJournalBatch($rows);
        $service->setWatermark((int) $rows->max('internal_id'));
    }

    /** What the backfill command does: clear, move the watermark, replay. */
    private function backfill(): void
    {
        DB::table('corpwalletmanager_character_contributions')->delete();
        $service = new ContributionService();
        $service->setWatermark((int) $this->rows()->max('internal_id'));
        $service->applyJournalBatch($this->rows());
    }

    private function rows(): \Illuminate\Support\Collection
    {
        return DB::table('corporation_wallet_journals')->orderBy('internal_id')->get();
    }

    /** @return array<string, array{float, int, float}> daily goals, how many, and the total, by month */
    private function counted(): array
    {
        return DB::table('corpwalletmanager_character_contributions')->orderBy('period')->get()
            ->mapWithKeys(fn ($r) => [$r->period => [(float) $r->daily_goal_amount, (int) $r->daily_goal_count, (float) $r->total_contribution_amount]])
            ->all();
    }

    /** SeAT's accounts, which put a pilot's characters under their main. */
    private function accounts(): void
    {
        Schema::create('refresh_tokens', function ($table) {
            $table->bigInteger('character_id');
            $table->integer('user_id');
            $table->softDeletes();
        });
        Schema::create('users', function ($table) {
            $table->integer('id');
            $table->bigInteger('main_character_id');
        });
    }
}
