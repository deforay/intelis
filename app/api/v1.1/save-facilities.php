<?php


use Slim\Psr7\Request;
use JsonMachine\Items;
use App\Services\VlService;
use App\Services\ApiService;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Utilities\RenamedPages;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use JsonMachine\JsonDecoder\ExtJsonDecoder;
use JsonMachine\Exception\PathNotFoundException;

ini_set('memory_limit', -1);
set_time_limit(0);
ini_set('max_execution_time', 20000);

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var VlService $vlService */
$vlService = ContainerRegistry::get(VlService::class);

/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);

$dataCounter = 0;
// The division names corrected from the request as sent, by record, so the
// tracked request records the names this request actually used.
$correctedDivisionNames = [];

try {

    // The division lookup relies on the gap locks of REPEATABLE READ, MySQL's
    // default, to keep another user from adding an equivalent name while this
    // batch runs. A server set to another level would lose them, so this
    // transaction asks for that level.
    $db->rawQuery('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->beginTransaction();

    /** @var Request $request */
    $request = AppRegistry::get('request');
    $noOfFailedRecords = 0;


    $origJson = $apiService->getJsonFromRequest($request);
    if (JsonUtility::isJSON($origJson) === false) {
        throw new SystemException("Invalid JSON Payload", 400);
    }
    // Attempt to extract appVersion
    try {
        $appVersion = Items::fromString($origJson, [
            'pointer' => '/appVersion',
            'decoder' => new ExtJsonDecoder(true)
        ]);

        $appVersion = _getIteratorKey($appVersion, 'appVersion');
    } catch (PathNotFoundException | Throwable $e) {
        // If the pointer is not found, appVersion remains null
        $appVersion = null;
    }
    try {
        $input = Items::fromString($origJson, [
            'pointer' => '/data',
            'decoder' => new ExtJsonDecoder(true)
        ]);
        if (empty($input)) {
            throw new PathNotFoundException();
        }
    } catch (PathNotFoundException $e) {
        throw new SystemException("Invalid request", 400, $e);
    }


    $transactionId = MiscUtility::generateULID();


    $authToken = ApiService::extractBearerToken($request);
    $user = $usersService->findUserByApiToken($authToken);

    // Creating a facility needs the privilege the web form needs, read from the
    // token user's role alone. A browser session sent with the request does not
    // count: the bearer token decides. As in the web ACL, the privilege can be
    // stored as the full path or as the file name alone. A full path the page
    // had before it was renamed is the same privilege on an install whose
    // privileges still hold it. The web ACL maps only those full paths, so an
    // old file name alone does not count.
    $roleId = (int) ($user['role_id'] ?? 0);
    $rolePrivileges = $roleId > 0 ? $usersService->getAllPrivileges((string) $roleId)[1] : [];
    $canAddFacility = $roleId === 1;
    $addFacilityPrivileges = [
        '/facilities/add-facility.php',
        'add-facility.php',
        ...RenamedPages::previousPaths('/facilities/add-facility.php'),
    ];
    foreach ($addFacilityPrivileges as $privilege) {
        $canAddFacility = $canAddFacility || isset($rolePrivileges[$privilege]);
    }
    // On an STS working as a lab, a lab operator who is not the admin may not
    // add facilities, whatever the role grants: the web app limits them to
    // users and instruments. An API account is not a lab operator. The
    // instance type comes from the system config, not from a session that may
    // predate a change of type. The token lookup fills a role's missing access
    // type from that session, so the role's own value is read here and a
    // missing one takes the default the config gives.
    $instanceType = (string) $general->getSystemConfig('sc_user_type');
    $isSts = in_array($instanceType, ['remoteuser', 'stsmode'], true);
    $roleAccessType = trim((string) ($roleId > 0
        ? ($db->rawQueryOne('SELECT access_type FROM roles WHERE role_id = ?', [$roleId])['access_type'] ?? '')
        : ''));
    if ($roleAccessType === '') {
        $roleAccessType = $isSts ? 'collection-site' : 'testing-lab';
    }
    $isLabOperator = $isSts
        && $roleAccessType === 'testing-lab'
        && $roleId !== 1
        && strtoupper(trim((string) ($user['role_code'] ?? ''))) !== 'API';
    if (!$canAddFacility || $isLabOperator) {
        throw new SystemException(_translate('You do not have permission to perform this action.'), 403);
    }

    $instanceId = $general->getInstanceId();

    /* To save the user attributes from API */
    $userAttributes = [];
    foreach (['deviceId', 'osVersion', 'ipAddress'] as $header) {
        $userAttributes[$header] = $apiService->getHeader($request, $header);
    }
    $userAttributes = JsonUtility::jsonToSetString(json_encode($userAttributes), 'user_attributes');
    $usersService->saveUserAttributes($userAttributes, $user['user_id']);

    // A state (parent 0) or a district (parent: its state) by name, added when
    // missing. Returns the id, the stored name, so the facility's name and id
    // agree when the collation matches a different spelling, and a reason to
    // skip the record, if any. An inactive division stays inactive: an admin
    // turned it off or merged it away, and the API does not undo that. The
    // activity log names the token user who added it.
    $findOrAddDivision = static function (string $name, int $parentId) use ($db, $general, $user): array {
        // The request sanitizer stores & < > HTML-encoded, as the web forms
        // do, but rows saved before it hold the plain text. Either spelling
        // matches. A new division is stored as the request gave it.
        $plainName = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $now = DateUtility::getCurrentDateTime();
        $parent = (string) $parentId;
        // A locking read, not a plain one. It reads the rows as they are now,
        // waiting for a change another user has not committed yet, and holds
        // what it read until this request commits: no edit or merge can land
        // between this lookup and the facility's save. Under the REPEATABLE
        // READ level the batch sets, it also locks the gaps it scanned, so no
        // one adds an equivalent name meanwhile. The normalized match cannot
        // use an index, so the scan locks the whole table: a batch can wait
        // for an admin's edit to another division. That is accepted. The
        // table is small, facility imports are rare, and a wait that times
        // out answers that the request can be sent again.
        // Runs of spaces are collapsed on both sides, so a stored name with a
        // double space still matches. When two stored names match, the active
        // one wins: a merge leaves the old row inactive. The status is
        // compared in SQL, under the table's collation, as the lists do. A
        // province saved before the parent defaulted to 0 can have an empty
        // parent, and the metadata sync still treats it as top level.
        $row = $db->rawQueryOne(
            "SELECT geo_id, geo_name, (geo_status = 'active') AS is_active FROM geographical_divisions
              WHERE TRIM(REGEXP_REPLACE(geo_name, '[[:space:]]+', ' ')) IN (?, ?)
                AND (geo_parent = ? OR (? = '0' AND geo_parent = ''))
              ORDER BY geo_status = 'active' DESC, geo_id LIMIT 1
              FOR UPDATE",
            [$name, $plainName, $parent, $parent]
        );
        $added = false;
        if (!empty($row['geo_id'])) {
            $geoId = (int) $row['geo_id'];
            // As stored, untrimmed: other pages compare the facility's
            // division name with the division's own, character for character.
            $storedName = (string) $row['geo_name'];
            $active = (int) $row['is_active'] === 1;
        } else {
            // A name longer than the facility's columns would be cut short,
            // and two names that differ only past the cut would become one
            // division. Nothing is added for it.
            if (mb_strlen($name) > 255) {
                return ['id' => 0, 'name' => $name, 'skip' => _translate('Province or district name is too long')];
            }
            $db->insert('geographical_divisions', [
                'geo_name' => $name,
                'geo_parent' => $parent,
                'geo_status' => 'active',
                'created_by' => isset($user['user_id']) ? (string) $user['user_id'] : null,
                'created_on' => $now,
                'updated_datetime' => $now,
                'data_sync' => 0,
            ]);
            $added = true;
            // Read the id before activityLog() inserts its own row and replaces it.
            $geoId = (int) $db->getInsertId();
            $storedName = $name;
            $active = true;
        }
        if ($added) {
            $general->activityLog(
                $parentId === 0 ? 'add-province' : 'add-district',
                sprintf(
                    $parentId === 0
                        ? _translate('%s added a new province %s')
                        : _translate('%s added a new district %s'),
                    (string) ($user['user_name'] ?? ''),
                    $storedName
                ),
                'geographical-divisions',
                isset($user['user_id']) ? (string) $user['user_id'] : null
            );
        }
        // The stored spelling of a matched division can be longer than the
        // name sent, and it too must fit the facility's columns.
        $skip = null;
        if (mb_strlen($storedName) > 255) {
            $skip = _translate('Province or district name is too long');
        } elseif (!$active) {
            $skip = _translate('Inactive province or district');
        }
        return ['id' => $geoId, 'name' => $storedName, 'skip' => $skip];
    };

    // The request as sent, for the division names the input cleaner would
    // damage. Every value read from it is cleaned before use.
    $uncleaned = json_decode($apiService->getUncleanedJsonFromRequest($request), true);
    $uncleanedRecords = is_array($uncleaned['data'] ?? null) ? $uncleaned['data'] : [];

    $responseData = [];
    $dataCounter = 0;
    // A facility type must be one the instance knows, or the facility appears
    // in no facility list.
    $facilityTypes = array_map('intval', array_column($db->rawQuery('SELECT facility_type_id FROM facility_type'), 'facility_type_id'));
    foreach ($input as $rootKey => $data) {
        $dataCounter++;

        $data = MiscUtility::arrayEmptyStringsToNull((array) $data);

        // Each required field is checked by its own key, so a field left out of
        // the record fails the same way as one sent empty.
        $skipReason = null;
        foreach (['facilityName', 'facilityCode', 'facilityType'] as $field) {
            // A list or a true/false is not a name, code or type, and a list
            // would fail the insert and roll back the whole batch.
            $value = $data[$field] ?? null;
            if ((!is_string($value) && !is_int($value)) || trim((string) $value) === '') {
                $skipReason = _translate("Missing required fields");
                break;
            }
        }

        if ($skipReason === null) {
            $facilityType = trim((string) $data['facilityType']);
            if (!ctype_digit($facilityType) || !in_array((int) $facilityType, $facilityTypes, true)) {
                $skipReason = _translate("Unknown facility type");
            }
        }

        if ($skipReason !== null) {
            $noOfFailedRecords++;
            $responseData[$rootKey] = [
                'transactionId' => $transactionId,
                'status' => 'failed',
                'action' => 'skipped',
                'message' => $skipReason
            ];
            continue;
        }

        // A number sent as the name or code is stored and answered as text.
        $data['facilityName'] = (string) $data['facilityName'];
        $data['facilityCode'] = (string) $data['facilityCode'];

        // The state is found or added at the top level and the district under
        // that state. Looked up here, inside this request's transaction, rather
        // than through the cached helpers: a rolled-back batch must not leave a
        // cached id for a division that was never saved. facilityState is the
        // documented field; state is still read for a caller that sends the old
        // name.
        // The input cleaner deletes a no-break space, as it does in every
        // field so a pasted thousands separator keeps a number numeric. In a
        // division name that joins the words around it, and "Green Valley"
        // would no longer match. These fields are read again from the request
        // as sent, their no-break spaces made ordinary spaces, and cleaned
        // like any other input.
        $sent = is_array($uncleanedRecords[$rootKey] ?? null) ? $uncleanedRecords[$rootKey] : [];
        foreach (['facilityState', 'state', 'facilityDistrict'] as $geoField) {
            if (is_string($sent[$geoField] ?? null)) {
                $spaced = preg_replace('/[\x{00A0}\x{202F}]/u', ' ', $sent[$geoField]) ?? $sent[$geoField];
                $corrected = _sanitizeInput($spaced);
                if ($corrected !== ($data[$geoField] ?? null)) {
                    $correctedDivisionNames[$rootKey][$geoField] = $corrected;
                }
                $data[$geoField] = $corrected;
            }
        }
        // Runs of whitespace, a no-break space among them, become one space
        // before the empty check, so a name of spaces alone adds nothing.
        $geoText = static fn(mixed $value): string => is_string($value) || is_int($value)
            ? trim(preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value)
            : '';
        $stateName = $geoText($data['facilityState'] ?? null);
        if ($stateName === '') {
            $stateName = $geoText($data['state'] ?? null);
        }
        $districtName = $geoText($data['facilityDistrict'] ?? null);
        $data['facilityState'] = $stateName !== '' ? $stateName : null;
        $data['facilityDistrict'] = $districtName !== '' ? $districtName : null;
        $data['facilityStateId'] = null;
        $data['facilityDistrictId'] = null;
        // A record is skipped when it names an inactive state or district,
        // whose facility no list would show, or a name too long for the
        // facility's columns. Its division work is undone with it, back to a
        // savepoint, so the rest of the batch is kept. An error here rolls
        // the whole batch back, as anywhere else.
        $db->createSavepoint('facility_record');
        $skipReason = null;
        if ($stateName !== '') {
            $state = $findOrAddDivision($stateName, 0);
            $skipReason = $state['skip'];
            if ($skipReason === null) {
                $data['facilityStateId'] = $state['id'];
                $data['facilityState'] = $state['name'];
                if ($districtName !== '') {
                    $district = $findOrAddDivision($districtName, $state['id']);
                    $skipReason = $district['skip'];
                    $data['facilityDistrictId'] = $district['id'];
                    $data['facilityDistrict'] = $district['name'];
                }
            }
        } elseif (mb_strlen($districtName) > 255) {
            // Without a state the district is kept as text only.
            $skipReason = _translate('Province or district name is too long');
        }
        if ($skipReason !== null) {
            $db->rollbackToSavepoint('facility_record');
            $noOfFailedRecords++;
            $responseData[$rootKey] = [
                'transactionId' => $transactionId,
                'status' => 'failed',
                'action' => 'skipped',
                'message' => $skipReason,
            ];
            continue;
        }
        $db->releaseSavepoint('facility_record');

        // Each facility starts with no report email, not the previous record's.
        $email = '';
        if (isset($data['reportEmail']) && trim((string) $data['reportEmail']) !== '') {
            $expEmail = explode(",", (string) $data['reportEmail']);
            $counter = count($expEmail);
            for ($i = 0; $i < $counter; $i++) {
                $reportEmail = filter_var($expEmail[$i], FILTER_VALIDATE_EMAIL);
                if ($reportEmail != '') {
                    if ($email != '') {
                        $email .= "," . $reportEmail;
                    } else {
                        $email .= $reportEmail;
                    }
                }
            }
        }

        if (!empty($data['testingPoints'])) {
            $data['testingPoints'] = explode(",", (string) $data['testingPoints']);
            $data['testingPoints'] = array_map('trim', $data['testingPoints']);
            $data['testingPoints'] = JsonUtility::encodeUtf8Json($data['testingPoints']);
        } else {
            $data['testingPoints'] = null;
        }


        $data['api'] = "yes";


        $facilityFulldata = [
            'vlsm_instance_id' => $instanceId,
            'facility_name' => $data['facilityName'],
            'facility_code' => $data['facilityCode'],
            'facility_type' => $data['facilityType'],
            'facility_emails' => $data['facilityEmails'] ?? null,
            'report_email' => $email,
            'contact_person' => $data['contactPerson'] ?? null,
            'facility_mobile_numbers' => $data['facilityMobileNumbers'] ?? null,
            'address' => $data['address'] ?? null,
            'country' => $data['country'] ?? null,
            'facility_state_id' => $data['facilityStateId'] ?? null,
            'facility_district_id' => $data['facilityDistrictId'] ?? null,
            'facility_state' => $data['facilityState'] ?? null,
            'facility_district' => $data['facilityDistrict'] ?? null,
            'facility_hub_name' => $data['facilityHubName'] ?? null,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            //  'facility_attributes'  => $data['facilityAttributes'],
            'testing_points' => $data['testingPoints'] ?? null,
            'facility_logo' => $data['facilityLogo'] ?? null,
            'header_text' => $data['headerText'] ?? null,
            'status' => $data['status'] ?? null,
            'test_type' => $data['testType'] ?? null,
            'report_format' => $data['reportFormat'] ?? null
        ];


        $id = $db->insert('facility_details', $facilityFulldata);

        if ($id) {
            $responseData[$rootKey] = [
                'transactionId' => $transactionId,
                'status' => 'success'
            ];

            $payload = [
                'facilityName' => $data['facilityName'],
                'facilityCode' => $data['facilityCode'],
                'status' => 'success',
                'timestamp' => time(),
                'transactionId' => $transactionId,
            ];
        } else {
            $responseData[$rootKey] = [
                'transactionId' => $transactionId,
                'facilityName' => $data['facilityName'],
                'facilityCode' => $data['facilityCode'],
                'status' => 'failed',
                'action' => 'skipped',
                'error' => _translate('Failed to process this request. Please contact the system administrator if the problem persists'),
            ];
            $payload = [
                'status' => 'failed',
                'timestamp' => time(),
                'transactionId' => $transactionId,
                'data' => $responseData ?? []
            ];
        }
    }


    // The response carries every record's outcome, so a skipped record is
    // reported even when others in the batch were saved. With every record
    // skipped, no branch above built a response at all.
    $payload ??= [
        'status' => 'failed',
        'timestamp' => time(),
        'transactionId' => $transactionId,
    ];
    $payload['data'] = $responseData;

    $db->commitTransaction();
    http_response_code(200);
} catch (SystemException $exc) {
    // A request the endpoint refuses, such as one from a user without the
    // privilege, gets its own message rather than the server-error text. The
    // API answers HTTP 200 for every endpoint; the outcome is in status.
    $db->rollbackTransaction();
    $statusCode = (int) $exc->getCode();
    $payload = [
        'status' => 'failed',
        'timestamp' => time(),
        'transactionId' => $transactionId ?? null,
        'error' => $statusCode >= 400 && $statusCode < 500
            ? $exc->getMessage()
            : _translate('Failed to process this request. Please contact the system administrator if the problem persists'),
        'data' => []
    ];
} catch (Throwable $exc) {
    $db->rollbackTransaction();
    // A deadlock with another user's change to the divisions, such as a
    // merge, or a lock wait that timed out, saved nothing. The request can be
    // sent again, and the answer says so, still with HTTP 200.
    $lockConflict = false;
    for ($cause = $exc; $cause !== null && !$lockConflict; $cause = $cause->getPrevious()) {
        $lockConflict = in_array((int) $cause->getCode(), [1205, 1213], true);
    }
    $lockConflict = $lockConflict || in_array((int) $db->getLastErrno(), [1205, 1213], true);
    if ($lockConflict) {
        LoggerUtility::logWarning('save-facilities: lock conflict, nothing saved: ' . $exc->getMessage(), [
            'transactionId' => $transactionId,
        ]);
        $payload = [
            'status' => 'failed',
            'timestamp' => time(),
            'transactionId' => $transactionId,
            'error' => _translate(
                'Another change was being saved at the same time, so nothing was saved. Send the request again.'
            ),
            'data' => []
        ];
    } else {
        http_response_code(500);
        $payload = [
            'status' => 'failed',
            'timestamp' => time(),
            'transactionId' => $transactionId,
            'error' => _translate('Failed to process this request. Please contact the system administrator if the problem persists'),
            'data' => []
        ];
        if (!empty($db->getLastError())) {
            LoggerUtility::logError($exc->getFile() . ':' . $exc->getLine() . ":" . $db->getLastError());
        }
        LoggerUtility::logError($exc->getMessage(), [
            'file' => $exc->getFile(),
            'line' => $exc->getLine(),
            'transactionId' => $transactionId,
            'stacktrace' => $exc->getTraceAsString()
        ]);
    }
}


$payload = JsonUtility::encodeUtf8Json($payload);
// The tracked request is the cleaned one, with the division names this
// request corrected put back, so it matches what was saved. Nothing uncleaned
// is kept.
if ($correctedDivisionNames !== []) {
    $tracked = json_decode((string) $origJson, true);
    if (is_array($tracked['data'] ?? null)) {
        foreach ($correctedDivisionNames as $recordKey => $fields) {
            foreach ($fields as $field => $value) {
                if (is_array($tracked['data'][$recordKey] ?? null)) {
                    $tracked['data'][$recordKey][$field] = $value;
                }
            }
        }
        $origJson = json_encode($tracked);
    }
}
$general->addApiTracking($transactionId, $user['user_id'], $dataCounter, 'save-request', 'facility', $_SERVER['REQUEST_URI'], $origJson, $payload, 'json', null, null, $authToken);

//echo $payload
echo ApiService::generateJsonResponse($payload, $request);
