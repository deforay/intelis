<?php

namespace App\Services;

use App\Services\ApiService;
use App\Utilities\DateUtility;
use App\Utilities\InputSanitizer;
use App\Utilities\JsonUtility;
use App\Utilities\LoggerUtility;
use App\Utilities\MemoUtility;
use App\Utilities\MiscUtility;
use App\Utilities\RenamedPages;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use Psr\Http\Message\ServerRequestInterface;
use Carbon\Carbon;
use Throwable;

final class UsersService
{
    /**
     * SQL on user_details for a user a facility names as its contact person.
     * The STS keeps contacts, and a lab takes its copy of one from the STS
     * whenever it syncs, so the STS's copy is the one both sides end up with.
     */
    public const string FACILITY_CONTACT_SQL = "EXISTS (SELECT 1 FROM facility_details"
        . " WHERE facility_details.contact_person = user_details.user_id)";

    /**
     * SQL on user_details for a user no lab claims on the STS: no lab, no STS
     * login, and no facility's contact. A lab may change such a user, which a
     * lab sent before users carried their lab.
     */
    public const string UNCLAIMED_ON_STS_SQL = "(COALESCE(user_details.testing_lab_id, 0) = 0"
        . " AND COALESCE(user_details.login_id, '') = ''"
        . " AND NOT " . self::FACILITY_CONTACT_SQL . ")";

    /**
     * Pages every signed-in user may open, whatever the role grants. The role
     * editor shows their privileges ticked and locked. Changing one's own
     * password needs no entry: those pages are outside the privilege check.
     */
    public const ALWAYS_ALLOWED_PAGES = ['/dashboard/index.php'];

    protected string $table = 'user_details';

    private int $passwordCost = 12;

    /** Whether user_details has the token before: from the 5.9.23 migration on. */
    private ?bool $hasPreviousTokenColumns = null;

    /** How long the token before keeps working once the new one has been used. */
    public const int PREVIOUS_TOKEN_GRACE_DAYS = 7;

    /**
     * How long the token before keeps working with no successful call. A client
     * that never takes the new token keeps working while it keeps calling.
     */
    public const int PREVIOUS_TOKEN_IDLE_DAYS = 30;

    /**
     * @var array{0: string, 1: array, 2: array{kept: bool, via: bool, token: ?string, until: ?string, idleKept: bool, lastUsed: ?string}}|null
     *      the last token found, its user, and the token before: whether it was that
     *      one, and the token before with the time it ends (null: at first use of the
     *      new) and when it was last used (idleKept: from the 5.9.29 migration on)
     */
    private ?array $lastTokenUser = null;

    /** @var array<string, bool> request => whether the user may open it, this request */
    private array $aclAnswers = [];

    /**
     * Pages where the STS makes, edits, prints and moves Specimen Referral
     * Manifests. A session working as a lab on the STS (Cloud LIS mode) receives
     * manifests through "Add Samples from Manifest", the same way a LIS does, so
     * isRefusedInCloudLisMode() refuses these pages to it.
     */
    private const array STS_ONLY_PAGES = [
        '/manifests/view.php',
        '/manifests/get-manifests.php',
        '/manifests/add.php',
        '/manifests/add-helper.php',
        '/manifests/edit.php',
        '/manifests/edit-helper.php',
        '/manifests/move.php',
        '/manifests/move-helper.php',
        '/manifests/get-manifest-package-code.php',
        '/manifests/generate-vl.php',
        '/manifests/generate-eid.php',
        '/manifests/generate-covid19.php',
        '/manifests/generate-hepatitis.php',
        '/manifests/generate-tb.php',
        '/manifests/generate-cd4.php',
        '/manifests/generate-generic.php',
    ];

    public function __construct(protected DatabaseService $db, protected CommonService $commonService)
    {
    }

    /**
     * Whether a facility names this user as its contact person. Asked of the
     * facilities by the id itself, as one may name a user with no row here.
     */
    public function isFacilityContact(string $userId): bool
    {
        return $userId !== '' && !empty($this->db->rawQueryOne(
            'SELECT 1 AS found FROM facility_details WHERE contact_person = ? LIMIT 1',
            [$userId]
        ));
    }

    public function isAllowed(mixed $currentRequest, mixed $privileges = null): bool
    {
        // Answers are kept for the signed-in user's own privileges only.
        $ownPrivileges = $privileges === null;
        $privileges ??= $_SESSION['privileges'] ?? null;

        // Checked before the superadmin bypass: on an STS working as a lab, no
        // one opens the STS manifest pages, not even the superadmin.
        if ($this->isRefusedInCloudLisMode($currentRequest)) {
            return false;
        }

        // Superadmin (role 1) is always allowed, independent of the stored
        // privilege map -- so its access can never be narrowed by, e.g., the
        // Access Type / show_mode filtering on the roles form. Single chokepoint
        // behind both AclMiddleware and the _requirePrivilege AJAX guards.
        if ((int) ($_SESSION['roleId'] ?? 0) === 1) {
            return true;
        }

        if (empty($currentRequest) || empty($privileges)) {
            return false;
        }

        // Kept for this request only. In the session it grew by one entry for every
        // link the user opened, ids and all, and was read and written on every request.
        unset($_SESSION['acl']);
        $cacheKey = is_string($currentRequest) ? $currentRequest : (string) $currentRequest->getUri();
        if ($ownPrivileges && isset($this->aclAnswers[$cacheKey])) {
            return $this->aclAnswers[$cacheKey];
        }

        $isAllowed = false;
        if (!empty($privileges) && !empty($currentRequest)) {
            $requestArray = $this->getRequestArray($currentRequest);
            foreach ($requestArray as $requestUrl) {
                if (isset($privileges[$requestUrl])) {
                    $isAllowed = true;
                    break;
                }
            }
            // A session that began before a page was renamed holds its
            // privilege under the old path until the user signs in again.
            if (!$isAllowed) {
                $isAllowed = $this->allowedUnderOldPath($requestArray, $privileges);
            }
        }
        if ($ownPrivileges) {
            $this->aclAnswers[$cacheKey] = $isAllowed;
        }
        return $isAllowed;
    }

    /**
     * Whether the request is one of the STS_ONLY_PAGES (whatever its query
     * string) and the session is in Cloud LIS mode. AclMiddleware asks this
     * before its AJAX and Referer exceptions, so no request reaches these pages
     * in Cloud LIS mode; isAllowed() asks it so menus and buttons hide them.
     */
    public function isRefusedInCloudLisMode(mixed $currentRequest): bool
    {
        $uri = $currentRequest instanceof ServerRequestInterface
            ? AppRegistry::get('currentRequestURI')
            : $currentRequest;
        // Not parse_url(): it reads a leading "//" as a host name.
        $path = strtok((string) $uri, '?#');
        if ($path === false) {
            return false;
        }

        // Cheap filter first: isAllowed() runs for every menu link.
        $stsOnlyNames = array_map(static fn(string $page): string => strtolower(basename($page)), self::STS_ONLY_PAGES);
        if (!in_array(strtolower(basename($path)), $stsOnlyNames, true)) {
            return false;
        }

        // Compared as the file LegacyRequestHandler would run, so an alias such
        // as /manifests/./add-helper.php is caught too.
        $file = self::resolveAppFile($path);
        $stsOnlyFiles = array_map(self::resolveAppFile(...), self::STS_ONLY_PAGES);

        return $file !== null
            && in_array($file, $stsOnlyFiles, true)
            && $this->commonService->isCloudLISMode();
    }

    /**
     * The file a request path runs, resolved the way LegacyRequestHandler
     * resolves it. Lowercased because some file systems ignore case.
     */
    private static function resolveAppFile(string $path): ?string
    {
        $file = realpath(APPLICATION_PATH . DIRECTORY_SEPARATOR . trim($path, '/'));

        return $file === false ? null : strtolower($file);
    }

    /**
     * @param list<string> $requestArray
     * @param array<string, mixed> $privileges
     */
    private function allowedUnderOldPath(array $requestArray, array $privileges): bool
    {
        foreach ($requestArray as $requestUrl) {
            $requestUrl = (string) $requestUrl;
            if (!str_starts_with($requestUrl, '/')) {
                continue;
            }
            $queryAt = strpos($requestUrl, '?');
            $path = $queryAt === false ? $requestUrl : substr($requestUrl, 0, $queryAt);
            $query = $queryAt === false ? '' : substr($requestUrl, $queryAt);
            foreach (RenamedPages::previousPaths($path) as $oldPath) {
                if (isset($privileges[$oldPath . $query])) {
                    return true;
                }
            }
        }
        return false;
    }

    private function getRequestArray($currentRequest): array
    {
        if ($currentRequest instanceof ServerRequestInterface) {
            $currentRequest = AppRegistry::get('currentRequestURI');
            $baseFileName = AppRegistry::get('currentRequestBaseName');
            $path = parse_url((string) $currentRequest, PHP_URL_PATH);
        } else {
            $parsedInput = parse_url((string) $currentRequest);
            $path = $parsedInput['path'];
            $baseFileName = basename($path);
        }

        $urlParts = parse_url((string) $currentRequest);
        $requestArray = [$currentRequest, $baseFileName, $path];

        if (isset($urlParts['query'])) {
            $queryParams = [];
            parse_str($urlParts['query'], $queryParams);

            $pathWithoutQuery = $urlParts['path'];

            while ($queryParams !== []) {
                array_pop($queryParams);
                $requestArray[] = $pathWithoutQuery . ($queryParams !== [] ? '?' . http_build_query($queryParams) : '');
            }
        }

        return array_unique($requestArray, SORT_REGULAR);
    }

    /**
     * Who entered a new sample that an API user sends. A client can name a colleague in createdBy.
     * Some users see a sample only because they created it, so a colleague counts only when their
     * clinics or their lab already cover it. Then a false name gives nobody a patient. For every
     * other value it is the sender.
     *
     * @param array<string, mixed> $sample the record as posted
     */
    public function creatorOfPostedSample(array $sample, string $senderId): string
    {
        $named = $sample['createdBy'] ?? null;
        if (!is_string($named) || trim($named) === '' || trim($named) === $senderId) {
            return $senderId;
        }
        $user = $this->db->rawQueryOne('SELECT * FROM user_details WHERE user_id = ?', [trim($named)]) ?: null;
        $map = $user === null ? null
            : ContainerRegistry::get(FacilitiesService::class)->getStoredFacilityMap((string) $user['user_id']);
        $covers = ApiUserScope::of($user, $map)
            ->coversSample((int) ($sample['facilityId'] ?? 0), (int) ($sample['labId'] ?? 0));

        return $covers ? (string) $user['user_id'] : $senderId;
    }

    /**
     * Whether a role may open a web page, for an API call that does what the page does.
     * Read from the role alone: the token decides, and a browser session sent with the
     * call does not count. As in the web ACL, the privilege is stored as the full path,
     * as the file name alone, or as a full path the page had before it was renamed. An
     * old file name alone does not count.
     */
    public function roleMayOpen(int $roleId, string $page): bool
    {
        if ($roleId <= 0) {
            return false;
        }
        $names = [$page, basename($page), ...RenamedPages::previousPaths($page)];
        return $roleId === 1
            || array_intersect_key($this->getAllPrivileges((string) $roleId)[1], array_flip($names)) !== [];
    }

    public function getAllPrivileges(string $role): array
    {
        $modules = $privileges = [];
        $privilegesQuery = "SELECT p.privilege_name, rp.privilege_id, r.module
                            FROM roles_privileges_map as rp
                            INNER JOIN privileges as p ON p.privilege_id=rp.privilege_id
                            INNER JOIN resources as r ON r.resource_id=p.resource_id
                            WHERE rp.role_id= ?";
        // A role with no privileges still gets the pages every user may open.
        $privilegesResult = $this->db->rawQuery($privilegesQuery, [$role]) ?: [];
        if (is_array($privilegesResult)) {
            $modules = array_unique(array_column($privilegesResult, 'module'));

            $privileges = array_column($privilegesResult, 'privilege_name');
            $sharedPages = [];
            foreach ($this->getSharedPrivileges() as $sharedPage => $owners) {
                if (array_intersect($owners, $privileges) !== []) {
                    $sharedPages[] = $sharedPage;
                }
            }
            $privileges = array_merge($this->getSkippedPrivileges(), $privileges, $sharedPages);
            // Keyed by name as stored. A full path opens that page only: several
            // modules have pages with the same file name (email-results.php), so
            // adding the file name too granted the page in every module. A name
            // stored without a folder still matches a request by its file name.
            $modules = array_combine($modules, $modules);
            $privileges = array_combine($privileges, $privileges);
        }
        return [$modules, $privileges];
    }

    /**
     * Shared page => every privilege that shares it.
     *
     * A page can be shared by more than one privilege (the patient search modal
     * belongs to both the add and the edit request pages), so each page keeps a
     * list. Keeping only one owner granted the page to holders of the last
     * privilege read and to nobody else.
     */
    public function getSharedPrivileges(): array
    {
        $sql = "SELECT privilege_name, shared_privileges
                    FROM privileges";
        $results = $this->db->rawQuery($sql);
        $sharedPrivileges = [];

        // Fetch each row from the result set
        foreach ($results as $row) {
            $privileges = json_decode((string) $row['shared_privileges'], true);
            if (!empty($privileges)) {
                foreach ($privileges as $privilege) {
                    $sharedPrivileges[$privilege][] = $row['privilege_name'];
                }
            }
        }
        // Return the array of shared privileges
        return $sharedPrivileges;
    }

    /**
     * Every page with a privilege of its own or shared from one, by path
     * without its query string. Read once per session: privileges change
     * only on update, and a session keeps its privilege map until the next
     * sign-in anyway.
     *
     * @return array<string, true>
     */
    public function getPrivilegedPaths(): array
    {
        if (isset($_SESSION['privilegedPaths']) && is_array($_SESSION['privilegedPaths'])) {
            return $_SESSION['privilegedPaths'];
        }
        $paths = [];
        foreach ($this->db->rawQuery("SELECT privilege_name, shared_privileges FROM privileges") ?: [] as $row) {
            $names = (array) (json_decode((string) $row['shared_privileges'], true) ?: []);
            $names[] = (string) $row['privilege_name'];
            foreach ($names as $name) {
                $path = strtok((string) $name, '?#');
                if ($path !== false && str_starts_with($path, '/')) {
                    $paths[$path] = true;
                }
            }
        }
        return $_SESSION['privilegedPaths'] = $paths;
    }

    // These files don't need privileges check
    public function getSkippedPrivileges(): array
    {
        return [
            '401.php',
            '404.php',
            'error.php',
            'edit-profile.php',
            ...self::ALWAYS_ALLOWED_PAGES,
        ];
    }

    public function getUserByID($userId, $columns = '*'): mixed
    {
        return MemoUtility::remember(function () use ($userId, $columns) {
            if (is_array($columns)) {
                $columns = implode(",", $columns);
            }
            $uQuery = "SELECT $columns,roles.role_name FROM $this->table INNER JOIN roles ON roles.role_id=$this->table.role_id WHERE user_id= ?";
            return $this->db->rawQueryOne($uQuery, [$userId]);
        });
    }


    public function getUserNameAndSignature(?string $defaultUserId): array
    {
        $result = [
            'user_name' => null,
            'user_signature' => null
        ];
        if ($defaultUserId !== null && $defaultUserId !== '' && $defaultUserId !== '0') {
            $userInfo = $this->getUserByID($defaultUserId, ['user_name', 'user_signature']);
            if ($userInfo) {
                $result['user_name'] = $userInfo['user_name'];

                // Process the signature from user info if it exists
                if (!empty($userInfo['user_signature'])) {
                    $result['user_signature'] = MiscUtility::getFullImagePath(
                        $userInfo['user_signature'],
                        UPLOAD_PATH . DIRECTORY_SEPARATOR . "users-signature" . DIRECTORY_SEPARATOR
                    );
                }
            }
        }

        return $result;
    }

    public function getAllUsers($facilityMap = null, $status = null, $type = null, $updatedDateTime = null): mixed
    {
        // With no map passed, the session decides the list. Its map and, for a lab
        // user, its lab are read here so they are part of the cache key: the list is
        // cached across requests, and one session's list is not another's.
        $fromSession = empty($facilityMap);
        $sessionMap = $fromSession ? ($_SESSION['facilityMap'] ?? null) : null;
        $sessionLabId = $fromSession && $this->commonService->isLabUserSession()
            ? (int) ($_SESSION['labId'] ?? 0)
            : null;

        return MemoUtility::remember(function () use (
            $facilityMap,
            $status,
            $type,
            $updatedDateTime,
            $fromSession,
            $sessionMap,
            $sessionLabId
        ) {
            $facilityMap = $fromSession ? $sessionMap : $facilityMap;

            // A lab user has no map: they see their own lab's users and users with
            // no lab, never another lab's (as getActiveLabScopedUsers()).
            if ($sessionLabId !== null) {
                if ($sessionLabId > 0) {
                    $this->db->whereRaw('(u.testing_lab_id = ? OR u.testing_lab_id IS NULL)', [$sessionLabId]);
                } else {
                    $this->db->whereRaw('u.testing_lab_id IS NULL');
                }
            }

            if (!empty($facilityMap)) {
                if (is_string($facilityMap)) {
                    $facilityMap = explode(",", $facilityMap);
                }
                $facilityIds = array_values(array_filter(array_map('intval', (array) $facilityMap)));
                if ($facilityIds !== []) {
                    // A session's map lists its own users and lab users, who have none
                    [$scopeSql, $scopeParams] = self::mappedUserSql($facilityIds, includeLabUsers: $fromSession);
                    $this->db->whereRaw($scopeSql, $scopeParams);
                }
            }

            if ($status == 'active') {
                $this->db->whereEq('status', 'active');
            }

            if ($updatedDateTime) {
                $this->db->whereRaw('updated_datetime >= ?', [(string) $updatedDateTime]);
            }

            $this->db->orderBy("user_name", "asc");

            if (isset($type) && $type == 'drop-down') {
                $result = $this->db->setQueryOption('DISTINCT')->get('user_details u');
                $userDetails = [];
                foreach ($result as $user) {
                    $userDetails[$user['user_id']] = $user['user_name'];
                }
                return $userDetails;
            } else {
                return $this->db->setQueryOption('DISTINCT')->get('user_details u');
            }
        });
    }

    /**
     * SQL true for a user (alias u) mapped to one of these facilities, or, with
     * $includeLabUsers, a lab user (see isLabUserRole()), who is never mapped.
     *
     * @param list<int> $facilityIds
     * @return array{0: string, 1: list<int>}
     */
    private static function mappedUserSql(array $facilityIds, bool $includeLabUsers): array
    {
        $sql = 'EXISTS (SELECT 1 FROM user_facility_map map WHERE map.user_id = u.user_id'
            . ' AND map.facility_id IN (' . implode(',', array_fill(0, count($facilityIds), '?')) . '))';
        if ($includeLabUsers) {
            $sql = "($sql OR u.role_id IN (SELECT r.role_id FROM roles r WHERE r.access_type = 'testing-lab'"
                . " AND r.role_id <> 1 AND UPPER(TRIM(IFNULL(r.role_code, ''))) <> 'API'))";
        }
        return [$sql, $facilityIds];
    }

    /**
     * A user dropdown list with these saved users added when the list leaves them
     * out. A form shows a saved value only if it is an option, and saves what it
     * shows: a signer no longer in the list would be blanked by an unrelated edit.
     *
     * @param array<string, string> $list user_id => user_name
     * @param array<mixed> $savedUserIds
     * @return array<string, string>
     */
    public function withSavedUsers(array $list, array $savedUserIds): array
    {
        $missing = array_values(array_unique(array_filter(
            array_map(static fn(mixed $id): string => is_scalar($id) ? trim((string) $id) : '', $savedUserIds),
            static fn(string $id): bool => $id !== '' && !array_key_exists($id, $list)
        )));
        if ($missing === []) {
            return $list;
        }
        $rows = $this->db->rawQuery(
            'SELECT user_id, user_name FROM user_details WHERE user_id IN ('
                . implode(',', array_fill(0, count($missing), '?')) . ')',
            $missing
        ) ?: [];
        foreach ($rows as $row) {
            $list[(string) $row['user_id']] = (string) $row['user_name'];
        }
        return $list;
    }

    public function getActiveUsers($facilityMap = null, $updatedDateTime = null)
    {
        return $this->getAllUsers($facilityMap, 'active', null, $updatedDateTime);
    }

    /**
     * Active users an API user may see: those of their facilities, those of their
     * lab, or only themselves. An integration account sees every active user.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getActiveUsersInApiScope(ApiUserScope $scope, ?string $updatedDateTime = null): array
    {
        [$scopeSql, $params] = $scope->users();
        if ($scopeSql === null) {
            $facilities = $scope->facilities();
            return $this->getActiveUsers($facilities === null ? null : implode(',', $facilities), $updatedDateTime) ?: [];
        }
        $sql = "SELECT u.* FROM user_details AS u WHERE u.status = 'active' AND $scopeSql";
        if ($updatedDateTime) {
            $sql .= ' AND u.updated_datetime >= ?';
            $params[] = $updatedDateTime;
        }
        return $this->db->rawQuery("$sql ORDER BY u.user_name ASC", $params) ?: [];
    }

    /**
     * Whether this user row is an integration account, such as an EMR's, which the
     * API never scopes by facility or lab. A row with no such column comes from a
     * server whose migration has not run yet, where no account was told apart.
     *
     * @param array<string, mixed> $user
     */
    public static function isIntegrationAccount(array $user): bool
    {
        return !array_key_exists('api_integration_account', $user) || $user['api_integration_account'] === 'yes';
    }

    /**
     * The columns that save the posted "Integration account" setting, or none when
     * it must not change: nothing valid was posted, the migration has not run, or
     * the operator is a lab's own. Such an operator manages one lab, and an
     * integration account sees every lab.
     *
     * Call it before setting the save's where: it runs a query, which clears one.
     *
     * @return array<string, string>
     */
    public function integrationAccountColumns(mixed $posted): array
    {
        if (!in_array($posted, ['yes', 'no'], true) || $this->commonService->isCloudLisNonAdmin()) {
            return [];
        }
        return $this->hasIntegrationAccountColumn() ? ['api_integration_account' => $posted] : [];
    }

    /** False between a code update and its migration. */
    private function hasIntegrationAccountColumn(): bool
    {
        return $this->db->rawQueryOne("SHOW COLUMNS FROM `$this->table` LIKE 'api_integration_account'") !== null;
    }

    /**
     * Active users the current session may name as a signer, as user_id => user_name.
     *
     * Applies the session's facility map and the lab axis: a cloud-LIS session (a
     * testing-lab user on STS) sees its own lab's users plus users with no lab
     * assigned, never users assigned to another lab. One with no lab resolved sees
     * only users with no lab. A LIS, and every other session, is not narrowed.
     *
     * Deliberately not labAdminScopeWhere(): that fails closed on cloud-LIS, and most
     * STS lab users have no testing_lab_id, so the Tested/Reviewed/Approved By lists
     * came up empty and results could not be entered.
     *
     * @param string|null $privilege        when set, only users whose role has this
     *                                      privilege (privileges.privilege_name)
     * @param bool        $requireSignature only users with a signature uploaded
     *
     * @return array<string, string>
     */
    public function getActiveLabScopedUsers(?string $privilege = null, bool $requireSignature = false): array
    {
        $sql = "SELECT DISTINCT u.user_id, u.user_name FROM user_details u";
        $params = [];
        $where = ["u.status = 'active'"];

        if ($privilege !== null && $privilege !== '') {
            $sql .= " INNER JOIN roles_privileges_map rpm ON rpm.role_id = u.role_id"
                . " INNER JOIN privileges p ON p.privilege_id = rpm.privilege_id";
            $where[] = 'p.privilege_name = ?';
            $params[] = $privilege;
        }

        if ($requireSignature) {
            $where[] = "u.user_signature IS NOT NULL AND u.user_signature <> ''";
        }

        $facilityMap = $_SESSION['facilityMap'] ?? null;
        if (!empty($facilityMap)) {
            $facilityIds = array_values(array_filter(array_map(
                'intval',
                is_array($facilityMap) ? $facilityMap : explode(',', (string) $facilityMap)
            )));
            if ($facilityIds !== []) {
                // Lab users have no map, and are still listed: they enter the results
                [$scopeSql, $scopeParams] = self::mappedUserSql($facilityIds, includeLabUsers: true);
                $where[] = $scopeSql;
                $params = array_merge($params, $scopeParams);
            }
        }

        [$labSql, $labParams] = $this->labUserScope();
        if ($labSql !== null) {
            $where[] = $labSql;
            $params = array_merge($params, $labParams);
        }

        $rows = $this->db->rawQuery(
            "$sql WHERE " . implode(' AND ', $where) . " ORDER BY u.user_name ASC",
            $params
        );
        $users = [];
        foreach ($rows as $row) {
            $users[(string) $row['user_id']] = (string) $row['user_name'];
        }
        return $users;
    }

    /** The columns of a test form that name a user who signs its result. */
    public const SIGNER_COLUMNS = [
        'tested_by', 'result_reviewed_by', 'result_approved_by', 'revised_by', 'authorized_by',
    ];

    /** The date each sign-off records, by its signer's column. */
    private const SIGN_OFF_DATES = [
        'result_reviewed_by' => 'result_reviewed_datetime',
        'result_approved_by' => 'result_approved_datetime',
        'revised_by' => 'revised_on',
        'authorized_by' => 'authorized_on',
    ];

    /**
     * $data, a test form's row about to be saved, with each signer the session
     * may not name put back to what the sample holds. A cloud-LIS session may
     * name its own lab's users and users with no lab, the users
     * getActiveLabScopedUsers() lists. A value that is no user's ID, such as a
     * name some forms take as free text, prints no signature and is saved as
     * posted. The signer the sample already holds stays, though they may have
     * moved to another lab since. Other sessions are not narrowed. $table and
     * $idColumn are the form's table and key, and $sampleId is null for a
     * sample not yet saved. An API save on an STS passes its client's own lab
     * as $apiUsersLab: the client has no session. A LIS is not narrowed. A signer outside the lab never
     * changes the sign-off date the sample holds. Call it before setting the
     * save's WHERE: it reads the database.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function withSignersInScope(
        array $data,
        string $table,
        string $idColumn,
        $sampleId,
        ?int $apiUsersLab = null
    ): array
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $table . $idColumn) !== 1) {
            throw new \InvalidArgumentException('Not a table or column name');
        }
        // This reads the database, which drops a pending WHERE: the caller's update
        // would then change every row. Call it before the WHERE is set.
        if ($this->db->hasPendingConditions()) {
            throw new \LogicException('Check the signers before setting the WHERE of the save');
        }
        [$labSql, $labParams] = $this->labUserScope($apiUsersLab);
        if ($labSql === null) {
            return $data;
        }
        $named = [];
        foreach (array_intersect(self::SIGNER_COLUMNS, array_keys($data)) as $column) {
            $userId = trim((string) ($data[$column] ?? ''));
            if ($userId !== '') {
                $named[$column] = $userId;
            }
        }
        if ($named === []) {
            return $data;
        }
        $refused = array_intersect($named, $this->usersOutOfScope(array_values($named), $labSql, $labParams));
        if ($refused === []) {
            return $data;
        }
        // A refused signer's sign-off date belongs to them: it is kept with them.
        $dates = array_intersect_key(self::SIGN_OFF_DATES, $refused);
        $keep = array_merge(array_keys($refused), array_values(array_filter(
            $dates,
            static fn(string $date): bool => array_key_exists($date, $data)
        )));
        $stored = [];
        if ($sampleId !== null && trim((string) $sampleId) !== '') {
            $stored = $this->db->rawQueryOne(
                'SELECT ' . implode(', ', $keep) . " FROM $table WHERE $idColumn = ?",
                [$sampleId]
            ) ?: [];
        }
        foreach ($refused as $column => $userId) {
            $date = self::SIGN_OFF_DATES[$column] ?? null;
            if ($date !== null && array_key_exists($date, $data)) {
                $data[$date] = $stored[$date] ?? null;
            }
            if ((string) ($stored[$column] ?? '') === $userId) {
                continue;
            }
            $data[$column] = $stored[$column] ?? null;
            LoggerUtility::logWarning('A signer outside the lab was not saved', [
                'table' => $table, 'column' => $column, 'sample' => $sampleId, 'user' => $userId,
            ]);
        }
        return $data;
    }

    /**
     * Who reviewed or approved a result, as [user ID, name], for its report. With
     * no signer recorded, the one the instrument names signs, but only a review or
     * an approval that has a date: without one, nobody is known to have done it.
     * Nobody signs in place of a recorded signer this server does not know.
     *
     * @return array{?string, string}
     */
    public function getResultSigner(
        ?string $recordedId,
        ?string $recordedName,
        ?string $defaultId,
        ?string $signedOn
    ): array {
        if (!empty($recordedId)) {
            return [$recordedId, (string) $recordedName];
        }
        if (empty($defaultId) || empty(DateUtility::humanReadableDateFormat($signedOn ?? ''))) {
            return [null, ''];
        }
        return [$defaultId, (string) $this->getUserNameAndSignature($defaultId)['user_name']];
    }

    /**
     * The signature file of the user who signed a result, or null. The user
     * the result names prints, though they may have moved lab or left since,
     * as on every other test's report. The file is the user's signature now:
     * the result keeps no copy of it. Who may be named a signer is checked
     * when a result is saved: see withSignersInScope().
     */
    public function getSignerSignature($userId): ?string
    {
        if (empty($userId)) {
            return null;
        }
        $row = $this->db->rawQueryOne(
            'SELECT u.user_signature FROM user_details u WHERE u.user_id = ?',
            [(string) $userId]
        );
        $file = trim((string) ($row['user_signature'] ?? ''));
        return $file === '' ? null : $file;
    }

    /**
     * Whether the session may name $userId as a signer: no one named, a
     * session that is not narrowed, or a value withSignersInScope() would
     * save. For a page that names one signer for many samples, such as a
     * result import. Call it before setting a WHERE: it reads the database.
     */
    public function isSignerInScope($userId): bool
    {
        $userId = trim((string) ($userId ?? ''));
        if ($userId === '') {
            return true;
        }
        if ($this->db->hasPendingConditions()) {
            throw new \LogicException('Check the signers before setting the WHERE of the save');
        }
        [$labSql, $labParams] = $this->labUserScope();
        return $labSql === null || $this->usersOutOfScope([$userId], $labSql, $labParams) === [];
    }

    /**
     * Which of $ids, as given, are users outside the lab scope $labSql. An ID
     * that is no user's is not one of them. Each ID is matched by MySQL, as
     * the reports join it, so a change of letter case does not get one past.
     *
     * @param list<string> $ids
     * @param list<int> $labParams
     * @return list<string>
     */
    private function usersOutOfScope(array $ids, string $labSql, array $labParams): array
    {
        $out = [];
        foreach (array_values(array_unique($ids)) as $id) {
            $row = $this->db->rawQueryOne(
                "SELECT MAX($labSql) AS in_scope FROM user_details u WHERE u.user_id = ?",
                array_merge($labParams, [$id])
            );
            if ($row !== null && $row['in_scope'] !== null && (int) $row['in_scope'] !== 1) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * The posted signers $keys, each one the session may not name emptied, so
     * a page saves no signer outside the lab. A signer the record holds, in
     * $held by the same key, stays. See isSignerInScope().
     *
     * @param list<string> $keys
     * @param array<string, mixed> $held
     */
    public function dropPostedSignersOutOfScope(array $keys, array $held = []): void
    {
        foreach ($keys as $key) {
            $posted = trim((string) ($_POST[$key] ?? ''));
            if ($posted === '' || $posted === trim((string) ($held[$key] ?? ''))) {
                continue;
            }
            if (!$this->isSignerInScope($posted)) {
                LoggerUtility::logWarning('A signer outside the lab was not saved', [
                    'field' => $key, 'user' => (string) $_POST[$key],
                ]);
                $_POST[$key] = '';
            }
        }
    }

    /**
     * The lab axis on user_details u. Users are mapped to a lab only on an
     * STS, for its cloud-LIS labs: there a cloud-LIS session, or an API client
     * of a lab ($forLab), sees its own lab's users and users with no lab, and
     * a cloud-LIS session with no lab sees only users with no lab. A LIS is
     * one lab, and every other caller is not narrowed: null.
     *
     * @return array{?string, list<int>}
     */
    private function labUserScope(?int $forLab = null): array
    {
        if (!$this->commonService->isSTSInstance()) {
            return [null, []];
        }
        if ($forLab !== null && $forLab > 0) {
            $labId = $forLab;
        } elseif ($this->commonService->isCloudLISMode()) {
            $labId = (int) ($this->commonService->getOwnLabId() ?? 0);
        } else {
            return [null, []];
        }
        return $labId > 0
            ? ['(u.testing_lab_id = ? OR u.testing_lab_id IS NULL)', [$labId]]
            : ['u.testing_lab_id IS NULL', []];
    }

    /**
     * A copy of $users that also holds $savedUserId, for one dropdown showing a
     * saved value. A signer saved earlier may no longer pass the role, signature
     * or lab filter; without this the dropdown renders blank and a re-save clears
     * the value. Apply it per field, never to a shared list: the kept user must
     * not become selectable on other records or cards.
     *
     * @param array<string, string> $users
     * @return array<string, string>
     */
    public function withSavedUser(array $users, $savedUserId): array
    {
        $savedUserId = (string) ($savedUserId ?? '');
        if ($savedUserId !== '' && !isset($users[$savedUserId])) {
            $users[$savedUserId] = $this->getUserName($savedUserId) ?? $savedUserId;
        }
        return $users;
    }

    public function getUserName($userId)
    {
        if (empty($userId) || $userId == '') {
            return null;
        }
        return MemoUtility::remember(function () use ($userId) {

            $this->db->whereEq('user_id', $userId);
            return $this->db->getValue($this->table, 'user_name', 1);
        });
    }

    /**
     * @param int|null $labId the lab the name was recorded at. When given, only that
     *                        lab's users and users with no lab are considered, its own
     *                        first, and a new user is created in that lab: on a server
     *                        shared by many labs, two labs can each have a "john".
     * @param bool $unclaimedOnly with $labId, a user with no lab counts only when it has
     *                        no login either: on the STS, a user with a login and no lab
     *                        is an STS account, which no lab may claim by name.
     */
    public function getOrCreateUser(
        $name,
        $status = 'active',
        $role = 4,
        ?int $labId = null,
        bool $unclaimedOnly = false
    ) {
        // No name, no user. A blank name never matches user_name, so each call used
        // to insert another nameless user: one per analyzer row with no tester.
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }
        $labId = $labId > 0 ? $labId : null;

        $uQuery = "SELECT `user_id`
                    FROM $this->table
                    WHERE (user_name = ?
                        OR (JSON_VALID(interface_user_name)
                            AND JSON_CONTAINS(interface_user_name, JSON_QUOTE(?), '$')
                        ))";
        $params = [$name, $name];
        if ($labId !== null && $unclaimedOnly) {
            $uQuery .= " AND (testing_lab_id = ? OR " . self::UNCLAIMED_ON_STS_SQL . ")
                        ORDER BY COALESCE(testing_lab_id, 0) = 0
                        LIMIT 1";
            $params[] = $labId;
        } elseif ($labId !== null) {
            $uQuery .= " AND (testing_lab_id = ? OR testing_lab_id IS NULL)
                        ORDER BY testing_lab_id IS NULL
                        LIMIT 1";
            $params[] = $labId;
        }

        $result = $this->db->rawQueryOne($uQuery, $params);
        $storedName = InputSanitizer::withoutTags($name);
        if ($result == null && $storedName !== $name) {
            // An earlier call may have created this user, with the name as stored below
            $result = $this->db->rawQueryOne($uQuery, array_replace($params, [$storedName, $storedName]));
        }
        if ($result == null) {
            $userId = $this->newUserId($storedName, $labId);
            // Kept as the user's name on the analyzer too, so it still finds the user
            // once someone corrects user_name. The user form splits these at a comma.
            $interfaceNames = str_contains($storedName, ',') ? null : json_encode([$storedName]);
            // Another import may add the same user meanwhile: then it is there already
            $this->db->rawQuery(
                "INSERT INTO $this->table
                    (user_id, user_name, interface_user_name, role_id, status, testing_lab_id)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)",
                [$userId, $storedName, $interfaceNames, $role, $status, $labId]
            );
        } else {
            $userId = $result['user_id'];
        }

        return $userId;
    }

    /**
     * The ID for a new user known only by a name. A lab's user gets the same ID on
     * the lab and on the STS, made from the lab's ID and the name, so a user both
     * of them add is one user once the lab's users sync. If the user with that ID
     * was renamed or moved since, the new user gets an ID of its own.
     *
     * Anyone who knows the lab and the name can work the ID out, so it starts with
     * its lab, and only that lab may send it: see labMaySendUserId().
     */
    private function newUserId(string $name, ?int $labId): string
    {
        if ($labId !== null) {
            // The name is matched whatever its case, so the ID ignores the case too
            $userId = "lab$labId-" . MiscUtility::generateUUIDv5(mb_strtolower($name));
            $holder = $this->db->rawQueryOne(
                "SELECT user_name, interface_user_name, testing_lab_id FROM $this->table WHERE user_id = ?",
                [$userId]
            );
            // The lookup by name misses an analyzer name in another case, and a user
            // another import added meanwhile
            $names = json_decode((string) ($holder['interface_user_name'] ?? ''), true);
            $names = array_map(strval(...), [$holder['user_name'] ?? '', ...(is_array($names) ? $names : [])]);
            $sameUser = $holder != null && (int) $holder['testing_lab_id'] === $labId
                && in_array(mb_strtolower($name), array_map(mb_strtolower(...), $names), true);
            if ($holder == null || $sameUser) {
                return $userId;
            }
        }
        return MiscUtility::generateUUID();
    }

    /**
     * Whether this is an ID a user can have: letters, digits, "-" and "_", with a
     * letter or digit at each end. MySQL and the name of a signature file each take
     * some other characters for these, or skip them, so an ID with any other
     * character could stand for another user.
     */
    public static function isUserId(string $userId): bool
    {
        return strlen($userId) <= 50 && preg_match('/^[A-Za-z0-9]([A-Za-z0-9_-]*[A-Za-z0-9])?$/D', $userId) === 1;
    }

    /**
     * Whether a user with this ID may be added or changed from outside: by the lab
     * $labId, or with null, by a caller nobody has identified. An ID newUserId()
     * made is its own lab's only.
     */
    public static function labMaySendUserId(string $userId, ?int $labId): bool
    {
        if (!self::isUserId($userId)) {
            return false;
        }
        $made = preg_match('/^lab([0-9]+)-[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $userId, $parts) === 1;
        return !$made || ($labId !== null && $parts[1] === (string) $labId);
    }

    /**
     * The active user an API token belongs to, or null.
     *
     * The token is the user's current one, or the one before it while that still
     * works (see renewToken()). An API call asks this three times: the token check,
     * the page, and the renewal after it. The last answer is kept, so the user is
     * read once. It lives as long as this service, one web request; the request was
     * let in by the first answer, and every token write here drops it.
     */
    public function findUserByApiToken(?string $token = null): ?array
    {
        if ($token === null || $token === '' || $token === '0') {
            return null;
        }
        if ($this->lastTokenUser !== null && $this->lastTokenUser[0] === $token) {
            return $this->lastTokenUser[1];
        }

        $this->db->whereEq('u.api_token', $token);
        $this->db->whereEq('u.status', 'active');
        $this->db->innerJoin("roles r", "u.role_id=r.role_id");
        $user = $this->db->getOne("$this->table as u") ?: null;
        $viaPrevious = false;
        if ($user === null) {
            $user = $this->findUserByPreviousToken($token);
            $viaPrevious = $user !== null;
        }

        // No user is null: it used to come back as an array holding only access_type.
        if ($user === null) {
            return null;
        }
        // The token before is not for the pages; renewal reads it from here.
        $previous = [
            // Before the 5.9.23 migration there is nowhere to keep it, so no renewal.
            'kept' => array_key_exists('api_token_previous', $user),
            'via' => $viaPrevious,
            'token' => $user['api_token_previous'] ?? null,
            'until' => $user['api_token_previous_until'] ?? null,
            'idleKept' => array_key_exists('api_token_previous_last_used', $user),
            'lastUsed' => $user['api_token_previous_last_used'] ?? null,
        ];
        unset($user['api_token_previous'], $user['api_token_previous_until'], $user['api_token_previous_last_used']);
        if (empty($user['access_type'])) {
            // in case of empty access_type, set default access_type
            // if the instance is STS, set access_type to collection-site
            // else set access_type to testing-lab
            $user['access_type'] = ($this->commonService->isSTSInstance()) ? 'collection-site' : 'testing-lab';
        }
        $this->lastTokenUser = [$token, $user, $previous];
        return $user;
    }

    /**
     * The active user whose token before the current one is $token, while it still
     * works: before its end, and used in the last PREVIOUS_TOKEN_IDLE_DAYS.
     */
    private function findUserByPreviousToken(string $token): ?array
    {
        $sql = "SELECT * FROM `$this->table` AS u INNER JOIN roles r ON u.role_id = r.role_id
                 WHERE u.api_token_previous = ? AND u.status = 'active'
                   AND (u.api_token_previous_until IS NULL OR u.api_token_previous_until > ?)";
        $now = DateUtility::getCurrentDateTime();
        $idleSince = self::previousTokenIdleCutoff();
        try {
            try {
                return $this->db->rawQueryOne(
                    "$sql AND (u.api_token_previous_last_used IS NULL OR u.api_token_previous_last_used >= ?)",
                    [$token, $now, $idleSince]
                ) ?: null;
            } catch (Throwable $e) {
                // Between this code and the 5.9.29 migration: no idle end yet.
                if (!str_contains($e->getMessage(), 'api_token_previous_last_used')) {
                    throw $e;
                }
                return $this->db->rawQueryOne($sql, [$token, $now]) ?: null;
            }
        } catch (Throwable $e) {
            // Before the 5.9.23 migration has added the column: nothing to find, nothing to log.
            if (!str_contains($e->getMessage(), 'Unknown column')) {
                LoggerUtility::logError('Could not look up a previous API token', ['error' => $e->getMessage()]);
            }
            return null;
        }
    }

    public function findUserByUserId(?string $userId = null, $specificColumns = '*'): ?array
    {
        if ($userId !== null && $userId !== '' && $userId !== '0') {
            $this->db->whereEq('u.user_id', $userId);
            $this->db->whereEq('u.status', 'active');
            $this->db->innerJoin("roles r", "u.role_id=r.role_id");
            $return = $this->db->getOne("$this->table as u", $specificColumns);
        } else {
            $return = null;
        }
        return $return;
    }

    /** Whether the token is an active user's, of a role that exists, as findUserByApiToken() needs. */
    public function validateAuthToken(?string $token = null): bool
    {
        return $this->findUserByApiToken($token) !== null;
    }

    /**
     * The token a client should use from now on, renewing it when it is due.
     *
     * With a token found: 'token_updated' says whether the client must change to
     * 'new_token', and 'token' is the one to use. $userId is given when signing in
     * with a password: the user's stored token is passed then, not one a client
     * sent, and without one the user gets a new token. Otherwise null.
     */
    public function handleTokenAuthentication(?string $token, ?string $userId = null): ?array
    {
        $result = $this->findUserByApiToken($token);

        if ($result !== null) {
            $current = (string) $result['api_token'];
            $newToken = null;
            $step = $this->tokenStep($token);
            if ($step === 'resend') {
                // The client still has the token before: give it the new one again,
                // until a call that keeps it comes.
                $newToken = $current;
                $this->notePreviousTokenUse((string) $result['user_id'], (string) $token);
            } elseif ($step === 'confirm') {
                // Signing in shows no client has the new token.
                if ($userId === null) {
                    $this->confirmTokenUse($token);
                }
            } elseif ($step === 'renew') {
                try {
                    $newToken = $this->renewToken(
                        (string) $result['user_id'],
                        $current,
                        $this->lastTokenUser[2]['idleKept'] ?? false
                    );
                } catch (Throwable $e) {
                    // The current token still works: a renewal that failed waits for
                    // the next call, and a password sign-in still signs in.
                    LoggerUtility::logError('Could not renew an API token', ['error' => $e->getMessage()]);
                }
            }

            $result['token_updated'] = $newToken !== null;
            $result['new_token'] = $newToken;
            $result['token'] = $newToken ?? $current;
        } elseif ($userId !== null) {
            $newToken = $this->updateUserToken($userId);
            $result = [
                'token' => $newToken,
                'token_updated' => true,
                'new_token' => $newToken
            ];
        } else {
            return null;
        }

        return $result;
    }

    /**
     * The token to send back with the answer to a successful call made with $token,
     * or null when the client keeps the one it has. Renews a token that is due,
     * sends the new token again to a client still on the one before, and confirms
     * the first use of a renewed token. A renewal that fails is logged and waits for
     * the next call: the call's own work is done.
     */
    public function tokenToSendAfterCall(?string $token): ?string
    {
        try {
            if (!$this->tokenNeedsAttention($token)) {
                return null;
            }
            $user = $this->handleTokenAuthentication($token);
        } catch (Throwable $e) {
            LoggerUtility::logError('Could not renew an API token', ['error' => $e->getMessage()]);
            return null;
        }
        return ($user['token_updated'] ?? false) === true ? (string) $user['new_token'] : null;
    }

    /**
     * What a successful call with $token does to it: 'resend' the new token to a
     * client still on the one before, 'confirm' the first use of a renewed token,
     * 'renew' a token that is due, or null for nothing. Read from the user already
     * looked up, so it costs no query beyond that.
     */
    private function tokenStep(?string $token): ?string
    {
        $user = $this->findUserByApiToken($token);
        if ($user === null) {
            return null;
        }
        $previous = $this->lastTokenUser[2];
        $previousWorks = $previous['token'] !== null
            && ($previous['until'] === null || strtotime((string) $previous['until']) > time())
            && ($previous['lastUsed'] === null || (string) $previous['lastUsed'] >= self::previousTokenIdleCutoff());
        if ($previous['via']) {
            return 'resend';
        }
        if ($previousWorks && $previous['until'] === null) {
            return 'confirm';
        }
        // Not while the token before still works: renewing would end it early.
        if ($previous['kept'] && !$previousWorks && $this->renewalDue($user)) {
            return 'renew';
        }
        return null;
    }

    /**
     * The token before works while its last use is on or after this time: the
     * start of the day PREVIOUS_TOKEN_IDLE_DAYS ago. Only the day's first use is
     * written, so a cutoff by the day never ends it before the full days are over.
     */
    private static function previousTokenIdleCutoff(): string
    {
        // Calendar days, not 86400-second steps: a clock change must not move the day.
        return Carbon::today()->subDays(self::PREVIOUS_TOKEN_IDLE_DAYS)->format('Y-m-d 00:00:00');
    }

    /**
     * A successful call came with the token before: it keeps working for
     * PREVIOUS_TOKEN_IDLE_DAYS from today. Written once a day, not on every call.
     */
    private function notePreviousTokenUse(string $userId, string $previousToken): void
    {
        $previous = $this->lastTokenUser[2] ?? null;
        $today = substr(DateUtility::getCurrentDateTime(), 0, 10);
        if ($previous === null || !$previous['idleKept'] || str_starts_with((string) $previous['lastUsed'], $today)) {
            return;
        }
        try {
            $this->db->rawQuery(
                "UPDATE `$this->table` SET api_token_previous_last_used = ?
                  WHERE user_id = ? AND api_token_previous = ?",
                [DateUtility::getCurrentDateTime(), $userId, $previousToken]
            );
            $this->lastTokenUser = null;
        } catch (Throwable $e) {
            // The call's work is done: the next call writes the date.
            LoggerUtility::logError('Could not note a previous API token\'s use', ['error' => $e->getMessage()]);
        }
    }

    /** Whether a successful call with $token changes or hands out a token. */
    public function tokenNeedsAttention(?string $token): bool
    {
        return $this->tokenStep($token) !== null;
    }

    /**
     * Whether the user's token is old enough to renew: older than their own
     * api_token_exipiration_days, or the api_token_renewal_days setting when they
     * have none. 0, or no setting, never renews; nor does a token with no date.
     *
     * @param array<string, mixed> $user
     */
    private function renewalDue(array $user): bool
    {
        $days = $user['api_token_exipiration_days'] ?? null;
        if ($days === null || $days === '') {
            $days = $this->commonService->getGlobalConfig('api_token_renewal_days');
        }
        $days = filter_var($days, FILTER_VALIDATE_INT);
        $issued = (string) ($user['api_token_generated_datetime'] ?? '');
        if ($days === false || $days <= 0 || $issued === '' || $issued === '0') {
            return false;
        }
        $issuedAt = strtotime($issued);
        return $issuedAt !== false && time() > $issuedAt + $days * 86400;
    }

    /**
     * Give the user a new token, and keep $current working beside it until a
     * client first uses the new one (see startPreviousTokenGrace()). A client that
     * never takes the new one keeps working while it keeps calling (see
     * notePreviousTokenUse()).
     *
     * Two calls renewing at once write once: the second finds the token changed
     * and hands out the one the first wrote.
     *
     * @param bool $idleKept whether user_details has api_token_previous_last_used
     */
    private function renewToken(string $userId, string $current, bool $idleKept): ?string
    {
        $newToken = ApiService::generateAuthToken();
        $now = DateUtility::getCurrentDateTime();
        $this->lastTokenUser = null;
        // The call renewing it is the token before's last use so far.
        $lastUsed = $idleKept ? ', api_token_previous_last_used = ?' : '';
        $this->db->rawQuery(
            "UPDATE `$this->table`
                SET api_token = ?, api_token_generated_datetime = ?,
                    api_token_previous = ?, api_token_previous_until = NULL$lastUsed
              WHERE user_id = ? AND api_token = ?",
            $idleKept
                ? [$newToken, $now, $current, $now, $userId, $current]
                : [$newToken, $now, $current, $userId, $current]
        );
        if ((int) $this->db->count > 0) {
            return $newToken;
        }
        // rawQueryOne, not rawQueryValue: that gives [null] for a NULL token.
        $renewed = $this->db->rawQueryOne(
            "SELECT api_token FROM `$this->table` WHERE user_id = ? AND api_token_previous = ?",
            [$userId, $current]
        );
        $token = $renewed['api_token'] ?? null;
        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * A client used $token, its user's current token, in a call that succeeded.
     * On the first such use after a renewal, the token before has
     * PREVIOUS_TOKEN_GRACE_DAYS left, for other phones signed in as this user.
     * Endpoints that check tokens themselves, outside ApiAuthMiddleware, call this.
     */
    public function confirmTokenUse(?string $token): void
    {
        $user = $this->findUserByApiToken($token);
        $previous = $this->lastTokenUser[2] ?? null;
        if ($user === null || $previous === null || $previous['via'] || $previous['token'] === null) {
            return;
        }
        if ($previous['until'] === null) {
            try {
                $this->startPreviousTokenGrace((string) $user['user_id'], (string) $user['api_token']);
            } catch (Throwable $e) {
                // The call's work is done: the next call starts the countdown.
                LoggerUtility::logError('Could not start a previous API token\'s end', ['error' => $e->getMessage()]);
            }
        }
    }

    /** The token before $current works for PREVIOUS_TOKEN_GRACE_DAYS more, then no more. */
    private function startPreviousTokenGrace(string $userId, string $current): void
    {
        $this->lastTokenUser = null;
        $until = date('Y-m-d H:i:s', time() + self::PREVIOUS_TOKEN_GRACE_DAYS * 86400);
        $this->db->rawQuery(
            "UPDATE `$this->table` SET api_token_previous_until = ?
              WHERE user_id = ? AND api_token = ?
                AND api_token_previous IS NOT NULL AND api_token_previous_until IS NULL",
            [$until, $userId, $current]
        );
    }

    /**
     * The columns that set a new token for a user, by sign-in or by hand: the
     * token before stops working with the same write.
     *
     * Call it before setting the update's where: its first call runs a query,
     * and a query clears a where still waiting for its update.
     *
     * @return array<string, ?string>
     */
    public function newTokenColumns(?string $token): array
    {
        $columns = [
            'api_token' => $token,
            'api_token_generated_datetime' => $token === null ? null : DateUtility::getCurrentDateTime(),
        ];
        // Before the 5.9.23 migration there is no token before.
        $this->hasPreviousTokenColumns ??= $this->db->rawQueryOne(
            "SHOW COLUMNS FROM `$this->table` LIKE 'api_token_previous'"
        ) !== null;
        if ($this->hasPreviousTokenColumns) {
            $columns['api_token_previous'] = null;
            $columns['api_token_previous_until'] = null;
        }
        return $columns;
    }

    /** A new token for a user signing in, replacing any they had. */
    private function updateUserToken(string $userId): ?string
    {
        $newToken = ApiService::generateAuthToken();

        // The old token is no one's now. The columns first: their query clears a
        // pending where, and the update would then reach every user.
        $columns = $this->newTokenColumns($newToken);
        $this->lastTokenUser = null;
        $this->db->whereEq('user_id', $userId);
        if (!$this->db->update($this->table, $columns)) {
            // Log error or handle failed update scenario
            error_log("Failed to update the user token in the database for user ID: $userId");
            return null;
        }
        return $newToken;
    }


    public function getUserRole(string $userId)
    {
        $query = "SELECT r.*
                    FROM roles as r
                    INNER JOIN user_details as u ON u.role_id=r.role_id
                    WHERE u.user_id = ?";
        return $this->db->rawQueryOne($query, [$userId]);
    }

    public function getUserRolePrivileges(string $userId): array
    {
        $response = [];
        $query = "SELECT r.role_id,
                    r.role_code,
                    r.role_name,
                    r.access_type,
                    res.module,
                    p.privilege_id,
                    p.resource_id,
                    p.privilege_name,
                    p.display_name
                    FROM roles as r
                    INNER JOIN roles_privileges_map as rpm ON rpm.role_id=r.role_id
                    INNER JOIN privileges as p ON rpm.privilege_id=p.privilege_id
                    INNER JOIN resources as res ON res.resource_id=p.resource_id
                    INNER JOIN user_details as u ON u.role_id=r.role_id
                    WHERE u.user_id = ?
                    ORDER by res.module, p.resource_id, p.display_name";
        $resultSet = $this->db->rawQuery($query, [$userId]);
        foreach ($resultSet as $row) {
            $response['role']['name'] = $row['role_name'];
            $response['role']['code'] = $row['role_code'];
            $response['role']['type'] = $row['access_type'];

            $row['display_name'] = strtolower(trim((string) preg_replace("![^a-z0-9]+!i", " ", (string) $row['display_name'])));
            $row['display_name'] = preg_replace("![^a-z0-9]+!i", "-", $row['display_name']);
            $response['privileges'][$row['module']][$row['resource_id']][] = $row['display_name'];
        }
        return $response;
    }

    public function recordLoginAttempt($loginId, $loginStatus, $userId = null): void
    {
        /** @var ServerRequestInterface $request */
        $request = AppRegistry::get('request');

        $data = [
            'login_id' => $loginId,
            'user_id' => $userId,
            'login_attempted_datetime' => DateUtility::getCurrentDateTime(),
            'login_status' => $loginStatus,
            'ip_address' => $this->commonService->getClientIpAddress($request),
            'browser' => $this->commonService->getClientBrowser($request),
            'operating_system' => $this->commonService->getClientOS($request)
        ];
        $this->db->insert('user_login_history', $data);
    }

    /**
     * A user's latest login attempts, newest first: the attempts made with
     * their login ID and the ones recorded against their user ID.
     *
     * @return list<array<string, mixed>>
     */
    public function getLoginHistory(string $loginId, string $userId, int $limit = 25): array
    {
        $this->db->reset();
        $this->db->whereRaw('login_id = ? OR user_id = ?', [$loginId, $userId]);
        $this->db->orderBy('login_attempted_datetime', 'DESC');
        $this->db->orderBy('history_id', 'DESC');

        return $this->db->get('user_login_history', $limit) ?: [];
    }

    /**
     * Whether another user on this instance already signs in with this login ID.
     *
     * The check is instance-wide, whatever the user's lab: sign-in looks a user
     * up by login ID alone, so two users with one login ID would collide there.
     * user_details has no unique key on login_id, so the saves must ask this
     * first. The column's collation ignores case, and so does this check.
     *
     * @param ?string $exceptUserId the user being edited, who may keep their own login ID
     */
    public function isLoginIdTaken(string $loginId, ?string $exceptUserId = null): bool
    {
        $loginId = trim($loginId);
        if ($loginId === '') {
            return false;
        }

        $this->db->reset();
        $this->db->whereEq('login_id', $loginId);
        if ($exceptUserId !== null && $exceptUserId !== '') {
            $this->db->whereNotEq('user_id', $exceptUserId);
        }

        return $this->db->getValue('user_details', '1') !== null;
    }

    /** The longest login ID user_details.login_id holds. */
    public const int LOGIN_ID_MAX_LENGTH = 255;

    /** Whether the end of this request already releases the login ID lock. */
    private bool $loginIdUnlockRegistered = false;

    /** How long a save waits for another save's login ID lock before it gives up. */
    public const int LOGIN_ID_LOCK_WAIT_SECONDS = 5;

    /**
     * Holds this database's login ID lock, so two saves cannot both find a login
     * ID free and both write it. Take it before isLoginIdTaken() and release it
     * after the write. Whatever ends the request without releasing it, such as
     * exit, a redirect or an error, the lock goes with the request: MySQL alone
     * would keep it, as the connection is persistent and outlives the request,
     * and every later save would wait for an idle PHP worker. The lock is named by a checksum of the database name, which keeps the name
     * under MySQL's 64-character limit whatever the database is called.
     *
     * @return bool false if another save held the lock for the whole wait; the
     *              caller must then refuse its save, not go on without the lock
     */
    public function lockLoginIds(int $waitSeconds = self::LOGIN_ID_LOCK_WAIT_SECONDS): bool
    {
        $locked = (int) $this->db->rawQueryValue(
            "SELECT GET_LOCK(CONCAT('intelis-login-id:', CRC32(DATABASE())), ?) LIMIT 1",
            [$waitSeconds]
        ) === 1;

        if ($locked && !$this->loginIdUnlockRegistered) {
            $this->loginIdUnlockRegistered = true;
            register_shutdown_function(function (): void {
                try {
                    $this->unlockLoginIds();
                } catch (Throwable) {
                    // The connection is gone, and the lock with it.
                }
            });
        }

        return $locked;
    }

    public function unlockLoginIds(): void
    {
        $this->db->rawQueryValue("SELECT RELEASE_LOCK(CONCAT('intelis-login-id:', CRC32(DATABASE()))) LIMIT 1");
    }

    public function passwordHash($password): ?string
    {
        if (empty($password)) {
            return null;
        }

        $options = [
            'cost' => $this->passwordCost
        ];

        return password_hash((string) $password, PASSWORD_BCRYPT, $options);
    }

    /**
     * Whether $password, exactly as the user typed it, is this user's password.
     *
     * Until 2026-08-12 the forms hashed the password after HTML sanitizing, so a
     * password with & or < was stored as the hash of, say, "a&amp;b"; sign-in then
     * compared the sanitized text too. Since then the typed text is hashed. When the
     * typed text does not match, its old sanitized form is tried, which is exactly
     * how every sign-in worked before. That hash is kept as it is: rewriting it could
     * lock out someone whose password really contains "&amp;".
     *
     * Callers pass the raw password (_rawInput()), never the sanitized $_POST copy,
     * and the user's id when they have it, so a cost rehash rewrites only that user:
     * login_id is not unique. $rehash false is for a hash kept outside user_details.
     */
    public function passwordVerify($loginId, $password, $hash, ?string $userId = null, bool $rehash = true)
    {
        if (empty($password) || empty($hash)) {
            return false;
        }

        if (password_verify((string) $password, (string) $hash)) {
            if ($rehash && password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => $this->passwordCost])) {
                $newHash = $this->passwordHash($password);
                // With neither id there is no row to update. where() wrote "login_id = NULL"
                // here, which matched nothing.
                if ($userId !== null && $userId !== '') {
                    $this->db->whereEq('user_id', $userId);
                    $this->db->update($this->table, ['password' => $newHash]);
                } elseif ((string) $loginId !== '') {
                    $this->db->whereEq('login_id', (string) $loginId);
                    $this->db->update($this->table, ['password' => $newHash]);
                }
            }
            return true;
        }

        return self::matchesOldForm((string) $password, (string) $hash);
    }

    /** Whether $hash is of $password's pre-2026-08-12 sanitized form (see passwordVerify()). */
    private static function matchesOldForm(string $password, string $hash): bool
    {
        $sanitized = self::sanitizedAsBefore($password);
        return $sanitized !== $password && password_verify($sanitized, $hash);
    }

    /**
     * What _sanitizeInput() makes of a string: the form the password forms hashed
     * before 2026-08-12. The same steps as its string branch, called directly so
     * they are the real ones wherever this runs.
     */
    public static function sanitizedAsBefore(string $password): string
    {
        $value = MiscUtility::toUtf8($password);
        $value = MiscUtility::cleanString($value);
        return InputSanitizer::purifiedAsBefore(is_string($value) ? $value : '');
    }

    /**
     * The rule the password forms show: 8+ characters, a letter and a number.
     * The pages print it into their scripts, so it must also work in JavaScript.
     * No repeat inside a repeat: that froze the page on a long password.
     */
    public static function passwordRule(): string
    {
        return '/^(?=.*[0-9])(?=.*[a-zA-Z])[a-zA-Z0-9!@#\$%\^\&*\)\(+=. _-]{8,}$/';
    }

    /**
     * Why a signed-in user's own password change must be refused, or null to allow it.
     *
     * The current password is checked here, on the server: a form's own check is skipped
     * by a direct POST, so without this an unattended session could change the password.
     *
     * @param string $storedHash the user's password hash as stored
     */
    public function passwordChangeRefusal(
        string $loginId,
        string $storedHash,
        string $currentPassword,
        string $newPassword,
        string $confirmPassword,
        ?string $userId = null
    ): ?string {
        if ($currentPassword === '' || trim($newPassword) === '') {
            return _translate("Please enter your current password and a new password.");
        }
        if (!$this->passwordVerify($loginId, $currentPassword, $storedHash, $userId)) {
            return _translate("Current password is incorrect.");
        }
        if ($newPassword !== $confirmPassword) {
            return _translate("New password and confirm password do not match.");
        }
        if (!preg_match(self::passwordRule(), $newPassword)) {
            return _translate(
                "Password must be at least 8 characters long and must include AT LEAST one number, " .
                    "one alphabet and may have special characters."
            );
        }
        // Against the hash, not the typed text: bcrypt reads only the first 72 bytes,
        // so a long password changed after those would still be the same password
        if (password_verify($newPassword, $storedHash) || self::matchesOldForm($newPassword, $storedHash)) {
            return _translate("Your new password cannot be same as the current password. Please try another password.");
        }
        return null;
    }

    public function saveUserAttributes($data, $userId)
    {
        if (!isset($data) || empty($data) || !isset($userId) || empty($userId)) {
            return null;
        }
        $saveData['user_attributes'] = empty($data) ? null : $this->db->func($data);
        $this->db->whereEq('user_id', $userId);
        return $this->db->update($this->table, $saveData);
    }

    /**
     * Failed sign-ins for a login since its last successful one, within the last
     * $intervalMinutes minutes, and when the latest of them was.
     *
     * Ordered by history_id, not by time: a failure and a success in the same second
     * still come out in the order they happened. Both lookups stay inside the window,
     * so they use the (login_status, login_attempted_datetime) index.
     *
     * @return array{count: int, lastFailed: ?string}
     */
    public function failedLoginsSinceLastSuccess(string $loginId, int $intervalMinutes = 15, ?string $userId = null): array
    {
        $now = DateUtility::getCurrentDateTime();
        // With $userId, only that account's rows count, failures and successes alike
        $byUser = $userId === null ? '' : ' AND f.user_id = ?';
        $byUserS = $userId === null ? '' : ' AND s.user_id = ?';
        $params = [$loginId, $now, $intervalMinutes];
        if ($userId !== null) {
            $params[] = $userId;
        }
        array_push($params, $loginId, $now, $intervalMinutes);
        if ($userId !== null) {
            $params[] = $userId;
        }
        $row = $this->db->rawQueryOne(
            "SELECT COUNT(*) AS failed, MAX(f.login_attempted_datetime) AS lastFailed
            FROM user_login_history f
            WHERE f.login_id = ? AND f.login_status = 'failed'
            AND f.login_attempted_datetime >= DATE_SUB(?, INTERVAL ? MINUTE)$byUser
            AND f.history_id > COALESCE((
                SELECT MAX(s.history_id) FROM user_login_history s
                WHERE s.login_id = ? AND s.login_status IN ('successful', 'success')
                AND s.login_attempted_datetime >= DATE_SUB(?, INTERVAL ? MINUTE)$byUserS
            ), 0)",
            $params
        );

        return ['count' => (int) ($row['failed'] ?? 0), 'lastFailed' => $row['lastFailed'] ?? null];
    }

    /** Failed sign-ins since the last successful one, within LOCK_MINUTES, that lock a login. */
    public const int LOCK_AFTER_FAILURES = 5;
    public const int LOCK_MINUTES = 15;

    /**
     * Whether a user with this role works as a lab user: a testing-lab role that is
     * neither the admin role nor an API role. A lab user is scoped by lab and is not
     * mapped to facilities, which are for collection sites. An admin can be mapped
     * to limit an STS admin to a region, and an API user's map scopes the app API.
     */
    public function isLabUserRole(mixed $roleId): bool
    {
        if (!is_scalar($roleId) || (int) $roleId <= 0 || (int) $roleId === 1) {
            return false;
        }
        $role = $this->db->rawQueryOne('SELECT access_type, role_code FROM roles WHERE role_id = ?', [(int) $roleId]);
        return ($role['access_type'] ?? null) === 'testing-lab'
            && strtoupper(trim((string) ($role['role_code'] ?? ''))) !== 'API';
    }

    /**
     * Whether a login is locked: LOCK_AFTER_FAILURES failed sign-ins since the last
     * successful one, within LOCK_MINUTES. A locked login is refused without checking
     * the password, and the refusal is not recorded: recorded, anyone could keep a
     * login locked by sending it. With $userId, only that account's rows count.
     */
    public function isLoginLocked(string $loginId, ?string $userId = null): bool
    {
        $failures = $this->failedLoginsSinceLastSuccess($loginId, self::LOCK_MINUTES, $userId);
        return $failures['count'] >= self::LOCK_AFTER_FAILURES;
    }

    public function continuousFailedLogins($loginId, $intervalMinutes = 15)
    {
        // Sign-ins are recorded as 'successful'; this once counted 'success', so a
        // successful sign-in never cleared the failures before it
        $attempts = $this->failedLoginsSinceLastSuccess((string) $loginId, (int) $intervalMinutes);

        $key = SecurityService::LOGIN_ATTEMPTS_KEY;

        // consider failed if there are 3 or more failed attempts since the last
        // successful one in the last $intervalMinutes minutes
        $_SESSION[$key] = [
            'failedAttempts' => 0,
            'lastFailedLogin' => null
        ];

        if ($attempts['count'] >= 3) {
            $_SESSION[$key]['failedAttempts'] = $attempts['count'];
            $_SESSION[$key]['lastFailedLogin'] = $attempts['lastFailed'];
        }

        // how many continuous failed attempts in the last $intervalMinutes minutes
        return $_SESSION[$key]['failedAttempts'];
    }

    /**
     * $userId is a string: user_details.user_id is a VARCHAR(50) holding a UUID, and
     * user_preferences.user_id is half of that table's primary key. Typed int, every
     * id starting with a hex letter collapsed to 0 and those users would have shared
     * one preferences row.
     */
    public function savePreferences(string $userId, string $page, array $newPreferences): bool
    {
        $pageId = MiscUtility::generateUUIDv5($page); // Generating UUIDv5 based on page name

        // Retrieve current preferences
        $currentPreferencesJson = $this->getPreferencesJson($userId, $pageId);

        // Validate and decode current preferences, ensuring it's always an array
        $currentPreferences = JsonUtility::isJSON($currentPreferencesJson) ? JsonUtility::decodeJson($currentPreferencesJson) : [];

        // Merge current preferences with new preferences
        $updatedPreferences = array_merge($currentPreferences, $newPreferences);

        // Use JsonUtility to safely encode the merged preferences
        $updatedPreferencesJson = JsonUtility::toJSON($updatedPreferences);

        $data = [
            'user_id' => $userId,
            'page_id' => $pageId,
            'preferences' => $updatedPreferencesJson,
            'updated_datetime' => DateUtility::getCurrentDateTime() // Assuming you have a DateUtility to get the current date and time
        ];

        // Define which columns should be updated on duplicate key
        $updateColumns = [
            'preferences' => $updatedPreferencesJson,
            'updated_datetime' => DateUtility::getCurrentDateTime()
        ];

        // Use the upsert method from DatabaseService
        return $this->db->upsert('user_preferences', $data, $updateColumns);
    }

    public function getPreferencesJson(string $userId, string $pageId): ?string
    {
        $query = "SELECT preferences FROM user_preferences WHERE user_id = ? AND page_id = ?";
        $result = $this->db->rawQueryOne($query, [$userId, $pageId]);
        return $result ? $result['preferences'] : null;
    }

    /** Readable labels for the fields activitySnapshot() returns. */
    private const array ACTIVITY_LABELS = [
        'user_name' => 'Name',
        'login_id' => 'Login ID',
        'email' => 'Email',
        'phone_number' => 'Phone number',
        'role' => 'Role',
        'status' => 'Status',
        'testing_lab' => 'Testing lab',
        'facilities' => 'Facilities',
        'app_access' => 'Mobile app access',
        'api_integration_account' => 'Integration account',
        'interface_user_name' => 'Interface user name',
        'user_signature' => 'Signature',
        'force_password_reset' => 'Must change password',
        'password' => 'Password',
        'api_token' => 'API token',
        'user_locale' => 'Language',
    ];

    /** Fields whose change alters what a user can see or do. */
    private const array ACCESS_FIELDS = [
        'role', 'status', 'testing_lab', 'facilities', 'app_access', 'api_integration_account',
    ];

    /**
     * A user as the activity log compares it: role, lab and facilities by name,
     * and the password and API token only as values that changed or not (the
     * log hides them by name).
     *
     * @return array<string, mixed>|null
     */
    public function activitySnapshot(string $userId): ?array
    {
        // The log must never stop the save it records: an unreadable record
        // is logged without its changes.
        try {
            return $this->readActivitySnapshot($userId);
        } catch (\Throwable $e) {
            \App\Utilities\LoggerUtility::logWarning('Activity log snapshot not read: ' . $e->getMessage());
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function readActivitySnapshot(string $userId): ?array
    {
        $integration = $this->hasIntegrationAccountColumn() ? 'ud.api_integration_account,' : '';
        $row = $this->db->rawQueryOne(
            "SELECT ud.user_name, ud.login_id, ud.email, ud.phone_number, ud.status, ud.app_access, $integration
                    ud.interface_user_name, ud.user_signature, ud.force_password_reset, ud.password,
                    ud.api_token, ud.user_locale, r.role_name AS role, f.facility_name AS testing_lab
               FROM user_details AS ud
               LEFT JOIN roles AS r ON r.role_id = ud.role_id
               LEFT JOIN facility_details AS f ON f.facility_id = ud.testing_lab_id
              WHERE ud.user_id = ?",
            [$userId]
        );
        if ($row === null) {
            return null;
        }
        $interfaceNames = json_decode((string) $row['interface_user_name'], true);
        $row['interface_user_name'] = is_array($interfaceNames) ? array_values($interfaceNames) : (string) $row['interface_user_name'];
        $row['force_password_reset'] = (int) $row['force_password_reset'] === 1 ? 'yes' : 'no';
        $row['facilities'] = array_column($this->db->rawQuery(
            "SELECT f.facility_name
               FROM user_facility_map AS m
               JOIN facility_details AS f ON f.facility_id = m.facility_id
              WHERE m.user_id = ?
              ORDER BY f.facility_name",
            [$userId]
        ) ?: [], 'facility_name');
        return $row;
    }

    /**
     * What to pass CommonService::activityLog() for a save of one user: the
     * user, the fields that changed since $before (null for a new user), and
     * the flag for changes to what the user can access.
     *
     * @param array<string, mixed>|null $before from activitySnapshot(), taken before the save
     * @return array<string, mixed>
     */
    public function activityDetails(string $userId, ?array $before): array
    {
        $after = $this->activitySnapshot($userId);
        return [
            'entity' => ['type' => 'user', 'id' => $userId, 'label' => $after['user_name'] ?? ($before['user_name'] ?? $userId)],
            'changes' => ActivityLogService::changes($before, $after, self::ACTIVITY_LABELS),
            // A new user is not flagged: the entry already lists every field.
            'importantFields' => $before === null ? [] : self::ACCESS_FIELDS,
            'reason' => 'Changes what the user can access',
        ];
    }
}
