<?php

declare(strict_types=1);

namespace App\Utilities;

/** Works out what a save may write from what the form posted. */
final class PostedFieldUtility
{
    /** Request details that not every country's form shows, though the API sets them. */
    private const FUNDING_FIELDS = [
        'funding_source' => 'fundingSource',
        'implementing_partner' => 'implementingPartner',
    ];

    /**
     * $data without the funding source and implementing partner, unless $post
     * holds their fields. An edit then keeps the saved value when its form does
     * not show the field, and clears it when the user empties the field.
     *
     * @param array<string, mixed> $data the columns to save
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function keepUnpostedFunding(array $data, array $post): array
    {
        foreach (self::FUNDING_FIELDS as $column => $field) {
            if (!array_key_exists($field, $post)) {
                unset($data[$column]);
            }
        }
        return $data;
    }
}
