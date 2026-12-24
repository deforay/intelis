<?php

declare(strict_types=1);

namespace App\Utilities;

use const COUNTRY\CAMEROON;

/**
 * "Patient is from Defence Forces (Patient Name and Patient ID will not be synced between
 * LIS and STS)" on the Cameroon VL form. The answer is saved in is_encrypted. Other forms
 * use that column for encryption, which is a different matter and does not hold back anything.
 */
final class HeldBackPatient
{
    private const array COLUMNS = ['patient_art_no', 'patient_first_name', 'patient_middle_name', 'patient_last_name'];

    /**
     * The row as the lab sends it. The STS leaves a column alone that is not sent.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function withoutNameAndId(array $row, string $testType, int $form): array
    {
        return self::isHeldBack($row, $testType, $form) ? array_diff_key($row, array_flip(self::COLUMNS)) : $row;
    }

    /**
     * What the STS sends back never erases the lab's own name and ID, or its answer: without
     * the answer, the next sync would send them. Only a sample registered on the STS can
     * bring a corrected name.
     *
     * @param array<string, mixed> $update from the STS
     * @param array<string, mixed> $saved the lab's row
     * @return array<string, mixed>
     */
    public static function keepLabCopy(array $update, array $saved, string $testType, int $form): array
    {
        if (!self::isHeldBack($saved, $testType, $form)) {
            return $update;
        }
        unset($update['is_encrypted']);
        $registeredOnSts = ($saved['remote_sample'] ?? null) === 'yes';
        foreach (self::COLUMNS as $column) {
            $isSaved = trim((string) ($saved[$column] ?? '')) !== '';
            if ($isSaved && (!$registeredOnSts || trim((string) ($update[$column] ?? '')) === '')) {
                unset($update[$column]);
            }
        }
        return $update;
    }

    /**
     * Whether the lab that registered this sample keeps the name and ID from the STS.
     * For a sample registered on the STS itself, the STS has them.
     *
     * @param array<string, mixed> $saved the row on the STS
     */
    public static function isWithheldFromSts(array $saved, string $testType, int $form): bool
    {
        return self::isHeldBack($saved, $testType, $form) && ($saved['remote_sample'] ?? null) !== 'yes';
    }

    /**
     * An edit on the STS never stores a name or ID for such a sample, or changes the answer.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function withoutStsEntry(array $row): array
    {
        return array_diff_key($row, array_flip([...self::COLUMNS, 'is_encrypted']));
    }

    /** @param array<string, mixed> $row */
    private static function isHeldBack(array $row, string $testType, int $form): bool
    {
        return $testType === 'vl' && $form === CAMEROON && ($row['is_encrypted'] ?? null) === 'yes';
    }
}
