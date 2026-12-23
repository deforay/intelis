<?php

declare(strict_types=1);

namespace App\Utilities;

/** Works out what a save may write from what the form posted. */
final class PostedFieldUtility
{
    /** Request details that not every country's form shows, though the API sets them. */
    private const API_FIELDS = [
        'funding_source' => ['fundingSource'],
        'implementing_partner' => ['implementingPartner'],
        'external_sample_code' => ['serialNo', 'externalSampleCode'],
    ];

    /**
     * $data without the funding source, implementing partner and external sample
     * code, unless $post holds their fields. An edit then keeps the saved value
     * when its form does not show the field, and clears it when the user empties
     * the field.
     *
     * @param array<string, mixed> $data the columns to save
     * @param array<string, mixed> $post
     * @param array<string, list<string>> $more other columns to treat the same way, each with its fields
     * @return array<string, mixed>
     */
    public static function keepUnposted(array $data, array $post, array $more = []): array
    {
        foreach (self::API_FIELDS + $more as $column => $fields) {
            if (array_intersect_key(array_flip($fields), $post) === []) {
                unset($data[$column]);
            }
        }
        return $data;
    }
}
