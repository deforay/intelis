<?php

declare(strict_types=1);

namespace App\Interop;

/**
 * Picks the bundle format send-rwanda.php builds for a VL row.
 */
final class RwandaVlFhirSend
{
    /**
     * The SQL form of formatFile() for form_vl aliased as vl: the rows it
     * gives a bundle to. The send takes 100 unsent rows per run, so a row it
     * selects but cannot send would come back on every run, and 100 of them
     * would stop every other result from going out.
     */
    public const SENDABLE_ROWS = "(vl.is_sample_rejected = 'yes'
                OR vl.result_status = " . \SAMPLE_STATUS\REJECTED . "
                OR (vl.result IS NOT NULL AND vl.result <> ''))";

    /**
     * Container entry a test sets to a stand-in Fhir client, so the send runs
     * without the interop config and posts nothing to a real server.
     */
    public const CLIENT_ENTRY = 'rwandaVlFhirClient';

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
