<?php

use App\Utilities\MiscUtility;

use App\Services\TestsService;
use App\Utilities\DateUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use const SAMPLE_STATUS\CANCELLED;
use const SAMPLE_STATUS\REFERRED;
use App\Registries\ContainerRegistry;
use Psr\Http\Message\ServerRequestInterface;

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());
/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// An operator with no lab assigned refers nothing: no lab's samples are theirs.
if ($general->hasNoAssignedLab()) {
    $_SESSION['alertMsg'] = _translate("No testing lab is assigned to you. Ask an administrator to assign one.");
    MiscUtility::redirect("/tb/results/tb-referral-list.php");
}

try {
    // Validate required fields
    if (empty($_POST['referralToLabId'])) {
        $_SESSION['alertMsg'] = _translate("Please select a referral to lab");
        header("Location: /tb/results/tb-referral-list.php");
        exit;
    }

    // The sending lab is authoritative from the session whenever the user acts as
    // one: comparing two POST values would let a crafted request name a sender it is
    // not, passing this check AND recording a forged referral. Only an all-labs
    // operator (no own lab) may name the sender, and then it is their picker value.
    $ownLabId = (int) ($general->getOwnLabId() ?? 0);
    $referredBy = $ownLabId > 0 ? $ownLabId : (int) ($_POST['referralLabId'] ?? 0);

    // A sample cannot be referred to the lab sending it. The receiving dropdown
    // already excludes the sending lab, so getting here means a stale page or a
    // crafted POST -- a dropdown is not a control.
    if ((int) $_POST['referralToLabId'] === $referredBy) {
        $_SESSION['alertMsg'] = _translate("A sample cannot be referred to the lab that is sending it");
        header("Location: /tb/results/tb-referral-list.php");
        exit;
    }

    if (empty($_POST['referralSamples']) || !is_array($_POST['referralSamples'])) {
        $_SESSION['alertMsg'] = _translate("Please select at least one sample");
        header("Location: /tb/results/tb-referral-list.php");
        exit;
    }

    $testType = $_POST['type'] ?? 'tb';
    $referralSamples = $_POST['referralSamples'];
    $referredTo = $_POST['referralToLabId'];

    // Get current user and lab information
    $userId = $_SESSION['userId'] ?? null;
    $userFacilityId = $_SESSION['facilityId'] ?? null;

    // Get table information
    $table = TestsService::getTestTableName($testType);
    $primaryKeyColumn = TestsService::getPrimaryColumn($testType);

    // Current datetime
    $currentDateTime = DateUtility::getCurrentDateTime();

    $errorCount = $updateCount = $manifestId = $cancelledCount = 0;
    $numberOfSamples = count($referralSamples);
    if (isset($_POST['packageCode']) && trim((string) $_POST['packageCode']) !== "") {
        $currentDateTime = DateUtility::getCurrentDateTime();
        $data = [
            'module' => 'tb',
            'lab_id' => $referredTo,
            'number_of_samples' => $numberOfSamples,
            'manifest_type' => 'referral',
            'manifest_status' => 'pending',
            'last_modified_datetime' => $currentDateTime
        ];
        if (isset($_POST['manifestId']) && !empty($_POST['manifestId'])) {
            $manifestId = $_POST['manifestId'];
            $db->where('manifest_id', $manifestId);
            $db->update('specimen_manifests', $data);
        } else {
            $data['manifest_code'] = $_POST['packageCode'];
            $data['added_by'] = $_SESSION['userId'];
            $data['request_created_datetime'] = $currentDateTime;
            $db->insert('specimen_manifests', $data);
            $manifestId = $db->getInsertId();
        }
    }
    foreach ($referralSamples as $sampleId) {
        $sampleId = (int) $sampleId;

        if ($sampleId <= 0) {
            $errorCount++;
            continue;
        }
        // Update the sample with referral information
        $updateData = [
            'referral_manifest_code' => $_POST['packageCode'],
            'data_sync' => 0,
            'result_status' => REFERRED,
            'referred_by_lab_id' => $referredBy,
            'referred_to_lab_id' => $referredTo,
            'reason_for_referral' => $_POST['referralReason'],
            'last_modified_by' => $userId,
            'last_modified_datetime' => $currentDateTime
        ];

        // The picker no longer offers cancelled samples, but the picker is a list in a
        // browser and this endpoint takes sample ids. A cancellation is the lab saying
        // the sample will not be tested; referring it would reopen it.
        //
        // Checked first so the count can say what happened, and repeated as a WHERE so
        // a cancellation landing between the two still wins.
        $db->where($primaryKeyColumn, $sampleId);
        if ((int) $db->getValue($table, 'result_status') === CANCELLED) {
            $cancelledCount++;
            continue;
        }

        $db->where($primaryKeyColumn, $sampleId);
        $db->where('result_status', CANCELLED, '!=');
        $update = $db->update($table, $updateData);

        // update() returns whether the statement ran, not whether it changed anything,
        // so the guard above would otherwise be reported as a successful referral.
        if ($update && $db->count > 0) {
            $updateCount++;

            //Add event log
            $eventType = 'Referred sample to lab';
            $action = $_SESSION['userName'] . ' updated Referred sample to lab';
            $resource = 'tb-results-referral-lab';
            $general->activityLog($eventType, $action, $resource);
        } else {
            $errorCount++;
        }
    }

    // Set success message
    if ($updateCount > 0) {
        $_SESSION['alertMsg'] = _translate("Successfully referred") . " $updateCount " . _translate("sample(s) to the lab");
        if ($cancelledCount > 0) {
            $_SESSION['alertMsg'] .= ". " . $cancelledCount . " " . _translate("cancelled sample(s) were not referred");
        }
        if ($errorCount > 0) {
            $_SESSION['alertMsg'] .= ". " . _translate("Failed to refer") . " $errorCount " . _translate("sample(s)");
        }
    } elseif ($cancelledCount > 0 && $errorCount === 0) {
        // Nothing failed. Every sample asked for had been cancelled, and saying
        // "please try again" would send somebody back to retry what will not change.
        $_SESSION['alertMsg'] = $cancelledCount . " " . _translate("cancelled sample(s) were not referred");
    } else {
        $_SESSION['alertMsg'] = _translate("Failed to refer samples. Please try again.");
    }
} catch (Throwable $e) {

    LoggerUtility::log("error", "TB Referral Error: " . $e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'last_db_query' => $db->getLastQuery(),
        'last_db_error' => $db->getLastError(),
        'trace' => $e->getTraceAsString(),
    ]);
    $_SESSION['alertMsg'] = _translate("An error occurred while processing the referral. Please try again.");
}

// Redirect back to the form
header("Location: /tb/results/tb-referral-list.php");
exit;
