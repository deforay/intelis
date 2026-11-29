<?php

use Slim\Psr7\UploadedFile;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Services\STS\TokensService;
use App\Registries\ContainerRegistry;
use App\Services\GeoLocationsService;
use App\Utilities\ImageResizeUtility;
use Psr\Http\Message\ServerRequestInterface;


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// Only a user who can edit facilities may reach this helper.
_requirePrivilege('/facilities/editFacility.php');

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var GeoLocationsService $geolocation */
$geolocation = ContainerRegistry::get(GeoLocationsService::class);

/** @var FacilitiesService $facilityService */
$facilityService = ContainerRegistry::get(FacilitiesService::class);

/** @var TokensService $stsTokensService */
$stsTokensService = ContainerRegistry::get(TokensService::class);


// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody(), nullifyEmptyStrings: true);

// Get the uploaded files from the request object
$uploadedFiles = $request->getUploadedFiles();

try {
	// Sanitize and validate the uploaded files
	$sanitizedLabLogo = $sanitizedSignature = $sanitizedReportTemplate = null;

	// Handle labReportTemplate (single file for lab's main report template)
	$labReportTemplateFile = $uploadedFiles['labReportTemplate'] ?? null;
	if ($labReportTemplateFile instanceof UploadedFile && $labReportTemplateFile->getError() === UPLOAD_ERR_OK) {
		$sanitizedReportTemplate = _sanitizeFiles($labReportTemplateFile, ['pdf']);
	}

	// Handle labLogo - can be single file or array
	$labLogoFile = $uploadedFiles['labLogo'] ?? null;
	if (is_array($labLogoFile)) {
		$labLogoFile = $labLogoFile[0] ?? null;
	}
	if ($labLogoFile instanceof UploadedFile && $labLogoFile->getError() === UPLOAD_ERR_OK) {
		$sanitizedLabLogo = _sanitizeFiles($labLogoFile, ['png', 'jpg', 'jpeg', 'gif']);
	}

	// Handle signature - can be single file or array
	$signatureFile = $uploadedFiles['signature'] ?? null;
	if (is_array($signatureFile)) {
		$signatureFile = $signatureFile[0] ?? null;
	}
	if ($signatureFile instanceof UploadedFile && $signatureFile->getError() === UPLOAD_ERR_OK) {
		$sanitizedSignature = _sanitizeFiles($signatureFile, ['png', 'jpg', 'jpeg', 'gif']);
	}


	/* For reference we define the table names */
	$tableName = "facility_details";
	$facilityId = base64_decode((string) $_POST['facilityId']);
	$provinceTable = "geographical_divisions";
	$testingLabsTable = "testing_labs";
	$healthFacilityTable = "health_facilities";
	$signTableName = "lab_report_signatories";

	// Compared after the save, so the activity log lists what changed.
	$activityBefore = $facilityService->activitySnapshot((int) $facilityId);

	$facilityRow = $db->rawQueryOne('SELECT facility_attributes, facility_code from facility_details where facility_id= ?', [$facilityId]);
	$facilityAttributes = json_decode((string) $facilityRow['facility_attributes'], true);
	$storedFacilityCode = $facilityRow['facility_code'] ?? null;


	//Province Table
	if (isset($_POST['facilityName']) && trim((string) $_POST['facilityName']) !== "") {
		// Province and district ids, and their names taken from those ids. A legacy
		// facility with no ids keeps its typed names (oldState / oldDistrict).
		$location = $geolocation->resolveFacilityLocation(
			$_POST['stateId'] ?? null,
			$_POST['provinceNew'] ?? null,
			$_POST['districtId'] ?? null,
			$_POST['districtNew'] ?? null,
			$_POST['oldState'] ?? null,
			$_POST['oldDistrict'] ?? null
		);
		if (!empty($location['error'])) {
			$_SESSION['alertMsg'] = $location['error'];
			header("Location:/facilities/editFacility.php?id=" . base64_encode((string) $facilityId));
			exit;
		}
		$_POST['stateId'] = $location['stateId'];
		$_POST['state'] = $location['state'];
		$_POST['districtId'] = $location['districtId'];
		$_POST['district'] = $location['district'];

		$email = '';
		if (isset($_POST['reportEmail']) && trim((string) $_POST['reportEmail']) !== '') {
			$expEmail = explode(",", (string) $_POST['reportEmail']);
			if (!empty($_POST['reportEmail'])) {
				$counter = count($expEmail);
				for ($i = 0; $i < $counter; $i++) {
					$reportEmail = filter_var($expEmail[$i], FILTER_VALIDATE_EMAIL);
					if ($reportEmail != '') {
						if ($email !== '') {
							$email .= "," . $reportEmail;
						} else {
							$email .= $reportEmail;
						}
					}
				}
			}
		}


		if (!empty($_POST['testingPoints'])) {
			$_POST['testingPoints'] = explode(",", (string) $_POST['testingPoints']);
			$_POST['testingPoints'] = array_map('trim', $_POST['testingPoints']);
			$_POST['testingPoints'] = json_encode($_POST['testingPoints']);
		} else {
			$_POST['testingPoints'] = null;
		}

		// Store the name without stray tabs, line breaks or repeated spaces.
		$_POST['facilityName'] = \App\Services\FacilitiesService::normalizeFacilityName($_POST['facilityName']);

		// The same name is allowed, but not twice in the same province and district.
		if ($facilityService->isFacilityNameTakenInArea((string) $_POST['facilityName'], $_POST['stateId'] ?? null, $_POST['districtId'] ?? null, (int) $facilityId)) {
			$_SESSION['alertMsg'] = _translate("A facility with this name already exists in the selected Province/State and District/County.");
			header("Location:/facilities/editFacility.php?id=" . base64_encode((string) $facilityId));
			exit;
		}

		// Preserve an existing code the admin left untouched, so legacy non-alphabetic
		// codes (e.g. "CSL2", "102207") are kept verbatim. Only normalise to A-Z when
		// the code was actually changed, and only auto-generate when it is left blank.
		$submittedCode = $_POST['facilityCode'] ?? null;
		if (!empty($storedFacilityCode) && (string) $submittedCode === (string) $storedFacilityCode) {
			$facilityCode = $storedFacilityCode;
		} else {
			$facilityCode = $facilityService->sanitizeFacilityCode($submittedCode);
			// Scoped to testing labs (type 2): their code becomes the STS sample-code postfix.
			if ($facilityCode === '' && (int) ($_POST['facilityType'] ?? 0) === 2) {
				$facilityCode = $facilityService->generateFacilityCode((string) $_POST['facilityName'], (int) $facilityId);
			}
		}

		$data = [
			'facility_name' => $_POST['facilityName'],
			'facility_code' => empty($facilityCode) ? null : $facilityCode,
			'other_id' => empty($_POST['otherId']) ? null : $_POST['otherId'],
			'facility_mobile_numbers' => $_POST['phoneNo'] ?? null,
			'address' => $_POST['address'] ?? null,
			'country' => $_POST['country'] ?? null,
			'facility_state_id' => $_POST['stateId'] ?? null,
			'facility_district_id' => $_POST['districtId'] ?? null,
			'facility_state' => $_POST['state'],
			'facility_district' => $_POST['district'],
			'facility_hub_name' => $_POST['hubName'] ?? null,
			'latitude' => $_POST['latitude'] ?? null,
			'longitude' => $_POST['longitude'] ?? null,
			'facility_emails' => $_POST['email'] ?? null,
			'report_email' => $email,
			'contact_person' => $_POST['contactPerson'],
			'facility_type' => $_POST['facilityType'],
			'test_type' => implode(', ', $_POST['testType'] ?? []),
			'testing_points' => $_POST['testingPoints'],
			'header_text' => $_POST['headerText'],
			// 'report_format' => (isset($_POST['facilityType']) && $_POST['facilityType'] == 2) ? json_encode($_POST['reportFormat'], true) : null,
			'updated_datetime' => DateUtility::getCurrentDateTime(),
			'status' => $_POST['status']
		];

		//$facilityAttributes = [];
		if (!empty($_POST['allowResultUpload'])) {
			$facilityAttributes['allow_results_file_upload'] = $_POST['allowResultUpload'];
		}
		if (!empty($_POST['sampleType'])) {
			foreach ($_POST['sampleType'] as $testType => $sampleTypes) {
				$facilityAttributes['sampleType'][$testType] = implode(",", $sampleTypes ?? []);
			}
		}
		if (!empty($_POST['displayPagenoInFooter'])) {
			$facilityAttributes['display_page_number_in_footer'] = $_POST['displayPagenoInFooter'];
		}
		if (!empty($_POST['displaySignatureTable'])) {
			$facilityAttributes['display_signature_table'] = $_POST['displaySignatureTable'];
		}
		if (!empty($_POST['reportTopMargin'])) {
			$facilityAttributes['report_top_margin'] = $_POST['reportTopMargin'];
		}
		if (!empty($_POST['bottomTextLocation'])) {
			$facilityAttributes['bottom_text_location'] = $_POST['bottomTextLocation'];
		}

		if ($data['facility_type'] == 2 && (isset($_POST['testTypeFile']) && !empty($_POST['testTypeFile']))) {
			$fileResponse = [];
			$directories = [UPLOAD_PATH, 'labs', $facilityId, 'report-template'];
			$currentPath = '';
			foreach ($directories as $directory) {
				$currentPath = $currentPath === '' ? $directory : $currentPath . DIRECTORY_SEPARATOR . $directory;
				MiscUtility::makeDirectory($currentPath, 0777); // will just skip if exists
			}
			foreach ($_POST['testTypeFile'] as $key => $test) {
				$uploadedFile = $uploadedFiles['reportTemplate'][$key] ?? null;
				// Only sanitize if a file was actually uploaded
				$sanitizedTestTypeTemplate = null;
				if ($uploadedFile instanceof UploadedFile && $uploadedFile->getError() === UPLOAD_ERR_OK) {
					$sanitizedTestTypeTemplate = _sanitizeFiles($uploadedFile, ['pdf']);
				}
				if ($sanitizedTestTypeTemplate instanceof UploadedFile && $sanitizedTestTypeTemplate->getError() === UPLOAD_ERR_OK) {
					$directoryPath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "labs" . DIRECTORY_SEPARATOR . "report-template" . DIRECTORY_SEPARATOR . $test . DIRECTORY_SEPARATOR . $facilityId;
					MiscUtility::makeDirectory($directoryPath, 0777, true);
					$string = MiscUtility::generateRandomString(12) . "-" . $test . ".";
					$extension = MiscUtility::getFileExtension($sanitizedTestTypeTemplate->getClientFilename());
					$fileName = "report-template-" . $string . $extension;
					$filePath = $directoryPath . DIRECTORY_SEPARATOR . $fileName;
					$fileResponse[$test]['file'] = $fileName;
					$fileResponse[$test]['mtop'] = $_POST['headerMargin'][$key];

					// Move the uploaded file to the desired location
					$sanitizedTestTypeTemplate->moveTo($filePath);
				} else {
					$fileResponse[$test]['file'] = $_POST['oldTemplate'][$key];
					$fileResponse[$test]['mtop'] = $_POST['headerMargin'][$key];
				}
				if (isset($_POST['deleteTemplate'][$key]) && !empty($_POST['deleteTemplate'][$key])) {
					MiscUtility::deleteFile(UPLOAD_PATH . DIRECTORY_SEPARATOR . "labs" . DIRECTORY_SEPARATOR . "report-template" . DIRECTORY_SEPARATOR . $test . DIRECTORY_SEPARATOR . $facilityId);
					$fileResponse[$test]['file'] = $_POST['oldTemplate'][$key];
					$fileResponse[$test]['mtop'] = $_POST['headerMargin'][$key];
				}
			}
			$reportFormatJson = JsonUtility::jsonToSetString(json_encode($fileResponse), 'report_format');
			$db->where('facility_id', $facilityId);
			$db->update('facility_details', ['report_format' => $db->func($reportFormatJson)]);
		}

		// // Mapping facility with users
		// $db->where('facility_id', $facilityId);
		// $delId = $db->delete('user_facility_map');
		// if ($facilityId > 0 && trim((string) $_POST['selectedUser']) !== '') {
		// 	$selectedUser = explode(",", (string) $_POST['selectedUser']);
		// 	if (!empty($_POST['selectedUser'])) {
		// 		$counter = count($selectedUser);
		// 		for ($j = 0; $j < $counter; $j++) {
		// 			$uData = ['user_id' => $selectedUser[$j], 'facility_id' => $facilityId];
		// 			$db->insert('user_facility_map', $uData);
		// 		}
		// 	}
		// }

		// Mapping facility as a Testing Lab
		// if (isset($_POST['testType']) && !empty($_POST['testType'])) {
		// 	$db->where('test_type NOT IN(' . sprintf("'%s'", implode("', '", $_POST['testType'])) . ')');
		// 	$db->where('facility_id', $facilityId);
		// 	$delId = $db->delete($testingLabsTable);
		// } else {
		// 	$db->where('facility_id', $facilityId);
		// 	$delId = $db->delete($testingLabsTable);
		// }
		if ($facilityId > 0) {

			if (!empty($_POST['testType'])) {

				if (isset($_POST['facilityType']) && $_POST['facilityType'] == 1) {
					$db->where('facility_id', $facilityId);
					$delId = $db->delete($healthFacilityTable);
				}
				if (isset($_POST['facilityType']) && $_POST['facilityType'] == 2) {

					$db->where('facility_id', $facilityId);
					$delId = $db->delete($testingLabsTable);
				}
				$tid = $hid = 0;
				foreach ($_POST['testType'] as $testType) {
					// Mapping facility as a Health Facility
					if (isset($_POST['facilityType']) && $_POST['facilityType'] == 1) {
						$hid = $db->insert($healthFacilityTable, ['test_type' => $testType, 'facility_id' => $facilityId, 'updated_datetime' => DateUtility::getCurrentDateTime()]);
						// Mapping facility as a Testing Lab
					} elseif (isset($_POST['facilityType']) && $_POST['facilityType'] == 2) {
						$facilityTypeData = [
							'test_type' => $testType,
							'facility_id' => $facilityId,
							'updated_datetime' => DateUtility::getCurrentDateTime()
						];
						// The platforms are TB's, so only the TB row keeps them.
						$platformAttributes = $testType === 'tb'
							? FacilitiesService::tbPlatformAttributes($_POST['availablePlatforms'] ?? [])
							: null;
						if ($platformAttributes !== null) {
							$facilityTypeData['attributes'] = $platformAttributes;
						}
						$tid = $db->insert($testingLabsTable, $facilityTypeData);
					}
				}
			}

			if (!empty($_POST['testData'])) {
				$counter = count($_POST['testData']);
				for ($tf = 0; $tf < $counter; $tf++) {
					$dataTest = [
						'test_type' => $_POST['testData'][$tf],
						'facility_id' => $facilityId,
						'monthly_target' => $_POST['monTar'][$tf],
						'suppressed_monthly_target' => $_POST['supMonTar'][$tf],
						"updated_datetime" => DateUtility::getCurrentDateTime()
					];

					$updateColumns = array_keys($dataTest);

					$db->upsert($testingLabsTable, $dataTest, $updateColumns);
				}
			}
		}

		// basename() pins the delete inside this facility's logo folder; a
		// crafted ../ path must not reach any other file.
		$removedLabLogoImage = basename((string) ($_POST['removedLabLogoImage'] ?? ''));
		if ($removedLabLogoImage !== "" && file_exists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "facility-logo" . DIRECTORY_SEPARATOR . $facilityId . DIRECTORY_SEPARATOR . $removedLabLogoImage)) {
			$filesToDelete = [
				UPLOAD_PATH . DIRECTORY_SEPARATOR . "facility-logo" . DIRECTORY_SEPARATOR . $facilityId . DIRECTORY_SEPARATOR . "actual-" . $removedLabLogoImage,
				UPLOAD_PATH . DIRECTORY_SEPARATOR . "facility-logo" . DIRECTORY_SEPARATOR . $facilityId . DIRECTORY_SEPARATOR . $removedLabLogoImage
			];
			MiscUtility::deleteFile($filesToDelete);
			$data['facility_logo'] = null;
			// $db->where('facility_id', $facilityId);
			// $db->update('facility_details',  $data);
		}


		if ($sanitizedReportTemplate instanceof UploadedFile && $sanitizedReportTemplate->getError() === UPLOAD_ERR_OK) {
			$directoryPath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "labs" . DIRECTORY_SEPARATOR . $facilityId . DIRECTORY_SEPARATOR . "report-template";
			MiscUtility::makeDirectory($directoryPath, 0777, true);
			$string = MiscUtility::generateRandomString(12) . ".";
			$extension = MiscUtility::getFileExtension($sanitizedReportTemplate->getClientFilename());
			$fileName = "report-template-" . $string . $extension;
			$filePath = $directoryPath . DIRECTORY_SEPARATOR . $fileName;

			// Move the uploaded file to the desired location
			$sanitizedReportTemplate->moveTo($filePath);

			$facilityAttributes['report_template'] = $fileName;
		}

		if (!empty($facilityAttributes)) {
			$data['facility_attributes'] = json_encode($facilityAttributes, true);
		}


		if ($sanitizedLabLogo instanceof UploadedFile && $sanitizedLabLogo->getError() === UPLOAD_ERR_OK) {
			MiscUtility::makeDirectory(UPLOAD_PATH . DIRECTORY_SEPARATOR . "facility-logo" . DIRECTORY_SEPARATOR . $facilityId, 0777, true);
			$extension = MiscUtility::getFileExtension($sanitizedLabLogo->getClientFilename());
			$string = MiscUtility::generateRandomString(12) . ".";
			$actualImageName = "actual-logo-" . $string . $extension;
			$imageName = "logo-" . $string . $extension;
			$actualImagePath = realpath(UPLOAD_PATH . DIRECTORY_SEPARATOR . "facility-logo") . DIRECTORY_SEPARATOR . $facilityId . DIRECTORY_SEPARATOR . $actualImageName;

			// Move the uploaded file to the desired location
			$sanitizedLabLogo->moveTo($actualImagePath);

			// Resize the image
			$resizeObj = new ImageResizeUtility($actualImagePath);
			$resizeObj->resizeToWidth(100);
			$resizeObj->save(UPLOAD_PATH . DIRECTORY_SEPARATOR . "facility-logo" . DIRECTORY_SEPARATOR . $facilityId . DIRECTORY_SEPARATOR . $imageName);


			$data['facility_logo'] = $imageName;
		}

		$db->where('facility_id', $facilityId);
		$id = $db->update('facility_details', $data);

		if ($data['facility_type'] == 2) {
			$facilityInfo = $facilityService->getFacilityById($facilityId);
			if ($facilityInfo['sts_token'] == "" || $facilityInfo['sts_token'] == NULL) {
				$stsTokensService->createToken($facilityId);
			}
		}

		// Uploading signatories
		if (!empty($sanitizedSignature) && !empty($_POST['signName'])) {
			foreach ($_POST['signName'] as $key => $name) {
				if (isset($name) && $name != "" && isset($sanitizedSignature[$key]) && $sanitizedSignature[$key] instanceof UploadedFile && $sanitizedSignature[$key]->getError() === UPLOAD_ERR_OK) {
					$signData = [
						'name_of_signatory' => $name,
						'designation' => $_POST['designation'][$key],
						'test_types' => implode(",", (array) $_POST['testSignType'][($key + 1)]),
						'lab_id' => $facilityId,
						'display_order' => $_POST['sortOrder'][$key],
						'signatory_status' => $_POST['signStatus'][$key],
						"added_by" => $_SESSION['userId'],
						"added_on" => DateUtility::getCurrentDateTime()
					];

					$pathname = MiscUtility::buildSafePath(UPLOAD_PATH, ['labs', $facilityId, 'signatures']) . DIRECTORY_SEPARATOR;
					$extension = MiscUtility::getFileExtension($sanitizedSignature[$key]->getClientFilename());
					$imageName = MiscUtility::generateRandomString(12) . ".";
					$imageName .= $extension;

					// Move the uploaded file to the desired location
					$sanitizedSignature[$key]->moveTo($pathname . $imageName);

					// Resize the image
					$resizeObj = new ImageResizeUtility($pathname . $imageName);
					$resizeObj->resizeToWidth(100);
					$resizeObj->save($pathname . $imageName);
					$signData['signature'] = $imageName;

					$db->insert('lab_report_signatories', $signData);
				}
			}
		}

		$_SESSION['alertMsg'] = _translate("Facility details updated successfully");
		$general->activityLog(
			'update-facility',
			'Updated facility ' . $_POST['facilityName'],
			'facility',
			null,
			$facilityService->activityDetails((int) $facilityId, $activityBefore)
		);
	}
	header("Location:facilities.php");
} catch (Exception $e) {

	LoggerUtility::log("error", $e->getMessage(), [
		'file' => $e->getFile(),
		'line' => $e->getLine(),
		'trace' => $e->getTraceAsString(),
	]);
	// Say which value clashed instead of always blaming the facility code.
	$reason = $e->getMessage();
	if (stripos($reason, 'Duplicate entry') !== false && stripos($reason, 'facility_code') !== false) {
		$_SESSION['alertMsg'] = _translate("Could not save the facility. This facility code is already used by another facility.");
	} elseif (stripos($reason, 'Duplicate entry') !== false && stripos($reason, 'other_id') !== false) {
		$_SESSION['alertMsg'] = _translate("Could not save the facility. This External Facility Code is already used by another facility.");
	} else {
		$_SESSION['alertMsg'] = _translate("Could not save the facility. Please try again.");
	}
	header("Location:facilities.php");
}
