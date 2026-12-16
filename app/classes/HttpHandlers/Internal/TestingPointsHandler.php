<?php

declare(strict_types=1);

namespace App\HttpHandlers\Internal;

use Slim\Psr7\Response;
use App\Http\ApiV2Response;
use App\Services\DatabaseService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST /internal/testing-points
 *
 * Fills the testing point drop-down of the request, result and QC pages with
 * the testing points of one testing lab. Replaces the two testing point
 * scripts that were in app/includes.
 *
 * Body (form fields):
 *   labId                 the testing lab the page has chosen, a whole number
 *   selectedTestingPoint  optional: the record's saved testing point, sent
 *                         while the record's own lab is chosen
 *
 * 200 text/html: nothing when the lab has no testing points and none was
 *     sent, so the page hides the field. Otherwise a "-- Select --" option,
 *     then one option per testing point the facility form saved for the lab.
 *     A sent point the lab no longer lists is kept as a last option, so a
 *     save does not erase it.
 * 403 the user must change their password first
 *
 * Testing points are a lab's own settings, not test, patient or user data,
 * and the pages send the testing lab they show. So any lab is answered.
 */
final readonly class TestingPointsHandler
{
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
        $labId = self::field($body, 'labId');

        $points = [];
        // A lab id is a whole number. MySQL would read "1abc" as lab 1.
        if (ctype_digit($labId)) {
            // Read for this request: a lab's testing points changed on the
            // facility page show on the next form that asks.
            $this->db->reset();
            $this->db->whereEq('facility_id', (int) $labId);
            // Decoded without the array flag, so a JSON object stays an object
            $saved = json_decode((string) $this->db->getValue('facility_details', 'testing_points'));
            // The facility form saves a list of names. Anything else saved
            // there, such as an object or a nested list, is skipped, never printed.
            foreach (is_array($saved) ? $saved : [] as $point) {
                $point = is_string($point) || is_int($point) ? trim((string) $point) : '';
                if ($point !== '') {
                    $points[$point] = true;
                }
            }
        }

        // The facility form stores "A & B" as "A &amp; B". Every page sends
        // the saved point as plain text, "A & B", which is matched first.
        // Decoding what was sent would lose a point typed as "Ward &lt;".
        $selected = ctype_digit($labId) ? self::field($body, 'selectedTestingPoint') : '';
        $names = array_map('strval', array_keys($points));
        // "A & B" and "A &amp; B" are one point once read as plain text
        $plain = array_values(array_unique(array_map(
            static fn(string $name): string => (string) _plainText($name),
            $names
        )));
        $chosen = array_search($selected, $plain, true);
        if ($chosen === false && $selected !== '') {
            // A QC record saved through the old script holds the name as the
            // facility form stored it, "A &amp; B". It is that point, not
            // another one to keep. Saved again, it is stored as plain text.
            $stored = array_search($selected, $names, true);
            $chosen = $stored === false
                ? false
                : array_search((string) _plainText($names[$stored]), $plain, true);
        }
        if ($chosen === false && $selected !== '') {
            // The saved point, though the lab no longer lists it or its list
            // cannot be read. Without it, saving the record would erase it.
            $plain[] = $selected;
            $chosen = array_key_last($plain);
        }

        $html = '';
        if ($plain !== []) {
            $html = '<option value="">' . _htmlTranslate('-- Select --') . '</option>';
            foreach ($plain as $i => $point) {
                // A point is never empty, so an empty selection matches none
                $isSelected = $i === $chosen;
                // Each option is the plain text it was matched by, escaped in
                // full, so the browser posts back that same text. "Ward &#65;"
                // is posted as typed, not as "Ward A".
                $text = htmlspecialchars($point, ENT_QUOTES, 'UTF-8');
                $html .= '<option value="' . $text . '"'
                    . ($isSelected ? ' selected="selected"' : '') . '>'
                    . $text . '</option>';
            }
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
