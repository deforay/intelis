<?php

// this file is included in /vl/interop/fhir/vl-receive.php

use App\Interop\Fhir;
use App\Interop\RwandaVlFhirStore;
use App\Services\VlService;
use App\Utilities\DateUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use DCarbone\PHPFHIRGenerated\R4\PHPFHIRResponseParser;

$interopConfig = [];
if (file_exists(APPLICATION_PATH . '/../configs/config.interop.php')) {
    $interopConfig = require_once(APPLICATION_PATH . '/../configs/config.interop.php');
}


if (empty($interopConfig)) {
    echo "Interop config not found";
    exit(0);
}


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var VlService $vlService */
$vlService = ContainerRegistry::get(VlService::class);

$vlsmSystemConfig = $general->getSystemConfig();

$fhir = new Fhir($interopConfig['FHIR']['url'], $interopConfig['FHIR']['auth']);

$receivedCounter = 0;
$processedCounter = 0;

$json = $fhir->get('/Organization');
//var_dump($json);die;

$organizations = json_decode((string) $json, true);
$parser = new PHPFHIRResponseParser();

$metaResource = $parser->parse($json);

$entries = $metaResource->getEntry();

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var RwandaVlFhirStore $store */
$store = ContainerRegistry::get(RwandaVlFhirStore::class);

foreach ($entries as $entry) {
    $resource = $entry->getResource();


    $facilityFHIRId = ((string) $resource->getId());
    $facilityName = $resource->getName() . "-$facilityFHIRId";
    $facilityCode = ((string) $resource->getIdentifier()[0]->getValue()) . "-$facilityFHIRId";
    $facilityState = ((string) $resource->getAddress()[0]->getState());

    $facilityStateId = $store->divisionId($facilityState, 0);
    if ($facilityStateId === null) {
        $facilityStateId = $db->insert('geographical_divisions', ['geo_name' => $facilityState, 'geo_parent' => 0, 'geo_status' => 'active']);
    }


    $facilityDistrict = ((string) $resource->getAddress()[0]->getDistrict());
    $facilityDistrictId = $store->divisionId($facilityDistrict, (int) $facilityStateId);
    if ($facilityDistrictId === null) {
        $facilityDistrictId = $db->insert('geographical_divisions', ['geo_name' => $facilityDistrict, 'geo_parent' => $facilityStateId, 'geo_status' => 'active']);
    }

    $facilityRow = $facilitiesService->getFacilityByAttribute('facility_fhir_id', $facilityFHIRId);

    // looks like this FHIR Facility ID is already in the database. No need to do anything
    if (!empty($facilityRow)) {
        continue;
    }

    $instanceResult = $db->rawQueryOne("SELECT vlsm_instance_id, instance_facility_name FROM s_vlsm_instance");
    $instanceId = $instanceResult['vlsm_instance_id'];

    // looks like the FHIR Facility ID is not in db, let us add/insert new facility
    $facilityRow = $store->facilityByName($facilityCode);
    $facilityId = $facilityRow['facility_id'] ?? null;
    $facilityAttributes = json_decode((string) ($facilityRow['facility_attributes'] ?? ''), true) ?: [];
    $facilityAttributes['facility_fhir_id'] = $facilityFHIRId;

    $data['facility_attributes'] = json_encode($facilityAttributes);
    $data['facility_code'] = $facilityCode;
    $data['facility_name'] = $facilityName;
    $data['facility_state_id'] = $facilityStateId;
    $data['facility_state'] = $facilityState;
    $data['facility_district_id'] = $facilityDistrictId;
    $data['facility_district'] = $facilityDistrict;
    $data['vlsm_instance_id'] = $instanceId;
    $data['updated_datetime'] = DateUtility::getCurrentDateTime();
    $data['facility_type'] = 1;
    $data['status'] = 'active';

    if (!empty($facilityRow)) {
        $store->updateFacility((int) $facilityId, $data);
        $id = $facilityId;
    } else {
        $id = $db->insert("facility_details", $data);
    }

    $dataTest = ['test_type' => 'vl', 'facility_id' => $id, "updated_datetime" => DateUtility::getCurrentDateTime()];
    $db->setQueryOption(['IGNORE'])->insert('health_facilities', $dataTest);
}
