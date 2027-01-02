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
        $where .= " OR TRIM(SUBSTRING_INDEX(patient_province, '##', 1)) IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')';
        array_push($values, ...$ids);
    }
    return ["($where)", $values];
};

/**
 * The requests whose field contains the text.
 *
 * @return array{string, list<string>}
 */
$contains = static fn(string $field, string $text): array
    => ["$field LIKE ?", ['%' . DatabaseService::likeLiteral($text) . '%']];

/**
 * The different places that requests hold in the field. A lab user gets those of the
 * user's own lab, and of requests that are not at a lab yet.
 *
 * @param list<string> $values
 * @return list<string>
 */
$places = static function (string $field, string $where = '1=1', array $values = []) use ($db, $general): array {
    $labScope = $general->labScopeWhere('');
    $where .= $labScope === '' ? '' : " AND $labScope";
    $rows = $db->rawQuery("SELECT DISTINCT $field FROM form_covid19 WHERE $where AND $field IS NOT NULL", $values);
    return array_column($rows ?: [], $field);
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

    if ($text != "") {
        $names = $places($field, ...$contains($field, (string) $text));
    } elseif ($_GET['zName'] != "") {
        $names = $places($field, ...$contains('patient_zone', (string) $_GET['zName']));
    } elseif ($_GET['pName'] != "") {
        $names = $places($field, ...$inProvince((string) $_GET['pName']));
    } else {
        $names = $places($field);
    }
    $echoResult = [];
    if ($names !== []) {
        // An older request holds its province's id, so two rows can name the same province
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
    $names = $places('patient_zone', ...$inProvince((string) $_POST['pName']));
    $option = $names === [] ? [] : array_combine($names, $names) + ['other' => 'Other'];
    echo $general->generateSelectOptions($option, null, '-- Sélectionner --');
} elseif (isset($_POST['zName']) && $_POST['zName'] != "") {
    $names = $places('patient_district', ...$contains('patient_zone', (string) $_POST['zName']));
    $option = $names === [] ? [] : array_combine($names, $names) + ['other' => 'Other'];
    echo $general->generateSelectOptions($option, null, '-- Sélectionner --');
}
