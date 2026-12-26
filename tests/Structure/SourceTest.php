<?php

namespace CorpWalletManager\Tests\Structure;

use PHPUnit\Framework\TestCase;

/**
 * What has to stay true of the source as a whole.
 */
final class SourceTest extends TestCase
{
    /**
     * tests/composer.json lets Carbon 2 install past four advisories: these
     * calls take quadratic time in the length of the string they are given.
     * That is only safe while Corp Wallet Manager never makes them, since a
     * format or duration typed by a user could then stall a request.
     */
    public function test_nothing_calls_the_carbon_parsers_its_tests_install_past(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $read = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $read++;
            $this->assertDoesNotMatchRegularExpression(
                '/(?:isoFormat|translatedFormat|fromString|parseFromLocale|translateTimeString(?:To)?|createFromLocale\w*|createFromIsoFormat)\s*\(|CarbonInterval::(?:make|createFromFormat)\s*\(/',
                file_get_contents($file->getPathname()),
                substr($file->getPathname(), strlen($src) + 1) . ' calls a Carbon parser that is slow on a long string'
            );
        }
        $this->assertGreaterThan(50, $read);
    }
}
