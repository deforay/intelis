<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\ValueInUseService;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The value-in-use checks match the schema, the privileges and the pages
 * that call them.
 *
 * A check whose column was renamed fails every time it runs, and the form
 * stops warning. A check whose page privilege does not exist opens for the
 * superadmin only. A page that names a check that does not exist gets a 400
 * on every blur.
 */
final class ValueInUseChecksTest extends TestCase
{
    private static string $schema = '';

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return string the CREATE TABLE body, empty when the table does not exist */
    private static function table(string $table): string
    {
        if (self::$schema === '') {
            self::$schema = (string) file_get_contents(self::root() . '/sql/init.sql');
        }
        $pattern = '/CREATE TABLE `' . preg_quote($table, '/') . '` \((.*?)\n\) ENGINE/s';
        return preg_match($pattern, self::$schema, $m) === 1 ? $m[1] : '';
    }

    /** @return array<string, true> every privilege path and shared page in a fresh install */
    private static function privilegePaths(): array
    {
        self::table('privileges');
        $prefix = 'INSERT INTO `privileges` VALUES ';
        $line = '';
        foreach (explode("\n", self::$schema) as $row) {
            if (str_starts_with($row, $prefix)) {
                $line = $row;
                break;
            }
        }
        self::assertNotSame('', $line, 'sql/init.sql has no privileges');

        preg_match_all("/\((\d+),'[^']*','([^']*)',(NULL|'((?:[^'\\\\]|\\\\.)*)')/", $line, $rows, PREG_SET_ORDER);
        $paths = [];
        foreach ($rows as $row) {
            $paths[$row[2]] = true;
            foreach ((array) json_decode(stripslashes($row[4] ?? ''), true) as $shared) {
                $paths[(string) $shared] = true;
            }
        }
        return $paths;
    }

    /**
     * @param list<string> $extensions
     * @return iterable<string, string> path from the repository root => source
     */
    private static function sources(array $extensions): iterable
    {
        foreach (['app', 'public'] as $folder) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::root() . "/$folder"));
            foreach ($files as $file) {
                $path = $file->getPathname();
                $wanted = $file->isFile() && in_array($file->getExtension(), $extensions, true);
                if ($wanted && !str_contains($path, '/locales/')) {
                    yield substr($path, strlen(self::root())) => (string) file_get_contents($path);
                }
            }
        }
    }

    /** @return array<string, list<string>> check name => files that name it */
    private static function checksNamedInPages(): array
    {
        $named = [];
        foreach (self::sources(['php']) as $path => $source) {
            preg_match_all("/(?:warnIfValueInUse|showPatientIfKnown)\(\s*['\"]([a-z0-9.-]+)['\"]/", $source, $m);
            $dynamic = [1 => []];
            if ($path === '/app/vl/results/forms/update-png-result.php') {
                // Names the check after the column the sample ID is in, then prints it
                $naming = "\$sampleCodeCheck = 'form-vl.' . str_replace('_', '-', \$sampleCode);";
                self::assertStringContainsString($naming, $source);
                $handler = "warnIfValueInUse('<?= _jsStringEscape(\$sampleCodeCheck); ?>'";
                self::assertStringContainsString($handler, $source);
                $dynamic[1] = ['form-vl.sample-code', 'form-vl.remote-sample-code'];
            }
            foreach ([...$m[1], ...$dynamic[1]] as $check) {
                $named[$check][] = $path;
            }
        }
        return $named;
    }

    public function testEveryCheckReadsATableAndColumnsThatExist(): void
    {
        foreach (ValueInUseService::CHECKS as $name => $check) {
            $table = self::table($check['table']);
            self::assertNotSame('', $table, "$name: no table {$check['table']}");
            foreach (['column', 'key', 'scope'] as $part) {
                if (isset($check[$part])) {
                    self::assertStringContainsString("`{$check[$part]}`", $table, "$name: no $part {$check[$part]}");
                }
            }
            self::assertMatchesRegularExpression(
                '/PRIMARY KEY \(`' . preg_quote($check['key'], '/') . '`\)/',
                $table,
                "$name: the key must be the primary key, so leaving it out leaves out one record"
            );
        }
    }

    /**
     * A page with a privilege of its own may run every check it calls. Form
     * partials are covered by their host page, which the scan cannot see.
     */
    public function testEveryCallingPageMayRunTheChecksItCalls(): void
    {
        $privileges = [];
        foreach (array_keys(self::privilegePaths()) as $path) {
            $privileges[(string) strtok($path, '?')] = true;
        }
        $openToAll = ['/app/users/edit-profile.php'];
        foreach (self::checksNamedInPages() as $check => $files) {
            if (!ValueInUseService::exists($check)) {
                continue;
            }
            $pages = ValueInUseService::CHECKS[$check]['pages'];
            foreach (array_unique($files) as $file) {
                $page = (string) preg_replace('#^/(app|public)#', '', $file);
                if (in_array($file, $openToAll, true) || !isset($privileges[$page])) {
                    continue;
                }
                // Every privilege of the page, one per ?type= for the batch pages
                $grants = array_values(array_filter(
                    array_keys(self::privilegePaths()),
                    static fn(string $privilege): bool => strtok($privilege, '?') === $page
                ));
                foreach ($grants as $grant) {
                    self::assertContains($grant, $pages, "$page calls $check, and $grant opens it");
                }
            }
        }
    }

    /**
     * The page privileges that open a form partial: the pages that include it.
     * A request form's country file is opened by the module's add or edit page.
     *
     * @return list<string>
     */
    private static function hostsOf(string $partial): array
    {
        $fixed = [
            '/generic-tests/requests/_request-form-body.php' => [
                '/generic-tests/requests/add-request.php',
                '/generic-tests/requests/edit-request.php',
                '/generic-tests/results/update-generic-test-result.php',
            ],
            '/generic-tests/configuration/_test-type-form.php' => [
                '/generic-tests/configuration/add-test-type.php',
                '/generic-tests/configuration/edit-test-type.php',
                '/generic-tests/configuration/clone-test-type.php',
            ],
            '/roles/_role-details.php' => ['/roles/add-role.php', '/roles/edit-role.php'],
            '/vl/results/forms/update-png-result.php' => ['/vl/results/update-vl-test-result.php'],
            '/vl/results/forms/update-cameroon-result.php' => ['/vl/results/update-vl-test-result.php'],
            '/eid/results/forms/update-cameroon-result.php' => ['/eid/results/eid-update-result.php'],
        ];
        if (isset($fixed[$partial])) {
            return $fixed[$partial];
        }
        if (preg_match('#^/(cd4|covid-19|eid|tb|vl)/requests/forms/(add|edit)-#', $partial, $m) === 1) {
            return [$m[1] === 'vl'
                ? "/vl/requests/{$m[2]}-vl-request.php"
                : "/{$m[1]}/requests/{$m[1]}-{$m[2]}-request.php"];
        }
        if (str_starts_with($partial, '/tb/results/forms/update-')) {
            return ['/tb/results/tb-update-result.php'];
        }
        return [];
    }

    public function testEveryFormPartialsHostPagesMayRunTheChecksItCalls(): void
    {
        $privileges = [];
        foreach (array_keys(self::privilegePaths()) as $path) {
            $privileges[(string) strtok($path, '?')] = true;
        }
        $unmapped = [];
        foreach (self::checksNamedInPages() as $check => $files) {
            if (!ValueInUseService::exists($check)) {
                continue;
            }
            $pages = ValueInUseService::CHECKS[$check]['pages'];
            foreach (array_unique($files) as $file) {
                $partial = (string) preg_replace('#^/(app|public)#', '', $file);
                if (isset($privileges[$partial]) || $file === '/app/users/edit-profile.php') {
                    continue;
                }
                $hosts = self::hostsOf($partial);
                if ($hosts === []) {
                    $unmapped[] = $partial;
                    continue;
                }
                foreach ($hosts as $host) {
                    self::assertContains($host, $pages, "$partial calls $check, and $host opens it");
                }
            }
        }
        sort($unmapped);
        self::assertSame(
            // No host to check: corrective actions take ?testType (checked with
            // {scope}), and add-vl-test-failure-reason.php's shared privilege is
            // misspelt.
            [
                '/common/reference/add-recommended-corrective-action.php',
                '/common/reference/edit-recommended-corrective-action.php',
                '/vl/reference/add-vl-test-failure-reason.php',
            ],
            array_values(array_unique($unmapped))
        );
    }

    public function testEverySampleTableHasTheColumnsItsScopeReads(): void
    {
        foreach (ValueInUseService::CHECKS as $name => $check) {
            if (str_starts_with($check['table'], 'form_')) {
                $table = self::table($check['table']);
                self::assertStringContainsString('`lab_id`', $table, $name);
                self::assertStringContainsString('`facility_id`', $table, $name);
            }
        }
    }

    public function testEveryCheckIsGuardedByPrivilegesThatExist(): void
    {
        $privileges = self::privilegePaths();
        foreach (ValueInUseService::CHECKS as $name => $check) {
            if (!empty($check['self'])) {
                self::assertSame([], $check['pages'], "$name: a self check has no pages");
                continue;
            }
            self::assertNotSame([], $check['pages'], "$name: no page may run it");
            foreach ($check['pages'] as $page) {
                if (str_contains($page, '{scope}')) {
                    self::assertArrayHasKey('scope', $check, "$name: {scope} in a page needs a scope column");
                    continue;
                }
                self::assertArrayHasKey($page, $privileges, "$name: $page is not a privilege or a shared page");
            }
        }
    }

    public function testEveryCheckAPageNamesExistsAndEveryCheckIsUsed(): void
    {
        $named = self::checksNamedInPages();
        foreach ($named as $check => $files) {
            self::assertTrue(ValueInUseService::exists($check), "$check, named in " . implode(', ', $files));
        }
        foreach (array_keys(ValueInUseService::CHECKS) as $check) {
            self::assertArrayHasKey($check, $named, "$check is used by no page");
        }
    }

    /**
     * The routes the endpoint tests drive are the ones the front controller
     * serves: registered there, before the catch-all page route.
     */
    public function testTheFrontControllerRegistersTheInternalRoutesBeforeThePages(): void
    {
        $source = (string) file_get_contents(self::root() . '/public/index.php');
        $internal = strpos($source, 'InternalRoutes::register($app);');
        $pages = strpos($source, "\$app->any('/{path:.*}'");

        self::assertNotFalse($internal, 'public/index.php does not register the /internal routes');
        self::assertNotFalse($pages);
        self::assertLessThan($pages, $internal, 'the catch-all would answer /internal first');
    }

    public function testNoPageStillCallsTheOldDuplicateCheck(): void
    {
        self::assertFileDoesNotExist(self::root() . '/app/includes/check-duplicate.php');
        foreach (self::sources(['php', 'js']) as $path => $source) {
            self::assertStringNotContainsString('includes/check-duplicate.php', $source, $path);
            self::assertDoesNotMatchRegularExpression('/\bcheck(NameValidation|PatientDetails)\(/', $source, $path);
        }
    }

    /**
     * The per-module check-sample-duplicate.php scripts named any sample of
     * any lab without checking access, and no page used their answer. The
     * server generates the sample ID, so nothing replaces them.
     */
    public function testNoPageStillAsksWhetherASampleIdIsTaken(): void
    {
        foreach (['vl', 'eid', 'covid-19', 'generic-tests'] as $module) {
            self::assertFileDoesNotExist(self::root() . "/app/$module/requests/check-sample-duplicate.php");
        }
        foreach (self::sources(['php', 'js']) as $path => $source) {
            self::assertStringNotContainsString('check-sample-duplicate.php', $source, $path);
            self::assertDoesNotMatchRegularExpression('/\bcheckSampleNameValidation\(/', $source, $path);
        }
    }

    /** The site drop-downs moved to POST /internal/site-options. */
    public function testNoPageStillCallsTheOldSiteOptionsScript(): void
    {
        self::assertFileDoesNotExist(self::root() . '/app/includes/site-information-dropdown-options.php');
        foreach (self::sources(['php', 'js']) as $path => $source) {
            self::assertStringNotContainsString('includes/site-information-dropdown-options.php', $source, $path);
        }
    }

    public function testNoPageStillCallsTheOldSampleTypeScript(): void
    {
        self::assertFileDoesNotExist(self::root() . '/app/includes/get-sample-type.php');
        foreach (self::sources(['php', 'js']) as $path => $source) {
            self::assertStringNotContainsString('includes/get-sample-type.php', $source, $path);
        }
    }

    public function testValuesAreComparedTrimmedAndOtherwiseAsTyped(): void
    {
        self::assertSame('Lab  A', ValueInUseService::normalize("  Lab  A \n"));
        self::assertSame('', ValueInUseService::normalize('   '));
        // Dots and commas are kept: the old pages dropped them, so "VL.001" was looked up as "VL001"
        self::assertSame('VL.001, B', ValueInUseService::normalize('VL.001, B'));
    }
}
