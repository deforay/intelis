<?php

namespace App\Services;

use Override;
use Throwable;
use App\Utilities\DateUtility;
use App\Utilities\FileCacheUtility;
use App\Registries\ContainerRegistry;
use App\Utilities\MemoUtility;
use App\Utilities\MiscUtility;
use App\Utilities\SampleStatusUtility;

use App\Utilities\LoggerUtility;
use App\Exceptions\SystemException;
use App\Abstracts\AbstractTestService;

use const COUNTRY\PNG;
use const COUNTRY\SOUTH_SUDAN;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\CANCELLED;
use const SAMPLE_STATUS\EXPIRED;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\NO_RESULT;
use const SAMPLE_STATUS\TEST_FAILED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

final class VlService extends AbstractTestService
{
    // Upper bound on a value the Log field can plausibly hold. A log of 10 is ten
    // billion copies per millilitre, well past anything an assay reports, so a figure
    // above this is a copies value typed into the wrong box rather than a log.
    public const int MAX_PLAUSIBLE_VL_LOG = 10;

    // keep in lowercase to make them easier to compare
    protected array $suppressedArray = [
        'hiv-1 not detected',
        'hiv-1 target not detected',
        'hiv-1 < titer min',
        'target not detected',
        'tnd',
        'not detected',
        'below detection limit',
        'below detection level',
        'bdl',
        'suppressed',
        '< 20',
        '<20',
        '< 40',
        '<40',
        //'< 839',
        //'<839',
        '-1.00',
        '< titer min',
        'negative',
        'negat'
    ];

    protected array $failureCases = [
        'fail',
        'failed',
        'failure',
        'error',
        'err',
        'invalid'
    ];

    public array $copiesPatterns = [
        'c/ml',
        'cp/ml',
        'copies/ml',
        'copies / ml',
        'copies /ml',
        'copies/ ml',
        '{copies}/ml',
        'cop/ml',
        'copies',
        'c0pies/ml',
        'cpml'
    ];

    protected int $suppressionLimit = 1000;
    public string $testType = 'vl';

    public function getSuppressionLimit(): int
    {

        $suppressionLimit = $this->commonService->getGlobalConfig('viral_load_threshold_limit');
        if ($suppressionLimit !== '' && $suppressionLimit !== '0' && $suppressionLimit !== [] && is_numeric($suppressionLimit)) {
            return (int) $suppressionLimit;
        }
        return $this->suppressionLimit;
    }

    /**
     * Safely converts a string with commas to float
     */
    private function parseNumericValue(string $value): float
    {
        // Remove thousand separators (commas) and spaces
        $cleaned = str_replace([',', ' '], '', trim($value));

        // Use is_numeric() to validate, then cast to float
        if (is_numeric($cleaned)) {
            return (float) $cleaned;
        }

        return 0.0;
    }

    /**
     * Preprocesses viral load input by removing patterns and units
     * @param string $input The input to preprocess
     * @return string The preprocessed input
     */
    private function preprocessViralLoadInput(string $input): string
    {

        $input = trim($input);

        // Only decode if HTML entities are detected
        if (str_contains($input, '&')) {
            $input = html_entity_decode(htmlspecialchars_decode($input), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        // Remove copy number units like cp/mL, copies/mL, etc.
        $input = str_ireplace($this->copiesPatterns, '', strtolower($input));

        // Explicitly remove (Ct 38.24) or similar values
        $input = preg_replace('/\(Ct\s*[0-9.]+\)/i', '', $input);

        // Replace common text patterns
        $textPatterns = [
            'hiv-1' => 'hiv1',
            'hiv-2' => 'hiv2',
            'hiv-' => 'hiv',
            'not-' => 'not',
            'hcv-' => 'hcv',
            'hcv-rna' => 'hcv'
        ];
        $input = str_ireplace(array_keys($textPatterns), array_values($textPatterns), $input);

        // Remove full phrases like 'HIV1 not detected'
        $phrasePatterns = [
            'hiv1 detected',
            'hiv2 detected',
            'hiv1 notdetected',
            'hiv2 notdetected',
            'hiv1 not detected',
            'hiv2 not detected',
            'hcv detected'
        ];
        $input = str_ireplace($phrasePatterns, '', $input);

        return trim($input);
    }

    #[Override]
    public function getSampleCode($params)
    {
        if (empty($params['sampleCollectionDate'])) {
            throw new SystemException("Sample Collection Date is required to generate Sample ID", 400);
        } else {
            $globalConfig = $this->commonService->getGlobalConfig();
            $params['sampleCodeFormat'] = $globalConfig['sample_code'] ?? 'MMYY';
            $params['prefix'] ??= $globalConfig['sample_code_prefix'] ?? $this->shortCode;
            $params['postfix'] ??= $this->labPostfix($params);

            try {
                return $this->generateSampleCode($this->table, $params);
            } catch (Throwable $e) {
                LoggerUtility::logError('Unable to generate Sample ID : ' . $e->getFile() . ":" . $e->getLine() . " - " . $e->getMessage(), [
                    'exception' => $e,
                    'file' => $e->getFile(), // File where the error occurred
                    'line' => $e->getLine(), // Line number of the error
                    'stacktrace' => $e->getTraceAsString()
                ]);
                return json_encode([]);
            }
        }
    }

    public function getVlSampleTypes($updatedDateTime = null): array
    {
        $query = "SELECT * FROM r_vl_sample_type where status='active'";
        if ($updatedDateTime) {
            $query .= " AND updated_datetime >= " . $this->db->quote($updatedDateTime) . " ";
        }
        $results = $this->db->rawQuery($query);
        $response = [];
        foreach ($results as $row) {
            $response[$row['sample_id']] = $row['sample_name'];
        }
        return $response;
    }

    /**
     * Resolve an incoming ART regimen string to a value the request form can render.
     *
     * form_vl.current_regimen stores an art_code, and the request form preselects an
     * <option> only on an exact match against r_vl_art_regimen. A caller that does not
     * share that vocabulary — an EMR posting over the API with its own catalogue labels —
     * therefore produces a row whose regimen is stored and printed correctly but shows as
     * an empty dropdown, and which the next save of the request form overwrites with the
     * blank select.
     *
     * What the caller sent is what gets stored. The method only guarantees the string is
     * registered in r_vl_art_regimen, so the form has an <option> to select:
     *
     *   1. Return the stored spelling when the code is already known.
     *   2. Otherwise register it (art_source = '<source>-auto') and return it unchanged.
     *
     * r_vl_art_regimen_alias is deliberately NOT consulted here. Mapping an external code
     * onto a canonical regimen is a reporting concern, applied when regimens are grouped
     * for a query, never when one is written. Resolving it on write would mean the same
     * incoming value was stored one way before an administrator created the mapping and
     * another way after, so what a row means would depend on when it was saved — the same
     * hazard that keeps an Edit button off the ART Regimen reference page, where changing
     * an art_code would silently reinterpret every historical row holding that string.
     *
     * For the same reason a mapped code must stay active. The request and result forms
     * populate the dropdown from art_status = 'active', so deactivating a code that
     * history still references puts those samples back to a blank dropdown.
     *
     * No fuzzy matching: r_vl_art_regimen holds drug-identical regimens under different
     * line codes (2b, 4c and 5c are all AZT+3TC+LPV/r), so a normalised comparison returns
     * several candidates with no way to choose. Registering and letting an administrator
     * map it once, for reporting, is the only outcome that cannot be quietly wrong.
     *
     * Fails open throughout. A regimen is reference data hanging off a test request, never
     * a reason to fail one, so any error here returns the caller's string unchanged rather
     * than propagating — the value still reaches current_regimen and still reaches the PDF
     * and the exports, exactly as it did before this method existed.
     */
    public function resolveArtRegimen(?string $regimen, string $source = 'api'): ?string
    {
        $regimen = trim((string) $regimen);
        if ($regimen === '') {
            return null;
        }

        // Longer than the column can hold. Registering it would store a value that never
        // matches on the way back out, so leave it to the caller untouched.
        if (mb_strlen($regimen) > 255) {
            return $regimen;
        }

        // An API payload carries hundreds of samples drawn from a handful of regimens, and
        // this used to cost a query per sample. Cached for the request only: the branch
        // below registers unknown regimens, so a longer-lived cache would have to be
        // invalidated on every reference-data edit to stay honest.
        static $resolved = [];
        if (array_key_exists($regimen, $resolved)) {
            return $resolved[$regimen];
        }

        try {
            // 1. Already a known regimen. Return the stored spelling rather than the
            // caller's, so that a difference the collation ignores (case, accents) does
            // not reach current_regimen and defeat the form's exact comparison.
            //
            // Inactive codes count as known. Deactivating one is how the reference page
            // retires a regimen from the dropdown without disturbing the rows that hold
            // it, so treating it as unknown would register a duplicate on the next
            // request carrying it and undo that. Active rows are preferred where both
            // exist, which is possible for codes registered before this release.
            $row = $this->db->rawQueryOne(
                "SELECT art_code FROM r_vl_art_regimen
                 WHERE art_code = ?
                 ORDER BY (art_status = 'active') DESC, art_id
                 LIMIT 1",
                [$regimen]
            );
            if (!empty($row['art_code'])) {
                return $resolved[$regimen] = $row['art_code'];
            }

            // 2. Unrecognised. Register it so the form has something to select. This runs
            // even where an alias already maps the string, because an alias is a reporting
            // instruction and does not put an <option> in the dropdown -- the value still
            // has to exist in r_vl_art_regimen to render on the request that carries it.
            $this->db->insert('r_vl_art_regimen', [
                'art_code' => $regimen,
                'parent_art' => 0,
                'art_status' => 'active',
                'art_source' => $source . '-auto',
                'updated_datetime' => DateUtility::getCurrentDateTime(),
            ]);

            LoggerUtility::log('info', "Registered unrecognised ART regimen from $source", [
                'regimen' => $regimen,
                'source' => $source,
            ]);
        } catch (Throwable $e) {
            LoggerUtility::logError("Unable to resolve ART regimen: " . $e->getMessage(), [
                'regimen' => $regimen,
                'source' => $source,
                'exception' => $e,
            ]);
        }

        // Covers both outcomes: the regimen was just registered, or resolving it failed
        // and the caller's string stands. Caching the failure too keeps a payload of
        // hundreds from retrying a broken query once per sample.
        return $resolved[$regimen] = $regimen;
    }

    public function getVLResultCategory($resultStatus, $finalResult): ?string
    {
        return MemoUtility::remember(function () use ($resultStatus, $finalResult): ?string {
            $vlResultCategory = null;
            if (self::saysNotDetected((string) $finalResult)) {
                // The clean-up below removes "HIV-1 Not Detected" and leaves nothing to sort.
                $finalResult = 'not detected';
            }
            $orignalResultValue = $finalResult;
            $finalResult = $this->preprocessViralLoadInput((string) $finalResult);


            if ($resultStatus == 4) {
                $vlResultCategory = 'rejected';
            } elseif ($resultStatus == 5) {
                $vlResultCategory = 'invalid';
            } elseif ($finalResult === null || $finalResult === '') {
                $vlResultCategory = null;
            } elseif (in_array(strtolower($finalResult), $this->failureCases)) {
                $vlResultCategory = 'failed';
            } elseif (in_array($resultStatus, [1, 2, 3, 10])) {
                $vlResultCategory = null;
            } else {
                if (is_numeric($finalResult)) {
                    $interpretedResult = $this->parseNumericValue($finalResult);
                } elseif (preg_match('/^([<>])\s*(\d+(\.\d+)?(E[+-]?\d+)?)$/i', $finalResult, $matches)) {
                    if (isset($matches[2]) && is_numeric($matches[2])) {
                        $interpretedResult = $this->parseNumericValue($matches[2]);
                    }
                } elseif (in_array(strtolower((string) $orignalResultValue), $this->suppressedArray)) {
                    $interpretedResult = 10;
                } elseif (preg_match('/\d+(\.\d+)?[eE][+-]?\d+/', $finalResult, $matches)) {
                    // Extract scientific notation if present
                    $interpretedResult = $this->parseNumericValue($matches[0]);
                } else {
                    $interpretedResult = (float) filter_var($finalResult, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_SCIENTIFIC);
                }

                if ($interpretedResult < $this->getSuppressionLimit()) {
                    $vlResultCategory = 'suppressed';
                } elseif ($interpretedResult >= $this->getSuppressionLimit()) {
                    $vlResultCategory = 'not suppressed';
                }
            }

            return $vlResultCategory;
        }, 3600);
    }

    /**
     * Removes the HIV detection from the front of a result, however many times it is
     * repeated there, so the caller can put it back exactly once.
     *
     * A stored GeneXpert result already starts with the detection ("HIV-1 Detected 121"),
     * and an API client posting a saved record back sends that whole result along with
     * hivDetection. Only the chosen detection is removed: a result that says the opposite
     * is left in place, so the contradiction stays visible instead of being settled by
     * guesswork.
     */
    public static function stripHivDetectionPrefix(string $result, ?string $hivDetection): string
    {
        $hivDetection = trim((string) $hivDetection);
        if ($hivDetection === '' || trim($result) === '') {
            return trim($result);
        }

        // Covers the spellings the edit forms already recognise: "HIV-1 Not Detected",
        // "HIV1 NotDetected", "HIV Detected" and so on.
        if (preg_match('/^HIV[\s-]*1?\s*(Not\s*)?Detected$/i', $hivDetection, $matches)) {
            $not = empty($matches[1]) ? '' : 'Not\s*';
            $phrase = 'HIV[\s-]*1?\s*' . $not . 'Detected\b';
        } else {
            $phrase = preg_quote($hivDetection, '/');
        }

        return trim((string) preg_replace('/^(?:\s*' . $phrase . ')+/i', '', $result));
    }

    /** Whether the text is "HIV-1 Not Detected" and nothing else, in any spelling the forms accept. */
    private static function saysNotDetected(string $text): bool
    {
        return trim($text) !== '' && self::stripHivDetectionPrefix($text, 'HIV-1 Not Detected') === '';
    }

    /**
     * The form keys a VL form carries its result in; PNG posts cphlVlResult and
     * finalViralLoadResult. Only the result box itself counts. vlLog and hivDetection
     * sit beside it, stay enabled while it is disabled, and are posted on every save --
     * counting them would let a save with the box disabled rebuild the result from the
     * log alone ("1200" became "1202.2644346174", and "< 20" became NULL).
     */
    public const RESULT_FORM_KEYS = ['vlResult', 'cphlVlResult', 'finalViralLoadResult'];

    /** The form_vl columns written from that result, all derived from the same entry. */
    public const RESULT_VALUE_COLUMNS = [
        'result',
        'cphl_vl_result',
        'result_value_log',
        'result_value_absolute',
        'result_value_absolute_decimal',
        'result_value_text',
        'result_value_hiv_detection',
        'vl_result_category',
    ];

    /**
     * Whether a VL request edit or result update has to keep the stored result because
     * the form sent none.
     *
     * A browser does not submit a disabled input, and the request forms disable the
     * result box until a testing platform is chosen. Writing the result from such a
     * post blanked a result already on the record. Rejecting the sample is the one
     * case where a result must be cleared without one being sent, so that still goes
     * through. An empty value that was sent is still a sent key: clearing the box on
     * purpose clears the result.
     *
     * @param array<string, mixed> $post the request exactly as the form sent it
     */
    public static function mustKeepSavedResult(array $post): bool
    {
        if (($post['isSampleRejected'] ?? null) === 'yes') {
            return false;
        }
        foreach (self::RESULT_FORM_KEYS as $key) {
            if (array_key_exists($key, $post)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether this user may reject samples from the VL request and result listings.
     *
     * A collection site edits requests but does not reject samples. Rejecting is a
     * lab decision.
     */
    public static function canRejectFromListing(): bool
    {
        $canEdit = _isAllowed("/vl/requests/edit-vl-request.php")
            || _isAllowed("/vl/results/update-vl-test-result.php");
        return $canEdit && ($_SESSION['accessType'] ?? null) !== 'collection-site';
    }

    /**
     * Whether a listing row can be rejected from the Reject Sample dialog.
     *
     * Only a sample with no result yet qualifies. A sample that carries a result is
     * rejected from its result screen, where the result change is recorded. A
     * cancelled or expired sample is not rejected, and a locked one only by an admin.
     *
     * @param array<string, mixed> $row form_vl columns: result, result_status, locked
     */
    public static function isRejectableFromListing(array $row, bool $isLis, bool $canEditLocked): bool
    {
        $status = (int) ($row['result_status'] ?? 0);
        return !in_array($status, [REJECTED, CANCELLED, EXPIRED], true)
            && !($isLis && $status === RECEIVED_AT_CLINIC)
            && trim((string) ($row['result'] ?? '')) === ''
            && (($row['locked'] ?? null) !== 'yes' || $canEditLocked);
    }

    /**
     * Drops the result columns from a form_vl update, so the stored ones stand.
     *
     * @param array<string, mixed> $vlData
     * @return array<string, mixed>
     */
    public static function withoutResultColumns(array $vlData): array
    {
        return array_diff_key($vlData, array_flip(self::RESULT_VALUE_COLUMNS));
    }

    /**
     * The result_status a VL edit or result update writes, or null to leave it as stored.
     *
     * processViralLoadResultFromForm() derives a status from whatever result entry it
     * was given, including a log typed beside a result box that was not posted. When
     * the saved result is kept, that entry is ignored, so a status derived from it
     * would mark the sample Awaiting Approval with no result on record. Only a
     * rejection may still change the status then.
     *
     * @param array<string, mixed> $processedResults what processViralLoadResultFromForm() returned
     */
    public static function resultStatusToWrite(array $processedResults, bool $keepSavedResult): ?int
    {
        if (($processedResults['isRejected'] ?? null) === 'yes') {
            return REJECTED;
        }
        if ($keepSavedResult) {
            return null;
        }
        $status = $processedResults['resultStatus'] ?? null;
        return empty($status) ? null : (int) $status;
    }

    /**
     * Whether a VL web save writes a result: one was sent, the sample is not
     * rejected, and the entry came to something.
     *
     * @param array<string, mixed> $processedResults what processViralLoadResultFromForm() returned
     */
    public static function writesResult(array $processedResults, bool $keepSavedResult): bool
    {
        return !$keepSavedResult
            && ($processedResults['isRejected'] ?? null) !== 'yes'
            && trim((string) ($processedResults['finalResult'] ?? '')) !== '';
    }

    /**
     * Whether a VL web save has to be refused because it writes a result with no
     * testing platform. A result is read off a platform, so one saved without it
     * cannot be traced to the run that produced it. A rejection needs no
     * platform, and neither does a save that keeps the stored result. Every VL
     * country form, PNG included, sends the platform as testingPlatform.
     *
     * @param array<string, mixed> $post the request as the form sent it
     * @param array<string, mixed> $processedResults what processViralLoadResultFromForm() returned
     */
    public static function refusesResultWithoutPlatform(
        array $post,
        array $processedResults,
        bool $keepSavedResult
    ): bool {
        return self::writesResult($processedResults, $keepSavedResult)
            && trim((string) ($post['testingPlatform'] ?? '')) === '';
    }

    /**
     * Whether a VL web save leaves a decided sample with no result and not
     * rejected, so its status has to go back to waiting for testing
     * (SampleStatusUtility::waitingForTestingStatus()).
     *
     * Two saves do that: a result cleared on purpose, and a rejection undone with
     * no result entered. Both used to leave the old status standing, so a sample
     * showed as Accepted or Awaiting Approval with nothing to approve, or as
     * Rejected while no longer rejected.
     *
     * A sample that was never decided keeps its status, so an edit of a request
     * still on hold, referred or cancelled does not move it.
     *
     * A rejection is undone only by a form that sent the rejection field: a
     * collection site's request edit has none and says nothing about it.
     *
     * @param array<string, mixed> $post the request as the form sent it
     * @param array<string, mixed> $stored the row before the save
     * @param array<string, mixed> $processedResults what processViralLoadResultFromForm() returned
     */
    public static function leavesSampleWaiting(
        array $post,
        array $stored,
        array $processedResults,
        bool $keepSavedResult
    ): bool {
        if (($processedResults['isRejected'] ?? null) === 'yes') {
            return false;
        }

        $resultAfterSave = $keepSavedResult
            ? trim((string) ($stored['result'] ?? '')) . trim((string) ($stored['cphl_vl_result'] ?? ''))
            : trim((string) ($processedResults['finalResult'] ?? ''));
        if ($resultAfterSave !== '') {
            return false;
        }

        return SampleStatusUtility::saveUndoesDecision($stored, array_key_exists('isSampleRejected', $post));
    }

    public function processViralLoadResultFromForm(array $params): array
    {
        $params['vlResult'] ??= $params['result'] ?? null;
        $params['vlLog'] ??= $params['result_value_log'] ?? null;
        $finalResult = $params['vlResult'];
        $absDecimalVal = $absVal = $logVal = $txtVal = null;
        $hivDetection = $params['hivDetection'] ?? null;
        $resultStatus = $params['result_status'] ?? null;
        $params['isSampleRejected'] ??= null;
        $isRejected = $params['isSampleRejected'] === 'no' ? 'no' : null;

        if ($resultStatus == REJECTED || $params['isSampleRejected'] == 'yes') {
            $isRejected = 'yes';
            $finalResult = $params['vlResult'] = $params['vlLog'] = null;
            $resultStatus = REJECTED;
        } elseif (!empty($params['vlResult'])) {
            $resultStatus = PENDING_APPROVAL; // Awaiting Approval
            //Result is saved as entered
            $finalResult = $params['vlResult'];

            if (in_array(strtolower((string) $params['vlResult']), $this->failureCases)) {
                $hivDetection = null;
                $resultStatus = TEST_FAILED; // Invalid/Failed
                //$finalResult = $params['vlResult'];
            } elseif (in_array(strtolower((string) $params['vlResult']), ['noresult', 'no result', 'no'])) {
                $hivDetection = null;
                $resultStatus = NO_RESULT; // No Result
            } else {

                $interpretedResults = $this->interpretViralLoadResult($params['vlResult'], null, null, $params['specimenType'] ?? null);

                $logVal = $interpretedResults['logVal'] ?? null;
                $absDecimalVal = $interpretedResults['absDecimalVal'] ?? null;
                $absVal = $interpretedResults['absVal'] ?? null;
                $txtVal = $interpretedResults['txtVal'] ?? null;
            }
        } elseif (!empty($params['vlLog']) && is_numeric($params['vlLog'])) {
            // Result left blank and a log entered, so the copies figure is derived from
            // it. Bounded, because 10 ** an unbounded entry turns a copies value typed
            // into the Log box into a result no assay could produce -- an operator
            // entering 20 meaning "<20 copies" otherwise gets a result of 1.0E+20, and
            // an entry of 839 overflows to INF outright.
            //
            // Out of range, nothing is derived: the result stays empty and the status
            // is left as it came in, so the sample does not advance to approval
            // carrying a fabricated figure. The entry is kept either way, so whatever
            // was typed is still on the record for someone to correct.
            $logVal = $params['vlLog'];
            if ((float) $params['vlLog'] <= self::MAX_PLAUSIBLE_VL_LOG) {
                $resultStatus = PENDING_APPROVAL; // Awaiting Approval
                $finalResult = 10 ** $params['vlLog'];
            }
        } elseif (self::saysNotDetected((string) $hivDetection)) {
            // Not detected is a whole result. The form asks for no number beside it.
            $resultStatus = PENDING_APPROVAL;
        }

        $hivDetection ??= '';
        $enteredResult = self::stripHivDetectionPrefix((string) $finalResult, $hivDetection);
        $finalResult = trim("$hivDetection $enteredResult");
        // A sample with a result is not rejected. Without either, the lab has not answered.
        $isRejected ??= $finalResult === '' ? null : 'no';

        if (
            !empty($params['api']) &&
            $params['api'] == 'yes' &&
            $resultStatus == PENDING_APPROVAL &&
            ($finalResult !== '' && $finalResult !== '0') &&
            $this->commonService->getGlobalConfig('vl_auto_approve_api_results') == 'yes'
        ) {
            $resultStatus = ACCEPTED;
        }


        $response = [
            'isRejected' => $isRejected,
            'finalResult' => $finalResult,
            'absDecimalVal' => $absDecimalVal,
            'absVal' => $absVal,
            'logVal' => $logVal,
            'txtVal' => $txtVal,
            'hivDetection' => $hivDetection,
            'resultStatus' => $resultStatus,
        ];
        return MiscUtility::arrayEmptyStringsToNull($response);
    }

    /**
     * The numeric columns beside a viral load result -- log, absolute and absolute
     * decimal -- are all derived from the same measurement, so they can be checked
     * against each other and against the range an assay can physically report.
     *
     * This exists because they are not derived in one place. Six of the twenty VL
     * instrument parsers call interpretViralLoadResult(); the other fourteen do their
     * own arithmetic, write it to temp_sample_import, and process-vl.php copies those
     * columns into form_vl verbatim. Bounding each site individually has not converged
     * -- an unbounded 10 ** produced absolutes of 1.0E+40 and INF, a log column read
     * straight off a spreadsheet produced "#NUM!" -- so the check lives here and is
     * applied wherever these columns are written, whatever computed them.
     *
     * Only derived values are dropped. `result` is never the caller's to lose here: it
     * holds what the instrument reported or the operator typed.
     *
     * @return array{logVal: float|null, absVal: mixed, absDecimalVal: float|null, dropped: string[]}
     */
    public function sanitizeDerivedVlValues(mixed $logVal, mixed $absVal, mixed $absDecimalVal): array
    {
        $dropped = [];
        $maxCopies = 10 ** self::MAX_PLAUSIBLE_VL_LOG;

        // A copies figure has to be a finite, non-negative number no larger than the
        // most an assay can report. "INF" and "#NUM!" fail is_numeric() and land here
        // too, which is the point: the check is on the value, not on where it came from.
        $decimal = null;
        if ($absDecimalVal !== null && trim((string) $absDecimalVal) !== '') {
            if (is_numeric($absDecimalVal) && is_finite((float) $absDecimalVal)
                && (float) $absDecimalVal >= 0 && (float) $absDecimalVal <= $maxCopies) {
                $decimal = (float) $absDecimalVal;
            } else {
                $dropped[] = 'result_value_absolute_decimal';
            }
        }

        // The absolute is the same measurement carrying its operator ("< 40"), so it is
        // judged on its numeric part and kept verbatim when that part is sound.
        $absolute = $absVal;
        if ($absVal !== null && trim((string) $absVal) !== '') {
            $numericPart = null;
            if (preg_match('/-?\d+(\.\d+)?([eE][+-]?\d+)?/', (string) $absVal, $matches)) {
                $numericPart = (float) $matches[0];
            }
            $unreadable = $numericPart === null && !is_numeric($absVal);
            if ($unreadable || ($numericPart !== null
                && (!is_finite($numericPart) || $numericPart < 0 || $numericPart > $maxCopies))) {
                $absolute = null;
                $dropped[] = 'result_value_absolute';
            }
        }

        $log = null;
        if ($logVal !== null && trim((string) $logVal) !== '') {
            if (is_numeric($logVal) && is_finite((float) $logVal)
                && (float) $logVal >= 0 && (float) $logVal <= self::MAX_PLAUSIBLE_VL_LOG) {
                $log = (float) $logVal;
            } else {
                $dropped[] = 'result_value_log';
            }
        }

        // Both survived their own bounds but describe different measurements. The log is
        // the one dropped: it is recomputable from the copies figure, and the copies
        // figure is what the assay actually reports. The tolerance absorbs the varying
        // rounding across the parsers, which store anywhere from two to four decimals.
        if ($log !== null && $decimal !== null && $decimal > 0
            && abs($log - log10($decimal)) > 0.5) {
            $log = null;
            $dropped[] = 'result_value_log';
        }

        return [
            'logVal' => $log,
            'absVal' => $absolute,
            'absDecimalVal' => $decimal,
            'dropped' => array_values(array_unique($dropped)),
        ];
    }

    /**
     * The gate as the write paths use it: hand it the row about to be inserted or
     * updated and it returns the row with any derived value that cannot be true removed.
     *
     * `result`, `result_value_text` and every other column are passed through unchanged.
     * Keys absent from the row stay absent, so a partial update is not turned into a
     * full one.
     */
    public function sanitizeResultColumnsForWrite(array $data, ?string $context = null): array
    {
        $hasAny = array_key_exists('result_value_log', $data)
            || array_key_exists('result_value_absolute', $data)
            || array_key_exists('result_value_absolute_decimal', $data);
        if (!$hasAny) {
            return $data;
        }

        $sanitized = $this->sanitizeDerivedVlValues(
            $data['result_value_log'] ?? null,
            $data['result_value_absolute'] ?? null,
            $data['result_value_absolute_decimal'] ?? null
        );

        if ($sanitized['dropped'] === []) {
            return $data;
        }

        foreach (
            [
                'result_value_log' => 'logVal',
                'result_value_absolute' => 'absVal',
                'result_value_absolute_decimal' => 'absDecimalVal',
            ] as $column => $key
        ) {
            if (array_key_exists($column, $data)) {
                $data[$column] = $sanitized[$key];
            }
        }

        LoggerUtility::log('warning', 'Implausible viral load values dropped before write', [
            'context' => $context,
            'columns' => $sanitized['dropped'],
            'result' => $data['result'] ?? null,
        ]);

        return $data;
    }

    public function interpretViralLoadResult($result, $unit = null, $defaultLowVlResultText = null, int|string|null $specimenType = null): ?array
    {
        return MemoUtility::remember(function () use ($result, $unit, $defaultLowVlResultText, $specimenType): ?array {

            // Remove copy number units like cp/mL, copies/mL, etc.
            $result = str_ireplace($this->copiesPatterns, '', $result);

            $interpretedData = [];
            $vlResultType = $this->checkViralLoadValueType($result);

            if ($vlResultType == 'empty') {
                return null;
            }

            $originalResult = $result;

            // Special case for -1.00
            if ($result == "-1.00" || $result == "BT") {
                $result = "Target Not Detected";
            }

            // Check for failure cases
            if (in_array(strtolower($originalResult), $this->failureCases, true)) {
                $interpretedData = [
                    'logVal' => null,
                    'result' => $originalResult,
                    'absDecimalVal' => null,
                    'absVal' => null,
                    'txtVal' => $originalResult,
                    'finalResult' => $originalResult,
                    'originalResult' => $originalResult,
                    'resultStatus' => TEST_FAILED
                ];
            } elseif ($vlResultType == 'numeric') {
                $interpretedData = $this->interpretViralLoadNumericResult($result, $unit);
            } else {
                $interpretedData = $this->interpretViralLoadTextResult($result, $unit, $defaultLowVlResultText, $specimenType);
            }

            return $interpretedData;
        }, 3600);
    }

    public function countrySpecificInterpretations($vlResult): mixed
    {
        return MemoUtility::remember(function () use ($vlResult) {
            $formId = (int) $this->commonService->getGlobalConfig('vl_form');
            if ($formId === SOUTH_SUDAN) {
                return match ($vlResult) {
                    'bdl', 'target not detected', 'not detected', 'tnd' => 'Below Detection Limit',
                    default => $vlResult,
                };
            }
            return $vlResult;
        }, 3600);
    }

    /**
     * The analyzer's lower limit of detection ("titer min"), in copies/mL.
     *
     * The assay reads down to 20 copies/mL for every specimen type except the
     * Plasma Separation Card (PSC), whose lower limit of quantitation is 790.
     * Anything we can't positively identify as a PSC therefore defaults to 20.
     * This is specimen-driven, not country-driven, so it applies wherever a PSC
     * specimen is used.
     *
     * NOTE: the assay also defines 200 µL plasma as 50 copies/mL (vs 20 for
     * 500 µL). We can't distinguish the two without a sample-volume signal,
     * which the interface does not currently provide, so all plasma is treated
     * as the 500 µL / 20 floor. isPlasmaSpecimen() is kept ready for that split.
     *
     * @param int|string|null $specimenType r_vl_sample_type.sample_id, or its name.
     */
    private function lowerTiterLimit(int|string|null $specimenType = null): int
    {
        return $this->isPlasmaSeparationCard($specimenType) ? 790 : 20;
    }

    /**
     * Resolve a specimen type to its sample-type name. Accepts either an
     * r_vl_sample_type id (as submitted by the request/result forms and the
     * API) or the name itself, so callers don't have to resolve it first.
     * Returns '' when blank/unknown.
     */
    private function resolveSpecimenName(int|string|null $specimenType): string
    {
        $specimenType = trim((string) $specimenType);
        if ($specimenType === '') {
            return '';
        }
        // Numeric values are sample-type ids — resolve them to their name.
        return is_numeric($specimenType)
            ? (string) ($this->getVlSampleTypes()[(int) $specimenType] ?? '')
            : $specimenType;
    }

    /**
     * Whether a specimen type is a Plasma Separation Card (PSC), which has a
     * higher lower limit of quantitation (790) than other specimens.
     */
    private function isPlasmaSeparationCard(int|string|null $specimenType): bool
    {
        $name = strtolower($this->resolveSpecimenName($specimenType));
        return $name !== '' && (str_contains($name, 'psc') || str_contains($name, 'separation card'));
    }

    /**
     * Whether a specimen type is (liquid) plasma. NB: a Plasma Separation Card
     * is NOT plasma for titer purposes, so it is excluded even though its name
     * contains the word "plasma".
     *
     * Currently unused — kept ready for the 200 µL (50) vs 500 µL (20) plasma
     * split, which we can implement once a sample-volume signal is available.
     */
    private function isPlasmaSpecimen(int|string|null $specimenType): bool
    {
        if ($this->isPlasmaSeparationCard($specimenType)) {
            return false;
        }
        return str_contains(strtolower($this->resolveSpecimenName($specimenType)), 'plasma');
    }

    public function interpretViralLoadTextResult($result, ?string $unit = null, $defaultLowVlResultText = null, $specimenType = null): ?array
    {

        // If result is blank, then return null
        if (in_array(trim((string) $result), ['', '0'], true)) {
            return null;
        }

        // If result is numeric, then process it as a number
        if ($this->checkViralLoadValueType($result) == 'numeric') {
            return $this->interpretViralLoadNumericResult($result, $unit);
        }

        $interpretAndConvertResult = $this->commonService->getGlobalConfig('vl_interpret_and_convert_results');
        $interpretAndConvertResult = $interpretAndConvertResult !== '' && $interpretAndConvertResult !== '0' && $interpretAndConvertResult !== [] && $interpretAndConvertResult === 'yes';

        $resultStatus = null;

        // Some machines and some countries prefer a default text result
        $vlDefaultTextResult = $this->lowVlResultText($defaultLowVlResultText);

        $vlResult = $logVal = $txtVal = $absDecimalVal = $absVal = null;

        $originalResultValue = $result;

        if ($result == '-1.00') {
            $result = "Target Not Detected";
        }

        // Normalise: lowercase, trim, and collapse internal whitespace so that
        // spacing/case variations from the analyzer all compare equal.
        $strToLowerresult = preg_replace('/\s+/', ' ', strtolower(trim((string) $result)));

        // "titer min" / "titer max" are symbolic limits some analyzers emit
        // instead of a number when a result is below the lower limit of
        // detection or above the upper limit of quantification. Match them
        // loosely (substring) so we keep working even if the analyzer tweaks the
        // exact wording, drops the operator, or prefixes it (e.g.
        // "HIV-1 < Titer Min", a trailing quote, etc.). The operator is implied
        // by which limit it is, so we don't rely on "<"/">" being present.
        if (str_contains($strToLowerresult, 'titer min')) {
            // Lower limit of detection — varies by assay/specimen type.
            $titerMin = $this->lowerTiterLimit($specimenType);
            $absDecimalVal = $titerMin;
            $txtVal = $vlResult = $absVal = "< $titerMin";
        } elseif (str_contains($strToLowerresult, 'titer max')) {
            // Upper limit of quantification.
            $absDecimalVal = 10000000;
            $txtVal = $vlResult = $absVal = "> 1000000";
        } else {
            switch ($strToLowerresult) {
                case 'bdl':
                    //case '< 839':
                    $vlResult = $txtVal = 'Below Detection Limit';
                    break;
                case 'target not detected':
                case 'not detected':
                case 'tnd':
                    $vlResult = $txtVal = $vlDefaultTextResult;
                    break;
                case '< 2.00e+1':
                    $absDecimalVal = 20;
                    $txtVal = $vlResult = $absVal = "< 20";
                    break;
                case '< inf':
                    $absDecimalVal = 839;
                    $vlResult = $absVal = 839;
                    $logVal = 2.92;
                    $txtVal = null;
                    break;
                default:
                    $vlResult = $txtVal = $result;
                    break;
            }
        }

        $vlResult = $this->countrySpecificInterpretations($vlResult);

        $sanitized = $this->sanitizeDerivedVlValues($logVal, $absVal, $absDecimalVal);
        $logVal = $sanitized['logVal'];
        $absVal = $sanitized['absVal'];
        $absDecimalVal = $sanitized['absDecimalVal'];

        $resultToUse = $this->resultToStore(
            $interpretAndConvertResult,
            $vlResult,
            $originalResultValue,
            $sanitized['dropped']
        );

        return [
            'logVal' => $logVal,
            'result' => $resultToUse,
            'absDecimalVal' => $absDecimalVal,
            'absVal' => $absVal,
            'txtVal' => $txtVal,
            'processedResult' => $vlResult,
            'originalResult' => $originalResultValue,
            'resultStatus' => $resultStatus
        ];
    }

    /**
     * Whether a text is one the result vocabulary already reads as a VL result, such as
     * "Target Not Detected", "Suppressed", "Failed" or an analyzer limit like
     * "HIV-1 > Titer Max", as interpretViralLoadTextResult() reads them.
     */
    public function isRecognisedResultText(string $text): bool
    {
        $text = (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim($text)));
        return in_array($text, $this->suppressedArray, true)
            || in_array($text, $this->failureCases, true)
            || in_array($text, ['bt', '< inf', '< 2.00e+1'], true)
            || str_contains($text, 'titer min')
            || str_contains($text, 'titer max');
    }

    /**
     * The text stored for an analyzer's "Target Not Detected", from the instrument's
     * Low VL Result Text setting.
     *
     * The setting holds a result value such as "< 20" or "Below Detection Limit". The
     * Low and High Viral Load Messages in Global Configuration are advice printed on the
     * result PDF, and they are not results. A lab that pasted one of those messages into
     * the instrument setting got the message stored as every patient's result. So the
     * setting is not used when it is one of those messages. Any other text, however
     * long, is the lab's choice and is stored as set.
     */
    private function lowVlResultText(mixed $configured): string
    {
        $default = 'Target Not Detected';
        $text = trim((string) $configured);
        if ($text === '' || $text === '0') {
            return $default;
        }

        $normalise = static fn(mixed $value): string =>
            (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $value)));

        $isPdfMessage = false;
        foreach (['l_vl_msg', 'h_vl_msg'] as $messageKey) {
            $message = $this->commonService->getGlobalConfig($messageKey);
            if (is_string($message) && trim($message) !== '' && $normalise($message) === $normalise($text)) {
                $isPdfMessage = true;
            }
        }

        // A message that is itself a result value, such as "< 20", is still a result.
        $readsAsResult = !preg_match('/\p{L}{2,}/u', $text) || $this->isRecognisedResultText($text);

        if ($isPdfMessage && !$readsAsResult) {
            LoggerUtility::log(
                'warning',
                'Instrument Low VL Result Text is not a result value; storing Target Not Detected',
                ['configured' => $text]
            );
            return $default;
        }

        return $text;
    }

    /**
     * Which value ends up in `result`.
     *
     * With vl_interpret_and_convert_results off -- the default -- the entry is stored
     * exactly as it arrived and interpretation only ever populates the columns beside
     * it. With the flag on, the interpreted value replaces the entry, which makes the
     * interpretation itself the stored record and raises the bar for accepting it.
     *
     * So when the sanitiser has just rejected part of that interpretation as impossible,
     * the interpreted result is not trustworthy enough to overwrite what was reported.
     * The original is kept instead: an entry that reads oddly is a question someone can
     * answer, and a fabricated figure that reads plausibly is not.
     */
    private function resultToStore(
        bool $interpretAndConvertResult,
        mixed $interpretedResult,
        mixed $originalResultValue,
        array $dropped
    ): mixed {
        if (!$interpretAndConvertResult) {
            return $originalResultValue;
        }

        if ($dropped !== []) {
            LoggerUtility::log('warning', 'Keeping the reported viral load result: its interpretation was implausible', [
                'columns' => $dropped,
                'reported' => $originalResultValue,
                'rejected' => $interpretedResult,
            ]);
            return $originalResultValue;
        }

        return $interpretedResult;
    }

    public function interpretViralLoadNumericResult(string $result, ?string $unit = null): ?array
    {
        $result = trim($result);
        if ($result === '' || $result === '0') {
            return null;
        }

        if ($this->checkViralLoadValueType($result) == 'text') {
            return $this->interpretViralLoadTextResult($result, $unit);
        }

        $resultStatus = $vlResult = $logVal = $txtVal = $absDecimalVal = $absVal = null;
        $originalResultValue = trim("$result $unit");
        $interpretAndConvertResult = $this->commonService->getGlobalConfig('vl_interpret_and_convert_results') === 'yes';

        $extracted = $this->extractViralLoadValue($result, true);

        $numericValue = null;
        $operator = '';
        // The exponent is part of the number. Without it this read "1.0" out of
        // "< 1.0E+20" and silently discarded the magnitude, turning a figure that is
        // obviously wrong into one copy per millilitre -- which looks like a deeply
        // suppressed patient and passes every check downstream. Small values were
        // unaffected because extractViralLoadValue() has already resolved them to
        // plain decimals; only results too large to print without an exponent reached
        // here still carrying one, which is exactly the set worth reading correctly.
        if ($extracted !== null && preg_match('/^([<>])?\s*(\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)/', $extracted, $matches)) {
            $operator = $matches[1] ?? '';
            $numericValue = $this->parseNumericValue($matches[2]);

            $absDecimalVal = 0;
            if ($numericValue !== null) {
                // A Log unit only settles how the value is labelled, not what was
                // actually typed, so the figure is exponentiated solely when it could
                // be a log. Without the bound, an operator entering copies on a form
                // configured in log units had them raised to that power: "< 40" became
                // an absolute of "< 1.0E+40" and a decimal of 1e40 while `result` kept
                // reading "< 40", so the row looked right on screen and was wrong
                // everywhere the numeric value was used.
                //
                // Out of range the value falls through to be read as copies, which is
                // what it is, and the log is then derived from it below.
                if ($unit !== null && $unit !== '' && $unit !== '0' && str_contains($unit, 'Log')
                    && $numericValue <= self::MAX_PLAUSIBLE_VL_LOG) {
                    $logVal = $numericValue;
                    $absDecimalVal = round(10 ** $logVal);
                } elseif ($unit !== null && $unit !== '' && $unit !== '0') {
                    [$absDecimalVal, $unit] = $this->processResultAndUnit($numericValue, $unit);
                } else {
                    $absDecimalVal = $numericValue;
                }
            }

            $absVal = $absDecimalVal;
            $vlResult = $operator !== '' && $operator !== '0' ? "$operator $absDecimalVal" : $absDecimalVal;
        } else {
            // Fallback parsing (rare)
            $absDecimalVal = $this->parseNumericValue($result);
            $absVal = $absDecimalVal;
            $vlResult = $absDecimalVal;
        }

        if (empty($logVal) && is_numeric($absDecimalVal) && $absDecimalVal > 0) {
            $logVal = round(log10($absDecimalVal), 2);
        }

        $sanitized = $this->sanitizeDerivedVlValues($logVal, $absVal, $absDecimalVal);
        $logVal = $sanitized['logVal'];
        $absVal = $sanitized['absVal'];
        $absDecimalVal = $sanitized['absDecimalVal'];

        $resultToUse = $this->resultToStore(
            $interpretAndConvertResult,
            $vlResult,
            $originalResultValue,
            $sanitized['dropped']
        );

        return [
            'logVal' => $logVal,
            'result' => $resultToUse,
            'absDecimalVal' => $absDecimalVal,
            'absVal' => $absVal,
            'txtVal' => $txtVal,
            'processedResult' => $vlResult,
            'originalResult' => $originalResultValue,
            'resultStatus' => $resultStatus
        ];
    }


    private function processResultAndUnit(string $result, ?string $unit): array
    {
        // Ensure result is converted to a float
        $processedResult = is_numeric($result) ? $this->parseNumericValue($result) : 0;
        $unit = str_ireplace(['×10^', 'x10^'], '10*', $unit);
        $processedUnit = $unit;

        // Check if the unit contains scientific notation (e.g., "10*2", "E-1")
        if (!empty($unit)) {
            // Extract the scientific notation part (e.g., "10*-1" or "E-1")
            if (preg_match('/10\*\s*(-?\d+)|E([+-]?\d+)/i', $unit, $matches)) {
                $exponent = isset($matches[1]) && $matches[1] !== ''
                    ? (float) $matches[1]
                    : (float) $matches[2];

                $processedResult *= 10 ** $exponent; // Apply the multiplier
                $processedUnit = preg_replace('/10\*\s*-?\d+|E[+-]?\d+/i', '', $unit); // Clean the unit
            }

            // Remove any non-printable or unexpected characters from the unit
            $processedUnit = preg_replace('/[^a-zA-Z0-9\s\/().%]/', '', (string) $processedUnit);

            // Trim extra spaces and clean up the unit string
            $processedUnit = trim((string) $processedUnit);
        }

        return [strval($processedResult), $processedUnit];
    }


    #[Override]
    public function insertSample($params, $returnSampleData = false): int|array
    {
        try {
            // Start a new transaction (this starts a new transaction if not already started)
            // see the beginTransaction() function implementation to understand how this works
            $this->db->beginTransaction();

            $formId = (int) $this->commonService->getGlobalConfig('vl_form');

            $provinceId = $params['provinceId'] ?? null;
            $sampleCollectionDate = $params['sampleCollectionDate'] ?? null;

            // PNG FORM (formId = 5) CANNOT HAVE PROVINCE EMPTY
            // Sample Collection Date Cannot be Empty
            if (
                empty($sampleCollectionDate) ||
                DateUtility::isDateValid($sampleCollectionDate) === false ||
                ($formId == PNG && empty($provinceId))
            ) {
                return 0;
            }

            $uniqueId = $params['uniqueId'] ?? MiscUtility::generateULID();
            // Session first: an interactive user's own role is authoritative. The API/sync
            // path (save-request.php) is token-authenticated with no session, so it falls
            // through to the per-sample accessType passed in $params.
            $accessType = $_SESSION['accessType'] ?? $params['accessType'] ?? null;

            // Insert into the Code Generation Queue
            $this->testRequestsService->addToSampleCodeQueue(
                $uniqueId,
                $this->testType,
                DateUtility::isoDateFormat($sampleCollectionDate, true),
                $params['provinceCode'] ?? null,
                $params['sampleCodeFormat'] ?? null,
                $params['prefix'] ?? $this->shortCode,
                $accessType,
                (int) ($params['labId'] ?? 0) ?: null
            );

            $id = 0;
            $tesRequestData = [
                'vlsm_country_id' => $formId,
                'sample_reordered' => $params['sampleReordered'] ?? 'no',
                'unique_id' => $uniqueId,
                'facility_id' => $params['facilityId'] ?? null,
                'lab_id' => $params['labId'] ?? null,
                'patient_art_no' => $params['artNo'] ?? null,
                'specimen_type' => $params['specimenType'] ?? null,
                'app_sample_code' => $params['appSampleCode'] ?? null,
                'sample_collection_date' => DateUtility::isoDateFormat($sampleCollectionDate, true),
                'vlsm_instance_id' => $_SESSION['instanceId'] ?? $this->commonService->getInstanceId() ?? null,
                'province_id' => _castVariable($provinceId, 'int'),
                'request_created_by' => $_SESSION['userId'] ?? $params['userId'] ?? null,
                'form_attributes' => $params['formAttributes'] ?? "{}",
                'request_created_datetime' => DateUtility::getCurrentDateTime(),
                'last_modified_by' => $_SESSION['userId'] ?? $params['userId'] ?? null,
                'last_modified_datetime' => DateUtility::getCurrentDateTime(),
                'result_modified' => 'no',
                'is_result_sms_sent' => 'no',
                'manual_result_entry' => 'yes',
                'locked' => 'no'
            ];

            if ($this->commonService->isSTSInstance()) {
                $tesRequestData['remote_sample'] = 'yes';
                // Only collection-site samples stay at the clinic; every other role
                // (testing-lab, or an unset/legacy access_type) works the lab side.
                $tesRequestData['result_status'] = SampleStatusUtility::initialStatus(true, $accessType);
            } else {
                $tesRequestData['remote_sample'] = 'no';
                $tesRequestData['result_status'] = RECEIVED_AT_TESTING_LAB;
            }

            $formAttributes = [
                'applicationVersion' => $this->commonService->getAppVersion(),
                'ip_address' => $this->commonService->getClientIpAddress()
            ];
            $tesRequestData['form_attributes'] = json_encode($formAttributes);

            $this->db->insert($this->table, $tesRequestData);

            $id = $this->db->getInsertId();
            if ($this->db->getLastErrno() > 0) {
                throw new SystemException($this->db->getLastErrno() . " | " . $this->db->getLastError());
            }
            // Commit the transaction after the successful insert
            $this->db->commitTransaction();
        } catch (Throwable $e) {
            // Rollback the current transaction to release locks and undo changes
            $this->db->rollbackTransaction();

            LoggerUtility::logError('Error Inserting VL Sample : ' . $e->getFile() . ":" . $e->getLine() . " - " . $e->getMessage(), [
                'exception' => $e,
                'file' => $e->getFile(), // File where the error occurred
                'line' => $e->getLine(), // Line number of the error
                'stacktrace' => $e->getTraceAsString(),
                'last_db_error' => "DB ERROR : " . $this->db->getLastErrno() . ":" . $this->db->getLastError(),
                'last_db_query' => $this->db->getLastQuery()
            ]);
            $id = 0;
        }
        if ($returnSampleData === true) {
            return [
                'id' => max($id, 0),
                'uniqueId' => $uniqueId
            ];
        } else {
            return max($id, 0);
        }
    }

    public function getReasonForFailure($option = true, $updatedDateTime = null)
    {
        $result = [];
        $this->db->whereEq('status', 'active');
        if ($updatedDateTime) {
            $this->db->whereRaw('updated_datetime >= ?', [(string) $updatedDateTime]);
        }
        $results = $this->db->get('r_vl_test_failure_reasons');
        if ($option) {
            foreach ($results as $row) {
                $result[$row['failure_id']] = $row['failure_reason'];
            }
            return $result;
        } else {
            return $results;
        }
    }

    public function getVlResults($instrumentId = null): array
    {
        $cacheKey = 'vl_results_for_instrument_' . (empty($instrumentId) ? 'all' : md5((string) $instrumentId));
        return ContainerRegistry::get(FileCacheUtility::class)->get($cacheKey, function () use ($instrumentId) {

            $this->db->whereEq('status', 'active');
            if (!empty($instrumentId)) {
                // A result with no instrument list, or an empty one, is available
                // on every instrument.
                $this->db->whereRaw(
                    'available_for_instruments IS NULL OR JSON_LENGTH(available_for_instruments) = 0
                        OR JSON_CONTAINS(available_for_instruments, JSON_QUOTE(?))',
                    [(string) $instrumentId]
                );
            }
            return $this->db->get('r_vl_results');
        }, ['r_vl_results']);
    }


    public function getVlReasonsForTesting(): array
    {
        return MemoUtility::remember(function () {
            return $this->db->rawQuery("SELECT test_reason_id,test_reason_name
                                            FROM r_vl_test_reasons
                                                WHERE `test_reason_status` LIKE 'active'
                                                AND (parent_reason IS NULL OR parent_reason = 0)");
        }, 3600);
    }

    /**
     * Determines the type of viral load value (empty, numeric, or text).
     *
     * This function analyzes input to categorize it as empty, numeric, or text.
     * It handles various number formats including scientific notation, commas,
     * and numbers with operators (<, >). It also processes custom text patterns
     * and specific hardcoded cases.
     *
     * @param mixed $input The viral load value to analyze
     * @param array $customTextPatterns Optional array of exact strings to treat as text (e.g., ['< 500', '> 999'])
     * @return string Returns 'empty', 'numeric', or 'text'
     *
     * Numeric formats supported:
     * - Regular numbers: 123, 123.45
     * - Numbers with commas: 1,234,567.89
     * - Scientific notation: 5.69E03, 1.23E-02
     * - Numbers with operators: < 1000, > 500
     *
     * Processing steps:
     * 1. Checks for null/empty input
     * 2. Checks against custom text patterns
     * 3. Handles hardcoded special case "< 839"
     * 4. Removes units and text patterns
     * 5. Removes detection phrases
     * 6. Validates remaining string as numeric
     */
    public function checkViralLoadValueType(mixed $input, $customTextPatterns = []): mixed
    {
        return MemoUtility::remember(function () use ($input, $customTextPatterns): string {
            // Check if it's null or empty first
            if (is_null($input) || trim((string) $input) === '') {
                return 'empty';
            }
            // Remove copy number units like cp/mL, copies/mL, etc.
            $input = str_ireplace($this->copiesPatterns, '', strtolower((string) $input));

            // Check for any custom text patterns (exact match)
            if (!empty($customTextPatterns) && in_array($input, $customTextPatterns, true)) {
                return 'text';
            }

            // // Hardcoded cases (can be expanded via customTextPatterns)
            // $hardcodedTextCases = ['< 839'];
            // if (in_array($input, $hardcodedTextCases, true)) {
            //     return 'text';
            // }

            $processed = $this->preprocessViralLoadInput($input);

            // Check if it's a pure number (including scientific notation and commas)
            // or a number with a < or > operator
            if (
                preg_match('/^-?\d+(?:,\d{3})*(?:\.\d+)?(?:[eE][-+]?\d+)?$/', $processed)
                || preg_match('/^[<>]\s*\d+(?:,\d{3})*(?:\.\d+)?(?:[eE][-+]?\d+)?$/', $processed)
            ) {
                return 'numeric';
            }

            return 'text';
        }, 3600);
    }

    public function extractViralLoadValue(string $input, $returnWithOperator = true): ?string
    {
        return MemoUtility::remember(function () use ($input, $returnWithOperator): float|string|null {
            $processed = $this->preprocessViralLoadInput($input);

            if (is_numeric($processed)) {
                return $this->parseNumericValue($processed);
            }

            // Check for numbers with comma separators (e.g., "1,116" or "1,234.56")
            if (preg_match('/^(\d+(?:,\d{3})*(?:\.\d+)?(?:[eE][-+]?\d+)?)$/i', $processed, $matches)) {
                return $this->parseNumericValue($matches[1]);
            }

            // More lenient: allows trailing units or (Ct ...) with < or > operators
            if (preg_match('/([\<\>])\s*(\d+(?:,\d{3})*(?:\.\d+)?(?:[eE][-+]?\d+)?)/i', $processed, $matches)) {
                $operator = $returnWithOperator ? $matches[1] : '';
                return trim("$operator " . $this->parseNumericValue($matches[2]));
            }

            return null;
        }, 3600);
    }
}
