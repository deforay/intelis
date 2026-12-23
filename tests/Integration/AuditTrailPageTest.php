<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\AuditArchiveService;
use App\Services\AuditTrailViewService;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use ZipArchive;

/**
 * The Audit Trail page when one Sample ID belongs to samples of several labs.
 *
 * The page took the first sample with the ID typed, whichever lab it was from,
 * so a lab's history was shown under another lab's sample, or not at all. It
 * also said "no records" for a history file it was not allowed to read.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class AuditTrailPageTest extends TestCase
{
    private const PAGE = '/admin/monitoring/audit-trail.php';
    private const CODE = 'VL1026-SHARED';
    private const LAB = 5;
    private const OTHER_LAB = 6;
    private const SESSION = ['userName' => 'Test User', 'roleCode' => 'AD', 'privileges' => [], 'menuItems' => [],
        'landingPage' => '/dashboard/index.php', 'roleId' => 1, 'userId' => 'u1', 'accessType' => 'testing-lab',
        'modules' => ['vl' => 'vl', 'eid' => 'eid'], 'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test'];

    /** Part of every unique_id here, so tearDown finds the files. */
    private string $run = '';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        // The footer loads the shared scripts from WEB_ROOT, which is empty in tests.
        if (!is_dir(WEB_ROOT . '/assets/js')) {
            mkdir(WEB_ROOT . '/assets/js', 0777, true);
        }
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }
        $db = LegacyAppHarness::boot(TestRun::database('intelis_audit_trail_page_test'), [
            's_app_menu', 'track_api_requests', 'privileges', 'roles', 'roles_privileges_map', 'user_details',
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'audit_log', 'facility_details',
            'r_sample_status', 'r_vl_sample_type', 'r_vl_sample_rejection_reasons', 'batch_details', 'form_vl',
            'form_eid', 'r_eid_sample_type', 'r_eid_sample_rejection_reasons', 'r_vl_test_reasons',
            'instrument_machines', 'instruments', 's_lis_remote_commands',
        ], ['modules' => ['vl' => true, 'eid' => true]]);
        LegacyAppHarness::seedDefaults('global_config');
        LegacyAppHarness::seedDefaults('r_sample_status');
        $db->insert('system_config', ['display_name' => 'Type', 'name' => 'sc_user_type', 'value' => 'remoteuser']);
        $db->insert('user_details', ['user_id' => 'tech-1', 'user_name' => 'Tech One']);
        foreach ([self::LAB => 'Lab Alpha', self::OTHER_LAB => 'Lab Beta', 11 => 'Clinic'] as $id => $name) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => $name, 'facility_type' => $id === 11 ? 1 : 2,
                'status' => 'active',
            ]);
        }
        $this->run = 'audit-page-' . bin2hex(random_bytes(6));
        // The other lab's sample has the lower id, so a first match would take it.
        $this->sample(1, self::OTHER_LAB, self::CODE, 'R-BETA');
        $this->sample(2, self::LAB, self::CODE, 'R-ALPHA');
    }

    protected function tearDown(): void
    {
        if (!LegacyAppHarness::configured()) {
            return;
        }
        LegacyAppHarness::shutdown();
        foreach (glob(VAR_PATH . "/audit-trail/{vl,eid}/{$this->run}*", GLOB_BRACE) ?: [] as $file) {
            chmod($file, 0600);
            MiscUtility::deleteFile($file);
        }
        MiscUtility::deleteFile(VAR_PATH . '/audit-trail/vl/1999-01.zip');
        MiscUtility::deleteFile(VAR_PATH . '/audit-trail/recency/1999-01.zip');
    }

    private function sample(int $id, ?int $lab, string $code, ?string $remoteCode): void
    {
        LegacyAppHarness::db()->insert('form_vl', [
            'vl_sample_id' => $id, 'unique_id' => $this->uid($id), 'sample_code' => $code,
            'remote_sample_code' => $remoteCode, 'lab_id' => $lab, 'facility_id' => 11, 'result_status' => 7,
            'result' => "result-$id",
        ]);
    }

    private function uid(int $id): string
    {
        return "{$this->run}-$id";
    }

    /** @param array<string, mixed> $row */
    private function log(int $id, int $revision, array $row): void
    {
        LegacyAppHarness::db()->insert('audit_log', [
            'form_table' => 'form_vl', 'record_id' => (string) $id, 'revision' => $revision,
            'action' => $revision === 1 ? 'insert' : 'update', 'dt_datetime' => "2026-11-04 10:0$revision:00",
            'row_data' => json_encode(['unique_id' => $this->uid($id)] + $row),
        ]);
    }

    /** Two revisions: the result comes in, and the status moves from 6 to 7. */
    private function logTwoRevisions(int $id, string $result): void
    {
        $this->log($id, 1, ['result' => '', 'result_status' => 6]);
        $this->log($id, 2, ['result' => $result, 'result_status' => 7, 'tested_by' => 'tech-1']);
    }

    private static function view(): AuditTrailViewService
    {
        return ContainerRegistry::get(AuditTrailViewService::class);
    }

    private static function archive(): AuditArchiveService
    {
        return ContainerRegistry::get(AuditArchiveService::class);
    }

    /** @param array<string, string> $post */
    private function open(array $post, array $session = []): string
    {
        $answer = LegacyAppHarness::runPageInProcess(
            self::PAGE,
            $post + ['testType' => 'vl', 'sampleCode' => self::CODE],
            $session + self::SESSION
        );
        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertStringContainsString('</html>', $answer['body'], 'the whole page is there');

        return $answer['body'];
    }

    public function testAnIdSeveralLabsUseAsksWhichSampleToOpen(): void
    {
        $this->logTwoRevisions(1, 'beta-history');
        $this->logTwoRevisions(2, 'alpha-history');

        $page = $this->open([]);

        self::assertStringContainsString('id="sampleChooser"', $page);
        foreach (['Lab Alpha', 'Lab Beta', $this->uid(1), $this->uid(2)] as $shown) {
            self::assertStringContainsString($shown, $page);
        }
        self::assertStringNotContainsString('id="sampleSummary"', $page, 'no sample is opened by guess');
    }

    public function testTheChosenSampleShowsItsOwnHistory(): void
    {
        $this->logTwoRevisions(1, 'beta-history');
        $this->logTwoRevisions(2, 'alpha-history');

        $page = $this->open(['uniqueId' => $this->uid(2)]);

        self::assertStringContainsString('alpha-history', $page);
        self::assertStringNotContainsString('beta-history', $page);
        self::assertStringContainsString('id="sampleChooser"', $page, 'the other sample is still one click away');
    }

    public function testARemoteIdOpensItsOnlySampleAtOnce(): void
    {
        $this->logTwoRevisions(2, 'alpha-history');

        $page = $this->open(['sampleCode' => 'R-ALPHA']);

        self::assertStringContainsString('alpha-history', $page);
        self::assertStringNotContainsString('id="sampleChooser"', $page);
        self::assertStringContainsString('Tech One', $page);
        self::assertStringContainsString('Accepted (7)', $page, 'a status shows its name, not only its number');
    }

    public function testWithoutATestTypeEveryTestIsSearched(): void
    {
        LegacyAppHarness::db()->insert('form_eid', [
            'eid_id' => 9, 'unique_id' => $this->uid(9), 'sample_code' => self::CODE, 'lab_id' => self::LAB,
            'facility_id' => 11, 'result_status' => 7, 'result' => 'negative',
        ]);
        LegacyAppHarness::db()->insert('audit_log', [
            'form_table' => 'form_eid', 'record_id' => '9', 'revision' => 1, 'action' => 'insert',
            'dt_datetime' => '2026-11-04 10:00:00',
            'row_data' => json_encode(['unique_id' => $this->uid(9), 'result' => 'eid-history']),
        ]);

        $list = $this->open(['testType' => '']);
        $opened = $this->open(['testType' => '', 'uniqueId' => $this->uid(9)]);
        $vlOnly = $this->open(['testType' => 'vl']);

        foreach ([1, 2, 9] as $id) {
            self::assertStringContainsString('data-unique-id="' . $this->uid($id) . '"', $list);
        }
        self::assertStringContainsString('eid-history', $opened);
        self::assertStringNotContainsString($this->uid(9), $vlOnly, 'a chosen test still narrows the search');
    }

    /** Recency and Viral Load share a table; the sample must not be listed twice. */
    public function testTwoTestsOnOneTableListASampleOnce(): void
    {
        LegacyAppHarness::withSession(['roleId' => 1]);

        self::assertCount(1, self::view()->findSamples(['vl', 'recency'], 'R-ALPHA'));
    }

    public function testAnExternalIdIsSearchedWhenTheOtherIdsFindNothing(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE form_vl SET external_sample_code = 'EXT-1' WHERE vl_sample_id = 2");
        LegacyAppHarness::withSession(['roleId' => 1]);

        self::assertSame(
            [$this->uid(2)],
            array_column(self::view()->findSamples(['vl', 'eid'], 'EXT-1'), 'unique_id')
        );
    }

    public function testAUniqueIdThatDoesNotHaveTheIdTypedOpensNothing(): void
    {
        $this->sample(3, self::LAB, 'VL-UNRELATED', null);
        $this->logTwoRevisions(3, 'unrelated-history');

        $page = $this->open(['uniqueId' => $this->uid(3)]);

        self::assertStringNotContainsString('unrelated-history', $page);
        self::assertStringNotContainsString('id="sampleSummary"', $page);
    }

    public function testAHistoryFileThatCannotBeReadIsNotCalledNoHistory(): void
    {
        $this->logTwoRevisions(2, 'alpha-history');
        self::archive()->archiveSample('vl', 2, self::CODE);
        $file = (string) self::archive()->resolveAuditFilePath('vl', $this->uid(2));
        file_put_contents($file, 'damaged');

        $page = $this->open(['sampleCode' => 'R-ALPHA']);

        self::assertStringContainsString('id="historyUnreadable"', $page);
        self::assertStringNotContainsString('id="noHistory"', $page);
        self::assertStringNotContainsString('damaged', $page);
    }

    public function testASampleWithNoHistorySaysSo(): void
    {
        $page = $this->open(['sampleCode' => 'R-ALPHA']);

        self::assertStringContainsString('id="noHistory"', $page);
        self::assertStringNotContainsString('id="historyUnreadable"', $page);
    }

    public function testAReasonForTestingIsNamed(): void
    {
        LegacyAppHarness::db()->insert('r_vl_test_reasons', ['test_reason_id' => 16, 'test_reason_name' => 'Routine']);

        self::assertSame(
            ['reason_for_vl_testing' => ['16' => 'Routine (16)']],
            self::view()->labels('vl', [['reason_for_vl_testing' => '16']])
        );
    }

    /** Two labs both have a machine 1. Naming the wrong one is worse than the number. */
    public function testAMachineIsNamedOnlyByItsOwnInstrument(): void
    {
        foreach (['inst-a' => 'Abbott A', 'inst-b' => 'Abbott B'] as $instrument => $name) {
            LegacyAppHarness::db()->insert('instruments', [
                'instrument_id' => $instrument, 'machine_name' => $name,
                'lab_id' => $instrument === 'inst-a' ? self::LAB : self::OTHER_LAB,
            ]);
            LegacyAppHarness::db()->insert('instrument_machines', [
                'instrument_id' => $instrument, 'config_machine_id' => 1, 'config_machine_name' => $name,
            ]);
        }
        // A second machine on the instrument, and one with the same name on another of the lab's.
        LegacyAppHarness::db()->insert('instrument_machines', [
            'instrument_id' => 'inst-b', 'config_machine_id' => 2, 'config_machine_name' => 'Abbott B two',
        ]);
        LegacyAppHarness::db()->insert('instruments', [
            'instrument_id' => 'inst-d', 'machine_name' => 'D', 'lab_id' => self::OTHER_LAB,
        ]);
        LegacyAppHarness::db()->insert('instrument_machines', [
            'instrument_id' => 'inst-d', 'config_machine_id' => 2, 'config_machine_name' => 'Abbott B two',
        ]);
        $labels = static fn(?string ...$instruments): array => self::view()->labels('vl', array_map(
            static fn(?string $id): array => ['import_machine_name' => '1', 'instrument_id' => $id],
            $instruments
        ));

        self::assertSame(['import_machine_name' => ['1' => 'Abbott B (1)']], $labels('inst-b', 'inst-b'));
        self::assertSame([], $labels('inst-a', 'inst-b'), 'one number, two machines');
        self::assertSame([], $labels(null), 'the instrument is not known');
        self::assertSame([], $labels('inst-c'), 'no such machine');
        self::assertSame(
            ['import_machine_name' => ['1' => 'Abbott B (1)']],
            array_intersect_key(self::view()->labels('vl', [
                ['import_machine_name' => '1', 'instrument_id' => '', 'lab_id' => (string) self::OTHER_LAB],
            ]), ['import_machine_name' => 0]),
            'saved without its instrument, the lab says which machine it is'
        );
        $machineTwo = static fn(array $row): ?string => self::view()->labels(
            'vl',
            [['import_machine_name' => '2'] + $row]
        )['import_machine_name']['2'] ?? null;
        self::assertSame('Abbott B two (2)', $machineTwo(['instrument_id' => 'inst-b']));
        self::assertNull($machineTwo(['lab_id' => (string) self::OTHER_LAB]), 'two machines with one name');
    }

    /** The row is unchanged by a delete, so the step has nothing else to show. */
    public function testADeletionIsNotHiddenAsTechnical(): void
    {
        $this->logTwoRevisions(2, 'Not detected');
        $row = ['result' => 'Not detected', 'result_status' => 7, 'tested_by' => 'tech-1'];
        $this->log(2, 3, $row);
        LegacyAppHarness::db()->rawQuery("UPDATE audit_log SET action = 'delete' WHERE revision = 3");

        self::assertStringContainsString(
            '<div class="audit-change"><strong>The sample was deleted.</strong></div>',
            $this->open(['uniqueId' => $this->uid(2)])
        );
    }

    public function testStoredTextIsNeverMarkupInThePage(): void
    {
        $this->log(2, 1, ['result' => '']);
        $this->log(2, 2, ['result' => '</script><img src=x onerror=alert(1)>']);

        $page = $this->open(['sampleCode' => 'R-ALPHA']);

        self::assertStringNotContainsString('<img src=x', $page);
        self::assertStringContainsString('&lt;img src=x', $page);
    }

    /** A typed result is saved with < as &lt;. Escaped as it was, the page showed "&lt; 40". */
    public function testASavedLessThanSignReadsAsOneEverywhere(): void
    {
        $this->log(2, 1, ['result' => '&lt; 40', 'sample_code' => self::CODE]);
        $this->log(2, 2, ['result' => '&lt; 20', 'sample_code' => self::CODE]);
        $this->log(2, 3, ['result' => '< 20', 'sample_code' => self::CODE]);
        LegacyAppHarness::db()->rawQuery("UPDATE form_vl SET result = '&lt; 20'");

        $page = $this->open(['uniqueId' => $this->uid(2)]);

        self::assertStringContainsString(
            '<span class="audit-old">&lt; 40</span> <span class="audit-new">&lt; 20</span>',
            $page
        );
        self::assertStringContainsString('<dd>&lt; 20</dd>', $page, 'the summary');
        self::assertStringContainsString('<td>&lt; 20</td>', $page, 'the current data and the list of samples');
        self::assertStringContainsString('\u0026lt; 40":"\u003C 40"', $page, 'Compare Versions');
        self::assertStringNotContainsString('&amp;lt;', $page, 'the stored form is never shown');
        // Revision 3 changed only the stored form, so it is hidden with the technical changes.
        self::assertMatchesRegularExpression(
            '/<div class="audit-change is-technical" data-column="result">.*?'
                . '&lt; 20 <em class="text-muted">\(same text, saved differently\)<\/em>/s',
            $page
        );
    }

    /** Shown by name alone, a change from one to the other looked like no change, and was hidden. */
    public function testAChangeBetweenTwoUsersWithOneNameIsShown(): void
    {
        LegacyAppHarness::db()->insert('user_details', ['user_id' => 'tech-2', 'user_name' => 'Tech One']);
        $this->log(2, 1, ['result' => '900', 'tested_by' => 'tech-1']);
        $this->log(2, 2, ['result' => '900', 'tested_by' => 'tech-2']);

        $page = $this->open(['uniqueId' => $this->uid(2)]);

        self::assertStringContainsString('<div class="audit-change " data-column="tested_by">', $page);
        self::assertStringContainsString(
            '<span class="audit-old">Tech One (tech-1)</span> <span class="audit-new">Tech One (tech-2)</span>',
            $page
        );
        self::assertStringNotContainsString('(same text, saved differently)', $page);
    }

    /** @return array<string, array{array<string, mixed>, list<int>}> session, the samples found */
    public static function viewers(): array
    {
        $cloudLab = ['roleId' => 2, 'accessType' => 'testing-lab', 'labId' => self::LAB];
        return [
            'cloud-LIS operator sees only their own lab' => [$cloudLab, [2]],
            'cloud-LIS operator with no lab sees nothing' => [['labId' => null] + $cloudLab, []],
            'cloud-LIS admin sees every lab' => [['roleId' => 1] + $cloudLab, [2, 1]],
            'STS user who works as no lab' => [['accessType' => 'collection-site'] + $cloudLab, [2, 1]],
        ];
    }

    /**
     * @param array<string, mixed> $session
     * @param list<int> $expected
     */
    #[DataProvider('viewers')]
    public function testWhoFindsWhichSamples(array $session, array $expected): void
    {
        // A sample with no lab must not match an operator with no lab.
        $this->sample(4, null, 'VL-NO-LAB', null);
        LegacyAppHarness::withSession($session);

        self::assertSame($expected, array_map(intval(...), array_column(
            self::view()->findSamples(['vl'], self::CODE),
            'record_id'
        )));
        self::assertCount(
            in_array(1, $expected, true) ? 1 : 0,
            self::view()->findSamples(['vl'], 'VL-NO-LAB')
        );
    }

    /** On a lab's own installation, the rule of its sample lists: its samples, and those no lab has yet. */
    public function testALabsOwnInstallationFindsWhatItsListsShow(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE system_config SET value = 'vluser' WHERE name = 'sc_user_type'");
        $this->sample(4, null, 'VL-NO-LAB', null);
        LegacyAppHarness::withSession(['roleId' => 2, 'labId' => self::LAB, 'instance' => ['type' => 'vluser']]);

        self::assertSame([$this->uid(2)], array_column(
            self::view()->findSamples(['vl'], self::CODE),
            'unique_id'
        ));
        self::assertCount(1, self::view()->findSamples(['vl'], 'VL-NO-LAB'));
    }

    public function testAnotherLabsSampleIsNotOpenedForACloudLisOperator(): void
    {
        $this->logTwoRevisions(1, 'beta-history');
        $this->logTwoRevisions(2, 'alpha-history');

        $page = $this->open(
            ['uniqueId' => $this->uid(1)],
            ['roleId' => 2, 'labId' => self::LAB, 'privileges' => [self::PAGE => self::PAGE]]
        );

        self::assertStringNotContainsString('beta-history', $page);
        self::assertStringNotContainsString('Lab Beta', $page);
    }

    /** The other sample's changes stay queued: opening one sample files that one only. */
    public function testOpeningASampleFilesThatSampleAndNotTheFirstWithItsCode(): void
    {
        $this->logTwoRevisions(1, 'beta-history');
        $this->logTwoRevisions(2, 'alpha-history');

        self::archive()->archiveSample('vl', 2, self::CODE);

        self::assertSame(['1', '1'], array_column(
            LegacyAppHarness::db()->rawQuery('SELECT record_id FROM audit_log ORDER BY id'),
            'record_id'
        ));
        self::assertSame(
            ['', 'alpha-history'],
            array_column(self::view()->history('vl', $this->uid(2))['rows'], 'result')
        );
    }

    /** The nightly drain runs as root. A file only its owner can read is closed to the web server. */
    /** @param list<string> $supports The commands the lab says it can run. */
    private static function labChecksIn(array $supports): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE facility_details SET facility_attributes = JSON_OBJECT('capabilities',
                JSON_OBJECT('commandPlane', true, 'supports', CAST(? AS JSON)), 'capabilitiesSeenAt', ?)
              WHERE facility_id = ?",
            [json_encode($supports), date('c'), self::LAB]
        );
    }

    /** @param list<array<string, mixed>> $samples What the lab answered. */
    private static function askedLab(int $n, int $lab, string $code, string $status, array $samples = []): void
    {
        LegacyAppHarness::db()->insert('s_lis_remote_commands', [
            'command_id' => "c-$n", 'lab_id' => $lab, 'command' => 'sample-history', 'status' => $status,
            'nonce' => "n-$n", 'params' => json_encode(['testType' => 'vl', 'codes' => [$code]]),
            'requested_at' => "2026-12-0$n 09:00:00",
            'completed_at' => $status === 'completed' ? "2026-12-0$n 09:10:00" : null,
            'result' => $samples === [] ? null : json_encode(['samples' => $samples]),
        ]);
    }

    /** @return array<string, mixed> */
    private static function heldByLab(string $code, string $remoteCode, string $result): array
    {
        return ['sampleCode' => $code, 'remoteSampleCode' => $remoteCode, 'versions' => [
            ['replacedOn' => null, 'replacedBy' => null, 'fields' => ['result' => $result]],
        ]];
    }

    public function testTheLabsLastAnswerIsShownForThisSampleOnly(): void
    {
        self::labChecksIn(['sample-history']);
        self::askedLab(1, self::LAB, 'R-ALPHA', 'completed', [self::heldByLab(self::CODE, 'R-ALPHA', 'older-answer')]);
        self::askedLab(2, self::LAB, 'R-ALPHA', 'completed', [
            self::heldByLab(self::CODE, 'R-ALPHA', 'newest-answer'),
            self::heldByLab('VL-ELSE', 'R-ELSE', 'other-sample'),
            self::heldByLab(self::CODE, 'R-TWIN', 'same-lab-code'),
            self::heldByLab(self::CODE, '', 'no-sts-code'),
            self::heldByLab('VL-ELSE', 'R-ALPHA', 'same-sts-code'),
        ]);
        self::askedLab(3, self::OTHER_LAB, 'R-ALPHA', 'completed', [
            self::heldByLab(self::CODE, 'R-ALPHA', 'other-lab'),
        ]);
        self::askedLab(4, self::LAB, 'R-ALPHA', 'failed');

        $page = $this->open(['uniqueId' => $this->uid(2)]);

        self::assertStringContainsString('newest-answer', $page);
        self::assertStringContainsString('id="labCopyAsk"', $page);
        self::assertStringContainsString('id="labCopyFailed"', $page);
        $others = ['older-answer', 'other-sample', 'same-lab-code', 'no-sts-code', 'same-sts-code', 'other-lab'];
        foreach ($others as $notThis) {
            self::assertStringNotContainsString($notThis, $page);
        }
    }

    public function testASampleTheLabHasNoStsCodeForIsFoundByItsLabCode(): void
    {
        self::askedLab(1, self::LAB, 'R-ALPHA', 'completed', [
            self::heldByLab('VL-ELSE', '', 'other-sample'),
            self::heldByLab(self::CODE, '', 'found-by-lab-code'),
        ]);

        $page = $this->open(['uniqueId' => $this->uid(2)]);

        self::assertStringContainsString('found-by-lab-code', $page);
        self::assertStringNotContainsString('other-sample', $page);
    }

    public function testWhileTheLabIsAskedItIsNotAskedAgain(): void
    {
        self::labChecksIn(['sample-history']);
        self::askedLab(1, self::LAB, 'R-ALPHA', 'pending');

        $page = $this->open(['uniqueId' => $this->uid(2)]);

        self::assertStringContainsString('id="labCopyWaiting"', $page);
        self::assertStringNotContainsString('id="labCopyAsk"', $page);
    }

    public function testALabThatCannotAnswerIsNotAsked(): void
    {
        self::labChecksIn(['ping']);
        $older = $this->open(['uniqueId' => $this->uid(2)]);
        self::assertStringContainsString('must be updated', $older);
        self::assertStringNotContainsString('id="labCopyAsk"', $older);

        // The other lab has never checked in.
        $silent = $this->open(['uniqueId' => $this->uid(1)]);
        self::assertStringContainsString('has not checked in', $silent);
        self::assertStringNotContainsString('id="labCopyAsk"', $silent);
    }

    public function testAUserWhoMayNotQueueCommandsReadsAnAnswerButCannotAsk(): void
    {
        self::labChecksIn(['sample-history']);
        $session = ['roleId' => 2, 'accessType' => 'collection-site', 'privileges' => [self::PAGE => self::PAGE]];
        self::assertStringNotContainsString('id="labCopy"', $this->open(['uniqueId' => $this->uid(2)], $session));

        self::askedLab(1, self::LAB, 'R-ALPHA', 'completed', [self::heldByLab(self::CODE, 'R-ALPHA', 'the-answer')]);
        $page = $this->open(['uniqueId' => $this->uid(2)], $session);

        self::assertStringContainsString('the-answer', $page);
        self::assertStringNotContainsString('id="labCopyAsk"', $page);
    }

    public function testALabsOwnInstallationHasNobodyToAsk(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE system_config SET value = 'vluser' WHERE name = 'sc_user_type'");

        $page = $this->open(['uniqueId' => $this->uid(2)], ['instance' => ['type' => 'vluser']]);

        self::assertStringNotContainsString('id="labCopy"', $page);
    }

    public function testAHistoryFileIsOpenToItsGroupAndToNobodyElse(): void
    {
        $this->logTwoRevisions(2, 'alpha-history');

        self::archive()->runFromAuditLog();

        $file = (string) self::archive()->resolveAuditFilePath('vl', $this->uid(2));
        clearstatcache();
        self::assertSame(0660, fileperms($file) & 0777, sprintf('%o', fileperms($file)));
    }

    public function testABundleThatCannotBeOpenedIsNotCalledNoHistory(): void
    {
        self::assertTrue(self::view()->history('vl', $this->uid(2))['readable']);
        MiscUtility::makeDirectory(VAR_PATH . '/audit-trail/vl');
        file_put_contents(VAR_PATH . '/audit-trail/vl/1999-01.zip', 'damaged');

        self::assertFalse(self::view()->history('vl', $this->uid(2))['readable']);
    }

    /** Recency files a Viral Load sample under its own folder. */
    public function testADamagedBundleDoesNotHideAGoodOneInAnotherFolder(): void
    {
        foreach (['vl', 'recency'] as $folder) {
            MiscUtility::makeDirectory(VAR_PATH . "/audit-trail/$folder");
        }
        file_put_contents(VAR_PATH . '/audit-trail/vl/1999-01.zip', 'damaged');
        $zip = new ZipArchive();
        $zip->open(VAR_PATH . '/audit-trail/recency/1999-01.zip', ZipArchive::CREATE);
        $zip->addFromString($this->uid(2) . '.csv.gz', (string) gzencode("action,revision,result\ninsert,1,kept\n"));
        $zip->close();

        self::assertSame(['kept'], array_column(self::view()->history('vl', $this->uid(2))['rows'], 'result'));
    }

    public function testASampleInAMonthBundleStillShowsItsHistory(): void
    {
        $this->logTwoRevisions(2, 'alpha-history');
        self::archive()->runFromAuditLog();
        $file = (string) self::archive()->resolveAuditFilePath('vl', $this->uid(2));
        $zip = new ZipArchive();
        $zip->open(dirname($file) . '/1999-01.zip', ZipArchive::CREATE);
        $zip->addFile($file, basename($file));
        $zip->close();
        unlink($file);

        $history = self::view()->history('vl', $this->uid(2));

        self::assertTrue($history['readable']);
        self::assertSame(['', 'alpha-history'], array_column($history['rows'], 'result'));
    }
}
