<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use App\Interop\RwandaVlFhirSend;
use App\Utilities\OutputEscapeUtility;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The Rwanda VL FHIR send (app/vl/interop/fhir/forms/rwanda/send-rwanda.php)
 * includes a format file per row and json_encode()s the array it returns.
 *
 * The fixtures in tests/Fixtures/fhir are the bundles the format files produced
 * for a plain row while they still built JSON by joining strings, so they pin
 * the structure the receiver has always been sent.
 */
final class RwandaVlFhirBundleTest extends TestCase
{
    private const FORMAT_DIR = __DIR__ . '/../../../app/vl/interop/fhir/forms/rwanda/result-fhir-formats';
    private const FIXTURE_DIR = __DIR__ . '/../../Fixtures/fhir';

    public static function formats(): array
    {
        return [
            'result' => ['return-result.php', 'rwanda-vl-result.json'],
            'rejected' => ['return-rejected.php', 'rwanda-vl-rejected.json'],
        ];
    }

    #[DataProvider('formats')]
    public function testPlainRowKeepsTodaysStructure(string $formatFile, string $fixture): void
    {
        $bundle = self::build($formatFile, [
            'result' => '1200',
            'external_sample_code' => 'EXT-001',
            'vl_result_category' => 'not suppressed',
        ]);

        $fixtureJson = (string) file_get_contents(self::FIXTURE_DIR . '/' . $fixture);
        $expected = json_decode($fixtureJson, true, 512, JSON_THROW_ON_ERROR);
        if (isset($expected['entry'][4]['resource']['effectiveDateTime'])) {
            // The format stamps today's date.
            $expected['entry'][4]['resource']['effectiveDateTime'] = date('Y-m-d');
        }

        $this->assertSame($expected, self::roundTrip($bundle));
    }

    #[DataProvider('formats')]
    public function testQuotesBackslashesAndEncodedTextGoOutAsTyped(string $formatFile, string $fixture): void
    {
        // As _sanitizeInput() stores them: < > & become entities, quotes and backslashes stay.
        $bundle = self::build($formatFile, [
            'result' => '&lt; 40 "copies"',
            'external_sample_code' => 'A\\B',
            'vl_result_category' => 'suppressed',
        ]);

        $sent = self::roundTrip($bundle);

        $identifier = $sent['entry'][0]['resource']['identifier'][1];
        $this->assertSame('http://openhie.org/fhir/lab-integration/test-order-number', $identifier['system']);
        $this->assertSame('A\\B', $identifier['value']);

        if ($formatFile === 'return-result.php') {
            $this->assertSame('< 40 "copies"', $sent['entry'][4]['resource']['valueString']);
        }
    }

    public static function formatFileRows(): array
    {
        return [
            'accepted with result' => ['no', '1200', 7, 'return-result.php'],
            'null rejection flag with result' => [null, '1200', 7, 'return-result.php'],
            'empty rejection flag with result' => ['', '1200', 7, 'return-result.php'],
            'rejected' => ['yes', null, 4, 'return-rejected.php'],
            'status rejected wins over result' => ['no', '1200', 4, 'return-rejected.php'],
            'no result yet' => [null, null, 6, null],
            'empty result' => [null, '', 6, null],
        ];
    }

    #[DataProvider('formatFileRows')]
    public function testFormatFilePicksTheRowsOwnBundle(
        ?string $isSampleRejected,
        ?string $result,
        int $resultStatus,
        ?string $expected
    ): void {
        $row = [
            'is_sample_rejected' => $isSampleRejected,
            'result' => $result,
            'result_status' => $resultStatus,
        ];

        $this->assertSame($expected, RwandaVlFhirSend::formatFile($row));
    }

    /** Runs the format file with the variables send-rwanda.php sets for a row. */
    private static function build(string $formatFile, array $storedRow): array
    {
        $row = OutputEscapeUtility::plainTextDeep($storedRow);
        $formAttributes = ['fhir' => [
            'OHRI_ENCOUNTER_UUID' => 'enc-1',
            'serviceRequest' => 'sr-1',
            'task' => 'task-1',
            'specimen' => 'spec-1',
            'patient' => 'pat-1',
        ]];
        $fhirFacilityId = 'fac-1';
        $fhirLabId = 'lab-1';
        $lastModifiedDateTime = '2026-11-30';
        $sampleCollectionDate = '2026-11-20';
        $testerFirstName = 'tester';
        $testerLastName = 'tester';
        $testerPhoneNumber = '0780000000';
        $specimenCode = 'venous-blood';
        $rejectionReasonCode = '3';
        $rejectionReason = ' Hemolyzed ';

        $bundle = include self::FORMAT_DIR . '/' . $formatFile;
        self::assertIsArray($bundle);
        return $bundle;
    }

    /** What the receiver decodes from what send-rwanda.php posts. */
    private static function roundTrip(array $bundle): array
    {
        $json = json_encode($bundle, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
