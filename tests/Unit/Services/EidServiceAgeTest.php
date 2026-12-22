<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\EidService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The infant's age on the day of collection, as it is stored and as it prints. */
final class EidServiceAgeTest extends TestCase
{
    /** @return array<string, array{?string, ?string, array{?int, ?int, ?int}, string}> */
    public static function ages(): array
    {
        $kept = [null, null, null];
        return [
            'a day before the month ends' => ['2026-01-15', '2026-03-14 23:59:00', [1, 8, 58], '1 Months'],
            'the day the month ends' => ['2026-01-15', '2026-03-15 00:01:00', [2, 8, 59], '2 Months'],
            'the last day of a shorter month' => ['2026-01-31', '2026-02-28 10:00:00', [1, 4, 28], '1 Months'],
            'the day before it' => ['2026-01-31', '2026-02-27 10:00:00', [0, 3, 27], '27 Days'],
            'born on 29 February' => ['2024-02-29', '2025-02-28 10:00:00', [12, 52, 365], '12 Months'],
            'over a new year' => ['2025-12-20', '2026-01-10 10:00:00', [0, 3, 21], '21 Days'],
            'collected on the day of birth' => ['2026-01-15', '2026-01-15 08:00:00', [0, 0, 0], '0 Days'],
            'born after the collection' => ['2026-04-01', '2026-03-15 10:00:00', $kept, '7 Months'],
            'no birth date' => [null, '2026-03-15 10:00:00', $kept, '7 Months'],
            'a zero birth date' => ['0000-00-00', '2026-03-15 10:00:00', $kept, '7 Months'],
            'a birth date without its day' => ['2026-01-00', '2026-03-15 10:00:00', $kept, '7 Months'],
            'no collection date' => ['2026-01-15', null, $kept, '7 Months'],
            'a collection date without its month' => ['2026-01-15', '2026-00-15 10:00:00', $kept, '7 Months'],
        ];
    }

    #[DataProvider('ages')]
    public function testTheStoredAndThePrintedAgeAgree(?string $born, ?string $on, array $age, string $printed): void
    {
        $sample = [
            'child_dob' => $born, 'sample_collection_date' => $on,
            'child_age' => 7, 'child_age_in_weeks' => 30, 'child_age_in_days' => 210,
        ];
        $stored = array_combine(['child_age', 'child_age_in_weeks', 'child_age_in_days'], $age);

        self::assertSame($age[0] === null ? [] : $stored, EidService::recordedAgeAtCollection($sample));
        self::assertSame($printed, EidService::ageAtCollection($sample));
    }

    public function testWeeksAndDaysThatWereNotRecordedStayEmpty(): void
    {
        $sample = [
            'child_dob' => '2026-01-15', 'sample_collection_date' => '2026-03-15 10:00:00',
            'child_age' => 9, 'child_age_in_weeks' => null,
        ];

        self::assertSame(['child_age' => 2], EidService::recordedAgeAtCollection($sample));
    }
}
