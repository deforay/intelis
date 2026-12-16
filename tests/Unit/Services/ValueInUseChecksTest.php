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

    public function testNoPageStillCallsTheOldTestingPointScripts(): void
    {
        foreach (['get-lab-testing-points.php', 'get-testing-points.php'] as $script) {
            self::assertFileDoesNotExist(self::root() . "/app/includes/$script");
            foreach (self::sources(['php', 'js']) as $path => $source) {
                self::assertStringNotContainsString("includes/$script", $source, $path);
            }
        }
    }

    /**
     * /internal/testing-points reads labId. A page that still sends the old
     * script's facilityId, or no lab, would get no testing points, and hide
     * the field. Each page sends the lab chosen in its lab drop-down.
     */
    public function testEveryPageAsksForTestingPointsByLabId(): void
    {
        $pages = 0;
        foreach (self::sources(['php', 'js']) as $path => $source) {
            $pattern = '#\$\.post\(\s*["\']/internal/testing-points["\']\s*,\s*\{([^}]*)\}'
                . '\s*,\s*function\s*\(data\)\s*\{#';
            $calls = preg_match_all($pattern, $source, $bodies, PREG_OFFSET_CAPTURE);
            // Every quoted mention of the path, as a page script writes it
            $named = preg_match_all('#["\']/internal/testing-points["\']#', $source);
            self::assertSame($named, $calls, "$path: a call this test cannot read");
            foreach ($bodies[1] as $n => [$body, $at]) {
                preg_match_all('/(\w+)\s*:/', $body, $fields);
                self::assertContains('labId', $fields[1], $path);
                self::assertSame([], array_values(array_diff($fields[1], ['labId', 'selectedTestingPoint'])), $path);
                preg_match('/\blabId\s*:\s*([^,]+)/', $body, $lab);
                self::assertSame('labId', trim($lab[1]), $path);
                // The variable as set last before the call
                preg_match_all('/\bvar labId = (.+?);/', substr($source, 0, $at), $set);
                // The testing lab drop-down: labName on the QC pages
                $id = str_contains($path, '-qc-data') ? 'labName' : 'labId';
                self::assertSame("$(\"#$id\").val()", trim((string) end($set[1])), $path);
                // One page draws one of two lab drop-downs, by who signs in
                $labTags = '/<select\b(?=[^>]*\bid="' . $id . '")(?:\?>|[^>])*>/';
                self::assertGreaterThan(0, preg_match_all($labTags, $source, $labTag), $path);
                // Each lab drop-down is sent under the name the save reads
                foreach ($labTag[0] as $tag) {
                    self::assertMatchesRegularExpression('/\sname="' . $id . '"/', $tag, "$path: lab not sent");
                    self::assertDoesNotMatchRegularExpression('/\s(disabled|form)(?=[\s=>])/', $tag, $path);
                }
                // A change of lab asks again: through the drop-down's onchange,
                // or a change handler that asks or calls the function that does
                $asker = self::enclosingFunction($source, $at);
                $onchange = "onchange=\"$asker();\"";
                $asksOnChange = $asker !== null && str_contains(implode(' ', $labTag[0]), $onchange);
                $handler = '/\$\(["\']#' . $id . '["\']\)\.(?:on\(["\']change["\']\s*,|change\()'
                    . '\s*function\s*\(\)\s*\{/';
                preg_match_all($handler, $source, $handlers, PREG_OFFSET_CAPTURE);
                foreach ($handlers[0] as [$opening, $from]) {
                    $start = $from + strlen($opening);
                    [$block, $end] = self::scanBlock($source, $start);
                    $asksOnChange = $asksOnChange
                        || ($at > $start && $at < $end)
                        || ($asker !== null && preg_match('/\b' . $asker . '\(\);/', $block) === 1);
                }
                self::assertTrue($asksOnChange, "$path does not ask again when the lab changes");

                // Each request is counted as it is sent
                $counted = '/window\.testingPointRequest = \(window\.testingPointRequest \|\| 0\) \+ 1;\s*'
                    . 'var request = window\.testingPointRequest;\s*$/';
                self::assertMatchesRegularExpression($counted, substr($source, 0, $bodies[0][$n][1]), $path);
                $answer = self::blockFrom($source, $bodies[0][$n][1] + strlen($bodies[0][$n][0]));
                // An answer to an older request, or for a lab no longer chosen,
                // is dropped. A late one would replace the user's choice.
                $guard = '/^\s*(\/\/[^\n]*\n\s*)?if \(request !== window\.testingPointRequest'
                    . ' \|\| \$\("#' . $id . '"\)\.val\(\) != labId\) \{\s*return;\s*\}/';
                self::assertMatchesRegularExpression($guard, $answer, "$path: a late answer is not dropped");
                // The answer fills the drop-down the form submits
                preg_match_all('/\$\(["\']#(\w+)["\']\)\.html\(data\)/', $answer, $filled);
                self::assertCount(1, array_unique($filled[1]), "$path: the drop-down the answer fills");
                $point = $filled[1][0];
                // The field the module's save helpers read
                $key = str_starts_with($path, '/app/eid/') ? 'labTestingPoint' : 'testingPoint';
                self::assertSame($key, $point, "$path fills a field the save does not read");
                // One control by that name, or PHP keeps the last and drops the point
                $named = preg_match_all('/\bname=["\']' . $key . '["\']/', $source);
                self::assertSame(1, $named, "$path: two $key fields");
                // One element by that id, or the answer may fill another one
                self::assertSame(1, preg_match_all('/\bid=["\']' . $key . '["\']/', $source), "$path: two #$key");
                // The drop-down is emptied once the lab is read. Saved before the
                // answer comes, the form then sends no point of the last lab.
                $read = (int) strrpos(substr($source, 0, $at), 'var labId = ');
                $cleared = self::withoutComments(substr($source, $read, $bodies[0][$n][1] - $read));
                self::assertStringContainsString("$(\"#$point\").html('');", $cleared, "$path keeps old points");
                $submitted = '/<select\b(?=[^>]*\bname="' . $point . '")(?=[^>]*\bid="' . $point . '")(?:\?>|[^>])*>/';
                self::assertSame(1, preg_match_all($submitted, $source, $select, PREG_OFFSET_CAPTURE), $path);
                // A disabled control, or one outside the form, is not sent
                self::assertDoesNotMatchRegularExpression('/\s(disabled|form)(?=[\s=>])/', $select[0][0][0], $path);
                $before = substr($source, 0, $select[0][0][1]);
                $opened = (int) strrpos($before, '<form');
                self::assertGreaterThan((int) strrpos($before, '</form'), $opened, "$path: outside the form");
                self::assertMatchesRegularExpression('#</form#', substr($source, $select[0][0][1]), $path);
                // A field drawn hidden is shown when the lab has points, and
                // hidden again when it has none
                $wrapper = '/class="([\w-]+)" style="display:\s*none;?"/';
                preg_match_all($wrapper, substr($before, -600), $hidden);
                self::assertTrue(
                    preg_match('/if \(data != (?:""|0)\) \{/', $answer, $test, PREG_OFFSET_CAPTURE) === 1,
                    "$path: the answer is not tested for points"
                );
                [$filled, $end] = self::scanBlock($answer, $test[0][1] + strlen($test[0][0]));
                self::assertMatchesRegularExpression('/^\s*else\s*\{/', substr($answer, $end + 1), $path);
                $emptied = self::blockFrom($answer, $end + 1 + strpos(substr($answer, $end + 1), '{') + 1);
                self::assertStringContainsString("$(\"#$point\").html(data);", $filled, $path);
                foreach (array_unique($hidden[1]) as $class) {
                    $show = '/\$\(["\']\.' . $class . '["\']\)\.(show\(\)|css\(["\']display["\'], ["\']block["\']\))/';
                    $hide = '/\$\(["\']\.' . $class . '["\']\)\.(hide\(\)|css\(["\']display["\'], ["\']none["\']\))/';
                    self::assertMatchesRegularExpression($show, $filled, "$path: .$class stays hidden");
                    self::assertMatchesRegularExpression($hide, $emptied, "$path: .$class stays shown");
                }
                // On the EID forms the point must be chosen while the lab lists
                // points, and must not block the save when it lists none
                if (str_starts_with($path, '/app/eid/')) {
                    $required = "$(\"#$point\").addClass(\"isRequired\");";
                    $optional = "$(\"#$point\").removeClass(\"isRequired\");";
                    self::assertStringContainsString($required, self::withoutComments($filled), "$path: not required");
                    $whenNone = self::withoutComments($emptied);
                    self::assertStringContainsString($optional, $whenNone, "$path: still required");
                }
            }
            $pages += $calls > 0 ? 1 : 0;
        }
        self::assertSame(14, $pages, 'the pages with a testing point drop-down');
    }

    /**
     * A page that saves the testing point must send the saved one back, or a
     * save without reselecting erases it. The COVID-19 result forms once sent
     * the sample id, and the QC edit page null. It sends the saved point only
     * while the saved lab is chosen, so another lab's point of the same name
     * is not chosen for the user. A page that starts with nothing saved
     * sends null.
     */
    /**
     * The code of a script block, from just after its opening brace to its
     * closing brace, without its comments, and the offset of that closing
     * brace. Braces in quoted strings and comments are not counted.
     *
     * @return array{string, int}
     */
    private static function scanBlock(string $source, int $start): array
    {
        $depth = 1;
        $code = '';
        $length = strlen($source);
        for ($i = $start; $i < $length; $i++) {
            $char = $source[$i];
            $next = $source[$i + 1] ?? '';
            if ($char === '/' && ($next === '/' || $next === '*')) {
                // A comment is left out. A line comment keeps its line break.
                $end = strpos($source, $next === '/' ? "\n" : '*/', $i + 2);
                $i = $end === false ? $length : ($next === '/' ? $end - 1 : $end + 1);
            } elseif ($char === '"' || $char === "'") {
                $from = $i;
                for ($i++; $i < $length && $source[$i] !== $char; $i++) {
                    $i += $source[$i] === '\\' ? 1 : 0;
                }
                $code .= substr($source, $from, $i - $from + 1);
            } else {
                $depth += $char === '{' ? 1 : ($char === '}' ? -1 : 0);
                if ($depth === 0) {
                    return [$code, $i];
                }
                $code .= $char;
            }
        }
        return [$code, $length];
    }

    /** Script code without its comments. Quoted strings are kept as they are. */
    private static function withoutComments(string $code): string
    {
        $kept = '';
        $length = strlen($code);
        for ($i = 0; $i < $length; $i++) {
            $char = $code[$i];
            $next = $code[$i + 1] ?? '';
            if ($char === '/' && ($next === '/' || $next === '*')) {
                $end = strpos($code, $next === '/' ? "\n" : '*/', $i + 2);
                $i = $end === false ? $length : ($next === '/' ? $end - 1 : $end + 1);
            } elseif ($char === '"' || $char === "'") {
                $from = $i;
                for ($i++; $i < $length && $code[$i] !== $char; $i++) {
                    $i += $code[$i] === '\\' ? 1 : 0;
                }
                $kept .= substr($code, $from, $i - $from + 1);
            } else {
                $kept .= $char;
            }
        }
        return $kept;
    }

    /** The code of a script block, without its comments: see scanBlock(). */
    private static function blockFrom(string $source, int $start): string
    {
        return self::scanBlock($source, $start)[0];
    }

    /** The name of the innermost named function around an offset, if any. */
    private static function enclosingFunction(string $source, int $at): ?string
    {
        $name = null;
        $named = '/function\s+(\w+)\s*\(\)\s*\{/';
        preg_match_all($named, substr($source, 0, $at), $functions, PREG_OFFSET_CAPTURE);
        foreach ($functions[0] as $i => [$opening, $from]) {
            $start = $from + strlen($opening);
            if (self::scanBlock($source, $start)[1] > $at) {
                $name = $functions[1][$i][0];
            }
        }
        return $name;
    }

    /**
     * Whether a $(document).ready block calls the function itself, outside
     * any function nested in the block, such as a change handler, and
     * outside a comment.
     */
    private static function readyCalls(string $source, string $function): bool
    {
        $offset = 0;
        $ready = '/\$\(document\)\.ready\(\s*function\s*\(\)\s*\{/';
        while (preg_match($ready, $source, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $depth = 1;
            $i = $m[0][1] + strlen($m[0][0]);
            $offset = $i;
            for ($length = strlen($source); $i < $length && $depth > 0; $i++) {
                $char = $source[$i];
                $next = $source[$i + 1] ?? '';
                if ($char === '/' && ($next === '/' || $next === '*')) {
                    // Skip a comment to its end
                    $end = strpos($source, $next === '/' ? "\n" : '*/', $i + 2);
                    $i = $end === false ? $length : $end;
                } elseif ($char === '"' || $char === "'") {
                    // Skip a quoted string, so a brace inside it is not counted
                    for ($i++; $i < $length && $source[$i] !== $char; $i++) {
                        $i += $source[$i] === '\\' ? 1 : 0;
                    }
                } elseif ($char === '{' || $char === '}') {
                    $depth += $char === '{' ? 1 : -1;
                } elseif ($depth === 1 && preg_match('/\G\b' . $function . '\(\);/', $source, $call, 0, $i)) {
                    return true;
                }
            }
        }
        return false;
    }

    public function testEveryPageSendsTheSavedTestingPointOrNone(): void
    {
        $savedPages = 0;
        foreach (self::sources(['php', 'js']) as $path => $source) {
            preg_match_all('#\$\.post\(\s*["\']/internal/testing-points["\']\s*,\s*\{([^}]*)\}#', $source, $bodies);
            if ($bodies[1] === []) {
                continue;
            }
            preg_match_all('/\bselectedTestingPoint\s*=\s*(.+?);\s*$/m', $source, $values);
            // COVID-19 and EID save the testing point, so their edit and result
            // pages open a saved one.
            $opensASavedPoint = (bool) preg_match('#^/app/(covid-19/.*/(edit|update)|eid/.*/edit)-[^/]+$#', $path);
            $savedPages += $opensASavedPoint ? 1 : 0;
            if ($opensASavedPoint) {
                // The saved point shows only once the page asks, so the page
                // asks when it opens, not first when the user changes the lab
                $asks = '#function\s+(\w+)\s*\(\)\s*\{(?:(?!function\b).)*?\$\.post\(\s*"/internal/testing-points"#s';
                self::assertSame(1, preg_match_all($asks, $source, $loader), "$path: the function that asks");
                $opens = self::readyCalls($source, $loader[1][0]);
                self::assertTrue($opens, "$path does not call {$loader[1][0]}() when it opens");
            }
            // The record the page opens: the QC record or the COVID-19 sample
            // The record the page opens: the EID sample, the QC record or the
            // COVID-19 sample
            $eid = str_starts_with($path, '/app/eid/');
            $record = $eid ? '$eidInfo' : (str_contains($path, '-qc-data') ? '$qcDataInfo' : '$covid19Info');
            $expected = $opensASavedPoint
                ? 'labId == savedLab ? savedPoint : null'
                : 'null';
            if ($opensASavedPoint) {
                self::assertCount(1, $values[1], "$path sets the selected testing point once");
                $savedLab = "var savedLab = '<?php echo _jsStringEscape((string) ({$record}['lab_id'] ?? '')); ?>';";
                self::assertSame(1, substr_count($source, $savedLab), $path);
                // The lab drop-down opens on the saved lab, or the saved point is
                // not asked for. Each lab drop-down the page may draw.
                $labId = str_contains($path, '-qc-data') ? 'labName' : 'labId';
                preg_match_all('/<select\b(?=[^>]*\bid="' . $labId . '")/', $source, $labs, PREG_OFFSET_CAPTURE);
                self::assertNotSame([], $labs[0], $path);
                foreach ($labs[0] as [, $from]) {
                    $options = '/^(?:(?!<\/select>).)*generateSelectOptions\(\$testingLabs, '
                        . preg_quote($record, '/') . '\[\'lab_id\'\],/s';
                    self::assertMatchesRegularExpression($options, substr($source, $from), "$path: no saved lab");
                }
                // As plain text, as the answer's options post it. "A &amp; B"
                // posted back would be saved as "A &amp;amp; B".
                // Every save stores the point through the input purifier
                $savedPoint = "var savedPoint = '<?php echo _jsStringEscape((string) _plainText("
                    . $record . "['" . ($eid ? 'lab_testing_point' : 'testing_point') . "'] ?? '')); ?>';";
                self::assertSame(1, substr_count($source, $savedPoint), $path);
                // Emptied for the new lab, the drop-down keeps the saved point
                // until the answer comes, so a save then does not erase it
                $point = $eid ? 'labTestingPoint' : 'testingPoint';
                $kept = '/var selectedTestingPoint = [^;]+;\s*(?:\/\/[^\n]*\n\s*)?if \(selectedTestingPoint\) \{\s*'
                    . 'var kept = \$\("<option>", \{ value: selectedTestingPoint, selected: true \}\);\s*'
                    . '\$\("#' . $point . '"\)\.append\(kept\.text\(selectedTestingPoint\)\);\s*\}/';
                // The code from reading the lab to sending the request, as it runs
                $post = (int) strpos($source, '$.post("/internal/testing-points"');
                $read = (int) strrpos(substr($source, 0, $post), 'var labId = ');
                $loader = self::withoutComments(substr($source, $read, $post - $read));
                self::assertMatchesRegularExpression($kept, $loader, "$path: an early save erases the point");
                // The saved lab and point are set before the choice reads them
                $chooses = (int) strpos($loader, 'var selectedTestingPoint = ');
                foreach (['var savedLab = ', 'var savedPoint = '] as $set) {
                    $at = strpos($loader, $set);
                    self::assertNotFalse($at, "$path: $set is not in the loader");
                    self::assertLessThan($chooses, $at, "$path: $set comes after the choice");
                }
                // Emptied first, then the saved point put back, and left there
                // until the request is sent
                $append = strpos($loader, "$(\"#$point\").append(kept");
                $cleared = strpos($loader, "$(\"#$point\").html('');");
                self::assertNotFalse($cleared, "$path: the old points stay");
                self::assertLessThan((int) $append, $cleared, "$path: the saved point is put back first");
                $after = substr($loader, (int) $append + 1);
                self::assertDoesNotMatchRegularExpression('/#' . $point . '["\']\)\.(html|empty)\(/', $after, $path);
            }
            foreach ($values[1] as $value) {
                self::assertSame($expected, trim($value), "$path sends $value as the selected testing point");
            }
            foreach ($bodies[1] as $body) {
                preg_match_all('/(\w+)\s*:\s*([^,]+)/', $body, $pairs);
                $sent = array_map('trim', array_combine($pairs[1], $pairs[2]));
                if ($opensASavedPoint) {
                    self::assertArrayHasKey('selectedTestingPoint', $sent, "$path sends no saved testing point");
                }
                if ($values[1] !== [] || isset($sent['selectedTestingPoint'])) {
                    // The page sets the selected point, so every request sends it
                    self::assertNotSame([], $values[1], "$path: $body");
                    self::assertSame('selectedTestingPoint', $sent['selectedTestingPoint'] ?? null, "$path: $body");
                }
            }
        }
        // Three COVID-19 edit forms, three result forms, the QC edit page and
        // the EID edit form
        self::assertSame(8, $savedPages);
    }

    public function testValuesAreComparedTrimmedAndOtherwiseAsTyped(): void
    {
        self::assertSame('Lab  A', ValueInUseService::normalize("  Lab  A \n"));
        self::assertSame('', ValueInUseService::normalize('   '));
        // Dots and commas are kept: the old pages dropped them, so "VL.001" was looked up as "VL001"
        self::assertSame('VL.001, B', ValueInUseService::normalize('VL.001, B'));
    }
}
