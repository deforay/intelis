<?php

declare(strict_types=1);

namespace App\HttpHandlers\Internal;

use Slim\Psr7\Response;
use App\Http\ApiV2Response;
use App\Services\DatabaseService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST /internal/sample-types
 *
 * Fills the sample type drop-down of the request and result pages with the
 * sample types a testing lab accepts. Replaces the sample type script that
 * was in app/includes.
 *
 * Body (form fields):
 *   facilityId  the testing lab the page has chosen
 *   testType    vl, eid, covid19, tb or hepatitis
 *   sampleId    optional: the sample type to mark selected
 *
 * 200 text/html: a "-- Select --" option, then one option per active sample
 *     type. The facility form saves each lab's sample types per test type.
 *     A lab with no saved list gets every active sample type. A damaged
 *     saved list, or one with no sample id in it, gets none.
 * 400 testType is not one of the above
 * 403 the user must change their password first
 *
 * Sample types are reference data, and the pages send a testing lab, which
 * is never in a user's facility map. So any facility id is answered.
 */
final readonly class SampleTypesHandler
{
    /** The test types with a sample type table, and that table */
    private const array TABLES = [
        'vl' => 'r_vl_sample_type',
        'eid' => 'r_eid_sample_type',
        'covid19' => 'r_covid19_sample_type',
        'tb' => 'r_tb_sample_type',
        'hepatitis' => 'r_hepatitis_sample_type',
    ];

    public function __construct(private DatabaseService $db)
    {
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
        $testType = self::field($body, 'testType');
        $table = self::TABLES[$testType] ?? null;
        if ($table === null) {
            return ApiV2Response::error('invalid_request', _translate('Unknown test type.'), 400);
        }

        $this->db->reset();
        $this->db->whereEq('facility_id', self::field($body, 'facilityId'));
        $facility = $this->db->getOne('facility_details', ['facility_attributes']);
        $attributes = json_decode((string) ($facility['facility_attributes'] ?? ''), true);
        // The facility form saves each test type's list as a comma-separated
        // string. A missing list means every sample type. Anything else saved
        // there is damaged. Only whole numbers are sample ids. A damaged list,
        // or one with no sample id in it, never widens to every sample type.
        $lists = is_array($attributes) && array_key_exists('sampleType', $attributes) ? $attributes['sampleType'] : [];
        // The lists are keyed by test type. An empty one saves as [], so only a
        // non-empty positional array is damaged.
        $isMap = is_array($lists) && ($lists === [] || !array_is_list($lists));
        $saved = $isMap ? (array_key_exists($testType, $lists) ? $lists[$testType] : '') : null;
        $savedList = is_string($saved) ? trim($saved) : null;
        $sampleIds = [];
        foreach (explode(',', $savedList ?? '') as $sampleId) {
            $sampleId = trim($sampleId);
            if (ctype_digit($sampleId)) {
                $sampleIds[] = (int) $sampleId;
            }
        }

        $sampleTypes = [];
        if ($savedList === '' || $sampleIds !== []) {
            if ($sampleIds !== []) {
                $this->db->whereIn('sample_id', $sampleIds);
            }
            $this->db->whereEq('status', 'active');
            $sampleTypes = $this->db->get($table, null, ['sample_id', 'sample_name']);
        }

        $selected = self::field($body, 'sampleId');
        $html = '<option value="">' . _translate('-- Select --') . '</option>';
        foreach ($sampleTypes as $sampleType) {
            $id = (string) $sampleType['sample_id'];
            $html .= '<option value="' . _escapeRequestValue($id) . '"'
                . ($selected !== '' && $selected === $id ? ' selected="selected"' : '') . '>'
                . _escapeRequestValue((string) $sampleType['sample_name']) . '</option>';
        }

        $response = new Response(200);
        $response->getBody()->write($html);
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
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
