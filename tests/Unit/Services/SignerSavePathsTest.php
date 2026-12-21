<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every page and service that saves the signers a form or the API posted
 * passes them through UsersService::withSignersInScope() before its WHERE.
 * The check reads the database, which drops a pending WHERE, so after it the
 * save would change every row. SignerLabScopeTest checks what the add pages
 * and the VL result page save; this keeps the rest from losing the call.
 *
 * A new page that saves posted signers belongs on this list.
 */
final class SignerSavePathsTest extends TestCase
{
    /** Every page and service that saves posted signers. */
    private const SAVE_PATHS = [
        'app/api/v1.1/covid-19/save-request.php',
        'app/api/v1.1/eid/save-request.php',
        'app/api/v1.1/generic-tests/save-request.php',
        'app/api/v1.1/tb/save-request.php',
        'app/api/v1.1/vl/save-request.php',
        'app/cd4/requests/cd4-add-request-helper.php',
        'app/cd4/requests/cd4-edit-request-helper.php',
        'app/cd4/results/cd4-update-result-helper.php',
        'app/covid-19/requests/covid-19-add-request-helper.php',
        'app/covid-19/requests/covid-19-edit-request-helper.php',
        'app/covid-19/results/covid-19-update-result-helper.php',
        'app/covid-19/results/update-record-confirmatory-tests-helper.php',
        'app/eid/requests/eid-add-request-helper.php',
        'app/eid/requests/eid-edit-request-helper.php',
        'app/eid/results/eid-update-result-helper.php',
        'app/generic-tests/results/update-generic-test-result-helper.php',
        'app/hepatitis/requests/hepatitis-add-request-helper.php',
        'app/hepatitis/requests/hepatitis-edit-request-helper.php',
        'app/hepatitis/results/hepatitis-update-result-helper.php',
        'app/tb/requests/tb-add-request-helper.php',
        'app/tb/requests/tb-edit-request-helper.php',
        'app/tb/results/tb-update-result-helper.php',
        'app/vl/requests/add-vl-request-helper.php',
        'app/vl/requests/edit-vl-request-helper.php',
        'app/vl/requests/reject-sample.php',
        'app/vl/results/update-vl-test-result-helper.php',
        'app/classes/Services/GenericTestsService.php',
        'app/classes/Services/TbTestsService.php',
    ];

    /** @return iterable<string, array{string}> */
    public static function savePaths(): iterable
    {
        foreach (self::SAVE_PATHS as $file) {
            yield $file => [$file];
        }
    }

    /**
     * An API client has no session: each API save holds the signers to the
     * client's own lab, read from the client's account.
     */
    #[DataProvider('savePaths')]
    public function testAnApiSaveHoldsItsSignersToTheClientsLab(string $file): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        if (!str_starts_with($file, 'app/api/')) {
            self::assertStringNotContainsString('$apiUsersLab', $source);
            return;
        }

        self::assertStringContainsString(
            "\$apiUsersLab = empty(\$user['testing_lab_id']) ? null : (int) \$user['testing_lab_id'];",
            $source
        );
        self::assertMatchesRegularExpression('/->withSignersInScope\([^;]*, \$apiUsersLab\);/', $source);
    }

    /** Pages that name one posted signer for many samples, or for one QC record. */
    private const POSTED_SIGNER_PATHS = [
        'app/common/reference/update-default-approver.php' => ['defaultApprover'],
        'app/common/reference/update-default-reviewer.php' => ['defaultReviewer'],
        'app/covid-19/results/save-covid-19-qc-data.php' => ['testerName'],
        'app/import-result/process-covid-19.php' => ['appBy', 'reviewedBy', 'testBy'],
        'app/import-result/process-eid.php' => ['appBy', 'reviewedBy', 'testBy'],
        'app/import-result/process-hepatitis.php' => ['appBy', 'reviewedBy', 'testBy'],
        'app/import-result/process-vl.php' => ['appBy', 'reviewedBy', 'testBy'],
    ];

    /** @return iterable<string, array{string, list<string>}> */
    public static function postedSignerPaths(): iterable
    {
        foreach (self::POSTED_SIGNER_PATHS as $file => $keys) {
            yield $file => [$file, $keys];
        }
    }

    /** The page empties a posted signer outside the lab before it saves anything. */
    #[DataProvider('postedSignerPaths')]
    public function testThePageChecksItsPostedSignersBeforeItSaves(string $file, array $keys): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $file);
        $check = strpos($source, '->dropPostedSignersOutOfScope(');

        // Every signer key the page reads from the post is checked.
        preg_match_all('/\$_POST\[\'([A-Za-z]+)\'\]/', $source, $posted);
        $signerKeys = array_values(array_unique(array_filter(
            $posted[1],
            static fn(string $key): bool => preg_match('/^(appBy|testBy|testerName|default\\w+|\\w+edBy)$/', $key) === 1
        )));
        sort($signerKeys);
        self::assertSame($keys, $signerKeys, "$file reads these posted signers");
        self::assertMatchesRegularExpression(
            '/->dropPostedSignersOutOfScope\\(\\[\'' . implode("', '", $keys) . '\'\\]/',
            $source,
            "$file checks every posted signer it reads"
        );

        self::assertNotFalse($check, "$file checks the posted signers it saves");
        self::assertDoesNotMatchRegularExpression(
            '/\$db->(where|update|insert)/',
            substr($source, 0, $check),
            "$file checks the posted signers before it saves"
        );
    }

    #[DataProvider('savePaths')]
    public function testTheSaveChecksItsSignersBeforeItsWhere(string $file): void
    {
        $lines = file(dirname(__DIR__, 3) . '/' . $file, FILE_IGNORE_NEW_LINES) ?: [];
        $checks = array_keys(array_filter(
            $lines,
            static fn(string $line): bool => str_contains($line, '->withSignersInScope(')
        ));
        $touchesTheDatabase = static fn(string $line): bool => str_contains($line, '$this->db->')
            || str_contains($line, '$db->');

        self::assertNotSame([], $checks, "$file checks the signers it saves");
        foreach ($checks as $check) {
            self::assertMatchesRegularExpression(
                '/(?:^|\s)(\$\w+) = [^;]*->withSignersInScope\(\1, /',
                trim($lines[$check - 1] ?? '') . ' ' . trim($lines[$check]),
                "$file:" . ($check + 1) . ' saves what the check returns'
            );
            // The next statement that touches the database is the save's WHERE.
            $next = $check + 1;
            while ($next < count($lines) && !$touchesTheDatabase($lines[$next])) {
                $next++;
            }
            self::assertMatchesRegularExpression(
                '/->whereEq\(/',
                $lines[$next] ?? '',
                "$file:" . ($check + 1) . ' checks the signers before setting the WHERE of the save'
            );
        }
    }
}
