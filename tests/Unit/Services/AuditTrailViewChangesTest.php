<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\AuditTrailViewService;
use PHPUnit\Framework\TestCase;

/**
 * What the Audit Trail page lists as changed between two revisions.
 */
final class AuditTrailViewChangesTest extends TestCase
{
    public function testOnlyColumnsThatDifferAreListedAndNeverTheRevisionItself(): void
    {
        $before = ['action' => 'insert', 'revision' => '1', 'dt_datetime' => 'a', 'result' => '', 'lot' => 'L1'];
        $after = ['action' => 'update', 'revision' => '2', 'dt_datetime' => 'b', 'result' => '40', 'lot' => 'L1'];

        self::assertSame(
            [['column' => 'result', 'key' => '', 'from' => '', 'to' => '40']],
            AuditTrailViewService::changes($before, $after)
        );
    }

    public function testAJsonColumnListsOnlyTheKeysThatChanged(): void
    {
        $changes = AuditTrailViewService::changes(
            ['form_attributes' => '{"ip":"1.1.1.1","version":"5.8.2","old":true}'],
            ['form_attributes' => '{"ip":"1.1.1.1","version":"5.9.0","tags":["a"]}']
        );

        self::assertSame([
            ['column' => 'form_attributes', 'key' => 'version', 'from' => '5.8.2', 'to' => '5.9.0'],
            ['column' => 'form_attributes', 'key' => 'old', 'from' => 'true', 'to' => ''],
            ['column' => 'form_attributes', 'key' => 'tags', 'from' => '', 'to' => '["a"]'],
        ], $changes);
    }

    /** 1 and "1" read the same, so both are then shown as stored. */
    public function testAJsonValueThatOnlyChangesItsTypeIsStillAChange(): void
    {
        $changes = AuditTrailViewService::changes(
            ['form_attributes' => '{"a":1,"b":null,"c":"","d":"same","e":{}}'],
            ['form_attributes' => '{"a":"1","d":"same","e":[]}']
        );

        self::assertSame(
            [['a', '1', '"1"'], ['b', 'null', ''], ['c', '""', ''], ['e', '{}', '[]']],
            array_map(static fn(array $change): array => [$change['key'], $change['from'], $change['to']], $changes)
        );
    }

    /** Where a sample is stored is kept in the same column as the sync details. */
    public function testStorageIsShownAndSyncDetailsAreNot(): void
    {
        self::assertFalse(AuditTrailViewService::isTechnical('form_attributes', 'storage'));
        self::assertTrue(AuditTrailViewService::isTechnical('form_attributes', 'syncTransactionId'));
    }

    /** Emptying a column, or filling one with text that is not JSON, is a change of the whole value. */
    public function testPlainTextIsComparedWhole(): void
    {
        foreach ([['40', ''], ['', '{not json'], ['', '{}'], ['{"a":1}', 'text']] as [$from, $to]) {
            self::assertSame(
                [['column' => 'result', 'key' => '', 'from' => $from, 'to' => $to]],
                AuditTrailViewService::changes(['result' => $from], ['result' => $to])
            );
        }
    }

    public function testChangedColumnsLeaveOutWhatTheFirstRevisionFilledIn(): void
    {
        $first = ['result' => '', 'lab_id' => '5'];
        $second = ['result' => '40', 'lab_id' => '5'];

        self::assertSame(['result'], AuditTrailViewService::changedColumns([$first, $second]));
        self::assertSame(['lab_id'], AuditTrailViewService::changedColumns([$first]), 'a single revision');
        self::assertSame([], AuditTrailViewService::changedColumns([]));
    }

    public function testASampleIsOpenedOnlyWhenItIsTheOnlyOneOrTheOneChosen(): void
    {
        $a = ['unique_id' => 'a'];
        $b = ['unique_id' => 'b'];

        self::assertSame($a, AuditTrailViewService::chosenSample([$a], ''));
        self::assertNull(AuditTrailViewService::chosenSample([$a, $b], ''));
        self::assertSame($b, AuditTrailViewService::chosenSample([$a, $b], 'b'));
        self::assertNull(AuditTrailViewService::chosenSample([$a], 'b'), 'chosen for another ID');
        self::assertNull(AuditTrailViewService::chosenSample([], ''));
    }

    public function testTheResultAndStatusComeFirstAndTechnicalColumnsLast(): void
    {
        $change = static fn(string $column): array => ['column' => $column, 'key' => '', 'from' => '', 'to' => 'x'];
        $changes = array_map($change, ['data_sync', 'tested_by', 'result_status', 'lot_number', 'cd4_result']);

        self::assertSame(
            ['cd4_result', 'result_status', 'tested_by', 'lot_number', 'data_sync'],
            array_column(AuditTrailViewService::mostImportantFirst('cd4', $changes), 'column')
        );
    }

    /** Hiding one of these by default would hide what a reader came for. */
    public function testWhatHappenedToTheSampleIsNeverTechnical(): void
    {
        $shown = ['result', 'result_status', 'lab_id', 'sample_code', 'remote_sample_code', 'locked', 'tested_by',
            'result_approved_by', 'is_sample_rejected', 'result_value_absolute', 'sample_tested_datetime'];

        self::assertSame([], array_values(array_filter(
            $shown,
            static fn(string $column): bool => AuditTrailViewService::isTechnical($column)
        )));
        self::assertTrue(AuditTrailViewService::isTechnical('data_sync'));
    }

    public function testColumnNamesReadAsWords(): void
    {
        self::assertSame('Result value text', AuditTrailViewService::columnTitle('result_value_text'));
        self::assertSame('Lab', AuditTrailViewService::columnTitle('lab_id'));
        self::assertSame('Unique ID', AuditTrailViewService::columnTitle('unique_id'));
        self::assertSame('Sample tested date', AuditTrailViewService::columnTitle('sample_tested_datetime'));
        self::assertSame('Patient sex', AuditTrailViewService::columnTitle('patient_gender'));
        self::assertSame(
            'Result printed on LIS date',
            AuditTrailViewService::columnTitle('result_printed_on_lis_datetime')
        );
    }

    public function testAPartOfAJsonColumnIsNamed(): void
    {
        self::assertSame('Result', AuditTrailViewService::changeTitle('result', ''));
        self::assertSame(
            'Times printed on LIS',
            AuditTrailViewService::changeTitle('form_attributes', 'result_printed_lis_count')
        );
        self::assertSame('Form attributes › storage', AuditTrailViewService::changeTitle('form_attributes', 'storage'));
    }
}
