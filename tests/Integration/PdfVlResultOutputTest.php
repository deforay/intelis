<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfOutputTestCase;
use Tests\Support\PrintsSigners;
use Tests\Support\PrintsVlResults;

use const COUNTRY\BURKINA_FASO;
use const COUNTRY\CAMEROON;
use const COUNTRY\DRC;
use const COUNTRY\PNG;
use const COUNTRY\RWANDA;
use const COUNTRY\SIERRA_LEONE;
use const COUNTRY\SOUTH_SUDAN;

/**
 * VL result PDFs, one per country form and report format. See Tests\Support\PdfOutputTestCase.
 */
final class PdfVlResultOutputTest extends PdfOutputTestCase
{
    use PrintsSigners;
    use PrintsVlResults;

    public static function pdfProvider(): array
    {
        return [
            'VL result, South Sudan form' => ['vl-result-south-sudan'],
            'VL result, Sierra Leone form' => ['vl-result-sierra-leone'],
            'VL result, DRC form' => ['vl-result-drc'],
            'VL result, Cameroon form' => ['vl-result-cameroon'],
            'VL result, PNG form' => ['vl-result-png'],
            'VL result, Rwanda form' => ['vl-result-rwanda'],
            'VL result, Burkina Faso form' => ['vl-result-burkina-faso'],
            'VL result, Cameroon CRESAR report format' => ['vl-result-cameroon-cresar'],
        ];
    }

    /**
     * The form, what has a date, who signs, whose signatures the form prints, and
     * the lab's report format.
     *
     * @return iterable<string, array{int, bool, bool, list<string>, list<string>, ?string}>
     */
    public static function signOffs(): iterable
    {
        $forms = [
            'Rwanda' => [RWANDA, false], 'DRC' => [DRC, false], 'South Sudan' => [SOUTH_SUDAN, true],
            'Burkina Faso' => [BURKINA_FASO, true], 'Sierra Leone' => [SIERRA_LEONE, true],
            // These two print no signature for one of the signers, or for either
            'Cameroon' => [CAMEROON, true, ['Approver']], 'PNG' => [PNG, false, []],
            'Cameroon CRESAR' => [CAMEROON, true, ['Reviewer', 'Approver'], 'pdf/result-pdf-cameroon-cresar.php'],
        ];
        foreach ($forms as $name => $values) {
            [$form, $printsReviewer] = $values;
            $print = [$values[2] ?? ['Reviewer', 'Approver'], $values[3] ?? null];
            yield "$name, no sign-off" => [$form, false, false, [], ...$print];
            yield "$name, reviewed" => [$form, true, false, $printsReviewer ? ['Reviewer'] : [], ...$print];
            yield "$name, approved" => [$form, false, true, ['Approver'], ...$print];
        }
    }

    /**
     * With no signer recorded, the ones the instrument names print for a review
     * or an approval that has a date, each on its own.
     *
     * @param list<string> $signers
     * @param list<string> $withSignature
     */
    #[RunInSeparateProcess]
    #[DataProvider('signOffs')]
    public function testTheInstrumentsSignersNeedADate(
        int $form,
        bool $reviewed,
        bool $approved,
        array $signers,
        array $withSignature,
        ?string $format
    ): void {
        $date = '2026-09-30 15:00:00';
        $this->resultReady('vl', ['vl_form' => (string) $form], [1 => [
            'instrument_id' => 'signers-1',
            'result_reviewed_by' => null, 'result_reviewed_datetime' => $reviewed ? $date : null,
            'result_approved_by' => null, 'result_approved_datetime' => $approved ? $date : null,
        ]]);
        if ($format !== null) {
            LegacyAppHarness::db()->rawQuery(
                'UPDATE facility_details SET report_format = ?',
                [json_encode(['vl' => $format])]
            );
        }
        $signatures = [
            'Reviewer' => $this->addSigner('2', 'Usual Reviewer'),
            'Approver' => $this->addSigner('3', 'Usual Approver'),
        ];
        LegacyAppHarness::db()->insert('instruments', [
            'instrument_id' => 'signers-1', 'machine_name' => 'Platform S', 'status' => 'active',
            'reviewed_by' => '{"vl": "2"}', 'approved_by' => '{"vl": "3"}',
        ]);
        $pdf = $this->vlPdf('1');
        $text = self::pageText($pdf, 1);
        $hashes = $this->imageHashes($pdf, 1);

        foreach ($signatures as $role => $signature) {
            $signs = in_array($role, $signers, true);
            self::assertSame($signs, str_contains($text, "Usual $role"), "the $role's name");
            $prints = $signs && in_array($role, $withSignature, true);
            self::assertSame($prints, in_array($signature, $hashes, true), "the $role's signature");
        }
    }
}
