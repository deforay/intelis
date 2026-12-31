<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\GeoLocationsService;

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());
$_GET = _sanitizeInput($request->getQueryParams());

/** @var GeoLocationsService $geoDb */
$geoDb = ContainerRegistry::get(GeoLocationsService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/**
 * The condition, and its bound values, for the requests of a province. An older request
 * holds the province's id, or "id##code", instead of its name.
 *
 * @return array{string, list<string>}
 */
$inProvince = static function (string $name) use ($geoDb): array {
    $where = 'patient_province LIKE ?';
    $values = ['%' . DatabaseService::likeLiteral($name) . '%'];
    $ids = $geoDb->provinceIds($name);
    if ($ids !== []) {
        $where .= " OR SUBSTRING_INDEX(patient_province, '##', 1) IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')';
        array_push($values, ...$ids);
    }
    return ["($where)", $values];
};

$text = '';
if (isset($_GET['type']) && $_GET['type'] == 'district') {
    $field = "patient_district";
} elseif (isset($_GET['type']) && $_GET['type'] == 'province') {
    $field = "patient_province";
} elseif (isset($_GET['type']) && $_GET['type'] == 'zone') {
    $field = "patient_zone";
}

if (!isset($_POST['pName']) && !isset($_POST['zName'])) {
    $text = $_GET['q'];
    $values = [];

    if ($text != "") {
        $cQuery = "SELECT DISTINCT $field FROM form_covid19 WHERE $field like '%" . $db->escapeLike($text) . "%' AND $field is not null";
    } elseif ($_GET['zName'] != "") {
        $cQuery = "SELECT DISTINCT $field FROM form_covid19 WHERE patient_zone like '%" . $db->escapeLike($_GET['zName']) . "%' AND $field is not null";
    } elseif ($_GET['pName'] != "") {
        [$where, $values] = $inProvince((string) $_GET['pName']);
        $cQuery = "SELECT DISTINCT $field FROM form_covid19 WHERE $where AND $field is not null";
    } else {
        $cQuery = "SELECT DISTINCT $field FROM form_covid19 WHERE $field is not null";
    }
    $cResult = $db->rawQuery($cQuery, $values);
    $echoResult = [];
    if (!empty($cResult)) {
        // An older request holds its province's id, so two rows can name the same province
        $names = array_column($cResult, $field);
        if ($field === 'patient_province') {
            $names = array_unique(array_map($geoDb->provinceName(...), $names));
        }
        foreach ($names as $name) {
            $echoResult[] = ["id" => $name, "text" => $name];
        }
    } else {
        $echoResult[] = ["id" => $text, 'text' => $text];
    }

    $result = ["result" => $echoResult];
    echo json_encode($result);
} elseif (isset($_POST['pName']) && $_POST['pName'] != "") {
    [$where, $values] = $inProvince((string) $_POST['pName']);
    $cResult = $db->rawQuery("SELECT DISTINCT patient_zone FROM form_covid19 WHERE $where AND patient_zone is not null", $values);
    $option = [];
    if (!empty($cResult)) {
        foreach ($cResult as $row) {
            $option[$row['patient_zone']] = $row['patient_zone'];
        }
        $option["other"] = "Other";
    }
    echo $general->generateSelectOptions($option, null, '-- Sélectionner --');
} elseif (isset($_POST['zName']) && $_POST['zName'] != "") {
    $cQuery = "SELECT DISTINCT patient_district FROM form_covid19 WHERE patient_zone like '%" . $db->escapeLike($_POST['zName']) . "%' AND patient_district is not null";
    $cResult = $db->rawQuery($cQuery);
    $option = [];
    if (!empty($cResult)) {
        foreach ($cResult as $row) {
            $option[$row['patient_district']] = $row['patient_district'];
        }
        $option["other"] = "Other";
    }
    echo $general->generateSelectOptions($option, null, '-- Sélectionner --');
}
