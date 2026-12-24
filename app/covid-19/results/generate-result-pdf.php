<?php

use App\Exceptions\SystemException;
use App\Helpers\Pdf\PdfJoiner;
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\PdfImagePolicy;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\Covid19Service;
use App\Services\DatabaseService;
use App\Services\ResultPrintRecorder;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use Psr\Http\Message\ServerRequestInterface;

use const COUNTRY\DRC;
use const SAMPLE_STATUS\REJECTED;

ini_set('memory_limit', -1);
set_time_limit(0);
ini_set('max_execution_time', 300000);

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var Covid19Service $covid19Service */
$covid19Service = ContainerRegistry::get(Covid19Service::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

// This only reads the session. Letting it go keeps the user's other pages from waiting.
session_write_close();

$arr = $general->getGlobalConfig();

//set mField Array
$mFieldArray = [];
if (isset($arr['r_mandatory_fields']) && trim((string) $arr['r_mandatory_fields']) !== '') {
    $mFieldArray = explode(',', (string) $arr['r_mandatory_fields']);
}

// The samples picked, or else every sample of the last list the session made.
// Both print from the query below, so a sample prints the same report from either.
$ids = trim((string) ($_POST['id'] ?? ''));
if ($ids === '' && !empty($_SESSION['covid19PrintQuery'])) {
    $listed = array_column($db->rawQuery($_SESSION['covid19PrintQuery']) ?: [], 'covid19_id');
    if (count($listed) > 100) {
        throw new SystemException(_translate('Maximum of 100 results allowed to print at a time'), 400);
    }
    $ids = implode(',', $listed);
}

$requestResult = [];
if ($ids !== '') {
    $searchQuery = "SELECT vl.*,f.*,
                l.facility_name as labName,
                l.facility_emails as labEmail,
                l.address as labAddress,
                l.facility_mobile_numbers as labPhone,
                l.facility_state as labState,
                l.facility_district as labCounty,
                l.facility_logo as facilityLogo,
                l.report_format as reportFormat,
                l.facility_attributes as vl_facility_attributes,
                l.header_text as labHeaderText,
                rip.i_partner_name,
                rsrr.rejection_reason_name ,
                u_d.user_name as reviewedBy,
                a_u_d.user_name as approvedBy,
                rfs.funding_source_name,
                c.iso_name as nationality,
                rst.sample_name,
                vl.data_sync,
                testres.test_reason_name as reasonForTesting,
                i.machine_name AS instrument_machine_name
                FROM form_covid19 as vl
                LEFT JOIN r_countries as c ON vl.patient_nationality=c.id
                LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
                LEFT JOIN facility_details as l ON l.facility_id=vl.lab_id
                LEFT JOIN user_details as u_d ON u_d.user_id=vl.result_reviewed_by
                LEFT JOIN user_details as a_u_d ON a_u_d.user_id=vl.result_approved_by
                LEFT JOIN r_covid19_test_reasons as testres ON testres.test_reason_id=vl.reason_for_covid19_test
                LEFT JOIN r_covid19_sample_rejection_reasons as rsrr
                    ON rsrr.rejection_reason_id=vl.reason_for_sample_rejection
                LEFT JOIN r_implementation_partners as rip ON rip.i_partner_id=vl.implementing_partner
                LEFT JOIN r_funding_sources as rfs ON rfs.funding_source_id=vl.funding_source
                LEFT JOIN r_covid19_sample_type as rst ON rst.sample_id=vl.specimen_type
                LEFT JOIN instruments as i ON i.instrument_id = vl.instrument_id
                WHERE vl.covid19_id IN(" . $db->inIntList($ids) . ")";
    // Facility isolation: a mapped STS user only gets PDFs for their own
    // facilities. No-op on LIS and for unmapped (all-access) users.
    if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
        $searchQuery .= " AND vl.facility_id IN (" . $_SESSION['facilityMap'] . ") ";
    }
    if ($labScope = $general->labScopeWhere('vl')) {
        $searchQuery .= " AND $labScope";
    }
    // One page per sample, in the order they were picked. MySQL keeps no order by itself.
    $searchQuery .= " ORDER BY FIELD(vl.covid19_id, " . $db->inIntList($ids) . ")";
    $requestResult = $db->rawQuery($searchQuery) ?: [];
}

$currentDateTime = DateUtility::getCurrentDateTime();

/* Test Results */
if ($requestResult !== [] && ($_POST['type'] ?? '') === 'qr') {
    try {
        $general->trackQRPageViews('covid19', $requestResult[0]['covid19_id'], $requestResult[0]['sample_code']);
    } catch (Exception $exc) {
        error_log($exc->getMessage());
    }
}

$countryFormId = (int) $general->getGlobalConfig('vl_form');
// A country with a form of its own. Every other country prints the default.
$countryForms = [DRC => 'pdf/result-pdf-drc.php'];

// Every value is escaped where it goes into the page. An entity a value already
// holds, such as the &lt; the input filter stores for "<", stays as it is.
$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
$date = static fn($value): string => (string) DateUtility::humanReadableDateFormat($value ?? '');
$dateAndTime = static fn($value): string
    => (string) DateUtility::humanReadableDateFormat($value ?? '', true, withSeconds: true);
// An image prints only when it is a raster file inside the web root.
$image = static function (string $src, string $style) use ($e): string {
    $file = PdfImagePolicy::rasterFile($src);
    return $file === null ? '' : '<img style="' . $style . '" src="' . $e($file) . '" alt="">';
};
// A signer's own signature: see getSignerSignature().
$signature = static function ($userId) use ($usersService, $image): string {
    $file = $usersService->getSignerSignature($userId);
    return $file === null ? '' : $image(
        UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR . $file,
        'max-width:60pt;max-height:45pt;'
    );
};

if (!empty($requestResult)) {
    $pathFront = TEMP_PATH . DIRECTORY_SEPARATOR . time() . '-' . MiscUtility::generateRandomString(6);
    MiscUtility::makeDirectory($pathFront);
    $pages = [];
    $page = 1;
    $covid19Results = $covid19Service->getCovid19Results();
    $printDate = DateUtility::humanReadableDateFormat($currentDateTime);
    $printDateTime = explode(' ', $currentDateTime)[1];
    // Saves the print once the PDF is written: see ResultPrintRecorder. A standalone
    // install's first print also sets the dispatch date. Each test's result is in
    // covid19_tests.
    $printRecorder = new ResultPrintRecorder(
        $db,
        $general,
        'form_covid19',
        'covid19_id',
        ['result', 'result_status', 'is_sample_rejected', 'reason_for_sample_rejection', 'lab_tech_comments'],
        isset($_POST['source']) && trim((string) $_POST['source']) === 'print',
        ['result_dispatched_datetime'],
        resultsInOtherRows: true
    );
    $resultFilename = 'COVID-19-Test-result-' . date('d-M-Y-H-i-s') . "-"
        . MiscUtility::generateRandomString(6) . '.pdf';
    $resultFile = TEMP_PATH . DIRECTORY_SEPARATOR . $resultFilename;
    // A print that fails, at any step, leaves no report and no pages behind.
    try {
        foreach ($requestResult as $result) {
            // A sample prints a page when it has a result, or when it is rejected.
            $rejected = $result['is_sample_rejected'] === 'yes' || $result['result_status'] == REJECTED;
            if (trim((string) $result['result']) === '' && !$rejected) {
                continue;
            }

            $pdfPrintCount = $printRecorder->printNumber($result);
            $covid19TestInfo = $db->rawQuery(
                'SELECT * FROM covid19_tests WHERE covid19_id = ? ORDER BY test_id ASC',
                [$result['covid19_id']]
            ) ?: [];
            $signResults = $db->rawQuery(
                "SELECT * FROM lab_report_signatories
                    WHERE lab_id = ? AND test_types LIKE '%covid19%' AND signatory_status LIKE 'active'
                    ORDER BY display_order ASC",
                [$result['lab_id']]
            ) ?: [];

            // A required field with no value makes the report a draft.
            $draft = false;
            foreach ($mFieldArray as $field) {
                $value = trim((string) ($result[$field] ?? ''));
                if ($value === '' || $value === '0000-00-00 00:00:00') {
                    $draft = true;
                    break;
                }
            }

            $patient = [
                'id' => (string) $result['patient_id'],
                'name' => (string) $result['patient_name'],
                'surname' => (string) $result['patient_surname'],
            ];
            if ($result['is_encrypted'] === 'yes') {
                $key = (string) $general->getGlobalConfig('key');
                $patient = array_map(
                    static fn(string $value): string => (string) $general->crypto('decrypt', $value, $key),
                    $patient
                );
            }
            $age = (string) (DateUtility::completedYears($result['patient_dob'])
                ?? ((float) $result['patient_age'] > 0 ? $result['patient_age'] : ''));
            $resultText = (string) ($covid19Results[$result['result']] ?? $result['result']);
            // A reprint keeps the date the result was first released.
            $releasedOn = $dateAndTime($result['result_printed_datetime']) ?: $dateAndTime($currentDateTime);
            $generatedAtLab = $general->isLISInstance() && $result['data_sync'] == 0
                ? ' | ' . _translate('Report generated at Testing Lab') : '';
            $qrLink = ($arr['covid19_report_qr_code'] ?? '') === 'yes'
                ? $general->getResultViewLink('covid-19', $result['unique_id'])
                : null;

            // The format the lab chose, while it exists. It makes the $document to print.
            $chosen = json_decode((string) $result['reportFormat'], true)['covid19'] ?? null;
            $isFormat = is_string($chosen) && preg_match('#^pdf/result-pdf-[a-z0-9-]+\.php$#', $chosen) === 1
                && is_file(__DIR__ . DIRECTORY_SEPARATOR . $chosen);
            require __DIR__ . DIRECTORY_SEPARATOR
                . ($isFormat ? $chosen : $countryForms[$countryFormId] ?? 'pdf/result-pdf-default.php');

            $filename = $pathFront . DIRECTORY_SEPARATOR . 'p' . $page . '.pdf';
            $bytes = ContainerRegistry::get(PdfRenderer::class)->render($document);
            if (file_put_contents($filename, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Could not write the result PDF');
            }
            $pages[] = $filename;
            $page++;
            $printRecorder->printed($result, ResultPrintRecorder::event('COVID-19', $result));
        }
        if ($pages !== []) {
            ContainerRegistry::get(PdfJoiner::class)->joinFiles($pages, $resultFile);
        }
        $printRecorder->save(($_POST['answer'] ?? '') === 'json');
    } catch (Throwable $e) {
        if (is_file($resultFile)) {
            unlink($resultFile);
        }
        throw $e;
    } finally {
        MiscUtility::removeDirectory($pathFront);
    }
    if ($pages !== []) {
        // A download token for download.php, or the details the print page asks for.
        echo $printRecorder->answer($resultFile, ($_POST['answer'] ?? '') === 'json');
    }
}
