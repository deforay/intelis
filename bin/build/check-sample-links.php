<?php

/**
 * Static check: new code does not read sample ids the old way.
 *
 * Sample pages get their sample from SampleAccessService. The old way was to
 * decode the id from the request by hand: base64_decode($_GET['id']) or
 * base64_decode($_POST['id']), or a call to MiscUtility::desqid(). Casts and
 * wrapping calls do not hide a read: base64_decode((string) $_GET['id']) counts.
 *
 * The check looks for those two patterns in app/, using PHP's tokenizer, so a
 * match inside a comment or a string does not count. Reference pages, batches
 * and users read their own ids this way, so the files that match today are
 * listed in KNOWN_FILES. Any other file that matches fails the check. A file in
 * KNOWN_FILES that no longer matches also fails it, so the commit that moves a
 * file off the old way removes it from the list and it cannot quietly come back.
 *
 * Usage: php bin/build/check-sample-links.php          run the check
 *        php bin/build/check-sample-links.php --list   print the files that match now
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

/**
 * Files that read ids the old way today: reference pages, batches and users.
 * Do not add a sample page here. Use SampleAccessService.
 */
const KNOWN_FILES = [
    'app/admin/monitoring/show-params.php',
    'app/batch/add-batch-position.php',
    'app/batch/delete-batch.php',
    'app/batch/edit-batch-position.php',
    'app/batch/edit-batch.php',
    'app/batch/generate-batch-pdf.php',
    'app/batch/generate-compact-batch-pdf.php',
    'app/batch/save-batch-helper.php',
    'app/cd4/requests/cd4-requests.php',
    'app/common/reference/edit-geographical-divisions.php',
    'app/common/reference/edit-lab-storage.php',
    'app/common/reference/edit-recommended-corrective-action.php',
    'app/covid-19/reference/edit-covid19-qc-test-kit.php',
    'app/covid-19/requests/covid-19-requests.php',
    'app/covid-19/results/covid-19-edit-confirmation-manifest.php',
    'app/covid-19/results/edit-covid-19-qc-data.php',
    'app/covid-19/results/generate-confirmation-manifest.php',
    'app/dashboard/vlTestResultStatus.php',
    'app/eid/requests/eid-requests.php',
    'app/facilities/edit-facility.php',
    'app/facilities/map-test-type-helper.php',
    'app/generic-tests/configuration/clone-test-type.php',
    'app/generic-tests/configuration/edit-test-type.php',
    'app/generic-tests/configuration/export-test-type.php',
    'app/generic-tests/configuration/sample-rejection-reasons/generic-edit-sample-rejection-reasons.php',
    'app/generic-tests/configuration/sample-types/generic-edit-sample-type.php',
    'app/generic-tests/configuration/symptoms/generic-edit-symptoms.php',
    'app/generic-tests/configuration/test-categories/generic-edit-test-categories.php',
    'app/generic-tests/configuration/test-failure-reasons/generic-edit-test-failure-reason.php',
    'app/generic-tests/configuration/test-methods/generic-edit-test-methods.php',
    'app/generic-tests/configuration/test-result-units/generic-edit-test-result-units.php',
    'app/generic-tests/configuration/testing-reasons/generic-edit-testing-reason.php',
    'app/generic-tests/requests/view-requests.php',
    'app/generic-tests/results/edit-generic-referral.php',
    'app/generic-tests/results/pdf/generate-generic-manifest.php',
    'app/hepatitis/requests/hepatitis-requests.php',
    'app/instruments/edit-instrument.php',
    'app/patients/edit-patient.php',
    'app/roles/edit-role.php',
    'app/specimen-referral-manifest/add-manifest-helper.php',
    'app/specimen-referral-manifest/edit-manifest-helper.php',
    'app/specimen-referral-manifest/edit-manifest.php',
    'app/specimen-referral-manifest/generateCD4Manifest.php',
    'app/specimen-referral-manifest/generateCovid19Manifest.php',
    'app/specimen-referral-manifest/generateEIDManifest.php',
    'app/specimen-referral-manifest/generateGenericManifest.php',
    'app/specimen-referral-manifest/generateHepatitisManifest.php',
    'app/specimen-referral-manifest/generateTBManifest.php',
    'app/specimen-referral-manifest/generateVLManifest.php',
    'app/tb/requests/tb-requests.php',
    'app/tb/results/edit-tb-referral.php',
    'app/tb/results/pdf/generate-generic-manifest.php',
    'app/users/add-user-helper.php',
    'app/users/edit-user.php',
    'app/users/edit-user-helper.php',
    'app/vl/program-management/add-contact-notes.php',
    'app/vl/reference/edit-vl-results.php',
    'app/vl/reference/edit-vl-test-failure-reason.php',
    'app/vl/requests/vl-requests.php',
];

$root = dirname(__DIR__, 2);
chdir($root);

$ignored = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
$names = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
// A call to a method or a static method with the same name, a definition or a
// `new` is not a call to the global function.
$notAFunctionCall = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW];
// Casts that may wrap the id before it is decoded: base64_decode((string) $_GET['id']).
$casts = [T_STRING_CAST, T_INT_CAST, T_BOOL_CAST, T_DOUBLE_CAST];
// The class whose desqid() decodes ids, however the call names it.
$desqidClasses = ['miscutility', 'app\\utilities\\miscutility'];

/**
 * The request variable the first argument of a call starts with, when that
 * argument is $_GET['id'] or $_POST['id']. Casts, extra brackets and wrapping
 * calls such as trim( are skipped, so base64_decode((string) ($_GET['id'] ?? ''))
 * and base64_decode(trim($_POST['id'])) count too.
 *
 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
 */
function idArgument(array $tokens, int $open, array $casts): ?string
{
    $i = $open + 1;
    while (isset($tokens[$i])) {
        $token = $tokens[$i];
        if ($token === '(' || (is_array($token) && in_array($token[0], $casts, true))) {
            $i++;
        } elseif (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && ($tokens[$i + 1] ?? null) === '(') {
            $i += 2;
        } else {
            break;
        }
    }

    $variable = $tokens[$i] ?? null;
    $key = $tokens[$i + 2] ?? null;
    if (
        is_array($variable) && in_array($variable[1], ['$_GET', '$_POST'], true)
        && ($tokens[$i + 1] ?? null) === '['
        && is_array($key) && $key[0] === T_CONSTANT_ENCAPSED_STRING && trim($key[1], '\'"') === 'id'
        && ($tokens[$i + 3] ?? null) === ']'
    ) {
        return $variable[1];
    }
    return null;
}

$found = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator('app', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = str_replace('\\', '/', $file->getPathname());
    if ($file->getExtension() !== 'php') {
        continue;
    }

    $tokens = array_values(array_filter(
        token_get_all((string) file_get_contents($path)),
        static fn($token): bool => !is_array($token) || !in_array($token[0], $ignored, true)
    ));
    $last = count($tokens) - 1;
    for ($i = 0; $i < $last; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || !in_array($token[0], $names, true) || $tokens[$i + 1] !== '(') {
            continue;
        }
        $function = strtolower(ltrim($token[1], '\\'));
        $before = $tokens[$i - 1] ?? null;
        if (is_array($before) && in_array($before[0], $notAFunctionCall, true)) {
            // MiscUtility::desqid() is the old way. Methods of other classes are not.
            $class = $tokens[$i - 2] ?? null;
            if (
                $function === 'desqid' && $before[0] === T_DOUBLE_COLON
                && is_array($class) && in_array(strtolower(ltrim($class[1], '\\')), $desqidClasses, true)
            ) {
                $found[$path][] = [$token[2], 'MiscUtility::desqid()'];
            }
            continue;
        }

        if ($function === 'desqid') {
            $found[$path][] = [$token[2], 'desqid()'];
        } elseif ($function === 'base64_decode') {
            $variable = idArgument($tokens, $i + 1, $casts);
            if ($variable !== null) {
                $found[$path][] = [$token[2], "base64_decode({$variable}['id'])"];
            }
        }
    }
}
ksort($found);

if (in_array('--list', array_slice($argv, 1), true)) {
    foreach (array_keys($found) as $path) {
        echo "    '{$path}',\n";
    }
    exit(0);
}

$problems = [];
foreach ($found as $path => $hits) {
    if (in_array($path, KNOWN_FILES, true)) {
        continue;
    }
    foreach ($hits as [$line, $what]) {
        $problems[] = "{$path}:{$line}: {$what} reads a sample id the old way. "
            . 'Use SampleAccessService for sample pages.';
    }
}
foreach (KNOWN_FILES as $path) {
    if (!isset($found[$path])) {
        $problems[] = "{$path} no longer reads ids the old way. "
            . 'Remove it from KNOWN_FILES in bin/build/check-sample-links.php.';
    }
}

if ($problems !== []) {
    foreach ($problems as $problem) {
        fwrite(STDERR, "check-sample-links: {$problem}\n");
    }
    exit(1);
}

echo 'check-sample-links: ' . count(KNOWN_FILES) . " known file(s) left, none added.\n";
