<?php

declare(strict_types=1);

namespace App\Services\STS;

use App\Services\DatabaseService;

/**
 * The facility contact persons the STS metadata endpoint sends a lab, so the
 * lab can show who they are.
 *
 * The endpoint answers anyone who asks, so a user goes without what could sign
 * in as them: no login, password or API token. Every lab release already
 * ignores login, role, password and status from the STS, so leaving them out
 * changes nothing there. A lab release from before September 2026 sets a column
 * the STS leaves out to NULL, so there a contact person loses the STS's API
 * token, which was never theirs on the lab. The other columns still go, for
 * that reason: leaving one out would blank it on those labs.
 */
final class MetadataContactPersons
{
    public const array NOT_SENT = [
        'login_id', 'password', 'role_id', 'status', 'api_token', 'api_token_generated_datetime',
        'api_integration_account',
        'api_token_previous', 'api_token_previous_until', 'api_token_previous_last_used',
    ];

    public function __construct(private readonly DatabaseService $db)
    {
    }

    /**
     * @param list<array<string, mixed>> $facilities the facility rows being sent
     * @return list<array<string, mixed>> their contact persons, each once
     */
    public function forFacilities(array $facilities): array
    {
        $ids = [];
        foreach ($facilities as $facility) {
            $id = trim((string) ($facility['contact_person'] ?? ''));
            if ($id !== '') {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $this->db->reset();
        $this->db->whereIn('user_id', array_values($ids));
        $users = [];
        foreach ($this->db->get('user_details') ?: [] as $user) {
            $users[] = array_diff_key($user, array_flip(self::NOT_SENT));
        }
        return $users;
    }
}
