<?php

use App\Utilities\MiscUtility;
use App\Exceptions\RedirectException;
use App\Services\TestsService;
use App\Utilities\DateUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;
use Psr\Http\Message\ServerRequestInterface;

use const SAMPLE_STATUS\CANCELLED;
use const SAMPLE_STATUS\REFERRED;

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

// The sample ids come from the browser: every one must be a sample the user may
// change. Before the try, so a refusal is answered as a 403, not as a failed save.
$postedSamples = $_POST['referralSamples'] ?? [];
ContainerRegistry::get(SampleAccessService::class)
    ->assertCanChangeAll('tb', is_array($postedSamples) ? $postedSamples : [$postedSamples]);

try {
    // Validate required fields
    if (empty($_POST['referralToLabId'])) {
        $_SESSION['alertMsg'] = _translate("Please select a referral to lab");
        MiscUtility::redirect("/tb/results/tb-referral-list.php");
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
        MiscUtility::redirect("/tb/results/tb-referral-list.php");
    }

    if (empty($_POST['referralSamples']) || !is_array($_POST['referralSamples'])) {
        $_SESSION['alertMsg'] = _translate("Please select at least one sample");
        MiscUtility::redirect("/tb/results/tb-referral-list.php");
    }

    // This page refers tb samples only. The table is never taken from the post.
    $testType = 'tb';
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

    $errorCount = $updateCount = $cancelledCount = 0;
    // The samples and their manifest are saved together or not at all.
    $db->beginTransaction();
    $refuse = static function (string $message) use ($db): void {
        $db->rollbackTransaction();
        $_SESSION['alertMsg'] = $message;
        MiscUtility::redirect("/tb/results/tb-referral-list.php");
    };

    // The referral manifest is found by its code, not by an id from the browser.
    // One that exists is this lab's to change only when no other lab has referred
    // samples on it. Checked before any sample is touched.
    $packageCode = trim((string) ($_POST['packageCode'] ?? ''));
    $manifestExists = false;
    if ($packageCode !== '') {
        $manifestRows = $db->rawQuery(
            "SELECT lab_id, manifest_status FROM specimen_manifests
                WHERE manifest_code = ? AND module = 'tb' AND manifest_type = 'referral'",
            [$packageCode]
        ) ?: [];
        $manifestExists = $manifestRows !== [];
        if ($manifestExists) {
            $foreign = $db->rawQueryOne(
                "SELECT 1 AS found FROM `$table` WHERE referral_manifest_code = ?
                    AND referred_by_lab_id IS NOT NULL AND referred_by_lab_id <> ? LIMIT 1",
                [$packageCode, (int) $referredBy]
            );
            if (!empty($foreign)) {
                $refuse(_translate("This referral manifest belongs to another lab"));
            }
            // A manifest goes to one receiving lab. A sample for another lab needs
            // a new manifest: moving this one would change where samples already on
            // it are going, which may already be on their way.
            foreach ($manifestRows as $manifestRow) {
                if ((int) ($manifestRow['lab_id'] ?? 0) !== (int) $referredTo) {
                    $refuse(_translate(
                        "This referral manifest goes to another lab. Start a new manifest for this lab."
                    ));
                }
            }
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
            'referral_manifest_code' => $packageCode,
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
        $db->whereEq($primaryKeyColumn, $sampleId);
        $db->whereEq('lab_id', $referredBy);
        if (!empty($_SESSION['facilityMap'])) {
            $db->whereIn('facility_id', array_map('intval', explode(',', (string) $_SESSION['facilityMap'])));
        }
        if ((int) $db->getValue($table, 'result_status') === CANCELLED) {
            $cancelledCount++;
            continue;
        }

        // Only the sending lab's own sample, in the user's facilities: the rule the
        // sample picker (get-referral-samples.php) lists by. The ids come from the
        // browser, so the rule is part of the update itself.
        $db->whereEq($primaryKeyColumn, $sampleId);
        $db->whereEq('lab_id', $referredBy);
        if (!empty($_SESSION['facilityMap'])) {
            $db->whereIn('facility_id', array_map('intval', explode(',', (string) $_SESSION['facilityMap'])));
        }
        $db->whereNotEq('result_status', CANCELLED);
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

    // The manifest is written only once a sample is on it, and counts every
    // sample on its code, not only those posted now. An existing manifest keeps
    // its status: a lab adding a sample does not undo its receipt. Every row
    // with the code is updated, as earlier edits added a row each time.
    if ($packageCode !== '' && $updateCount > 0) {
        $onManifest = (int) ($db->rawQueryOne(
            "SELECT COUNT(*) AS n FROM `$table` WHERE referral_manifest_code = ?",
            [$packageCode]
        )['n'] ?? 0);
        $data = [
            'lab_id' => $referredTo,
            'number_of_samples' => $onManifest,
            'last_modified_datetime' => $currentDateTime,
        ];
        if ($manifestExists) {
            $db->whereEq('manifest_code', $packageCode);
            $db->whereEq('module', 'tb');
            $db->whereEq('manifest_type', 'referral');
            $saved = $db->update('specimen_manifests', $data);
        } else {
            $saved = $db->insert('specimen_manifests', $data + [
                'manifest_code' => $packageCode,
                'module' => 'tb',
                'manifest_type' => 'referral',
                'manifest_status' => 'pending',
                'added_by' => $_SESSION['userId'],
                'request_created_datetime' => $currentDateTime,
            ]);
        }
        if (!$saved) {
            throw new RuntimeException('The referral manifest could not be saved: ' . $db->getLastError());
        }
    }
    $db->commitTransaction();

    // Set success message
    if ($updateCount > 0) {
        $_SESSION['alertMsg'] = _translate("Successfully referred") . " $updateCount "
            . _translate("sample(s) to the lab");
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
} catch (RedirectException $e) {
    // A refusal above, with its own message: not an error.
    throw $e;
} catch (Throwable $e) {
    $db->rollbackTransaction();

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
MiscUtility::redirect("/tb/results/tb-referral-list.php");
