<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use PHPUnit\Framework\TestCase;

/**
 * The Custom Test export/import file (version 2) must carry the answers a test
 * marks as critical results, so the result PDF flags them on the instance the
 * test is imported into too.
 */
final class CustomTestPortableResultsConfigTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/app/generic-tests/configuration/_portable-results-config.php';
    }

    public function testExportMarksOnlyTheCriticalAnswers(): void
    {
        $portable = portableResultsConfigToV2([
            'result_type' => ['1' => 'qualitative'],
            'sub_test_name' => ['1' => 'HPV'],
            'methods' => ['1' => ['Xpert HPV - HPV 16']],
            'qualitative' => [
                'expectedResult' => ['1' => ['1' => 'Positive', '2' => 'Negative']],
                'resultCode' => ['1' => ['1' => 'POS', '2' => 'NEG']],
                'sortOrder' => ['1' => ['1' => '1', '2' => '2']],
                'critical' => ['1' => ['1' => 'yes', '2' => 'no']],
            ],
        ]);

        self::assertSame(
            [
                ['value' => 'Positive', 'code' => 'POS', 'sort' => '1', 'critical' => 'yes'],
                ['value' => 'Negative', 'code' => 'NEG', 'sort' => '2'],
            ],
            $portable['sub_tests'][0]['options']
        );
    }

    public function testImportRestoresTheCriticalAnswers(): void
    {
        $config = portableResultsConfigFromV2(['sub_tests' => [[
            'name' => 'HPV',
            'result_type' => 'qualitative',
            'methods' => ['Xpert HPV - HPV 16'],
            'options' => [
                ['value' => 'Positive', 'code' => 'POS', 'sort' => '1', 'critical' => 'yes'],
                ['value' => 'Negative', 'code' => 'NEG', 'sort' => '2'],
            ],
        ]]]);

        self::assertSame(['1' => ['1' => 'yes', '2' => 'no']], $config['qualitative']['critical']);
        // And back again: the round trip loses nothing.
        self::assertSame(
            'yes',
            portableResultsConfigToV2($config)['sub_tests'][0]['options'][0]['critical'] ?? null
        );
    }

    public function testTheAnalyzerNamesAndValuesTravelWithTheTest(): void
    {
        $config = [
            'result_type' => ['1' => 'qualitative', '2' => 'quantitative'],
            'sub_test_name' => ['1' => 'HPV', '2' => 'Load'],
            'methods' => ['1' => ['A'], '2' => ['B']],
            'analyzer_names' => ['1' => 'HPV16', '2' => ''],
            'qualitative' => [
                'expectedResult' => ['1' => ['1' => 'Positive', '2' => 'Negative']],
                'analyzerValues' => ['1' => ['1' => 'POS, DETECTED', '2' => '']],
            ],
        ];

        $portable = portableResultsConfigToV2($config);
        self::assertArrayNotHasKey('analyzer_names', $portable);
        self::assertSame('HPV16', $portable['sub_tests'][0]['analyzer_names']);
        self::assertArrayNotHasKey('analyzer_names', $portable['sub_tests'][1]);
        self::assertArrayNotHasKey('analyzer_values', $portable['sub_tests'][0]['options'][1]);

        $restored = portableResultsConfigFromV2($portable);
        self::assertEquals($config['analyzer_names'], $restored['analyzer_names']);
        self::assertEquals($config['qualitative']['analyzerValues'], $restored['qualitative']['analyzerValues']);
    }
}
