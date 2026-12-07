<?php

declare(strict_types=1);

namespace App\Interop;

/**
 * Picks the bundle format send-rwanda.php builds for a VL row.
 */
final class RwandaVlFhirSend
{
    /**
     * The format file under result-fhir-formats/ for this row, or null when
     * the row has nothing to send yet.
     *
     * Rejection is checked first so a rejected sample is never sent as a result.
     */
    public static function formatFile(array $row): ?string
    {
        if (($row['is_sample_rejected'] ?? null) === 'yes' || 4 === (int) ($row['result_status'] ?? 0)) {
            return 'return-rejected.php';
        }

        $result = $row['result'] ?? null;
        if ($result !== null && $result !== '') {
            return 'return-result.php';
        }

        return null;
    }
}
