<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\LegacyAppHarness;
use Tests\Support\SampleLabScopeTestCase;

/**
 * The DRC COVID-19 form sends every symptom and medical history question, also the ones
 * it hides, such as the symptoms of an asymptomatic patient. A blank answer was saved as
 * null, which the column refuses: the request was not saved.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Covid19BlankAnswersTest extends SampleLabScopeTestCase
{
    protected static function databaseName(): string
    {
        return 'intelis_covid19_blank_answers_test';
    }

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        yield 'add' => ['/covid-19/requests/covid-19-add-request-helper.php'];
        yield 'edit' => ['/covid-19/requests/covid-19-edit-request-helper.php'];
    }

    #[RunInSeparateProcess]
    #[DataProvider('pages')]
    public function testARequestWithBlankAnswersIsSaved(string $path): void
    {
        $id = self::seed('covid19', self::LAB);
        self::signIn();
        self::reserve('covid19', $id);
        // Answered before: a blank answer replaces it
        LegacyAppHarness::db()->insert('covid19_patient_symptoms', [
            'covid19_id' => $id, 'symptom_id' => 1, 'symptom_detected' => 'yes',
        ]);

        self::assertNull(self::drive($path, [
            'patientId' => 'P-1', 'oldStatus' => '6', 'asymptomatic' => 'yes',
            'symptomId' => ['1', '2'], 'symptomDetected' => ['', 'no'],
            'comorbidityId' => ['1', '2'], 'comorbidityDetected' => ['yes', ''],
        ] + self::addPost('covid19', 'covid19SampleId', $id)));

        self::assertSame('P-1', self::row('covid19', $id)['patient_id'], 'the save is done');
        self::assertSame([1 => '', 2 => 'no'], self::answers('symptom', $id));
        self::assertSame([1 => 'yes', 2 => ''], self::answers('comorbidity', $id));
    }

    /** @return array<int, ?string> */
    private static function answers(string $kind, int $id): array
    {
        $table = $kind === 'symptom' ? 'covid19_patient_symptoms' : 'covid19_patient_comorbidities';
        return array_column(LegacyAppHarness::db()->rawQuery(
            "SELECT {$kind}_id AS id, {$kind}_detected AS answer FROM $table WHERE covid19_id = ? ORDER BY {$kind}_id",
            [$id]
        ), 'answer', 'id');
    }
}
