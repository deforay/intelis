<?php

declare(strict_types=1);

namespace App\Services;

/**
 * What an API user may see and send, decided in one place for every endpoint:
 *
 * 1. an integration account, such as an EMR's: every facility and every lab
 * 2. a user mapped to facilities: those facilities
 * 3. a user with no map and a testing lab: that lab
 * 4. any other user: the requests they created
 *
 * The role never decides: admins can edit roles.
 *
 * On a server whose code is updated before its migration has run, the user row has
 * no api_integration_account. Each endpoint then answers as it did before the
 * setting: a map still scopes, and a user with no map is not scoped.
 */
final readonly class ApiUserScope
{
    private const string NOTHING = 'nothing';
    private const string EVERYTHING = 'everything';
    private const string BEFORE_SETTING = 'before-setting';
    private const string FACILITIES = 'facilities';
    private const string LAB = 'lab';
    private const string OWN_REQUESTS = 'own-requests';

    /** @param list<int> $facilityIds the user's map, also when it does not scope them */
    private function __construct(
        private string $kind,
        private string $userId,
        private array $facilityIds = [],
        private int $labId = 0,
    ) {
    }

    /**
     * @param array<string, mixed>|null $user the row UsersService::findUserByApiToken() returns
     * @param string|null $facilityMap from FacilitiesService::getStoredFacilityMap()
     */
    public static function of(?array $user, ?string $facilityMap): self
    {
        $userId = (string) ($user['user_id'] ?? '');
        if ($user === null || $userId === '') {
            return new self(self::NOTHING, '');
        }

        $facilityIds = array_values(array_filter(array_map('intval', explode(',', (string) $facilityMap))));
        $hasSetting = array_key_exists('api_integration_account', $user);
        $integration = UsersService::isIntegrationAccount($user);
        $labId = (int) ($user['testing_lab_id'] ?? 0);

        $kind = match (true) {
            $integration && $hasSetting => self::EVERYTHING,
            $facilityIds !== [] => self::FACILITIES,
            $integration => self::BEFORE_SETTING,
            $labId > 0 => self::LAB,
            default => self::OWN_REQUESTS,
        };
        return new self($kind, $userId, $facilityIds, $labId);
    }

    /**
     * The condition for the samples this user may see, and its bound values.
     * Null when every sample is theirs to see.
     *
     * @return array{0: ?string, 1: list<int|string>}
     */
    public function samples(string $alias = 'vl'): array
    {
        return match ($this->kind) {
            self::EVERYTHING, self::BEFORE_SETTING => [null, []],
            self::FACILITIES => $this->inFacilities($alias),
            self::LAB => ["$alias.lab_id = ?", [$this->labId]],
            self::OWN_REQUESTS => $this->ownRequests($alias),
            default => ['1 = 0', []],
        };
    }

    /**
     * The same for fetch-results and get-request. These never give a user with no
     * map every facility: an integration account gets the requests it created.
     *
     * @return array{0: string, 1: list<int|string>}
     */
    public function requestsAndResults(string $alias = 'vl'): array
    {
        [$sql, $params] = $this->samples($alias);
        if ($sql !== null) {
            return [$sql, $params];
        }
        return $this->facilityIds !== [] ? $this->inFacilities($alias) : $this->ownRequests($alias);
    }

    /** Whether the user may name this facility or lab in a request to an STS. */
    public function allowsFacility(int $facilityId): bool
    {
        return match ($this->kind) {
            self::EVERYTHING => true,
            self::FACILITIES => in_array($facilityId, $this->facilityIds, true),
            self::LAB => $facilityId === $this->labId,
            default => false,
        };
    }

    /** Whether the user may send, change or cancel a sample of this facility and lab on an STS. */
    public function allowsSample(int $facilityId, int $labId): bool
    {
        return $this->seesEverything() || $this->coversSample($facilityId, $labId);
    }

    /** Whether a clinic or the lab of this user gives them the sample, whoever created it. */
    public function coversSample(int $facilityId, int $labId): bool
    {
        return match ($this->kind) {
            self::FACILITIES => in_array($facilityId, $this->facilityIds, true),
            self::LAB => $labId === $this->labId,
            default => false,
        };
    }

    /** @return list<int>|null the facilities that scope this user, null when none do */
    public function facilities(): ?array
    {
        return $this->kind === self::FACILITIES ? $this->facilityIds : null;
    }

    /** Whether this user is another system, such as an EMR, that nothing scopes. */
    public function seesEverything(): bool
    {
        return $this->kind === self::EVERYTHING;
    }

    /** The lab whose users may sign the samples this user sends, null when any lab's may. */
    public function signerLab(): ?int
    {
        return $this->seesEverything() || $this->labId <= 0 ? null : $this->labId;
    }

    /**
     * The condition for the users this user may see (user_details AS u), and its
     * bound values. Null when facilities(), or nothing, scopes the list.
     *
     * @return array{0: ?string, 1: list<int|string>}
     */
    public function users(): array
    {
        return match ($this->kind) {
            self::LAB => ['u.testing_lab_id = ?', [$this->labId]],
            self::OWN_REQUESTS => ['u.user_id = ?', [$this->userId]],
            self::NOTHING => ['1 = 0', []],
            default => [null, []],
        };
    }

    /** @return array{0: string, 1: list<int>} */
    private function inFacilities(string $alias): array
    {
        $marks = implode(', ', array_fill(0, count($this->facilityIds), '?'));
        return ["$alias.facility_id IN ($marks)", $this->facilityIds];
    }

    /** @return array{0: string, 1: list<string>} */
    private function ownRequests(string $alias): array
    {
        return ["$alias.request_created_by = ?", [$this->userId]];
    }
}
