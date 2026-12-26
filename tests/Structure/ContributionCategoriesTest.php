<?php

namespace CorpWalletManager\Tests\Structure;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The contribution categories are spelled out wherever they are added up or
 * shown. One left out of a total or a table goes missing without an error, so
 * a file that names some of them has to name them all, equally often.
 */
final class ContributionCategoriesTest extends TestCase
{
    private const SRC = __DIR__ . '/../../src/';

    #[DataProvider('files')]
    public function test_daily_goals_are_wherever_missions_are(string $file, string $mission, string $dailyGoal): void
    {
        $source = file_get_contents(self::SRC . $file);
        // Comments may name a category or not.
        $source = preg_replace('~^\s*(?://|\*|/\*).*$~m', '', $source);

        $missions = preg_match_all($mission, $source);

        $this->assertGreaterThan(0, $missions);
        $this->assertSame($missions, preg_match_all($dailyGoal, $source));
    }

    public static function files(): array
    {
        $columns = ['/\bmission_(?:amount|count)\b/', '/\bdaily_goal_(?:amount|count)\b/'];
        $rate = ['/\balliance_tax_mission_pct\b/', '/\balliance_tax_daily_goal_pct\b/'];

        return [
            'alliance tax, income'       => ['Services/AllianceTaxService.php', ...$columns],
            'alliance tax, rates'        => ['Services/AllianceTaxService.php', ...$rate],
            'contributions, rates'       => ['Services/ContributionService.php', ...$rate],
            'contributions, lists'       => ['Services/ContributionService.php', "/'mission', /", "/'daily_goal', /"],
            'export'                     => ['Services/DataExportService.php', ...$columns],
            'member page and rank'       => ['Http/Controllers/WalletController.php', ...$columns],
            'member page, empty answers' => ['Http/Controllers/WalletController.php', "/'mission' => 0\.0/", "/'daily_goal' => 0\.0/"],
            'settings, saved'            => ['Http/Controllers/SettingsController.php', ...$rate],
            'settings, page'             => ['resources/views/settings.blade.php', ...$rate],
            'report, CSV'                => ['Http/Controllers/ReportsController.php', ...$columns],
            'report, built'              => ['Jobs/GenerateReport.php', ...$columns],
            'report, PDF'                => ['resources/views/reports/pdf/_retro_sections.blade.php', "/mission_amount|'mission'|>Mission</", "/daily_goal_amount|'daily_goal'|>Daily Goals</"],
            'director page'              => ['resources/views/director.blade.php', "/mission_amount|per_bucket\.mission|^\s+mission:|>Mission</m", "/daily_goal_amount|per_bucket\.daily_goal|^\s+daily_goal:|>Daily Goals</m"],
            'member page, bars'          => ['resources/views/member.blade.php', "/\['mission',/", "/\['daily_goal',/"],
        ];
    }

    /** A placeholder row narrower than its table leaves a gap under the last columns. */
    #[DataProvider('tables')]
    public function test_a_tables_placeholder_spans_every_column(string $table): void
    {
        $page = file_get_contents(self::SRC . 'resources/views/director.blade.php');

        $this->assertSame(1, preg_match('~id="' . $table . '">(.*?)</table>~s', $page, $html));
        $this->assertSame(1, preg_match('~colspan="(\d+)"~', $html[1], $span));
        $this->assertSame(substr_count($html[1], '<th'), (int) $span[1] + substr_count($html[1], '<thead'));
    }

    public static function tables(): array
    {
        return [['cwm-contrib-table'], ['cwm-alliance-tax-table']];
    }
}
