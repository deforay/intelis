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
        if (!self::isHeldBack($row, $testType, $form)) {
            return $row;
        }
        if (array_key_exists('form_attributes', $row)) {
            $row['form_attributes'] = self::withoutDuplicateCheck($row['form_attributes']);
        }
        return array_diff_key($row, array_flip(self::COLUMNS));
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
     * Erases the name and ID the STS got before the lab changed the answer to "Yes".
     * A lab on an older version still sends them with that answer. Its row is left as
     * sent: the erased copy could go back to that lab and blank its own.
     *
     * @param array<string, mixed> $update from the lab
     * @param array<string, mixed> $saved the row on the STS, empty for a new sample
     * @return array<string, mixed>
     */
    public static function eraseStsCopy(array $update, array $saved, string $testType, int $form): array
    {
        $isSent = array_intersect_key($update, array_flip(self::COLUMNS)) !== [];
        $answer = ['is_encrypted' => $update['is_encrypted'] ?? null] + $saved + $update;
        if ($isSent || !self::isWithheldFromSts($answer, $testType, $form)) {
            return $update;
        }
        if (array_key_exists('form_attributes', $update)) {
            $update['form_attributes'] = self::withoutDuplicateCheck($update['form_attributes']);
        }
        // Only what the STS holds, so a repeat of the same upload changes nothing.
        foreach (self::COLUMNS as $column) {
            if (($saved[$column] ?? null) !== null) {
                $update[$column] = null;
            }
        }
        return $update;
    }

    /**
     * An edit or an API post on the STS never stores a name or ID for such a sample, or
     * changes the answer.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function withoutStsEntry(array $row): array
    {
        return array_diff_key($row, array_flip([...self::COLUMNS, 'is_encrypted']));
    }

    /** The duplicate check of an API post kept the name and ID it searched for in the form attributes. */
    public static function withoutDuplicateCheck(mixed $attributes): mixed
    {
        $decoded = is_string($attributes) ? json_decode($attributes, true) : $attributes;
        if (!is_array($decoded) || !isset($decoded['duplicateDetection'])) {
            return $attributes;
        }
        unset($decoded['duplicateDetection']);
        return is_string($attributes) ? JsonUtility::toJSON($decoded) : $decoded;
    }

    /** @param array<string, mixed> $row */
    private static function isHeldBack(array $row, string $testType, int $form): bool
    {
        return $testType === 'vl' && $form === CAMEROON && ($row['is_encrypted'] ?? null) === 'yes';
    }
}
