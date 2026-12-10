<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Services\CommonService;
use App\Registries\ContainerRegistry;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Role names are capped at RoleNameRule::MAX_LENGTH characters.
 *
 * The add and edit role helpers refuse a longer name and save nothing, whatever
 * the form allowed. A name at the limit saves.
 *
 * A new role's code follows RoleCodeRule on save: a code with no letter is made
 * from the name, and a taken code gets a number.
 *
 * LegacyRequestHandler requires a page with require_once, so each test runs in its
 * own process and drives one helper once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class RoleNameLimitTest extends TestCase
{
    private const DATABASE = 'intelis_role_name_limit_test';

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'privileges', 'roles_privileges_map', 'system_config', 'global_config',
        ]);
        $db->rawQuery("INSERT INTO roles (role_id, role_name, role_code, status, access_type)
                       VALUES (1, 'Admin', 'AD', 'active', 'testing-lab'),
                              (3, 'Lab Technicians', 'LAB', 'active', 'testing-lab')");
        LegacyAppHarness::withSession(['roleId' => 1, 'instance' => ['type' => 'vluser']]);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $post */
    private function drive(string $path, array $post): void
    {
        $request = LegacyAppHarness::withPost($post, $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $handler->handle($request);
    }

    /** @return list<string> */
    private function roleNames(): array
    {
        $rows = LegacyAppHarness::db()->rawQuery("SELECT role_name FROM roles ORDER BY role_id");
        return array_column($rows, 'role_name');
    }

    /** @return array<string, string> */
    private function form(string $name): array
    {
        return [
            'roleName' => $name, 'roleCode' => 'NEW', 'status' => 'active',
            'accessType' => 'testing-lab', 'landingPage' => '/dashboard/index.php',
        ];
    }

    #[RunInSeparateProcess]
    public function testAddingARoleWithANameOverTheLimitSavesNothing(): void
    {
        $this->drive('/roles/add-role-helper.php', $this->form(str_repeat('a', 41)));
        self::assertSame(['Admin', 'Lab Technicians'], $this->roleNames());
    }

    #[RunInSeparateProcess]
    public function testAddingARoleWithANameAtTheLimitSavesIt(): void
    {
        $this->drive('/roles/add-role-helper.php', $this->form(str_repeat('a', 40)));
        self::assertSame(['Admin', 'Lab Technicians', str_repeat('a', 40)], $this->roleNames());
    }

    private function savedCode(string $name): ?string
    {
        $row = LegacyAppHarness::db()->rawQueryOne("SELECT role_code FROM roles WHERE role_name = ?", [$name]);
        return $row['role_code'] ?? null;
    }

    #[RunInSeparateProcess]
    public function testANumberTypedAsTheRoleCodeIsReplacedByOneFromTheName(): void
    {
        $this->drive('/roles/add-role-helper.php', ['roleCode' => '123'] + $this->form('Lab Manager'));
        self::assertSame('LAB-MAN', $this->savedCode('Lab Manager'));
    }

    #[RunInSeparateProcess]
    public function testARoleCodeAnotherRoleHasGetsANumber(): void
    {
        $this->drive('/roles/add-role-helper.php', ['roleCode' => 'lab'] + $this->form('Lab Two'));
        self::assertSame('LAB-2', $this->savedCode('Lab Two'));
    }

    #[RunInSeparateProcess]
    public function testARoleNamedApiDoesNotGetTheApiCode(): void
    {
        $this->drive('/roles/add-role-helper.php', ['roleCode' => ''] + $this->form('Api'));
        self::assertSame('API-2', $this->savedCode('Api'));
    }

    #[RunInSeparateProcess]
    public function testAPastedRoleNameIsSavedOnOneLine(): void
    {
        $this->drive('/roles/add-role-helper.php', ['roleCode' => ''] + $this->form("Lab\tData \u{200B}\r\nManager"));
        self::assertSame('LAB-DATA-MAN', $this->savedCode('Lab Data Manager'));
    }

    #[RunInSeparateProcess]
    public function testEditingARoleToANameOverTheLimitKeepsTheOldName(): void
    {
        $this->drive(
            '/roles/edit-role-helper.php',
            $this->form(str_repeat('a', 41)) + ['roleId' => base64_encode('3')]
        );
        self::assertSame(['Admin', 'Lab Technicians'], $this->roleNames());
    }
}
