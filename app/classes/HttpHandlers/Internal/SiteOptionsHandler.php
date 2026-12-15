<?php

declare(strict_types=1);

namespace App\HttpHandlers\Internal;

use Slim\Psr7\Response;
use App\Http\ApiV2Response;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Services\GeoLocationsService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST /internal/site-options
 *
 * Fills the site information drop-downs of the request, result, patient,
 * facility and user pages. Replaces the site information drop-down script
 * that was in app/includes.
 *
 * Body (form fields), each optional:
 *   cName           a facility id: its province, district and contact person
 *   pName           a province id, or "name##id"
 *   dName           a district id or name
 *   fType           1 health facilities (default), 2 testing labs, 3 health facilities
 *   testType        the test type the facilities serve (default vl)
 *   requestType     "patient": districts of pName with dName selected
 *   comingFromUser  set: the facility list has no "-- Select --" option
 *
 * 200 text/html: up to three parts joined by "###", as the pages expect:
 *   cName                 province options ### district options ### contact person
 *   pName with dName      ### district options ###
 *   pName                 facility options ### district options ###
 *   otherwise             facility options ### testing lab options ###
 * 400 fType is not 1, 2 or 3
 * 403 the user must change their password first
 *
 * Facilities are only those the user's facility map holds, when the user has one.
 */
final readonly class SiteOptionsHandler
{
    private const array FACILITY_TYPES = ['1', '2', '3'];

    public function __construct(
        private DatabaseService $db,
        private CommonService $general,
        private FacilitiesService $facilities,
        private GeoLocationsService $geoLocations
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        // A user who must change their password may use edit-profile.php only
        if ((int) ($_SESSION['forcePasswordReset'] ?? 0) === 1) {
            return ApiV2Response::error(
                'forbidden',
                _translate('You do not have permission to perform this action.'),
                403
            );
        }

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $facilityId = self::field($body, 'cName');
        $province = self::field($body, 'pName');
        $district = self::field($body, 'dName');
        // Only a missing or empty fType means the default. An array is refused below.
        $facilityType = isset($body['fType']) && !is_scalar($body['fType']) ? 'array' : self::field($body, 'fType');
        $facilityType = $facilityType === '' ? '1' : $facilityType;
        $testType = self::field($body, 'testType') ?: 'vl';
        $comingFromUser = self::field($body, 'comingFromUser') ?: null;

        if (!in_array($facilityType, self::FACILITY_TYPES, true)) {
            return ApiV2Response::error('invalid_request', _translate('Unknown facility type.'), 400);
        }

        $option = '<option value=""> ' . _translate("-- Select --") . ' </option>';
        // A province arrives as "name##id" from some pages
        $provinceName = explode('##', $province)[0];

        if ($facilityId !== '') {
            // First: the lab scope reads the instance type through the same query builder
            $contactJoin = $this->facilities->contactPersonJoin();
            $this->db->reset();
            $this->db->whereEq('f.facility_id', $facilityId);
            // Only a facility the user is mapped to, as in the facility drop-down
            if (!empty($_SESSION['facilityMap'])) {
                $this->db->whereIn('f.facility_id', array_map('intval', explode(',', (string) $_SESSION['facilityMap'])));
            }
            $this->db->leftJoin('user_details u', $contactJoin);
            $facility = $this->db->getOne('facility_details f', 'f.facility_state_id, f.facility_district_id, u.user_name as contact_person') ?: [];

            $text = $this->geoLocations->getProvinceDropdown(selectedProvince: $facility['facility_state_id'] ?? null, option: $option)
                . '###' . $this->geoLocations->getDistrictDropdown(
                    selectedProvince: $facility['facility_state_id'] ?? null,
                    selectedDistrict: $facility['facility_district_id'] ?? null,
                    option: $option
                )
                // Plain text: every page puts it in an input with .val()
                . '###' . ($facility['contact_person'] ?? '');
        } elseif (
            $province !== '' && $district !== ''
            && (self::field($body, 'requestType') === 'patient' || (is_numeric($province) && is_numeric($district)))
        ) {
            $text = '###' . $this->geoLocations->getDistrictDropdown(selectedProvince: $provinceName, selectedDistrict: $district, option: $option) . '###';
        } elseif ($province !== '') {
            $text = $this->facilities->getFacilitiesDropdown(
                testType: $testType,
                facilityType: (int) $facilityType,
                provinceName: $provinceName,
                districtRequested: null,
                option: $option,
                comingFromUser: $comingFromUser
            )
                . '###' . $this->geoLocations->getDistrictDropdown(selectedProvince: $provinceName, selectedDistrict: null, option: $option) . '###';
        } else {
            $text = $this->facilities->getFacilitiesDropdown(
                $testType,
                (int) $facilityType,
                null,
                $district === '' ? null : $district,
                $option,
                $comingFromUser
            )
                . '###' . $this->general->generateSelectOptions($this->facilities->getTestingLabs($testType), null, _translate('-- Select --')) . '###';
        }

        $response = new Response(200);
        $response->getBody()->write($text);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * A body field as a trimmed string, empty when missing or not a scalar.
     *
     * @param array<array-key, mixed> $body
     */
    private static function field(array $body, string $name): string
    {
        $value = $body[$name] ?? '';
        return is_scalar($value) ? trim((string) _sanitizeInput((string) $value)) : '';
    }
}
