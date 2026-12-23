<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\Helpers\Pdf\MpdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Services\CommonService;
use App\Utilities\DownloadTokenUtility;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfFingerprint;
use Tests\Support\PdfOutputTestCase;
use Tests\Support\PrintsSigners;
use Tests\Support\ReadsBarcodes;

use const COUNTRY\CAMEROON;
use const COUNTRY\DRC;
use const COUNTRY\RWANDA;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

/** The COVID-19 result PDF: the DRC form with each lab's own lines, and the default for every other country. */
#[Group('poppler')]
final class PdfCovid19ResultTest extends PdfOutputTestCase
{
    use PrintsSigners;
    use ReadsBarcodes;

    private const int LAB_ID = 5;

    public static function pdfProvider(): array
    {
        return ['COVID-19 result, DRC form' => ['covid-19-result-drc']];
    }

    /** @return array<string, array{int}> */
    public static function forms(): array
    {
        return ['DRC' => [DRC], 'default' => [RWANDA]];
    }

    /** Names print decrypted, and a stored value prints as text. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testStoredValuesPrintAsTheTextTheyHold(int $form): void
    {
        $this->formReady($form, ['patient_address' => '<b>12</b> <title>Road', 'patient_dob' => '1990-09-25']);
        $key = LegacyAppHarness::db()->rawQueryOne("SELECT value FROM global_config WHERE name = 'key'")['value'];
        $this->change([
            'is_encrypted' => 'yes', 'patient_id' => CommonService::encrypt('PID-9', $key),
            'patient_name' => CommonService::encrypt('Hidden', $key),
            'patient_surname' => CommonService::encrypt('Person', $key),
        ]);
        $text = self::pageText($this->covidPdf('1'), 1);

        $name = $form === DRC ? 'Person Hidden' : 'Hidden Person';
        foreach ([$name, '36', '<b>12</b> <title>Road'] as $value) {
            self::assertStringContainsString($value, $text);
        }
        self::assertFalse(class_exists(\TCPDF::class, false), 'the print loads no TCPDF');
    }

    /** The footer follows the sample's own sync, not its clinic's. Another disease found prints with the result. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testTheReportPrintsTheSamplesOwnValues(int $form): void
    {
        $this->formReady($form, ['data_sync' => 1, 'result' => 'negative', 'other_diseases' => 'Influenza A']);
        LegacyAppHarness::db()->rawQuery('UPDATE facility_details SET data_sync = 0');
        $pdf = $this->covidPdf('1,2');

        self::assertStringContainsString('Influenza A', self::pageText($pdf, 1));
        self::assertStringNotContainsString('generated at Testing Lab', self::pageText($pdf, 1));
        self::assertStringContainsString('generated at Testing Lab', self::pageText($pdf, 2));
    }

    /** With no birth date, the age the request holds prints. With neither, no age of another sample does. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testEachPagePrintsItsOwnAge(int $form): void
    {
        $this->formReady($form, ['patient_dob' => null, 'patient_age' => '57']);
        $db = LegacyAppHarness::db();
        $db->whereEq('covid19_id', 2);
        $db->update('form_covid19', ['patient_dob' => null, 'patient_age' => null]);
        $pdf = $this->covidPdf('1,2');

        self::assertStringContainsString('57', self::pageText($pdf, 1));
        self::assertStringNotContainsString('57', self::pageText($pdf, 2));
        self::assertStringNotContainsString(' ans', self::pageText($pdf, 2));
    }

    /** @return iterable<string, array{int, ?string, int}> the form, the rejected flag and the status */
    public static function rejections(): iterable
    {
        foreach (self::forms() as $name => [$form]) {
            yield "$name, the flag alone" => [$form, 'yes', ACCEPTED];
            yield "$name, the status alone" => [$form, 'no', REJECTED];
        }
    }

    /** A rejected sample says so, and why, and never prints a result it still holds. One with no result has no page. */
    #[RunInSeparateProcess]
    #[DataProvider('rejections')]
    public function testARejectedSamplePrintsItsRejection(int $form, ?string $flag, int $status): void
    {
        $this->formReady($form, [
            'result' => 'positive', 'is_sample_rejected' => $flag, 'result_status' => $status,
            'reason_for_sample_rejection' => 1,
        ]);
        $this->printTheTestsTable();
        $db = LegacyAppHarness::db();
        $db->insert('r_covid19_sample_rejection_reasons', [
            'rejection_reason_id' => 1, 'rejection_reason_name' => 'Volume <1ml',
        ]);
        $db->whereEq('covid19_id', 2);
        $db->update('form_covid19', ['result' => null]);
        $pdf = $this->covidPdf('1,2');
        $text = self::pageText($pdf, 1);

        self::assertSame(1, PdfFingerprint::of($pdf)['pages']);
        self::assertStringNotContainsString('Positive', $text);
        self::assertMatchesRegularExpression($form === DRC ? '/: +Rejeté/' : '/: +Rejected/', $text);
        self::assertStringContainsString('Volume <1ml', $text);
    }

    /** @return iterable<string, array{int, string, bool}> */
    public static function mandatoryFields(): iterable
    {
        foreach (self::forms() as $name => [$form]) {
            yield "$name, all there" => [$form, 'patient_id,sample_code', false];
            yield "$name, one missing" => [$form, 'sample_code,patient_phone_number', true];
        }
    }

    /** A report without a field the country asks for prints as a draft. */
    #[RunInSeparateProcess]
    #[DataProvider('mandatoryFields')]
    public function testAMissingMandatoryFieldMakesADraft(int $form, string $fields, bool $draft): void
    {
        $this->formReady($form, ['patient_phone_number' => null], ['r_mandatory_fields' => $fields]);

        self::assertSame($draft, str_contains(self::watermarkText($this->covidPdf('1'), 1), 'DRAFT'));
    }

    /** @return iterable<string, array{int, string}> */
    public static function qrForms(): iterable
    {
        yield 'default' => [RWANDA, ''];
        // The tallest header
        yield 'DRC, Lubumbashi' => [DRC, 'pdf/result-pdf-drc-7.php'];
    }

    /** Each page's QR code opens that page's own result. */
    #[RunInSeparateProcess]
    #[DataProvider('qrForms')]
    public function testTheQrCodeReads(int $form, string $format): void
    {
        $this->formReady($form, ['patient_address' => str_repeat('A long address ', 12)]);
        $this->labFormat($format);
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO global_config (display_name, name, value) VALUES ('QR', 'covid19_report_qr_code', 'yes')
                ON DUPLICATE KEY UPDATE value = 'yes'"
        );
        $codes = self::qrCodes($this->covidPdf('1,2'));

        self::assertCount(2, array_unique($codes));
        foreach ($codes as $code) {
            self::assertStringStartsWith('https://sts.example.org/covid-19/results/view.php?q=', $code);
        }
    }

    /** @return array<string, array{string, list<string>}> the format a lab chose, and its own lines */
    public static function labLines(): array
    {
        $reference = 'Laboratoire National de Référence';
        return [
            '1' => ['1', ['Central Lab', 'Département de Virologie', $reference, 'Fait à Kinshasa, le',
                "Chef de l'unité Virus Respiratoires"]],
            '3' => ['3', ['Archidiocèse de Kinshasa', 'Hôpital Saint Joseph', 'Fait à Kinshasa, le',
                "Chef de laboratoire de l'hôpital Saint Joseph"]],
            '4' => ['4', ['Central Lab', 'Fait à Kinshasa, le', 'Chef de laboratoire']],
            '5' => ['5', ['Central Lab', 'Département de Biologie Médicale', $reference, 'Fait à Kinshasa, le',
                'Chef de Labo Spécialisé Covid']],
            '6' => ['6', ['Central Lab', 'Service de Biologie Médicale', $reference, 'Fait à Kinshasa, le',
                'Chef de Service de Biologie Médicale']],
            '7' => ['7', ['DIVISION PROVINCIALE DE LA SANTÉ', 'PROVINCE DU HAUT KATANGA', 'Central Lab',
                'Service de Biologie Moléculaire', $reference, 'Fait à Lubumbashi, le', 'Chef de laboratoire']],
            '8' => ['8', ['DIVISION PROVINCIALE DE LA SANTÉ', 'PROVINCE DE LUALABA', 'Central Lab',
                'Biologie Moléculaire', $reference, 'Fait à Kolwezi, le', 'Chef de laboratoire']],
        ];
    }

    /** @param list<string> $lines */
    #[RunInSeparateProcess]
    #[DataProvider('labLines')]
    public function testADrcLabPrintsItsOwnLines(string $format, array $lines): void
    {
        $this->formReady(DRC);
        $this->labFormat("pdf/result-pdf-drc-$format.php");
        $text = self::pageText($this->covidPdf('1'), 1);

        foreach ($lines as $line) {
            self::assertStringContainsString($line, $text);
        }
    }

    /** One print may hold samples of two labs. The second lab, with no format, prints none of the first lab's lines. */
    #[RunInSeparateProcess]
    public function testALabsLinesStayOnItsOwnPages(): void
    {
        $this->formReady(DRC);
        $this->labFormat('pdf/result-pdf-drc-7.php');
        $db = LegacyAppHarness::db();
        $db->whereEq('covid19_id', 2);
        $db->update('form_covid19', ['lab_id' => 6]);
        // A session of no one lab
        LegacyAppHarness::withSession(['instance' => ['type' => 'vluser'], 'APP_TIMEZONE' => 'UTC']);
        $pdf = $this->covidPdf('1,2');

        self::assertStringContainsString('Fait à Lubumbashi', self::pageText($pdf, 1));
        $second = self::pageText($pdf, 2);
        self::assertStringContainsString('Reference Lab', $second);
        foreach (['KATANGA', 'Lubumbashi', 'Moléculaire', 'Laboratoire National'] as $line) {
            self::assertStringNotContainsString($line, $second);
        }
        self::assertMatchesRegularExpression('/Fait le : +30-Sep-2026/', $second);
    }

    /** @return array<string, array{string}> */
    public static function unusableFormats(): array
    {
        return [
            'removed' => ['pdf/result-pdf-drc-2.php'],
            'outside the folder' => ['pdf/../generate-confirmation-manifest.php'],
            'not a format' => ['generate-confirmation-manifest.php'],
        ];
    }

    /** A saved format that is not one of the forms is never included. The country's own form prints. */
    #[RunInSeparateProcess]
    #[DataProvider('unusableFormats')]
    public function testAnUnusableFormatPrintsTheCountrysForm(string $format): void
    {
        $this->formReady(DRC);
        $this->labFormat($format);

        self::assertStringContainsString('Fait le :', self::pageText($this->covidPdf('1'), 1));
    }

    /** The lab manager signs, or else the lab's contact person. The stamp prints when the lab has one. */
    #[RunInSeparateProcess]
    public function testTheDrcFormPrintsTheLabManagerAndTheStamp(): void
    {
        $this->formReady(DRC, ['lab_manager' => '2']);
        $db = LegacyAppHarness::db();
        $signature = $this->addSigner('2', 'A Manager');
        $contactSignature = $this->addSigner('3', 'A Contact');
        $db->whereEq('facility_id', self::LAB_ID);
        $db->update('facility_details', ['contact_person' => '3']);
        $stamp = UPLOAD_PATH . '/facility-logo/' . self::LAB_ID . '/stamps/stamp-1.png';
        MiscUtility::makeDirectory(dirname($stamp), 0777, true);
        copy(ROOT_PATH . '/public/assets/img/cross.png', $stamp);
        $this->files[] = $stamp;
        $pdf = $this->covidPdf('1,2');

        self::assertStringContainsString('A Manager', self::pageText($pdf, 1));
        self::assertStringContainsString('A Contact', self::pageText($pdf, 2));
        self::assertContains($signature, $this->imageHashes($pdf, 1));
        self::assertContains($contactSignature, $this->imageHashes($pdf, 2));
        // The logo prints three times, the signature once, and the stamp twice
        $times = array_values(array_count_values($this->imageHashes($pdf, 1)));
        sort($times);
        self::assertSame([1, 2, 3], $times);
    }

    /** Who tested and who approved sign with their own signatures. */
    #[RunInSeparateProcess]
    public function testTheDefaultPrintsWhoTestedAndApproved(): void
    {
        $this->formReady(RWANDA, ['tested_by' => '2', 'result_approved_by' => '3']);
        $tester = $this->addSigner('2', 'A Tester');
        $approver = $this->addSigner('3', 'An Approver');
        $pdf = $this->covidPdf('1');
        $text = self::pageText($pdf, 1);

        self::assertMatchesRegularExpression(
            '/TESTED BY.*A Tester +30-Sep-2026.*APPROVED BY.*An Approver +30-Sep-2026/s',
            $text
        );
        self::assertSame([$tester, $approver], array_slice($this->imageHashes($pdf, 1), 1));
        self::assertStringContainsString('Page 1 of 1', $text);
    }

    /** A lab turns off the signatures and the page number. */
    #[RunInSeparateProcess]
    public function testTheDefaultFollowsTheLabsSettings(): void
    {
        $this->formReady(RWANDA);
        $this->labSettings(['display_signature_table' => 'no', 'display_page_number_in_footer' => 'no']);
        $text = self::pageText($this->covidPdf('1'), 1);

        self::assertStringContainsString('COV-TEST-0001', $text);
        self::assertStringNotContainsString('TESTED BY', $text);
        self::assertStringNotContainsString('APPROVED BY', $text);
        self::assertStringNotContainsString('Page 1', $text);
    }

    /** A lab's own signatories take the place of who tested and who approved. */
    #[RunInSeparateProcess]
    public function testTheDefaultPrintsTheLabsSignatories(): void
    {
        $this->formReady(RWANDA);
        foreach (['2' => 'Second Person', '1' => 'First Person', '3' => 'Left Person'] as $order => $name) {
            LegacyAppHarness::db()->insert('lab_report_signatories', [
                'name_of_signatory' => $name, 'designation' => 'Director', 'test_types' => 'vl,covid19',
                'lab_id' => self::LAB_ID, 'display_order' => $order,
                'signatory_status' => $name === 'Left Person' ? 'inactive' : 'active',
            ]);
        }
        $text = self::pageText($this->covidPdf('1'), 1);

        self::assertMatchesRegularExpression('/DIRECTOR.*First Person.*DIRECTOR.*Second Person/s', $text);
        self::assertStringNotContainsString('Left Person', $text);
        self::assertStringNotContainsString('TESTED BY', $text);
    }

    /** The optional lines: the lab's address, the tests done, comments, and a changed result. */
    #[RunInSeparateProcess]
    public function testTheDefaultPrintsWhatTheSampleHolds(): void
    {
        $history = [['usr' => '1', 'msg' => 'Typing error', 'dtime' => '2026-09-30 16:00:00',
            'previousResult' => 'negative']];
        $this->formReady(RWANDA, [
            'lab_tech_comments' => 'Seen <twice', 'result_modified' => 'yes',
            'reason_for_changing' => json_encode($history), 'patient_passport_number' => 'PASS-1',
        ]);
        $db = LegacyAppHarness::db();
        $this->printTheTestsTable();
        $db->whereEq('facility_id', self::LAB_ID);
        $db->update('facility_details', ['address' => '1 Lab Street']);
        $text = self::pageText($this->covidPdf('1'), 1);

        foreach (['1 Lab Street', 'PASS-1', 'Seen <twice', 'Name of the Testkit'] as $value) {
            self::assertStringContainsString($value, $text);
        }
        self::assertMatchesRegularExpression('/\s1 +Real Time RT-PCR +GeneXpert +30-Sep-2026 +Positive/', $text);
        self::assertMatchesRegularExpression('/PREVIOUS RESULT\s+Yes +30-Sep-2026 +Negative/', $text);
    }

    /** The lab's letterhead takes the header's place. */
    #[RunInSeparateProcess]
    public function testTheReportPrintsOnTheLabsLetterhead(): void
    {
        $this->formReady(CAMEROON);
        $this->labSettings(['report_template' => 'letterhead.pdf']);
        $file = UPLOAD_PATH . '/labs/' . self::LAB_ID . '/report-template/letterhead.pdf';
        MiscUtility::makeDirectory(dirname($file), 0777, true);
        file_put_contents($file, (new MpdfRenderer())->render(new PrintDocument(body: 'OWN LETTERHEAD')));
        $this->files[] = $file;
        $text = self::pageText($this->covidPdf('1'), 1);

        self::assertStringContainsString('OWN LETTERHEAD', $text);
        self::assertStringNotContainsString('Patient Report', $text, 'no other header');
        self::assertStringContainsString('COV-TEST-0001', $text);
    }

    /** @return array<string, array{int, bool}> */
    public static function reprints(): array
    {
        return ['Cameroon' => [CAMEROON, true], 'every other country' => [RWANDA, false]];
    }

    /** Cameroon numbers each reprint. */
    #[RunInSeparateProcess]
    #[DataProvider('reprints')]
    public function testCameroonNumbersAReprint(int $form, bool $numbered): void
    {
        $this->formReady($form, [
            'result_printed_on_lis_datetime' => '2026-09-30 16:00:00',
            'form_attributes' => '{"result_printed_lis_count": 1}',
        ]);
        $pdf = $this->covidPdf('1,2');

        self::assertSame($numbered, str_contains(self::pageText($pdf, 1), 'Duplicata: 2'));
        self::assertStringNotContainsString('Duplicata', self::pageText($pdf, 2), 'its first print');
    }

    /** A sample with no lab and no manager prints no manager, not the one of some other lab. */
    #[RunInSeparateProcess]
    public function testASampleWithNoLabPrintsNoManager(): void
    {
        $this->formReady(DRC, ['lab_id' => null]);
        $this->addSigner('3', 'A Contact');
        LegacyAppHarness::db()->rawQuery("UPDATE facility_details SET contact_person = '3'");
        $text = self::pageText($this->covidPdf('1'), 1);

        self::assertStringContainsString('COV-TEST-0001', $text);
        self::assertStringNotContainsString('A Contact', $text);
    }

    /** A print of the whole list follows the lab's settings, and keeps the list's order. */
    #[RunInSeparateProcess]
    public function testAPrintOfTheWholeListPrintsTheSameReport(): void
    {
        $this->formReady(RWANDA);
        $this->labSettings(['display_signature_table' => 'no']);
        $_SESSION['covid19PrintQuery'] = 'SELECT vl.covid19_id FROM form_covid19 as vl
            WHERE vl.covid19_id < 3 ORDER BY vl.covid19_id DESC';
        $pdf = $this->covidPdf('');

        self::assertStringContainsString('COV-TEST-0002', self::pageText($pdf, 1));
        self::assertStringContainsString('COV-TEST-0001', self::pageText($pdf, 2));
        self::assertStringNotContainsString('APPROVED BY', self::pageText($pdf, 1));
    }

    /** The confirmation manifest lists its own samples, each with its own barcode, and no other manifest's. */
    #[RunInSeparateProcess]
    public function testTheConfirmationManifestListsItsOwnSamples(): void
    {
        $this->formReady(RWANDA);
        $db = LegacyAppHarness::db();
        // Two manifests may have the same code
        $this->addManifests('C19-7', 'C19-7');
        $db->rawQuery('UPDATE form_covid19 SET positive_test_manifest_id = IF(covid19_id = 3, 2, 1)');
        $pdf = $this->confirmationManifest(1);
        $text = self::pageText($pdf, 1);

        self::assertMatchesRegularExpression('/COV-TEST-0001 +Amina Kamara +COVP-0001/', $text);
        self::assertStringContainsString('Hillside Clinic', $text);
        self::assertStringNotContainsString('COV-TEST-0003', $text);
        self::assertSame(['C19-7', 'COV-TEST-0001', 'COV-TEST-0002'], self::barcodes($pdf, 1));
        self::assertSame([], glob(VAR_TEMP_PATH . '/sample-manifests/*C19-7*') ?: [], 'no copy is left behind');
    }

    /** @return array<string, array{string, string}> who prints, and what puts a sample out of their reach */
    public static function scopedUsers(): array
    {
        return ['a lab user' => ['vluser', 'lab_id = 6'], 'an STS clinic user' => ['remoteuser', 'facility_id = 6']];
    }

    /** A user sees their own samples of a manifest, and no manifest without one. */
    #[RunInSeparateProcess]
    #[DataProvider('scopedUsers')]
    public function testTheConfirmationManifestStaysInTheUsersScope(string $instance, string $other): void
    {
        $this->scopedManifestsReady($instance, $other);
        $list = $this->body(LegacyAppHarness::withPost(
            ['sEcho' => '1', 'iDisplayStart' => '0', 'iDisplayLength' => '10', 'sSearch' => ''],
            '/covid-19/results/get-confirm-manifest-in-grid-helper.php'
        ));
        $text = self::pageText($this->confirmationManifest(1), 1);

        self::assertStringContainsString('"C19-7"', $list);
        self::assertStringNotContainsString('C19-8', $list);
        self::assertStringNotContainsString('C19-9', $list, 'a manifest with no samples');
        self::assertStringContainsString('COV-TEST-0001', $text);
        self::assertStringNotContainsString('COV-TEST-0002', $text);
    }

    /** A user who knows the id of a manifest with none of their samples gets nothing. */
    #[RunInSeparateProcess]
    #[DataProvider('scopedUsers')]
    public function testAnotherLabsConfirmationManifestPrintsNothing(string $instance, string $other): void
    {
        $this->scopedManifestsReady($instance, $other);

        self::assertStringStartsNotWith('%PDF', $this->confirmationManifest(2));
    }

    /**
     * The save takes off each sample the form does not post, so the form selects every
     * one the manifest holds. One of them has since been rejected.
     */
    #[RunInSeparateProcess]
    public function testTheEditFormSelectsEverySampleOfTheManifest(): void
    {
        $this->formReady(RWANDA);
        $this->addManifests('C19-7');
        LegacyAppHarness::db()->rawQuery("UPDATE form_covid19 SET result = 'positive',
            positive_test_manifest_id = IF(covid19_id = 3, NULL, 1),
            is_sample_rejected = IF(covid19_id = 2, 'yes', 'no')");
        $form = $this->editForm(1);

        preg_match_all('/<option value="(\d+)"\s+selected/', $form, $selected);
        self::assertEqualsCanonicalizing(['1', '2'], $selected[1]);
        self::assertMatchesRegularExpression('/<option value="3"\s*>\s*COV-TEST-0003/', $form, 'one to add');
    }

    /** The save refuses this user, so the form does not open and shows no sample. */
    #[RunInSeparateProcess]
    public function testTheEditFormOfAnotherClinicsSampleDoesNotOpen(): void
    {
        $this->scopedManifestsReady('remoteuser', 'facility_id = 6');

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        $this->editForm(1);
    }

    private function editForm(int $id): string
    {
        $_SESSION['landingPage'] = '/';
        if (!defined('VERSION')) {
            define('VERSION', 'test');
        }
        // The page's footer loads shared scripts from WEB_ROOT, which has none in tests
        MiscUtility::makeDirectory(WEB_ROOT . '/assets/js', 0777, true);
        foreach (['main.js.php', 'smart-date-format.js.php'] as $script) {
            if (!is_file(WEB_ROOT . "/assets/js/$script")) {
                file_put_contents(WEB_ROOT . "/assets/js/$script", '');
                $this->files[] = WEB_ROOT . "/assets/js/$script";
            }
        }
        return $this->body($this->get(
            '/covid-19/results/covid-19-edit-confirmation-manifest.php',
            ['id' => base64_encode((string) $id)]
        ));
    }

    /** Manifest 1 holds one sample the user sees and one they do not. Manifest 2 holds one they do not, and 3 none. */
    private function scopedManifestsReady(string $instance, string $other): void
    {
        $this->formReady(RWANDA);
        $this->addManifests('C19-7', 'C19-8', 'C19-9');
        $db = LegacyAppHarness::db();
        $db->rawQuery('UPDATE form_covid19 SET positive_test_manifest_id = 1 WHERE covid19_id = 1');
        $db->rawQuery("UPDATE form_covid19 SET positive_test_manifest_id = 1, $other WHERE covid19_id = 2");
        $db->rawQuery("UPDATE form_covid19 SET positive_test_manifest_id = 2, $other WHERE covid19_id = 3");
        $clinic = $db->rawQueryOne('SELECT facility_id FROM form_covid19 WHERE covid19_id = 1')['facility_id'];
        LegacyAppHarness::withSession([
            'instance' => ['type' => $instance], 'APP_TIMEZONE' => 'UTC',
        ] + (
            $instance === 'vluser' ? ['labId' => self::LAB_ID]
                : ['accessType' => 'collection-site', 'facilityMap' => (string) $clinic]
        ));
    }

    #[RunInSeparateProcess]
    public function testAnUnknownConfirmationManifestPrintsNothing(): void
    {
        $this->formReady(RWANDA);
        $this->addManifests('C19-7');

        self::assertStringStartsNotWith('%PDF', $this->confirmationManifest(9));
    }

    /** Each manifest's id is its place in the list, from 1. */
    private function addManifests(string ...$codes): void
    {
        foreach ($codes as $index => $code) {
            LegacyAppHarness::db()->insert('covid19_positive_confirmation_manifest', [
                'manifest_id' => $index + 1, 'manifest_code' => $code, 'added_by' => '1',
                'manifest_status' => 'pending', 'module' => 'C19',
            ]);
        }
    }

    private function confirmationManifest(int $id): string
    {
        return $this->body($this->get(
            '/covid-19/results/generate-confirmation-manifest.php',
            ['id' => base64_encode((string) $id)]
        ));
    }

    /**
     * @param array<string, mixed> $sample values to set on sample 1
     * @param array<string, string> $config
     */
    private function formReady(int $form, array $sample = [], array $config = []): void
    {
        $this->resultReady('covid-19', ['vl_form' => (string) $form] + $config);
        if ($sample !== []) {
            $this->change($sample);
        }
    }

    /** @param array<string, mixed> $values */
    private function change(array $values): void
    {
        $db = LegacyAppHarness::db();
        $db->whereEq('covid19_id', 1);
        self::assertTrue($db->update('form_covid19', $values), (string) $db->getLastError());
    }

    private function printTheTestsTable(): void
    {
        LegacyAppHarness::db()->rawQuery("INSERT INTO global_config (display_name, name, value)
            VALUES ('Tests', 'covid19_tests_table_in_results_pdf', 'yes') ON DUPLICATE KEY UPDATE value = 'yes'");
    }

    private function labFormat(string $format): void
    {
        LegacyAppHarness::db()->rawQuery(
            'UPDATE facility_details SET report_format = ? WHERE facility_id = ?',
            [json_encode(['covid19' => $format]), self::LAB_ID]
        );
    }

    /** @param array<string, string> $settings what the lab set for its own reports */
    private function labSettings(array $settings): void
    {
        LegacyAppHarness::db()->rawQuery(
            'UPDATE facility_details SET facility_attributes = ? WHERE facility_id = ?',
            [json_encode($settings), self::LAB_ID]
        );
    }

    private function covidPdf(string $ids): string
    {
        $file = DownloadTokenUtility::resolve($this->resultPrint('covid-19', ids: $ids), $reason);
        self::assertNotNull($file, "the print answered with a token ($reason)");
        $pdf = (string) file_get_contents($file);
        unlink($file);
        return $pdf;
    }
}
