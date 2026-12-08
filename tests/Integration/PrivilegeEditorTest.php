<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The privilege editor (app/roles/_privilege-matrix.php) shared by Add Role and
 * Edit Role.
 *
 * It posts what the save helpers read: resource[<privilege_id>] as a hidden
 * "deny" followed by an "allow" checkbox, so a ticked box wins and an unticked
 * one still posts "deny". These tests render the editor, submit it the way a
 * browser would, and check what editRolesHelper.php saves. A privilege saves
 * with the parent it needs (privileges.parent_privilege), ticked or not.
 *
 * "Compare with" lists the other roles and what each grants, never the role
 * being edited. Admin grants everything, whatever its stored list says.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PrivilegeEditorTest extends TestCase
{
    private const DATABASE = 'intelis_privilege_editor_test';
    private const ROLE = 5;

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
                              (2, 'Lab Technicians', 'LAB', 'active', 'testing-lab'),
                              (5, 'TB Monitoring', 'TB-MON', 'active', 'testing-lab')");
        $db->rawQuery("INSERT INTO privileges
                       (privilege_id, resource_id, privilege_name, display_name, display_order, show_mode)
                       VALUES (101, 'vl-requests', 'view', 'View Requests', 1, 'always'),
                              (102, 'vl-requests', 'add', 'Add Request', 2, 'lis'),
                              (103, 'vl-requests', 'manifest', 'Add Manifest', 3, 'sts'),
                              (201, 'vl-results', 'enter', 'Enter Result', 1, 'lis')");
        // sql/init.sql predates the 5.9.8 column.
        $db->rawQuery("ALTER TABLE privileges ADD COLUMN parent_privilege VARCHAR(255) NULL DEFAULT NULL");
        $db->rawQuery("UPDATE privileges SET parent_privilege = 'view' WHERE privilege_id IN (102, 103)");
        $db->rawQuery("INSERT INTO roles_privileges_map (role_id, privilege_id)
                       VALUES (2, 101), (2, 102), (2, 201), (5, 101)");
        LegacyAppHarness::withSession(['roleId' => 1, 'instance' => ['type' => 'vluser']]);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    /** Renders the role details and the privilege editor as Edit Role does for role 5. */
    private function render(): DOMXPath
    {
        $db = LegacyAppHarness::db();
        $roleInfo = $db->rawQueryOne("SELECT * FROM roles WHERE role_id = ?", [self::ROLE]);
        $activeModules = ['vl'];
        $general = ContainerRegistry::get(CommonService::class);
        $rInfo = [['module' => 'vl', 'module_resources' => 'vl-requests,VL Requests##vl-results,VL Results']];
        $priId = array_column(
            $db->rawQuery("SELECT privilege_id FROM roles_privileges_map WHERE role_id = ?", [self::ROLE]),
            'privilege_id'
        );
        $currentRoleId = self::ROLE;
        $isSuperAdmin = false;

        ob_start();
        require APPLICATION_PATH . '/roles/_role-details.php';
        require APPLICATION_PATH . '/roles/_privilege-matrix.php';
        $html = (string) ob_get_clean();

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><form>' . $html . '</form>');
        libxml_clear_errors();
        return new DOMXPath($dom);
    }

    /**
     * The whole form as a browser would post it: text and hidden inputs, the
     * selected option of each select, checked radios, and the privilege boxes
     * in $tick. A later field of the same name wins, as in PHP.
     *
     * @param list<int> $tick privilege ids to tick
     * @param array<string, string> $typed text typed over a field's value
     * @return array<string, mixed>
     */
    private function post(DOMXPath $page, array $tick, array $typed = []): array
    {
        $pairs = [];
        foreach ($page->query('//input[@name] | //select[@name]') as $field) {
            \assert($field instanceof DOMElement);
            $name = $field->getAttribute('name');
            $type = $field->getAttribute('type');
            if ($field->tagName === 'select') {
                $chosen = $page->query('.//option[@selected]', $field)->item(0)
                    ?? $page->query('.//option', $field)->item(0);
                $value = $chosen instanceof DOMElement ? $chosen->getAttribute('value') : '';
            } elseif ($type === 'checkbox') {
                if (!str_starts_with($name, 'resource[') || !in_array((int) substr($name, 9, -1), $tick, true)) {
                    continue;
                }
                $value = $field->getAttribute('value');
            } elseif ($type === 'radio') {
                if (!$field->hasAttribute('checked')) {
                    continue;
                }
                $value = $field->getAttribute('value');
            } else {
                $value = $typed[$name] ?? $field->getAttribute('value');
            }
            $pairs[] = urlencode($name) . '=' . urlencode($value);
        }
        parse_str(implode('&', $pairs), $sent);
        return $sent;
    }

    /**
     * The form a browser would send: every hidden input, and each checkbox that is
     * ticked, in page order, so a later field of the same name wins.
     *
     * @param list<int> $tick privilege ids to tick before sending
     * @return array<int, string>
     */
    private function submit(DOMXPath $page, array $tick): array
    {
        $sent = [];
        foreach ($page->query('//input[starts-with(@name, "resource[")]') as $input) {
            \assert($input instanceof DOMElement);
            $id = (int) substr($input->getAttribute('name'), 9, -1);
            $isBox = $input->getAttribute('type') === 'checkbox';
            if (!$isBox || in_array($id, $tick, true)) {
                $sent[$id] = $input->getAttribute('value');
            }
        }
        return $sent;
    }

    #[RunInSeparateProcess]
    public function testEachPrivilegeSendsDenyUnlessItsBoxIsTicked(): void
    {
        $page = $this->render();

        $boxes = [];
        foreach ($page->query('//input[@type="checkbox"][@class="priv-check"]') as $box) {
            \assert($box instanceof DOMElement);
            $boxes[(int) substr($box->getAttribute('name'), 9, -1)] = $box->hasAttribute('checked');
        }
        self::assertSame(
            [101 => true, 102 => false, 103 => false, 201 => false],
            $boxes,
            'One box per privilege; only the granted one is ticked.'
        );

        self::assertSame(
            [101 => 'deny', 102 => 'allow', 103 => 'deny', 201 => 'deny'],
            $this->submit($page, [102]),
            'An unticked box leaves the hidden deny; a ticked one sends allow.'
        );
    }

    #[RunInSeparateProcess]
    public function testTheSubmittedEditorSavesTheTickedPrivileges(): void
    {
        // The whole rendered form, renamed. 102 and 201 ticked; 103 is for
        // collection sites only. 101 is unticked, but 102 needs it.
        $post = $this->post($this->render(), [102, 103, 201], ['roleName' => 'TB Monitoring Team']);
        $request = LegacyAppHarness::withPost($post, '/roles/editRolesHelper.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $handler->handle($request);

        $saved = array_map('intval', array_column(LegacyAppHarness::db()->rawQuery(
            "SELECT privilege_id FROM roles_privileges_map WHERE role_id = ? ORDER BY privilege_id",
            [self::ROLE]
        ), 'privilege_id'));
        self::assertSame([101, 102, 201], $saved);
        $role = LegacyAppHarness::db()->rawQueryOne("SELECT role_name FROM roles WHERE role_id = ?", [self::ROLE]);
        self::assertSame('TB Monitoring Team', $role['role_name'], 'The form names the role it edits.');
    }

    #[RunInSeparateProcess]
    public function testAPrivilegeShowsUnderItsStoredParent(): void
    {
        $page = $this->render();
        $add = $page->query('//li[@data-privilegeid="102"]')->item(0);
        $view = $page->query('//li[@data-privilegeid="101"]')->item(0);
        \assert($add instanceof DOMElement && $view instanceof DOMElement);
        self::assertSame('101', $add->getAttribute('data-parent'));
        self::assertStringContainsString('depth-1', $add->getAttribute('class'));
        self::assertSame('0', $view->getAttribute('data-parent'));
    }

    #[RunInSeparateProcess]
    public function testTheRoleDetailsSendWhichRoleIsBeingEdited(): void
    {
        $roleInfo = LegacyAppHarness::db()->rawQueryOne("SELECT * FROM roles WHERE role_id = ?", [self::ROLE]);
        $activeModules = ['vl'];
        $general = ContainerRegistry::get(CommonService::class);

        ob_start();
        require APPLICATION_PATH . '/roles/_role-details.php';
        $html = (string) ob_get_clean();

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><form>' . $html . '</form>');
        libxml_clear_errors();
        $roleId = (new DOMXPath($dom))->query('//input[@name="roleId"]')->item(0);
        \assert($roleId instanceof DOMElement);
        self::assertSame((string) self::ROLE, base64_decode($roleId->getAttribute('value')));
    }

    #[RunInSeparateProcess]
    public function testCompareWithListsTheOtherRolesAndWhatTheyGrant(): void
    {
        $page = $this->render();

        $options = [];
        foreach ($page->query('//select[@id="privCompare"]/option[@value!=""]') as $option) {
            \assert($option instanceof DOMElement);
            $options[(int) $option->getAttribute('value')] = trim($option->textContent);
        }
        self::assertSame([1 => 'Admin', 2 => 'Lab Technicians'], $options, 'The role being edited is not offered.');

        $script = $page->query('//script')->item(0)->textContent ?? '';
        self::assertMatchesRegularExpression('/var compareRoles = (\{.*\});/', $script);
        preg_match('/var compareRoles = (\{.*\});/', $script, $m);
        $roles = json_decode($m[1], true);
        self::assertSame([101, 102, 201], $roles['2']['privileges']);
        self::assertSame([101, 102, 103, 201], $roles['1']['privileges'], 'Admin has every privilege, stored or not.');
        self::assertArrayNotHasKey((string) self::ROLE, $roles);
    }
}
