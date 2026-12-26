<?php

namespace CorpWalletManager\Tests\Structure;

use PHPUnit\Framework\TestCase;

/**
 * Diagnostics is for SeAT admins only: nobody else can open it, sees it in the
 * sidebar, or is told about it in Help.
 */
final class DiagnosticsAccessTest extends TestCase
{
    private const SRC = __DIR__ . '/../../src/';

    /** The page, and its tabs by name. */
    private const NAMES = '/diagnostic|health checks|master test|system validation|settings health|data integrity|wallet trace|donation audit|schedule trace|notification testing/i';

    public function test_every_route_to_it_is_for_seat_admins(): void
    {
        $routes = file_get_contents(self::SRC . 'Http/routes.php');
        $this->assertSame(1, preg_match("/\['middleware' => 'can:global\.superuser'\], function \(\) \{(.*?)\n    \}\);/s", $routes, $group));

        $inside = substr_count($group[1], 'DiagnosticController@');
        $this->assertGreaterThan(0, $inside);
        $this->assertSame(substr_count($routes, 'DiagnosticController@'), $inside);
        $this->assertStringNotContainsString("'can:corpwalletmanager", $group[1]);
    }

    public function test_the_sidebar_has_it_right_above_settings_for_seat_admins(): void
    {
        $menu = require self::SRC . 'Config/corpwalletmanager.sidebar.php';
        $entries = array_values($menu)[0]['entries'];

        $at = array_search('corpwalletmanager.diagnostic', array_column($entries, 'route'), true);
        $this->assertNotFalse($at);
        $this->assertSame('global.superuser', $entries[$at]['permission']);
        $this->assertSame('fas fa-stethoscope', $entries[$at]['icon']);
        $this->assertSame('corpwalletmanager.settings', $entries[$at + 1]['route']);
    }

    public function test_no_other_page_names_it_to_anyone_else(): void
    {
        $texts = require self::SRC . 'resources/lang/en/help.php';
        $views = self::SRC . 'resources/views';
        $read = 0;

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($views, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($views) + 1));
            // The page itself is behind the route.
            if (!str_ends_with($name, '.blade.php') || str_starts_with($name, 'diagnostic/')) {
                continue;
            }
            $read++;
            $page = self::whatEveryoneGets(file_get_contents($file->getPathname()));
            $this->assertDoesNotMatchRegularExpression(self::NAMES, $page, $name);

            // A key ending in a number is printed by a loop.
            preg_match_all('/corpwalletmanager::help\.(\w+)(\{\$i\})?/', $page, $printed, PREG_SET_ORDER);
            foreach ($printed as $key) {
                $keys = isset($key[2])
                    ? preg_grep('/^' . $key[1] . '\d+$/', array_keys($texts))
                    : [$key[1]];
                $this->assertNotEmpty($keys, $key[0]);
                foreach ($keys as $one) {
                    $text = str_replace(':diagnostics', '', is_string($texts[$one] ?? '') ? $texts[$one] ?? '' : json_encode($texts[$one]));
                    $this->assertDoesNotMatchRegularExpression(self::NAMES, $text, "$name prints help.$one");
                }
            }
        }
        $this->assertGreaterThan(5, $read);
    }

    /** A text with a :diagnostics part prints the placeholder itself when nobody fills it in. */
    public function test_every_text_with_a_part_for_seat_admins_gets_it(): void
    {
        $texts = require self::SRC . 'resources/lang/en/help.php';
        $help = file_get_contents(self::SRC . 'resources/views/help/index.blade.php');
        $parts = 0;

        foreach ($texts as $key => $text) {
            if (!is_string($text) || !str_contains($text, ':diagnostics')) {
                continue;
            }
            $parts++;
            $printed = preg_replace('/^(faq_a)\d+$/', '$1{$i}', $key);
            $this->assertSame(1, preg_match(
                '/help\.' . preg_quote($printed, '/') . '[\'"], \[\'diagnostics\' => \$seatAdminOnly\([\'"]([\w{}$]+)[\'"]\)\]/',
                $help,
                $call
            ), "help.$key");
            $part = str_replace('{$i}', substr($key, 5), $call[1]);
            $this->assertArrayHasKey($part, $texts, "help.$key");
        }
        $this->assertGreaterThan(0, $parts);
    }

    private static function whatEveryoneGets(string $page): string
    {
        $page = preg_replace('/\{\{--.*?--\}\}/s', '', $page);
        $page = preg_replace("/@can\('global\.superuser'\).*?@endcan/s", '', $page);
        $page = preg_replace("/^ *\/\/.*$/m", '', $page);
        $page = preg_replace("/'diagnostics' => \\\$seatAdminOnly\([^)]*\)/", '', $page);
        $page = preg_replace('/\$seatAdminOnly\([^)]*\)/', '', $page);

        return preg_replace("/can\('global\.superuser'\) \? '(?:[^'\\\\]|\\\\.)*' : ''/", '', $page);
    }
}
