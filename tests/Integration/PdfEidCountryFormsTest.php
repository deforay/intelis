<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Helpers\Pdf\MpdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Services\CommonService;
use App\Utilities\DownloadTokenUtility;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\KeepsTcpdfLayout;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfFingerprint;
use Tests\Support\PdfOutputTestCase;
use Tests\Support\PrintsSigners;

use const COUNTRY\BURKINA_FASO;
use const COUNTRY\CAMEROON;
use const COUNTRY\DRC;
use const COUNTRY\RWANDA;
use const COUNTRY\SIERRA_LEONE;
use const COUNTRY\SOUTH_SUDAN;
use const SAMPLE_STATUS\REJECTED;

/**
 * The EID result PDF on the country forms printed from their HTML, with
 * TCPDF's layout (see KeepsTcpdfLayout). The Rwanda form, and what every form
 * shares, are in PdfEidResultTest.
 */
#[Group('poppler')]
final class PdfEidCountryFormsTest extends PdfOutputTestCase
{
    use KeepsTcpdfLayout;
    use PrintsSigners;

    /** The forms still match their snapshots. */
    public static function pdfProvider(): array
    {
        return [
            'EID result, Burkina Faso form' => ['eid-result-burkina-faso'],
            'EID result, DRC form' => ['eid-result-drc'],
            'EID result, Cameroon form' => ['eid-result-cameroon'],
            'EID result, Sierra Leone form' => ['eid-result-sierra-leone'],
            'EID result, South Sudan form' => ['eid-result-south-sudan'],
        ];
    }

    /** @return array<string, array{int}> */
    public static function forms(): array
    {
        return [
            'Burkina Faso' => [BURKINA_FASO], 'DRC' => [DRC], 'Cameroon' => [CAMEROON],
            'Sierra Leone' => [SIERRA_LEONE], 'South Sudan' => [SOUTH_SUDAN],
        ];
    }

    /**
     * TCPDF's print was recorded with the dates in the configured format, the
     * age in the words the forms now print, and the labels they now print it under.
     */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testThePrintKeepsTcpdfsLinesInTheirPlaces(int $form): void
    {
        $name = [
            BURKINA_FASO => 'burkina-faso', DRC => 'drc', CAMEROON => 'cameroon', SIERRA_LEONE => 'sierra-leone',
            SOUTH_SUDAN => 'south-sudan',
        ][$form];
        $this->formReady($form);
        $this->assertKeepsTcpdfLayout(
            $this->eidPdf(),
            __DIR__ . "/../Fixtures/pdf-layout/eid-result-$name-tcpdf.json"
        );
    }

    /** Each page prints its own sample, and TCPDF is never loaded. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testEachPagePrintsItsOwnSample(int $form): void
    {
        $this->formReady($form);
        $pdf = $this->eidPdf();

        self::assertFalse(class_exists(\TCPDF::class, false), 'the print loads no TCPDF');
        self::assertSame(2, PdfFingerprint::of($pdf)['pages']);
        self::assertMatchesRegularExpression(
            '/^(?=.*INF-0001)(?=.*EID-TEST-0001).*R[eé]sult(at)?\s+:\s+Positive/su',
            self::pageText($pdf, 1)
        );
        self::assertMatchesRegularExpression(
            '/^(?=.*INF-0002)(?=.*EID-TEST-0002).*R[eé]sult(at)?\s+:\s+Negative/su',
            self::pageText($pdf, 2)
        );
    }

    /** A rejected sample says so, and why, and names no tester. One that keeps a result says so too. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testRejectedSamplePrintsItsRejection(int $form): void
    {
        $this->formReady($form);
        $db = LegacyAppHarness::db();
        $reason = (int) $db->insert('r_eid_sample_rejection_reasons', [
            'rejection_reason_name' => 'Volume <1ml', 'rejection_reason_status' => 'active',
        ]);
        // Either the status or the flag marks a rejection.
        $db->whereEq('eid_id', 1);
        $db->update('form_eid', [
            'result' => null, 'result_status' => REJECTED, 'reason_for_sample_rejection' => $reason,
        ]);
        $db->whereEq('eid_id', 2);
        $db->update('form_eid', ['is_sample_rejected' => 'yes', 'reason_for_sample_rejection' => $reason]);
        $pdf = $this->eidPdf();

        $text = self::pageText($pdf, 1);
        self::assertMatchesRegularExpression('/R[eé]sult(at)?\s+:\s+(Rejected|Rejeté)\s/u', $text);
        self::assertMatchesRegularExpression('/(Rejection Reason|Motif du rejet)\s+:\s+Volume <1ml/', $text);
        self::assertStringNotContainsString('TESTED BY', $text, 'a rejected sample was not tested');
        $text = self::pageText($pdf, 2);
        self::assertMatchesRegularExpression('/:\s+Negative \((Rejected|Rejeté)\)/u', $text);
        self::assertStringContainsString('Volume <1ml', $text);
    }

    /** A reason left behind by a rejection since undone does not print. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testAReasonPrintsOnlyOnARejectedSample(int $form): void
    {
        $this->formReady($form);
        $db = LegacyAppHarness::db();
        $reason = (int) $db->insert('r_eid_sample_rejection_reasons', [
            'rejection_reason_name' => 'Volume <1ml', 'rejection_reason_status' => 'active',
        ]);
        $db->whereEq('eid_id', 1);
        $db->update('form_eid', ['is_sample_rejected' => 'no', 'reason_for_sample_rejection' => $reason]);

        self::assertStringNotContainsString('Volume', self::pageText($this->eidPdf(), 1));
    }

    /** The age is the one at the sample's collection: see EidService::ageAtCollection(). */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testAgePrintsAsItWasAtCollection(int $form): void
    {
        $this->formReady($form, ['child_dob' => '2026-03-25', 'child_age' => '2']);

        self::assertMatchesRegularExpression('/\s5 Months\s+Male/', self::pageText($this->eidPdf(), 1));
    }

    /** @return array<string, array{int}> every form printed from HTML */
    public static function htmlForms(): array
    {
        return self::forms() + ['Rwanda' => [RWANDA]];
    }

    /** The sex prints translated, however it was typed or sent. */
    #[RunInSeparateProcess]
    #[DataProvider('htmlForms')]
    public function testSexPrintsTranslated(int $form): void
    {
        $this->formReady($form, ['child_gender' => 'FEMALE']);
        // Read by the tests' _translate(). This test has a process of its own, so it does not leak.
        $GLOBALS['testTranslations'] = ['Female' => 'Femme'];

        $text = self::pageText($this->eidPdf(), 1);
        self::assertStringContainsString('Femme', $text);
        self::assertStringNotContainsStringIgnoringCase('female', $text);
    }

    /** An ID of 0 is an ID. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testAnIdOfZeroPrints(int $form): void
    {
        $this->formReady($form, ['child_id' => '0']);

        self::assertMatchesRegularExpression('/(ART-77|2026 10:00|Baby)\s+0\s/', self::pageText($this->eidPdf(), 1));
    }

    /**
     * A stored value prints as the text it holds, and nothing after it goes
     * missing. A comment prints once.
     */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testStoredValuesPrintAsText(int $form): void
    {
        $this->formReady($form, [
            'child_id' => '<i>7</i>', 'sample_code' => '<b>B</b>',
            'lab_tech_comments' => 'Below &lt;LDL <title>hidden?',
        ]);
        $text = self::pageText($this->eidPdf(), 1);

        self::assertStringContainsString('<b>B</b>', $text);
        self::assertStringContainsString('<i>7</i>', $text);
        self::assertSame(1, substr_count($text, 'Below <LDL <title>hidden?'));
        self::assertMatchesRegularExpression('/Printed on|Imprimé le/u', $text, 'nothing after it goes missing');
    }

    /** Encrypted patient details print as the values they hold. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testEncryptedDetailsPrintDecrypted(int $form): void
    {
        $this->formReady($form);
        $db = LegacyAppHarness::db();
        $key = $db->rawQueryOne("SELECT value FROM global_config WHERE name = 'key'")['value'];
        $db->whereEq('eid_id', 1);
        $db->update('form_eid', ['is_encrypted' => 'yes'] + array_map(
            static fn(string $value): string => CommonService::encrypt($value, $key),
            ['child_id' => 'INF-9', 'child_name' => 'Hidden', 'mother_id' => 'ART-9']
        ));

        $printed = match ($form) {
            BURKINA_FASO, SIERRA_LEONE, SOUTH_SUDAN => '/Hidden\s+ART-9\s+INF-9\s/',
            DRC => '/2026 10:00\s+INF-9\s/',
            CAMEROON => '/Hidden\s+INF-9\s/',
        };
        self::assertMatchesRegularExpression($printed, self::pageText($this->eidPdf(), 1));
    }

    /** In one print, each sample is a draft or not by its own fields. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testDraftMarkFollowsEachSample(int $form): void
    {
        $this->formReady($form, ['lab_tech_comments' => 'Checked'], [
            'r_mandatory_fields' => 'sample_code,lab_tech_comments',
        ]);
        $pdf = $this->eidPdf();

        self::assertStringNotContainsString('DRAFT', self::watermarkText($pdf, 1), 'sample 1 has every field');
        self::assertStringContainsString('DRAFT', self::watermarkText($pdf, 2), 'sample 2 lacks a comment');
    }

    /** Each signer's row holds their own signature. The one who revised the report once had the reviewer's. */
    #[RunInSeparateProcess]
    public function testBurkinaFasoReviserSignsWithTheirOwnSignature(): void
    {
        $this->formReady(BURKINA_FASO, [
            'tested_by' => null, 'result_approved_by' => null, 'result_reviewed_by' => '2',
            'revised_by' => '3', 'revised_on' => '2026-09-30 16:00:00',
        ]);
        $signatures = [];
        foreach (['2' => 'First Reviewer', '3' => 'Second Reviser'] as $id => $name) {
            $signatures[$id] = $this->addSigner((string) $id, $name);
        }
        $pdf = $this->eidPdf();

        $printed = array_values(array_intersect($this->imageHashes($pdf, 1), $signatures));
        self::assertSame(array_values($signatures), $printed, 'the reviewer signs, then the reviser');
        self::assertMatchesRegularExpression(
            '/REVIEWED BY.*First Reviewer.*REPORT REVISED BY.*Second Reviser\s+30-Sep-2026/s',
            self::pageText($pdf, 1)
        );
    }

    /** With no reviewer or approver of its own, a result prints the ones its instrument names. */
    #[RunInSeparateProcess]
    public function testBurkinaFasoPrintsTheInstrumentsSigners(): void
    {
        $this->formReady(BURKINA_FASO, ['result_approved_by' => null, 'result_reviewed_by' => null]);
        $signatures = [$this->addSigner('2', 'Usual Reviewer'), $this->addSigner('3', 'Usual Approver')];
        LegacyAppHarness::db()->insert('instruments', [
            'instrument_id' => 'eid-instrument', 'machine_name' => 'Platform A',
            'reviewed_by' => '{"eid": "2"}', 'approved_by' => '{"eid": "3"}',
        ]);

        $pdf = $this->eidPdf();

        self::assertSame($signatures, array_values(array_intersect($this->imageHashes($pdf, 1), $signatures)));
        self::assertMatchesRegularExpression(
            '/REVIEWED BY.*Usual Reviewer\s+30-Sep-2026.*APPROVED BY.*Usual Approver\s+30-Sep-2026/s',
            self::pageText($pdf, 1)
        );
    }

    /**
     * A lab's signatories print in place of the approver, each with their own
     * signature and the time of the approval. Lab comments print with them too.
     */
    #[RunInSeparateProcess]
    public function testDrcPrintsTheLabsSignatories(): void
    {
        $this->formReady(DRC, ['lab_tech_comments' => 'Repeat in two weeks']);
        $db = LegacyAppHarness::db();
        $db->rawQuery('UPDATE form_eid SET result_approved_datetime = NULL WHERE eid_id = 2');
        $folder = UPLOAD_PATH . '/labs/5/signatures';
        MiscUtility::makeDirectory($folder, 0777, true);
        $signatures = [];
        // The order is a text column: 10 still comes after 2.
        $rows = [['Dr Deputy', '10', 'active'], ['Dr Director', '2', 'active'], ['Dr Former', '1', 'inactive']];
        foreach ($rows as $n => $row) {
            $signatures[$row[0]] = $this->addSigner((string) ($n + 2), "User $n");
            $file = "signatory-$n.png";
            copy((string) end($this->files), "$folder/$file");
            $this->files[] = "$folder/$file";
            LegacyAppHarness::db()->insert('lab_report_signatories', [
                'name_of_signatory' => $row[0], 'designation' => 'Head of lab', 'signature' => $file,
                'test_types' => 'vl,eid', 'lab_id' => 5, 'display_order' => $row[1], 'signatory_status' => $row[2],
            ]);
        }
        $pdf = $this->eidPdf();

        $text = self::pageText($pdf, 1);
        self::assertMatchesRegularExpression(
            '/Head of lab\s+Dr Director\s+30-Sep-2026 15:00.*Dr Deputy\s+30-Sep-2026 15:00/s',
            $text
        );
        self::assertStringContainsString('Repeat in two weeks', $text);
        self::assertStringNotContainsString('Dr Former', $text);
        self::assertStringNotContainsString('Approuvé par', $text);
        self::assertSame(
            [$signatures['Dr Director'], $signatures['Dr Deputy']],
            array_values(array_intersect($this->imageHashes($pdf, 1), $signatures))
        );
        self::assertMatchesRegularExpression(
            '/Dr Director\s*\n.*Dr Deputy\s*\n/s',
            self::pageText($pdf, 2),
            'no approval time, none printed'
        );
    }

    /**
     * Each signer's row holds their own signature. The one who revised the report
     * once had the reviewer's. A date nobody recorded prints blank.
     */
    #[RunInSeparateProcess]
    public function testCameroonSignersSignWithTheirOwnSignatures(): void
    {
        $this->formReady(CAMEROON, [
            'tested_by' => null, 'revised_by' => '3', 'revised_on' => '2026-09-30 16:00:00',
            'result_reviewed_by' => '2', 'result_approved_by' => '4', 'result_approved_datetime' => null,
        ]);
        $signatures = [];
        foreach (['3' => 'First Reviser', '2' => 'Second Reviewer', '4' => 'Third Approver'] as $id => $name) {
            $signatures[] = $this->addSigner((string) $id, $name);
        }
        $pdf = $this->eidPdf();

        self::assertSame($signatures, array_values(array_intersect($this->imageHashes($pdf, 1), $signatures)));
        self::assertMatchesRegularExpression(
            '/REPORT REVISED BY.*First Reviser\s+30-Sep-2026 16:00.*'
                . '\sREVIEWED BY.*Second Reviewer\s+30-Sep-2026\s.*'
                . '\sAPPROVED BY.*Third Approver\s+Printed on/s',
            self::pageText($pdf, 1)
        );
    }

    /** One person who did both prints once, unless the dates differ. A date nobody recorded is never made up. */
    #[RunInSeparateProcess]
    public function testCameroonNeverPrintsADateNobodyRecorded(): void
    {
        $this->formReady(CAMEROON, [
            'sample_tested_datetime' => '2026-09-28 11:00:00', 'result_approved_datetime' => null,
        ]);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_eid SET sample_tested_datetime = '2026-09-28 11:00:00', result_reviewed_datetime = NULL
                WHERE eid_id = 2"
        );
        $pdf = $this->eidPdf();

        self::assertMatchesRegularExpression(
            '/\sREVIEWED BY\s+SIGNATURE\s+DATE\s+Test User\s+30-Sep-2026\s+'
                . 'APPROVED BY\s+SIGNATURE\s+DATE\s+Test User\s+Printed on/',
            self::pageText($pdf, 1)
        );
        self::assertMatchesRegularExpression(
            '/\sREVIEWED BY\s+SIGNATURE\s+DATE\s+Test User\s+'
                . 'APPROVED BY\s+SIGNATURE\s+DATE\s+Test User\s+30-Sep-2026\s+Printed on/',
            self::pageText($pdf, 2)
        );
    }

    /** With no reviewer or approver of its own, a result prints the ones its instrument names. */
    #[RunInSeparateProcess]
    public function testCameroonPrintsTheInstrumentsSigners(): void
    {
        $this->formReady(CAMEROON, ['result_approved_by' => null, 'result_reviewed_by' => null]);
        $signatures = [$this->addSigner('2', 'Usual Reviewer'), $this->addSigner('3', 'Usual Approver')];
        LegacyAppHarness::db()->insert('instruments', [
            'instrument_id' => 'eid-instrument', 'machine_name' => 'Platform A',
            'reviewed_by' => '{"eid": "2"}', 'approved_by' => '{"eid": "3"}',
        ]);
        $pdf = $this->eidPdf();

        self::assertSame($signatures, array_values(array_intersect($this->imageHashes($pdf, 1), $signatures)));
        self::assertMatchesRegularExpression(
            '/\sREVIEWED BY.*Usual Reviewer.*\sAPPROVED BY.*Usual Approver/s',
            self::pageText($pdf, 1)
        );
    }

    /** A changed result prints when it changed, and from what. A second print says it is one. */
    #[RunInSeparateProcess]
    public function testCameroonPrintsTheChangeOfAResultAndTheNumberOfPrints(): void
    {
        $this->formReady(CAMEROON, [
            'result_modified' => 'yes',
            'reason_for_changing' => json_encode([
                ['usr' => '1', 'msg' => 'Typing error', 'dtime' => '2026-09-29 09:00:00',
                    'previousResult' => 'indeterminate'],
                ['usr' => '1', 'msg' => 'Wrong tube', 'dtime' => '2026-09-30 09:00:00',
                    'previousResult' => 'Negative'],
            ]),
            'result_printed_on_lis_datetime' => '2026-09-30 17:00:00',
            'form_attributes' => '{"result_printed_lis_count": 1}',
        ]);
        $pdf = $this->eidPdf();

        $text = self::pageText($pdf, 1);
        self::assertMatchesRegularExpression(
            '/Was the result modified\? : Yes\s+Result Modification Date : 30-Sep-2026\s+Previous Result : Negative/',
            $text
        );
        self::assertStringContainsString('(Duplicata: 2)', $text);
        $text = self::pageText($pdf, 2);
        self::assertStringContainsString('Was the result modified? : No', $text);
        self::assertStringNotContainsString('Previous Result', $text);
        self::assertStringNotContainsString('Duplicata', $text);
    }

    /** Each signer signs with their own signature. A date nobody recorded prints blank. */
    #[RunInSeparateProcess]
    public function testSierraLeoneSignersSignWithTheirOwnSignatures(): void
    {
        $this->formReady(SIERRA_LEONE, [
            'result_reviewed_by' => '2', 'result_reviewed_datetime' => null,
            'result_approved_by' => '4', 'result_approved_datetime' => null,
            'revised_by' => '3', 'revised_on' => '2026-09-29 16:00:00',
        ]);
        $signatures = [];
        foreach (['2' => 'First Reviewer', '4' => 'Second Approver', '3' => 'Third Reviser'] as $id => $name) {
            $signatures[] = $this->addSigner((string) $id, $name);
        }
        $pdf = $this->eidPdf();

        self::assertSame($signatures, array_values(array_intersect($this->imageHashes($pdf, 1), $signatures)));
        self::assertMatchesRegularExpression(
            '/\sREVIEWED BY\s+SIGNATURE\s+DATE\s+First Reviewer\s+APPROVED BY\s+SIGNATURE\s+DATE\s+Second Approver\s+'
                . 'REPORT REVISED BY\s+SIGNATURE\s+DATE\s+Third Reviser\s+29-Sep-2026/',
            self::pageText($pdf, 1)
        );
    }

    /** With no reviewer or approver of its own, a result prints the ones its instrument names. */
    #[RunInSeparateProcess]
    public function testSierraLeonePrintsTheInstrumentsSigners(): void
    {
        $this->formReady(SIERRA_LEONE, ['result_approved_by' => null, 'result_reviewed_by' => null]);
        $signatures = [$this->addSigner('2', 'Usual Reviewer'), $this->addSigner('3', 'Usual Approver')];
        LegacyAppHarness::db()->insert('instruments', [
            'instrument_id' => 'eid-instrument', 'machine_name' => 'Platform A',
            'reviewed_by' => '{"eid": "2"}', 'approved_by' => '{"eid": "3"}',
        ]);
        $pdf = $this->eidPdf();

        self::assertSame($signatures, array_values(array_intersect($this->imageHashes($pdf, 1), $signatures)));
        self::assertMatchesRegularExpression(
            '/\sREVIEWED BY.*Usual Reviewer.*\sAPPROVED BY.*Usual Approver/s',
            self::pageText($pdf, 1)
        );
    }

    /** A rejected sample prints what the clinic should do next. Another sample does not. */
    #[RunInSeparateProcess]
    public function testSierraLeonePrintsTheCorrectiveActionOfARejectedSample(): void
    {
        $this->formReady(SIERRA_LEONE);
        $db = LegacyAppHarness::db();
        $action = (int) $db->insert('r_recommended_corrective_actions', [
            'recommended_corrective_action_name' => 'Collect <2 spots again', 'test_type' => 'eid',
            'status' => 'active',
        ]);
        $db->rawQuery('UPDATE form_eid SET recommended_corrective_action = ?', [$action]);
        $db->rawQuery(
            "UPDATE form_eid SET is_sample_rejected = 'yes', result_status = 4, result = NULL WHERE eid_id = 1"
        );
        $pdf = $this->eidPdf();

        self::assertMatchesRegularExpression(
            '/Recommended Corrective Action\s+:\s+Collect <2 spots again/',
            self::pageText($pdf, 1)
        );
        self::assertStringNotContainsString('Corrective Action', self::pageText($pdf, 2));
    }

    /** Four signers and the approved stamp fit on the page. A date nobody recorded prints blank. */
    #[RunInSeparateProcess]
    public function testSouthSudanSignersSignWithTheirOwnSignatures(): void
    {
        $this->approvedStampReady();
        $this->formReady(SOUTH_SUDAN, [
            'eid_test_platform' => 'Gene-Xpert', 'tested_by' => '5', 'lab_tech_comments' => 'Seen <twice>',
            'result_reviewed_by' => '2', 'result_reviewed_datetime' => null,
            'result_approved_by' => '4', 'result_approved_datetime' => '2026-09-30 15:00:00',
            'revised_by' => '3', 'revised_on' => '2026-10-01 09:00:00',
        ]);
        $signatures = [];
        $signers = ['5' => 'A Tester', '2' => 'First Reviewer', '4' => 'An Approver', '3' => 'A Reviser'];
        foreach ($signers as $id => $name) {
            $signatures[] = $this->addSigner((string) $id, $name);
        }
        $pdf = $this->eidPdf();

        self::assertSame(2, PdfFingerprint::of($pdf)['pages']);
        self::assertSame($signatures, array_values(array_intersect($this->imageHashes($pdf, 1), $signatures)));
        $text = self::pageText($pdf, 1);
        self::assertMatchesRegularExpression(
            '/\sTESTED BY\s+SIGNATURE\s+DATE\s+A Tester\s+30-Sep-2026 11:00\s+'
                . 'REVIEWED BY\s+SIGNATURE\s+DATE\s+First Reviewer\s+APPROVED BY\s+SIGNATURE\s+DATE\s+An Approver\s+'
                . '30-Sep-2026\s+REPORT REVISED BY\s+SIGNATURE\s+DATE\s+A Reviser\s+01-Oct-2026/',
            $text
        );
        self::assertSame(1, substr_count($text, 'Seen <twice>'), 'the comments print once');
    }

    /** With no review or approval recorded, no form prints the ones the instrument names. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testNobodySignsAResultNobodySignedOff(int $form): void
    {
        $this->formReady($form, [
            'result_reviewed_by' => null, 'result_reviewed_datetime' => null,
            'result_approved_by' => null, 'result_approved_datetime' => null,
        ]);
        $signatures = [$this->addSigner('2', 'Usual Reviewer'), $this->addSigner('3', 'Usual Approver')];
        LegacyAppHarness::db()->insert('instruments', [
            'instrument_id' => 'eid-instrument', 'machine_name' => 'Platform A',
            'reviewed_by' => '{"eid": "2"}', 'approved_by' => '{"eid": "3"}',
        ]);
        $pdf = $this->eidPdf();

        self::assertStringNotContainsString('Usual', self::pageText($pdf, 1));
        self::assertSame([], array_values(array_intersect($this->imageHashes($pdf, 1), $signatures)));
    }

    /** @return array<string, array{?string, ?string, bool}> a signer, a date, and if the two sign */
    public static function instrumentSigners(): array
    {
        return [
            'with a date' => [null, '2026-09-30 15:00:00', true], 'with no date' => [null, null, false],
            'in place of a signer nobody here knows' => ['99', '2026-09-30 15:00:00', false],
        ];
    }

    /** The instrument's signers sign only a review and an approval that have a date and no signer. */
    #[RunInSeparateProcess]
    #[DataProvider('instrumentSigners')]
    public function testSouthSudanInstrumentsSignersNeedADate(?string $recorded, ?string $date, bool $sign): void
    {
        $this->approvedStampReady();
        $this->formReady(SOUTH_SUDAN, [
            'eid_test_platform' => 'GeneXpert', 'instrument_id' => 'signers-1',
            'result_reviewed_by' => $recorded, 'result_reviewed_datetime' => $date,
            'result_approved_by' => $recorded, 'result_approved_datetime' => $date,
        ]);
        $signatures = [$this->addSigner('2', 'Usual Reviewer'), $this->addSigner('3', 'Usual Approver')];
        LegacyAppHarness::db()->insert('instruments', [
            'instrument_id' => 'signers-1', 'machine_name' => 'Platform S', 'status' => 'active',
            'reviewed_by' => '{"eid": "2"}', 'approved_by' => '{"eid": "3"}',
        ]);
        $pdf = $this->eidPdf();
        $text = self::pageText($pdf, 1);

        $printed = array_values(array_intersect($this->imageHashes($pdf, 1), $signatures));
        self::assertSame($sign ? $signatures : [], $printed);
        self::assertStringContainsString('Platform S', $text);
        self::assertSame($sign ? 1 : 0, substr_count($text, 'Usual Reviewer'));
        self::assertSame($sign ? 1 : 0, substr_count($text, 'Usual Approver'));
    }

    /** @return array<string, array{array<string, mixed>, int, string}> the changes, the stamps, the approver's row */
    public static function approvals(): array
    {
        $approved = 'APPROVED BY\s+SIGNATURE\s+DATE\s+Test User\s+30-Sep-2026\s+Printed on';
        $noDate = 'APPROVED BY\s+SIGNATURE\s+DATE\s+Test User\s+Printed on';
        return [
            'GeneXpert, approved' => [['eid_test_platform' => 'GeneXpert'], 1, $approved],
            'GeneXpert, no approval date' => [
                ['eid_test_platform' => 'GeneXpert', 'result_approved_datetime' => null], 0, $noDate,
            ],
            'GeneXpert, no approver' => [
                ['eid_test_platform' => 'GeneXpert', 'result_approved_by' => null], 0,
                'REVIEWED BY\s+SIGNATURE\s+DATE\s+Test User\s+30-Sep-2026\s+Printed on',
            ],
            'another platform' => [['eid_test_platform' => 'Platform A'], 0, $approved],
        ];
    }

    /** The approved stamp needs an approver and a date. The date of the test does not stand in for it. */
    #[RunInSeparateProcess]
    #[DataProvider('approvals')]
    public function testSouthSudanStampsAnApprovedResult(array $sample, int $stamps, string $row): void
    {
        $this->approvedStampReady();
        $this->formReady(SOUTH_SUDAN, $sample);
        $pdf = $this->eidPdf();

        self::assertMatchesRegularExpression("/$row/", self::pageText($pdf, 1));
        // The harness copies the stamp's picture for the logo and each signature.
        $signatures = substr_count(self::pageText($pdf, 1), 'SIGNATURE');
        self::assertSame(1 + $signatures + $stamps, max(array_count_values($this->imageHashes($pdf, 1))));
    }

    /** The laboratory's own stamp prints on each page, and moves nothing. */
    #[RunInSeparateProcess]
    public function testSouthSudanPrintsTheLaboratorysStamp(): void
    {
        $this->formReady(SOUTH_SUDAN);
        $stamp = $this->addSigner('9', 'Nobody');
        $file = UPLOAD_PATH . '/stamps/hrl-stamp.png';
        MiscUtility::makeDirectory(dirname($file), 0777);
        rename(array_pop($this->files), $file);
        $this->files[] = $file;
        $pdf = $this->eidPdf();

        self::assertContains($stamp, $this->imageHashes($pdf, 1));
        self::assertContains($stamp, $this->imageHashes($pdf, 2));
        $this->assertKeepsTcpdfLayout($pdf, __DIR__ . '/../Fixtures/pdf-layout/eid-result-south-sudan-tcpdf.json');
    }

    /** The mother's protocol prints as it was typed. A 0, once kept of any text, prints blank. */
    #[RunInSeparateProcess]
    public function testCameroonPrintsTheMothersProtocol(): void
    {
        $this->formReady(CAMEROON, ['mother_arv_protocol' => 'ABC+3TC']);
        LegacyAppHarness::db()->rawQuery("UPDATE form_eid SET mother_arv_protocol = '0' WHERE eid_id = 2");
        $pdf = $this->eidPdf();

        self::assertMatchesRegularExpression('/Baby\s+ABC\+3TC\s+INF-0001/', self::pageText($pdf, 1));
        self::assertMatchesRegularExpression('/Infant\s+INF-0002/', self::pageText($pdf, 2));
    }

    /** A lab turns off the page number and the signatures, and prints on its own letterhead. */
    #[RunInSeparateProcess]
    public function testCameroonFollowsTheLabsSettings(): void
    {
        $this->formReady(CAMEROON);
        LegacyAppHarness::db()->rawQuery('UPDATE facility_details SET facility_attributes = ? WHERE facility_id = 5', [
            json_encode([
                'display_page_number_in_footer' => 'no', 'display_signature_table' => 'no',
                'report_top_margin' => '40', 'report_template' => 'letterhead.pdf',
            ]),
        ]);
        $file = UPLOAD_PATH . '/labs/5/report-template/letterhead.pdf';
        MiscUtility::makeDirectory(dirname($file), 0777, true);
        file_put_contents($file, (new MpdfRenderer())->render(new PrintDocument(body: 'OWN LETTERHEAD')));
        $this->files[] = $file;
        $pdf = $this->eidPdf();

        foreach ([1, 2] as $page) {
            $text = self::pageText($pdf, $page);
            self::assertSame(1, substr_count($text, 'OWN LETTERHEAD'));
            self::assertStringNotContainsString('EARLY INFANT DIAGNOSIS', $text, 'no other header');
            self::assertStringNotContainsString('SIGNATURE', $text);
            self::assertStringNotContainsString('Page 1', $text);
            self::assertStringContainsString('Printed on', $text);
        }
        // The report starts 27 + 40 mm down: the 40 set, on top of the space every report keeps.
        $lines = array_column(self::linesByPage($pdf)[0], 'y', 'text');
        self::assertEqualsWithDelta(67 * 72 / 25.4, $lines['[AGE] [SEX]'] - 27 * 72 / 25.4, 12);
    }

    /** @return array<string, array{string, array<string, mixed>, ?string}> the setting, sample 1, and its picture */
    public static function pictures(): array
    {
        return [
            'positive' => ['yes', ['result' => 'positive'], 'smiley_frown.png'],
            'positive, with a capital' => ['yes', ['result' => 'Positive'], 'smiley_frown.png'],
            'negative' => ['yes', ['result' => 'negative'], 'smiley_smile.png'],
            'turned off' => ['no', [], null],
            'rejected, turned off' => ['no', ['is_sample_rejected' => 'yes', 'result_status' => REJECTED], 'cross.png'],
        ];
    }

    /** A face prints by the result unless it is turned off. A rejected sample always prints a cross. */
    #[RunInSeparateProcess]
    #[DataProvider('pictures')]
    public function testBurkinaFasoPrintsThePictureOfTheResult(string $setting, array $sample, ?string $picture): void
    {
        // The tests' web folder starts with no pictures.
        $folder = WEB_ROOT . '/assets/img';
        MiscUtility::makeDirectory($folder, 0777, true);
        foreach (['smiley_frown.png', 'smiley_smile.png', 'cross.png'] as $name) {
            copy(ROOT_PATH . "/public/assets/img/$name", "$folder/$name");
            // Left behind, it would print on the next test's reports.
            $this->files[] = "$folder/$name";
        }
        $this->formReady(BURKINA_FASO, $sample, ['show_smiley' => $setting]);

        self::assertSame($picture, self::pictureOnFirstPage($this->eidPdf()));
    }

    /** The face or cross on page 1. All three are black, so they are told apart by the shape of their mask. */
    private static function pictureOnFirstPage(string $pdf): ?string
    {
        $prefix = TEMP_PATH . '/picture-' . getmypid();
        file_put_contents("$prefix.pdf", $pdf);
        shell_exec('pdfimages -png -l 1 ' . escapeshellarg("$prefix.pdf") . ' ' . escapeshellarg($prefix));
        $found = null;
        foreach (glob("$prefix-*.png") ?: [] as $file) {
            $mask = imagecreatefrompng($file);
            foreach (['smiley_frown.png', 'smiley_smile.png', 'cross.png'] as $name) {
                $source = imagecreatefrompng(WEB_ROOT . "/assets/img/$name");
                if (imagesx($mask) !== imagesx($source) || imagesy($mask) !== imagesy($source)) {
                    continue;
                }
                $different = 0;
                for ($i = 0; $i < 64 * 64; $i++) {
                    [$x, $y] = [$i % 64, intdiv($i, 64)];
                    $drawn = imagecolorsforindex($mask, imagecolorat($mask, $x, $y))['red'] > 127;
                    $solid = imagecolorsforindex($source, imagecolorat($source, $x, $y))['alpha'] < 64;
                    $different += $drawn === $solid ? 0 : 1;
                }
                $found = $different < 40 ? $name : $found;
            }
        }
        array_map(unlink(...), glob("$prefix*") ?: []);
        return $found;
    }

    /** Sample 1 holds every value the form prints but a comment. */
    private function formReady(int $form, array $first = [], array $config = []): void
    {
        $this->resultReady('eid', ['vl_form' => (string) $form] + $config, [1 => $first + [
            'mother_id' => 'ART-77', 'sample_requestor_name' => 'Dr Deng', 'eid_test_platform' => 'Platform A',
            'child_age' => '6', 'eid_number' => 'EID-55',
        ]]);
        if (in_array($form, [CAMEROON, SIERRA_LEONE, SOUTH_SUDAN], true)) {
            $db = LegacyAppHarness::db();
            $db->whereEq('facility_name', 'Hillside Clinic');
            $db->update('facility_details', [
                'facility_code' => 'HC-01', 'facility_state' => 'North',
                'facility_mobile_numbers' => '555 0100', 'facility_emails' => 'clinic@example.org',
            ]);
        }
    }

    /** Prints the samples formReady() made, and returns the PDF. */
    private function eidPdf(): string
    {
        $answer = $this->resultPrint('eid');
        $file = DownloadTokenUtility::resolve($answer, $reason);
        self::assertNotNull($file, "the print answered '$answer' ($reason)");
        $pdf = (string) file_get_contents($file);
        unlink($file);
        return $pdf;
    }
}
