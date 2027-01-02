<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The patient search on the VL, EID, CD4 and Custom Tests request forms. It
 * finds earlier requests by patient ID or name at every clinic and lab, because
 * patients move. Requests with encrypted patient details stay within the user's
 * facilities, and on cloud-LIS the user's lab.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PatientSearchModalTest extends TestCase
{
    private const DATABASE = 'intelis_patient_search_modal_test';
    private const KEY = 'abcdefghijklmnopqrstuvwxyz012345';

    /** A testing-lab user of lab 10 on the STS, mapped to facilities 1 and 2. */
    private const array LAB_10_OPERATOR = [
        'userId' => 'u', 'userName' => 'User', 'roleId' => 2, 'instance' => ['type' => 'remoteuser'],
        'accessType' => 'testing-lab', 'labId' => 10, 'facilityMap' => '1,2',
    ];

    /** Module => [page, table, id column, name column, search parameter]. */
    private const array MODULES = [
        'vl' => ['/vl/requests/patient-modal.php', 'form_vl', 'vl_sample_id', 'patient_first_name', 'artNo'],
        'eid' => ['/eid/requests/patient-modal.php', 'form_eid', 'eid_id', 'child_name', 'id'],
        'cd4' => ['/cd4/requests/patient-modal.php', 'form_cd4', 'cd4_id', 'patient_first_name', 'artNo'],
        'generic-tests' => [
            '/generic-tests/requests/patient-modal.php', 'form_generic', 'sample_id', 'patient_first_name', 'artNo',
        ],
        'covid-19' => ['/covid-19/requests/patient-modal.php', 'form_covid19', 'covid19_id', 'patient_name', 'artNo'],
        'tb' => ['/tb/requests/patient-modal.php', 'form_tb', 'tb_id', 'patient_name', 'artNo'],
    ];

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function modules(): iterable
    {
        foreach (array_keys(self::MODULES) as $module) {
            yield $module => [$module];
        }
    }

    private function search(
        string $module,
        string $term,
        string $extraName = '',
        ?string $patientProvince = null,
        array $extraRow = [],
        array $encrypted = [],
        bool $answerOnly = false,
        array $session = [],
        bool $mother = false,
        int $oldImports = 0
    ): string {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        [$page, $table, $idColumn, $nameColumn, $parameter] = self::MODULES[$module];
        $parameter = $mother ? 'motherId' : $parameter;
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'facility_details', 'geographical_divisions',
            'r_sample_status', $table,
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->insert('r_sample_status', ['status_id' => 6, 'status_name' => 'Received at lab']);
        foreach ([1 => 'Clinic One', 3 => 'Clinic Three'] as $id => $name) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => $name, 'facility_type' => 1, 'status' => 'active',
            ]);
        }
        // id => [facility, lab, first name]
        $rows = [
            1 => [1, 10, 'Asha-own-lab'],
            2 => [1, null, 'Asha-no-lab-yet'],
            3 => [1, 20, 'Asha-other-lab'],
            4 => [3, 10, 'Asha-other-facility'],
            5 => [1, 10, 'Bina-not-searched'],
        ];
        foreach ($encrypted as $id) {
            $rows[$id + 10] = [$rows[$id][0], $rows[$id][1], str_replace('Asha', 'Asha-secret', $rows[$id][2])];
        }
        if ($extraName !== '') {
            $rows[6] = [1, 10, $extraName];
        }
        foreach ($rows as $id => [$facility, $lab, $name]) {
            $row = [
                $idColumn => $id, 'unique_id' => "$module-$id", 'vlsm_instance_id' => 'test',
                'facility_id' => $facility, 'lab_id' => $lab, $nameColumn => $name,
                'sample_collection_date' => '2026-11-01 00:00:00', 'is_encrypted' => $id > 10 ? 'yes' : 'no',
            ];
            if ($table !== 'form_eid') {
                $row['result_status'] = 6;
            }
            if ($table === 'form_generic') {
                $row['request_created_by'] = 'u';
            }
            $db->insert($table, $row);
        }
        if ($extraRow !== []) {
            $db->insert('global_config', ['display_name' => 'Key', 'name' => 'key', 'value' => self::KEY]);
            $db->insert($table, $extraRow + [
                $idColumn => 7, 'unique_id' => "$module-7", 'vlsm_instance_id' => 'test',
                'facility_id' => 1, 'lab_id' => 10, 'sample_collection_date' => '2026-11-01 00:00:00',
            ] + ($table === 'form_generic' ? ['request_created_by' => 'u'] : []));
        }

        for ($id = 101; $id <= 100 + $oldImports; $id++) {
            $db->insert($table, [
                $idColumn => $id, 'unique_id' => "$module-$id", 'vlsm_instance_id' => 'test', 'result_status' => 6,
                'facility_id' => 1, 'lab_id' => 10, $nameColumn => 'Asha-old-import',
                'sample_collection_date' => '2019-01-01 00:00:00',
            ]);
        }

        if ($patientProvince !== null) {
            $db->insert('geographical_divisions', [
                'geo_id' => 7, 'geo_name' => 'Home Province', 'geo_parent' => 0, 'geo_status' => 'active',
            ]);
            $db->rawQuery("UPDATE $table SET patient_province = ?", [$patientProvince]);
        }

        LegacyAppHarness::withSession(self::LAB_10_OPERATOR);
        if ($answerOnly) {
            $answer = str_replace('patient-modal.php', 'search-patients.php', $page);
            return trim(LegacyAppHarness::runPageInProcess(
                $answer,
                [['motherId' => 'motherNo', 'id' => 'childIdNo'][$parameter] ?? 'artPatientNo' => $term],
                $session + self::LAB_10_OPERATOR
            )['body']);
        }
        $_GET = [$parameter => $term];
        $request = (new ServerRequestFactory())->createServerRequest('GET', $page)->withQueryParams($_GET)
            ->withHeader('User-Agent', 'intelis-tests')->withHeader('X-Forwarded-For', '127.0.0.1');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        return (string) $handler->handle($request)->getBody();
    }

    #[DataProvider('modules')]
    #[RunInSeparateProcess]
    public function testTheSearchFindsThePatientsOfEveryClinicAndLab(string $module): void
    {
        $page = $this->search($module, 'Asha');

        self::assertStringContainsString('Asha-own-lab', $page);
        self::assertStringContainsString('Asha-no-lab-yet', $page, 'a sample not yet at a lab');
        self::assertStringContainsString('Asha-other-lab', $page, 'a patient who was at another lab');
        self::assertStringContainsString('Asha-other-facility', $page, 'a patient who was at another clinic');
        self::assertStringNotContainsString('Bina-not-searched', $page, 'a patient who does not match stays out');
    }

    /** The search shows encrypted details in readable form, so they stay with the user's own clinics and lab. */
    #[DataProvider('modules')]
    #[RunInSeparateProcess]
    public function testEncryptedPatientsOfOtherClinicsAndLabsStayOut(string $module): void
    {
        // Request 1 is the user's own, 3 is at another lab, and 4 comes from another clinic
        $found = fn(string $name): string => $this->search($module, $name, encrypted: [1, 3, 4], answerOnly: true);

        self::assertSame('1', $found('Asha-secret-own-lab'));
        self::assertSame('0', $found('Asha-secret-other-lab'));
        self::assertSame('0', $found('Asha-secret-other-facility'));
        self::assertSame('1', $found('Asha-other-lab'), 'plain details are found');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> the session, and the name it must not find */
    public static function singleLimits(): iterable
    {
        yield 'a lab user, who has no list of clinics' => [['facilityMap' => null], 'Asha-secret-other-lab'];
        yield 'a clinic user, who has no lab' => [
            ['accessType' => 'collection-site', 'labId' => null], 'Asha-secret-other-facility',
        ];
    }

    /** @param array<string, mixed> $session */
    #[DataProvider('singleLimits')]
    #[RunInSeparateProcess]
    public function testEachLimitAloneKeepsEncryptedPatientsOut(array $session, string $hidden): void
    {
        $found = fn(string $name): string
            => $this->search('vl', $name, encrypted: [1, 3, 4], answerOnly: true, session: $session);

        self::assertSame('1', $found('Asha-secret-own-lab'));
        self::assertSame('0', $found($hidden));
    }

    private const array SURNAME_COLUMNS = [
        'vl' => 'patient_last_name', 'cd4' => 'patient_last_name', 'generic-tests' => 'patient_last_name',
        'eid' => 'child_surname', 'covid-19' => 'patient_surname', 'tb' => 'patient_surname',
    ];

    /** Staff type a full name. Each word can be in another field, in any order. */
    #[DataProvider('modules')]
    #[RunInSeparateProcess]
    public function testAFullNameIsFoundInAnyOrder(string $module): void
    {
        $patient = [self::MODULES[$module][3] => 'Ada', self::SURNAME_COLUMNS[$module] => 'Lovelace']
            + ($module === 'eid' ? [] : ['result_status' => 6]);
        $search = fn(string $text, bool $answerOnly): string
            => $this->search($module, $text, extraRow: $patient, answerOnly: $answerOnly);

        self::assertStringContainsString('Lovelace', $search('ada  lovelace ', false));
        self::assertSame('1', $search('Lovelace Ada', true));
        self::assertSame('0', $search('Ada Asha', true), 'both words have to fit one patient');
        self::assertSame('0', $search('Lovelace Asha', true), 'also when the longer word fits');
    }

    /** @return iterable<string, array{string, string}> */
    public static function textsThatNameNobody(): iterable
    {
        $texts = ['nothing' => '', 'spaces' => '  ', 'any text' => '%', 'any letter' => 'Ash_-own-lab'];
        foreach (array_keys(self::MODULES) as $module) {
            foreach ($texts as $name => $text) {
                yield "$module, $name" => [$module, $text];
            }
        }
    }

    /** A search has to name a patient. It cannot list the patients of every lab. */
    #[DataProvider('textsThatNameNobody')]
    #[RunInSeparateProcess]
    public function testATextThatNamesNobodyListsNobody(string $module, string $text): void
    {
        self::assertSame('0', $this->search($module, $text, answerOnly: true));
        self::assertStringNotContainsString('onclick="getPatientDetails(', $this->search($module, $text));
    }

    /** @return iterable<string, array{string, string}> */
    public static function idsWithLiteralCharacters(): iterable
    {
        foreach (array_keys(self::MODULES) as $module) {
            yield "$module, percent" => [$module, 'P%77'];
            yield "$module, underscore" => [$module, 'P_77'];
        }
    }

    #[DataProvider('idsWithLiteralCharacters')]
    #[RunInSeparateProcess]
    public function testAPercentOrUnderscoreInAnIdIsFound(string $module, string $id): void
    {
        $idColumn = match ($module) {
            'vl', 'cd4' => 'patient_art_no',
            'eid' => 'child_id',
            default => 'patient_id',
        };
        $search = fn(string $saved, bool $answerOnly): string => $this->search(
            $module,
            $id,
            extraRow: [$idColumn => $saved, self::MODULES[$module][3] => 'Lovelace']
                + ($module === 'eid' ? [] : ['result_status' => 6]),
            answerOnly: $answerOnly
        );

        self::assertSame('1', $search($id, true));
        self::assertStringContainsString('Lovelace', $search($id, false));
        self::assertSame('0', $search('PX77', true), 'another character in its place');
    }

    #[RunInSeparateProcess]
    public function testAnImportOfOldSamplesDoesNotHideTheLatestOnes(): void
    {
        self::assertStringContainsString('Asha-own-lab', $this->search('vl', 'Asha', oldImports: 30));
    }

    /** No word is dropped in silence: that would list patients who do not match. */
    #[RunInSeparateProcess]
    public function testASearchWithTooManyWordsFindsNobody(): void
    {
        self::assertSame('1', $this->search('vl', 'A s h a - o w n l', answerOnly: true));
        self::assertSame('0', $this->search('vl', 'A s h a - o w n l b Asha own lab', answerOnly: true));
    }

    #[RunInSeparateProcess]
    public function testTheEidSearchFindsAChildByItsMother(): void
    {
        $search = fn(string $text, bool $answerOnly): string => $this->search(
            'eid',
            $text,
            extraRow: ['child_name' => 'Ada', 'mother_id' => 'MOTHER-7', 'mother_name' => 'Anne'],
            answerOnly: $answerOnly,
            mother: true
        );

        self::assertStringContainsString('Ada', $search('Anne MOTHER-7', false));
        self::assertSame('1', $search('MOTHER-7', true));
        self::assertSame('0', $search('Ada', true), 'the name of the child');
        self::assertSame('0', $search('', true));
    }

    #[RunInSeparateProcess]
    public function testALabUserWithNoLabFindsNobody(): void
    {
        self::assertSame('0', $this->search('vl', 'Asha', answerOnly: true, session: [
            'labId' => null, 'facilityMap' => null,
        ]));
    }

    #[DataProvider('modules')]
    #[RunInSeparateProcess]
    public function testTheListLeavesOutTheSameEncryptedPatients(string $module): void
    {
        $page = $this->search($module, 'Asha', encrypted: [1, 3, 4]);

        // One Select button for each patient in the list
        self::assertSame(5, substr_count($page, 'onclick="getPatientDetails('));
    }

    #[DataProvider('modules')]
    #[RunInSeparateProcess]
    public function testAPatientNameCannotAddMarkupToThePage(string $module): void
    {
        $page = $this->search($module, 'Asha', "Asha' onmouseover='x'><b>bold");

        self::assertStringContainsString('Asha&#039; onmouseover=&#039;x&#039;&gt;&lt;b&gt;bold', $page);
        self::assertStringNotContainsString("<b>bold", $page, 'the name cell is text');
        self::assertStringNotContainsString("' onmouseover='x'", $page, 'the patient details stay one attribute');
    }

    /** The search finds an encrypted child by the caretaker's phone number, which stays plain. */
    #[RunInSeparateProcess]
    public function testTheEidSearchGivesTheReadableDetailsOfAnEncryptedChild(): void
    {
        $details = [
            'child_id' => 'CHILD-7', 'child_name' => 'Ada', 'child_surname' => 'Lovelace',
            'mother_id' => 'MOTHER-7', 'mother_name' => 'Anne',
        ];
        $saved = array_map(
            static fn(string $text): string => (string) CommonService::crypto('encrypt', $text, self::KEY),
            $details
        );
        $page = html_entity_decode($this->search(
            'eid',
            '5550007',
            extraRow: $saved + ['caretaker_phone_number' => '5550007', 'is_encrypted' => 'yes']
        ), ENT_QUOTES);

        self::assertStringContainsString('"name":"Ada Lovelace"', $page);
        self::assertStringContainsString('"child_id":"CHILD-7"', $page);
        self::assertStringContainsString('"mother_id":"MOTHER-7"', $page);
        self::assertStringContainsString('"mother_name":"Anne"', $page);
        self::assertStringContainsString('"is_encrypted":"yes"', $page);
        foreach ($saved as $text) {
            self::assertStringNotContainsString($text, $page);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function modulesWithNamesInParts(): iterable
    {
        yield 'vl' => ['vl'];
        yield 'cd4' => ['cd4'];
    }

    /** A short search can match the encrypted text by chance. The row it finds has to be readable. */
    #[DataProvider('modulesWithNamesInParts')]
    #[RunInSeparateProcess]
    public function testTheSearchGivesTheReadableDetailsOfAnEncryptedPatient(string $module): void
    {
        $details = ['patient_art_no' => 'ART-7', 'patient_first_name' => 'Ada', 'patient_last_name' => 'Lovelace'];
        $saved = array_map(
            static fn(string $text): string => (string) CommonService::crypto('encrypt', $text, self::KEY),
            $details
        );
        $page = html_entity_decode($this->search(
            $module,
            substr($saved['patient_art_no'], 0, 12),
            extraRow: $saved + ['is_encrypted' => 'yes', 'result_status' => 6]
        ), ENT_QUOTES);

        self::assertStringContainsString('"name":"Ada Lovelace"', $page);
        self::assertStringContainsString('"patient_art_no":"ART-7"', $page);
        self::assertStringContainsString('"is_encrypted":"yes"', $page);
        foreach ($saved as $text) {
            self::assertStringNotContainsString($text, $page);
        }
    }

    /** The request forms fill in the previous result from "result", next to the date it was tested. */
    #[DataProvider('modulesWithNamesInParts')]
    #[RunInSeparateProcess]
    public function testTheSearchGivesThePreviousResultUnderTheNameTheFormsRead(string $module): void
    {
        $page = html_entity_decode($this->search($module, 'ART-7', extraRow: [
            'patient_art_no' => 'ART-7', 'result_status' => 6, 'sample_tested_datetime' => '2026-11-03 10:00:00',
            $module === 'cd4' ? 'cd4_result' : 'result' => '431',
        ]), ENT_QUOTES);

        self::assertStringContainsString('"result":"431"', $page);
        self::assertStringContainsString('"sample_tested_datetime":"03-Nov-2026"', $page);
    }

    #[RunInSeparateProcess]
    public function testTheEidSearchDoesNotSwitchOffTheEncryptAnswer(): void
    {
        $page = html_entity_decode($this->search('eid', 'Asha-own-lab'), ENT_QUOTES);

        self::assertStringContainsString('Asha-own-lab', $page);
        self::assertStringNotContainsString('is_encrypted', $page);
    }

    /** @return iterable<string, array{string, string}> */
    public static function savedProvinces(): iterable
    {
        yield 'an id, as the add forms saved it' => ['7', 'Home Province'];
        yield 'a name' => ['Home Province', 'Home Province'];
        yield 'a name and a code' => ['Home Province##HP', 'Home Province'];
        yield 'none' => ['', ''];
    }

    #[DataProvider('savedProvinces')]
    #[RunInSeparateProcess]
    public function testTheCovid19SearchGivesTheNameOfThePatientsProvince(string $saved, string $name): void
    {
        $page = html_entity_decode($this->search('covid-19', 'Asha-own-lab', '', $saved), ENT_QUOTES);

        self::assertStringContainsString('"patient_province_name":"' . $name . '"', $page);
    }
}
