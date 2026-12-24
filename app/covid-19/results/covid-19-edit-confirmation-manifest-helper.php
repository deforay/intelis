<?php

use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\SampleAccessService;
use App\Utilities\MiscUtility;


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$packageTable = "covid19_positive_confirmation_manifest";

$sampleIds = MiscUtility::postedIds($_POST['sampleCode'] ?? null);

if (isset($_POST['manifestCode']) && trim((string) $_POST['manifestCode']) !== "" && $sampleIds !== []) {
    $lastId = (int) ($_POST['manifestId'] ?? 0);

    $db->beginTransaction();
    try {
        // The sample ids are posted. The user must be allowed to change each
        // sample: the user's facilities and, in cloud-LIS, the user's lab. All
        // are checked before anything is changed.
        ContainerRegistry::get(SampleAccessService::class)->assertCanChangeAll('covid19', $sampleIds);

        // The manifest id is posted too: refuse one that is not a confirmation
        // manifest, so the save cannot land on a made-up id.
        $manifest = $lastId > 0
            ? $db->rawQueryOne("SELECT manifest_id, manifest_code FROM $packageTable WHERE manifest_id = ?", [$lastId])
            : null;
        if (empty($manifest)) {
            throw new SystemException(_translate('Manifest not found'), 404);
        }
        $manifestCode = (string) $manifest['manifest_code'];

        // The save takes every sample off the manifest and changes its status,
        // so the user must also be allowed to change every sample now on it.
        // Otherwise a posted manifest id would empty another facility's or
        // another lab's manifest.
        $onManifest = $db->rawQuery(
            "SELECT covid19_id FROM form_covid19 WHERE positive_test_manifest_id = ?",
            [$lastId]
        ) ?: [];
        ContainerRegistry::get(SampleAccessService::class)
            ->assertCanChangeAll('covid19', array_column($onManifest, 'covid19_id'));

        $db->whereEq('manifest_id', $lastId);
        $db->update($packageTable, ['manifest_status' => $_POST['manifestStatus'] ?? null]);

        // Take every sample off the manifest, then put back the ones still ticked,
        // so a sample unticked on the edit page leaves it.
        $value = ['positive_test_manifest_id'   => null, 'positive_test_manifest_code' => null];
        $db->whereEq('positive_test_manifest_id', $lastId);
        $db->update('form_covid19', $value);

        // Write the stored code, not the posted one. Put back only samples on no
        // manifest (or on this one), so a posted id cannot move a sample off
        // another manifest.
        foreach ($sampleIds as $sampleId) {
            $value = ['positive_test_manifest_id'   => $lastId, 'positive_test_manifest_code' => $manifestCode];

            $db->whereEq('covid19_id', (int) $sampleId);
            $db->whereRaw('positive_test_manifest_id IS NULL OR positive_test_manifest_id = ?', [$lastId]);
            $db->update('form_covid19', $value);
        }
        $db->commitTransaction();
    } catch (Throwable $exc) {
        $db->rollbackTransaction();
        throw $exc;
    }
    $_SESSION['alertMsg'] = "Manifest details updated successfully";
    header("Location:/covid-19/results/covid-19-confirmation-manifest.php");
} else {
    $_SESSION['alertMsg'] = "Please select the sample id to processed";
    header("Location:/covid-19/results/covid-19-edit-confirmation-manifest.php?id='" . base64_encode((string) ($_POST['manifestId'] ?? '')) . "'");
}
