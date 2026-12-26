<?php

namespace CorpWalletManager\Tests\Unit;

use Carbon\Carbon;
use CorpWalletManager\Services\DataExportService;
use CorpWalletManager\Tests\Journal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

/** The Contributions section of Data Export, read from the table the plugin's migrations make. */
final class DataExportTest extends TestCase
{
    private const CORP = 98000001;
    private const PILOT = 90000001;

    private Journal $journal;

    protected function setUp(): void
    {
        $this->journal = new Journal();
        $this->journal->contributions();
    }

    protected function tearDown(): void
    {
        $this->journal->close();
    }

    public function test_it_holds_the_months_asked_for_oldest_first(): void
    {
        foreach (['2026-11', '2025-12', '2026-10', '2026-12'] as $i => $period) {
            $this->counted($period, ['ratting_amount' => 100 + $i, 'ratting_count' => 1]);
        }
        $this->counted('2026-11', ['ratting_amount' => 7], self::PILOT, 98000002);

        $months = array_map(
            fn (array $row) => $row['year'] . '-' . $row['month'] . ' ' . $row['ratting_amount'],
            $this->export('2025-12-15', '2026-11-03')
        );

        $this->assertSame(['2025-12 101', '2026-10 102', '2026-11 100'], $months);
    }

    public function test_the_total_is_what_the_member_paid_in(): void
    {
        $this->counted('2026-11', [
            'ratting_amount' => 1, 'mission_amount' => 10, 'industry_amount' => 100, 'tax_payment_amount' => 1000,
            'donation_voluntary_amount' => 10000, 'withdrawal_amount' => 500000,
        ]);

        [$row] = $this->export('2026-11-01', '2026-11-30');

        $this->assertSame('11111', $row['total_amount']);
        $this->assertSame('500000', $row['withdrawal_amount']);
        $this->assertSame((string) self::PILOT, $row['character_id']);
    }

    private function counted(string $period, array $figures, int $pilot = self::PILOT, int $corporation = self::CORP): void
    {
        DB::table('corpwalletmanager_character_contributions')->insert(
            ['corporation_id' => $corporation, 'character_id' => $pilot, 'period' => $period] + $figures
        );
    }

    /** @return array<int, array<string, string>> the rows, by column name */
    private function export(string $from, string $to): array
    {
        $build = new \ReflectionMethod(DataExportService::class, 'buildContributions');
        $section = $build->invoke(new DataExportService(), self::CORP, Carbon::parse($from), Carbon::parse($to));
        $header = array_shift($section);

        return array_map(fn (array $row) => array_combine($header, $row), $section);
    }
}
