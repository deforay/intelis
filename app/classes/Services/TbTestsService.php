<?php

namespace App\Services;

use RuntimeException;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\ContainerRegistry;

/**
 * The per-test TB form keeps one tb_tests row per test, and form_tb carries the
 * details of the sample's latest test.
 *
 * Rows are saved in place. A card the form posts back updates its own row, a new
 * card adds one, and a row is deleted only when the user removed its card. A row
 * the form did not post -- one an analyzer added while the page was open -- is
 * left alone. The form used to delete every row and insert what it posted, which
 * lost those rows and gave every test a new id on each save.
 */
final class TbTestsService
{
    /**
     * Everything a TB request form posts from its result section: a request save takes
     * none of it from a user the form does not show that section to. The received date
     * is added for the one form that keeps it there; the others show it to everyone.
     */
    private const array REQUEST_FORM_RESULT_KEYS = [
        'finalResult', 'isResultFinalized', 'testResult', 'actualNo', 'microscopyTestId', 'deletedTestIds',
        'tbLamResult', 'xPertMTMResult', 'cultureResult', 'identicationResult', 'drugMGITResult', 'drugLPAResult',
        'xpertDateOfResult', 'cultureDateOfResult', 'tbLamDateOfResult', 'identificationDateOfResult',
        'drugMGITDateOfResult', 'drugLPADateOfResult', 'resultDispatchedDatetime', 'reviewedBy', 'reviewedOn',
        'approvedBy', 'approvedOn', 'sampleTestedDateTime', 'testedBy', 'resultDate', 'labComments',
        'sampleDispatchedDate', 'isSampleRejected', 'sampleRejectionReason', 'newRejectionReason', 'rejectionDate',
        'correctiveAction',
    ];

    /** The results themselves, among the columns a TB request form can write. */
    private const array RESULT_VALUES = [
        'result', 'xpert_mtb_result', 'tb_lam_result', 'culture_result', 'identification_result',
        'drug_mgit_result', 'drug_lpa_result',
    ];

    /** What the lab records with them. Not the dispatch dates: they move without the lab changing a result. */
    private const array RESULT_DETAILS = [
        'result_status', 'is_result_finalized', 'is_sample_rejected', 'reason_for_sample_rejection', 'rejection_on',
        'recommended_corrective_action', 'sample_received_at_lab_datetime', 'sample_tested_datetime', 'tested_by',
        'result_date', 'xpert_result_date', 'tblam_result_date', 'culture_result_date',
        'identification_result_date', 'drug_mgit_result_date', 'drug_lpa_result_date', 'result_reviewed_by',
        'result_reviewed_datetime', 'result_approved_by', 'result_approved_datetime', 'lab_tech_comments',
    ];

    /** The dates among them that are saved without a time, though the form posts one. */
    private const array DATE_ONLY = [
        'xpert_result_date', 'tblam_result_date', 'culture_result_date', 'identification_result_date',
        'drug_mgit_result_date', 'drug_lpa_result_date', 'rejection_on',
    ];

    /** What a form with one card per test shows of a sample's result, apart from the cards. */
    private const array CARD_FORM_SAMPLE = [
        'result', 'is_result_finalized', 'is_sample_rejected', 'reason_for_sample_rejection', 'rejection_on',
    ];

    /** What a card shows and saves of its test. */
    private const array CARD = [
        'tb_test_id', 'lab_id', 'sample_received_at_lab_datetime', 'test_type', 'test_result',
        'sample_tested_datetime', 'tested_by', 'result_reviewed_by', 'result_reviewed_datetime',
        'result_approved_by', 'result_approved_datetime', 'revised_by', 'revised_on', 'reason_for_result_change',
        'comments',
    ];

    /**
     * The tests that form_tb.tests_requested names. It holds a JSON list. Requests from
     * older versions hold the names with commas between them.
     *
     * @return list<string>
     */
    public static function requestedTests(?string $saved): array
    {
        $tests = json_validate((string) $saved) ? json_decode((string) $saved, true) : $saved;
        if (!is_array($tests)) {
            $tests = explode(',', (string) $tests);
        }
        $tests = array_map(static fn($test) => is_scalar($test) ? trim((string) $test) : '', $tests);
        return array_values(array_filter($tests, static fn(string $test) => $test !== ''));
    }

    /**
     * Whether the instance's TB request form shows its result section to this user,
     * by the rule the forms themselves use: to a user who may enter results or who is
     * not at a collection site, and on the Rwanda form never on an STS.
     */
    public static function requestFormShowsResults(CommonService $general): bool
    {
        if ($general->isSTSInstance() && (int) $general->getGlobalConfig('vl_form') === \COUNTRY\RWANDA) {
            return false;
        }
        return _isAllowed('/tb/results/tb-update-result.php')
            || ($_SESSION['accessType'] ?? null) !== 'collection-site';
    }

    /**
     * A request form's post without its result section when the form hid that section
     * from this user: such a post carries no results.
     *
     * @param array<array-key, mixed> $post
     * @return array<array-key, mixed>
     */
    public static function withoutHiddenResults(CommonService $general, array $post): array
    {
        if (self::requestFormShowsResults($general)) {
            return $post;
        }
        $hidden = self::REQUEST_FORM_RESULT_KEYS;
        if ((int) $general->getGlobalConfig('vl_form') === \COUNTRY\SIERRA_LEONE) {
            $hidden[] = 'sampleReceivedDate';
        }
        return array_diff_key($post, array_flip($hidden));
    }

    public function __construct(private ?DatabaseService $db = null)
    {
        $this->db ??= ContainerRegistry::get(DatabaseService::class);
    }

    /**
     * The tests a single-result form shows (microscopyRowsForLab()), as they matter to a
     * result. In a transaction, $lock reads them as saved now and holds them.
     *
     * @return list<array<string, mixed>>
     */
    public function savedTests(int $tbId, bool $lock = false): array
    {
        return self::microscopyRowsForLab($this->db->rawQuery(
            'SELECT tb_test_id, lab_id, test_type, actual_no, test_result, is_sample_rejected
                FROM tb_tests WHERE tb_id = ? ORDER BY tb_test_id' . ($lock ? ' FOR UPDATE' : ''),
            [$tbId]
        ) ?: []);
    }

    /**
     * A short token for the results saved on a sample. A page that shows them posts the
     * token back: when it no longer matches, the results changed while the page was open.
     *
     * @param array<string, mixed>       $sample The form_tb row as saved.
     * @param list<array<string, mixed>> $tests  savedTests().
     */
    public static function resultsToken(array $sample, array $tests): string
    {
        $results = [];
        foreach ([...self::RESULT_VALUES, ...self::RESULT_DETAILS] as $column) {
            $results[$column] = trim((string) ($sample[$column] ?? ''));
        }
        foreach ($tests as $test) {
            $results[] = array_map(static fn($value): string => trim((string) $value), $test);
        }
        return hash('sha256', (string) json_encode($results));
    }

    /**
     * Every test of a sample, as the form with one card per test shows them. Call it in a
     * transaction: it reads them as saved now and holds them.
     *
     * @return list<array<string, mixed>>
     */
    public function lockedCards(int $tbId): array
    {
        return $this->db->rawQuery(
            'SELECT ' . implode(', ', self::CARD) . ' FROM tb_tests WHERE tb_id = ? ORDER BY tb_test_id FOR UPDATE',
            [$tbId]
        ) ?: [];
    }

    /**
     * resultsToken() for the form with one card per test: the final result, the rejection
     * and the cards. Not the sample's other details, which come from its latest test and so
     * move when an analyzer adds one. Compared as saved, to the second.
     *
     * @param array<string, mixed>       $sample The form_tb row as saved.
     * @param list<array<string, mixed>> $tests  The tb_tests rows the page shows.
     */
    public static function cardsToken(array $sample, array $tests): string
    {
        $saved = static fn(array $columns, array $row): array
            => array_map(static fn($column): string => trim((string) ($row[$column] ?? '')), $columns);
        $shown = [$saved(self::CARD_FORM_SAMPLE, $sample)];
        foreach ($tests as $test) {
            $shown[] = $saved(self::CARD, self::withSampleDefaults($test, $sample));
        }
        return hash('sha256', (string) json_encode($shown));
    }

    /**
     * The tests a page showed, among those saved now: the ones it posts a card for or
     * asks to delete. A test added since is not among them.
     *
     * @param list<array<string, mixed>> $tests
     * @param array<array-key, mixed>    $post
     * @return list<array<string, mixed>>
     */
    public static function cardsShown(array $tests, array $post): array
    {
        $cards = is_array($post['testResult'] ?? null) ? $post['testResult'] : [];
        $ids = array_merge(
            array_values((array) ($cards['testId'] ?? [])),
            array_values((array) ($post['deletedTestIds'] ?? []))
        );
        $ids = array_map(static fn($id): string => trim((string) $id), array_filter($ids, is_scalar(...)));
        return array_values(array_filter(
            $tests,
            static fn(array $test): bool => in_array((string) $test['tb_test_id'], $ids, true)
        ));
    }

    /**
     * A test as its card shows it: without a lab or a received date of its own, the
     * card shows the sample's and saves that on the test.
     *
     * @param array<string, mixed> $test
     * @param array<string, mixed> $sample The form_tb row as saved.
     * @return array<string, mixed>
     */
    private static function withSampleDefaults(array $test, array $sample): array
    {
        foreach (['lab_id', 'sample_received_at_lab_datetime'] as $column) {
            $test[$column] = ($test[$column] ?? null) ?: ($sample[$column] ?? null);
        }
        return $test;
    }

    /**
     * Whether a save of the cards left every test as its card showed it.
     *
     * @param list<array<string, mixed>> $before lockedCards() before the save.
     * @param list<array<string, mixed>> $after  lockedCards() after it.
     * @param array<string, mixed>       $sample The form_tb row as saved.
     */
    public static function sameCards(array $before, array $after, array $sample): bool
    {
        $shown = static function (array $test) use ($sample): array {
            $test = self::withSampleDefaults($test, $sample);
            $values = [];
            foreach (self::CARD as $column) {
                $values[$column] = self::asShown($column, $test[$column] ?? null);
            }
            return $values;
        };
        return array_map($shown, $before) === array_map($shown, $after);
    }

    /**
     * Whether a save leaves the results as they are stored: the values, and who tested,
     * reviewed and approved them and when. An approval covers all of these.
     *
     * @param array<string, mixed> $update The form_tb columns about to be written.
     * @param array<string, mixed> $stored The form_tb row as saved.
     */
    public static function keepsResults(array $update, array $stored): bool
    {
        // The status is what the caller decides on, and the form does not ask whether a result is final
        $columns = array_diff(
            [...self::RESULT_VALUES, ...self::RESULT_DETAILS],
            ['result_status', 'is_result_finalized']
        );
        foreach ($columns as $column) {
            if (
                array_key_exists($column, $update)
                && self::asShown($column, $update[$column]) !== self::asShown($column, $stored[$column] ?? null)
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * A saved value as the form shows it: times without seconds, the date alone where the
     * column holds no time, and an unanswered rejection as "no".
     */
    private static function asShown(string $column, mixed $value): string
    {
        $value = trim((string) $value);
        if ($column === 'is_sample_rejected') {
            return $value === 'yes' ? 'yes' : 'no';
        }
        if (in_array($column, self::DATE_ONLY, true)) {
            return substr($value, 0, 10);
        }
        if (preg_match('/_(datetime|date|on)$/', $column) !== 1) {
            return $value;
        }
        return (string) preg_replace('/^(\d{4}-\d\d-\d\d \d\d:\d\d):\d\d$/', '$1', $value);
    }

    /**
     * Save the test cards a form posted for one sample.
     *
     * Call inside the caller's transaction. Throws when a row cannot be written.
     *
     * @param array<string, mixed> $cards          The posted testResult[field][] arrays.
     * @param array<int, mixed>    $deletedTestIds The posted deletedTestIds[]: saved tests whose card was removed.
     */
    public function saveCards(int $tbId, array $cards, array $deletedTestIds, ?string $userId): void
    {
        if ($tbId <= 0) {
            throw new RuntimeException('Cannot save TB tests without a sample');
        }

        // The sample's own rows. An id the form posts is only ever looked up here, so
        // it cannot reach another sample's test, and the change history is read from
        // the row rather than taken from the form.
        $existing = [];
        foreach ($this->db->rawQuery('SELECT * FROM tb_tests WHERE tb_id = ?', [$tbId]) ?: [] as $row) {
            $existing[(string) $row['tb_test_id']] = $row;
        }

        $kept = [];
        foreach ((array) ($cards['labId'] ?? []) as $key => $labId) {
            $testId = trim((string) ($cards['testId'][$key] ?? ''));
            $isSaved = $testId !== '' && isset($existing[$testId]);
            // A new card without a lab is a blank card. A saved test posted without
            // one keeps its own lab: the edits are saved rather than dropped.
            if (empty($labId)) {
                if (!$isSaved) {
                    continue;
                }
                $labId = $existing[$testId]['lab_id'];
            }

            $history = MiscUtility::parseResultChangeHistory(
                $isSaved ? ($existing[$testId]['reason_for_result_change'] ?? null) : null
            );
            $reason = trim((string) ($cards['reasonForChange'][$key] ?? ''));
            if ($reason !== '') {
                $history[] = ['usr' => $userId, 'dtime' => DateUtility::getCurrentDateTime(), 'msg' => $reason];
            }

            $row = [
                'tb_id' => $tbId,
                'lab_id' => $labId,
                // The cards do not all ask for it: a saved test keeps its own
                'specimen_type' => $cards['specimenType'][$key]
                    ?? ($isSaved ? $existing[$testId]['specimen_type'] : null),
                'sample_received_at_lab_datetime' => self::dateTime($cards['sampleReceivedDate'][$key] ?? null),
                'test_type' => $cards['testType'][$key] ?? null,
                'test_result' => $cards['testResult'][$key] ?? null,
                'sample_tested_datetime' => self::dateTime($cards['sampleTestedDateTime'][$key] ?? null),
                'tested_by' => $cards['testedBy'][$key] ?? null,
                'result_reviewed_by' => $cards['reviewedBy'][$key] ?? null,
                'result_reviewed_datetime' => self::dateTime($cards['reviewedOn'][$key] ?? null),
                'result_approved_by' => $cards['approvedBy'][$key] ?? null,
                'result_approved_datetime' => self::dateTime($cards['approvedOn'][$key] ?? null),
                'revised_by' => $cards['revisedBy'][$key] ?? null,
                'revised_on' => self::dateTime($cards['revisedOn'][$key] ?? null),
                'reason_for_result_change' => $history !== [] ? json_encode($history) : null,
                'comments' => $cards['comments'][$key] ?? null,
                'updated_datetime' => DateUtility::getCurrentDateTime(),
            ];
            // The card shows times without seconds: one it posts back as shown keeps its own
            foreach ($isSaved ? array_intersect(self::CARD, array_keys($row)) : [] as $column) {
                $stored = $existing[$testId][$column];
                if (self::asShown($column, $row[$column]) === self::asShown($column, $stored)) {
                    $row[$column] = $stored;
                }
            }
            // A signer this session's lab may not name is not saved: see withSignersInScope().
            $row = ContainerRegistry::get(UsersService::class)
                ->withSignersInScope($row, 'tb_tests', 'tb_test_id', $isSaved ? (int) $testId : null);

            if ($isSaved) {
                $this->db->whereEq('tb_test_id', (int) $testId);
                $this->db->whereEq('tb_id', $tbId);
                $written = $this->db->update('tb_tests', $row);
                $kept[$testId] = true;
            } else {
                $written = $this->db->insert('tb_tests', $row);
            }
            if (!$written) {
                throw new RuntimeException("Could not save a test on TB sample $tbId: " . $this->db->getLastError());
            }
        }

        // Only a test whose card the user removed. Its audit trigger keeps a copy.
        foreach (array_unique(array_map('strval', $deletedTestIds)) as $testId) {
            if (!isset($existing[$testId]) || isset($kept[$testId])) {
                continue;
            }
            $this->db->whereEq('tb_test_id', (int) $testId);
            $this->db->whereEq('tb_id', $tbId);
            if (!$this->db->delete('tb_tests')) {
                throw new RuntimeException("Could not delete test $testId on TB sample $tbId");
            }
        }
    }

    /**
     * Save the microscopy rows a single-result form posted (testResult[], actualNo[]).
     *
     * Each slot the page drew posts the id of the row it showed (microscopyTestId[],
     * blank for an empty slot): a changed slot updates its row, a slot the user
     * emptied deletes it, and a filled empty slot adds a row -- unless a row with the
     * same number and result is already there, as when a form is posted twice. A row
     * no slot names -- past the slots the page drew, added while it was open, or
     * another lab's -- is left alone, as is a slot whose row is no longer on the
     * sample. Rows posted back unchanged are not touched: an unchanged row the API
     * client sent stays the client's, so its next post matches it instead of adding
     * it again. The forms used to delete every row and insert all their slots, blank
     * ones included.
     *
     * A page from before the ids ($testIds null) cannot say which row a slot showed,
     * so it only adds rows to a sample that has none; the rows already there are left
     * as they are.
     *
     * Call inside the caller's transaction. Throws when a row cannot be written.
     *
     * Returns how many filled slots named a row that is gone -- removed by a retest or a
     * sync while the page was open. Those values are not saved: bringing the row back
     * could revive an attempt the lab just replaced, so the caller tells the user instead.
     *
     * @param array<array-key, mixed>      $results   The posted testResult[].
     * @param array<array-key, mixed>      $actualNos The posted actualNo[].
     * @param array<array-key, mixed>|null $testIds   The posted microscopyTestId[], null when not posted.
     * @return int Filled slots not saved because their row is gone.
     */
    public function saveMicroscopyRows(
        int $tbId,
        array $results,
        array $actualNos,
        mixed $labId,
        ?array $testIds = null
    ): int {
        if ($tbId <= 0) {
            throw new RuntimeException('Cannot save TB tests without a sample');
        }
        // Acting as one lab, another lab's rows are that lab's: the form neither reads,
        // changes nor deletes them. A row the form adds belongs to the lab acting, not
        // to a lab the sample was referred from.
        $general = ContainerRegistry::get(CommonService::class);
        $ownLabId = $general->getOwnLabId();
        $labScope = $general->labScopeWhere('');
        $existing = $this->db->rawQuery(
            'SELECT * FROM tb_tests WHERE tb_id = ?' . ($labScope !== '' ? " AND $labScope" : '')
                . ' ORDER BY tb_test_id',
            [$tbId]
        ) ?: [];
        $existing = self::microscopyRowsForLab($existing);
        if ($testIds === null) {
            if ($existing !== []) {
                return 0;
            }
            $testIds = [];
        }
        $byId = array_column($existing, null, 'tb_test_id');
        $newRowLabId = $ownLabId ?? (empty($labId) ? null : $labId);
        $actualNos = array_values($actualNos);
        $testIds = array_map(
            static fn($id): string => is_scalar($id) ? trim((string) $id) : '',
            array_values($testIds)
        );

        $claimed = [];
        $notSaved = 0;
        foreach (array_values($results) as $slot => $result) {
            $result = is_scalar($result) ? trim((string) $result) : '';
            $actualNo = is_scalar($actualNos[$slot] ?? null) ? trim((string) $actualNos[$slot]) : '';
            $testId = $testIds[$slot] ?? '';
            if ($testId !== '') {
                if (!isset($byId[$testId])) {
                    if ($result !== '' || $actualNo !== '') {
                        $notSaved++;
                    }
                    continue;
                }
                $row = $byId[$testId];
                $claimed[$testId] = true;
            } else {
                if ($result === '' && $actualNo === '') {
                    continue;
                }
                $row = null;
                foreach ($existing as $candidate) {
                    $candidateId = (string) $candidate['tb_test_id'];
                    if (
                        !isset($claimed[$candidateId]) && !in_array($candidateId, $testIds, true)
                        && (string) ($candidate['actual_no'] ?? '') === $actualNo
                        && (string) ($candidate['test_result'] ?? '') === $result
                    ) {
                        $claimed[$candidateId] = true;
                        continue 2;
                    }
                }
            }

            if ($row === null) {
                $written = $this->db->insert('tb_tests', [
                    'tb_id' => $tbId,
                    'lab_id' => $newRowLabId,
                    'actual_no' => $actualNo === '' ? null : $actualNo,
                    'test_result' => $result === '' ? null : $result,
                    'updated_datetime' => DateUtility::getCurrentDateTime(),
                ]);
            } elseif ($result === '' && $actualNo === '') {
                $this->db->whereEq('tb_test_id', (int) $row['tb_test_id']);
                $written = $this->db->delete('tb_tests');
            } elseif (
                $result !== (string) ($row['test_result'] ?? '')
                || $actualNo !== (string) ($row['actual_no'] ?? '')
            ) {
                $this->db->whereEq('tb_test_id', (int) $row['tb_test_id']);
                $written = $this->db->update('tb_tests', [
                    // A row the lab changed is the lab's.
                    'lab_id' => $row['lab_id'] ?? $newRowLabId,
                    'actual_no' => $actualNo === '' ? null : $actualNo,
                    'test_result' => $result === '' ? null : $result,
                    'updated_datetime' => DateUtility::getCurrentDateTime(),
                ]);
            } else {
                continue;
            }
            if (!$written) {
                throw new RuntimeException("Could not save a test on TB sample $tbId: " . $this->db->getLastError());
            }
        }
        return $notSaved;
    }

    /** The warning for microscopy results saveMicroscopyRows() could not save; '' when none. */
    public static function microscopyNotSavedMessage(int $notSaved): string
    {
        if ($notSaved <= 0) {
            return '';
        }
        if ($notSaved === 1) {
            return _translate(
                '1 microscopy result was not saved because it was removed from this sample'
                    . ' while the form was open (for example by a retest).'
                    . ' Open the sample again to check the microscopy results.'
            );
        }
        return sprintf(_translate(
            '%d microscopy results were not saved because they were removed from this sample'
                . ' while the form was open (for example by a retest).'
                . ' Open the sample again to check the microscopy results.'
        ), $notSaved);
    }

    /**
     * The microscopy rows a single-result form shows and may change: acting as one lab,
     * that lab's rows and the unassigned ones, never another lab's.
     *
     * @param list<array<string, mixed>> $rows tb_tests rows, oldest first.
     * @return list<array<string, mixed>>
     */
    public static function microscopyRowsForLab(array $rows): array
    {
        $ownLabId = ContainerRegistry::get(CommonService::class)->getOwnLabId();
        return array_values(array_filter(
            $rows,
            static fn(array $row): bool => $ownLabId === null || empty($row['lab_id'])
                || (int) $row['lab_id'] === $ownLabId
        ));
    }

    /**
     * A microscopy slot's options, with the row's stored result added when the
     * form's list does not offer it, so the page shows it and posts it back.
     *
     * @param array<string, string> $options
     * @return array<string, string>
     */
    public static function microscopyOptions(array $options, mixed $stored): array
    {
        $stored = is_scalar($stored) ? trim((string) $stored) : '';
        if ($stored !== '' && !array_key_exists($stored, $options)) {
            $options[$stored] = $stored;
        }
        return $options;
    }

    /**
     * The sample's latest test: the one with the latest tested date, or when none has
     * been tested yet, the last one added. Empty when the sample has no tests.
     *
     * @return array<string, mixed>
     */
    public function latestTest(int $tbId): array
    {
        return $this->db->rawQueryOne(
            'SELECT * FROM tb_tests WHERE tb_id = ?
                ORDER BY sample_tested_datetime IS NULL, sample_tested_datetime DESC, tb_test_id DESC
                LIMIT 1',
            [$tbId]
        ) ?: [];
    }

    /**
     * Save the test results an API client sent for one sample.
     *
     * The client knows nothing of tb_tests ids, only the test number (actualNo) and
     * its result, and its rows carry no lab. A result for a number it sent before
     * updates that row; a new one is added, and a result it already sent without a
     * number is not added twice. Rows with a lab -- the ones the lab entered or an
     * analyzer imported -- are never matched, changed or deleted: a client
     * re-posting its whole dataset used to wipe them on every post.
     *
     * @param array<array-key, mixed> $testResults The payload's testResults.
     */
    public function saveApiTests(int $tbId, array $testResults): void
    {
        if ($tbId <= 0) {
            return;
        }
        $existing = $this->db->rawQuery(
            'SELECT * FROM tb_tests WHERE tb_id = ? AND lab_id IS NULL ORDER BY tb_test_id',
            [$tbId]
        ) ?: [];

        $posted = [];
        foreach ($testResults as $test) {
            $result = is_array($test) ? trim((string) ($test['testResult'] ?? '')) : '';
            if ($result !== '') {
                $posted[] = ['actualNo' => trim((string) ($test['actualNo'] ?? '')), 'result' => $result];
            }
        }

        // Pair each posted test with a stored row: by number, then an unnumbered
        // test by its result, then any unnumbered test left over with an unnumbered
        // row left over, in order -- that is a changed result. A stored row answers
        // for one posted test at most, so two tests with the same result stay two.
        $pairs = array_fill(0, count($posted), null);
        $isUnnumbered = static fn(array $row): bool => (string) ($row['actual_no'] ?? '') === '';
        $passes = [
            static fn(array $test, array $row): bool => $test['actualNo'] !== ''
                && (string) $row['actual_no'] === $test['actualNo'],
            static fn(array $test, array $row): bool => $test['actualNo'] === '' && $isUnnumbered($row)
                && (string) $row['test_result'] === $test['result'],
            static fn(array $test, array $row): bool => $test['actualNo'] === '' && $isUnnumbered($row),
        ];
        foreach ($passes as $matches) {
            foreach ($posted as $i => $test) {
                if ($pairs[$i] !== null) {
                    continue;
                }
                foreach ($existing as $key => $row) {
                    if ($matches($test, $row)) {
                        $pairs[$i] = $row;
                        unset($existing[$key]);
                        break;
                    }
                }
            }
        }

        foreach ($posted as $i => $test) {
            $match = $pairs[$i];
            if ($match === null) {
                $row = [
                    'tb_id' => $tbId,
                    'actual_no' => $test['actualNo'] === '' ? null : $test['actualNo'],
                    'test_result' => $test['result'],
                    'updated_datetime' => DateUtility::getCurrentDateTime(),
                ];
                if (!$this->db->insert('tb_tests', $row)) {
                    throw new RuntimeException('Could not save a TB test: ' . $this->db->getLastError());
                }
            } elseif ((string) $match['test_result'] !== $test['result']) {
                $this->db->whereEq('tb_test_id', (int) $match['tb_test_id']);
                $written = $this->db->update('tb_tests', [
                    'test_result' => $test['result'],
                    'updated_datetime' => DateUtility::getCurrentDateTime(),
                ]);
                if (!$written) {
                    throw new RuntimeException('Could not save a TB test: ' . $this->db->getLastError());
                }
            }
        }
    }

    /**
     * The form_tb columns that describe the sample's latest test. Empty when the
     * sample has no tests, and without the received date when that test has none:
     * the caller leaves what is missing as it is on the sample.
     *
     * @return array<string, mixed>
     */
    public function latestTestColumns(int $tbId): array
    {
        return self::sampleColumnsOf($this->latestTest($tbId));
    }

    /**
     * @param array<string, mixed> $test A tb_tests row, or [] for none.
     * @return array<string, mixed>
     */
    public static function sampleColumnsOf(array $test): array
    {
        if ($test === []) {
            return [];
        }
        $columns = [
            'sample_tested_datetime' => $test['sample_tested_datetime'] ?? null,
            'tested_by' => $test['tested_by'] ?? null,
            'result_reviewed_by' => $test['result_reviewed_by'] ?? null,
            'result_reviewed_datetime' => $test['result_reviewed_datetime'] ?? null,
            'result_approved_by' => $test['result_approved_by'] ?? null,
            'result_approved_datetime' => $test['result_approved_datetime'] ?? null,
        ];
        // A test without a received date says nothing about when the sample arrived.
        if (!empty($test['sample_received_at_lab_datetime'])) {
            $columns['sample_received_at_lab_datetime'] = $test['sample_received_at_lab_datetime'];
        }
        return $columns;
    }

    private static function dateTime(mixed $value): ?string
    {
        return DateUtility::isoDateFormat($value, true);
    }
}
