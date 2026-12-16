<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Run history box reads the sample as stored, not as the country form shows it.
 *
 * Four VL country forms strip the detection text out of the result for display, so a
 * current result of "HIV-1 Not Detected" becomes empty and the box read it as a repeat
 * still awaiting its run. Each Enter Result page therefore copies the sample for the box
 * straight after loading it, before any form is included.
 *
 * This checks the order in the page source. Rendering a full Enter Result page needs the
 * header, the menu and every country form's lookups, which no test harness here builds.
 */
final class RunHistorySampleTest extends TestCase
{
    /** @return array<string, array{string, string, string}> page, sample variable, first form include */
    public static function pages(): array
    {
        $form = 'require_once($fileArray';
        return [
            'VL' => ['app/vl/results/update-vl-test-result.php', '$vlQueryInfo', $form],
            'EID' => ['app/eid/results/eid-update-result.php', '$eidInfo', $form],
            'Hepatitis' => ['app/hepatitis/results/hepatitis-update-result.php', '$hepatitisInfo', $form],
            'COVID-19' => ['app/covid-19/results/covid-19-update-result.php', '$covid19Info', $form],
            'TB' => ['app/tb/results/tb-update-result.php', '$tbInfo', $form],
            // CD4 has one result form for every country
            'CD4' => ['app/cd4/results/cd4-update-result.php', '$cd4QueryInfo', 'require_once($cd4Form'],
            'Custom Tests' => [
                'app/generic-tests/results/update-generic-test-result.php',
                '$genericResultInfo',
                "require APPLICATION_PATH . '/includes/_run-history.php'",
            ],
        ];
    }

    #[DataProvider('pages')]
    public function testTheSampleIsCopiedBeforeAnyFormCanChangeIt(string $page, string $sample, string $form): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $page);

        $loaded = strpos($source, "$sample = \$sampleAccess->load(");
        $copied = strpos($source, "\$runHistorySample = $sample;");
        $formIncluded = strpos($source, $form);

        self::assertNotFalse($loaded, "$page loads the sample");
        self::assertNotFalse($copied, "$page copies the sample for the run history");
        self::assertNotFalse($formIncluded, "$page includes its form");
        self::assertGreaterThan($loaded, $copied, 'copied after it is loaded');
        self::assertLessThan($formIncluded, $copied, 'copied before the form can rewrite it');
        // Nothing between loading and copying writes to the sample.
        $between = substr($source, $loaded, $copied - $loaded);
        self::assertSame(1, substr_count($between, "$sample = "), 'nothing changes the sample before the copy');
        self::assertSame(0, substr_count($between, "{$sample}["), 'nothing changes the sample before the copy');
    }
}
