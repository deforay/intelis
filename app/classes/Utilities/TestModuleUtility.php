<?php

declare(strict_types=1);

namespace App\Utilities;

/**
 * Which folder holds each test's pages, and which request form a test uses
 * in each country.
 *
 * A test with no request form for the instance's country cannot be used, so
 * sign-in turns it off for the session (see login-process.php), and
 * ActiveModuleMiddleware answers 404 for the pages of a test that is off.
 */
final class TestModuleUtility
{
    /** Each test's key in SYSTEM_CONFIG['modules'], and the folder under app/ that holds its pages. */
    public const array FOLDERS = [
        'vl' => 'vl',
        'eid' => 'eid',
        'covid19' => 'covid-19',
        'hepatitis' => 'hepatitis',
        'tb' => 'tb',
        'cd4' => 'cd4',
        'generic-tests' => 'generic-tests',
    ];

    /** The part of a country's request form file name, as in forms/add-southsudan.php. */
    private const array COUNTRY_FORM_NAMES = [
        \COUNTRY\SOUTH_SUDAN => 'southsudan',
        \COUNTRY\SIERRA_LEONE => 'sierraleone',
        \COUNTRY\DRC => 'drc',
        \COUNTRY\CAMEROON => 'cameroon',
        \COUNTRY\PNG => 'png',
        \COUNTRY\RWANDA => 'rwanda',
        \COUNTRY\BURKINA_FASO => 'burkina-faso',
    ];

    /** A test with one request form for every country. It must match the test's add-request page. */
    private const array SINGLE_FORMS = [
        'cd4' => 'forms/add-rwanda.php',
    ];

    /**
     * Pages in one test's folder that other tests use. Each one stays open
     * while its own test is off.
     */
    private const array SHARED_PAGES = [
        // The Burkina Faso VL request and result forms load provinces and districts from here.
        '/covid-19/requests/get-province-district-list.php',
        // The CD4 and TB email-results pages link to the result email settings.
        '/vl/result-mail/test-result-email-config.php',
        '/vl/result-mail/edit-test-result-email-config.php',
        '/vl/result-mail/edit-test-result-email-config-helper.php',
        '/vl/result-mail/get-result-email-config-details.php',
        // The CD4 request list sends and receives through VL's FHIR pages.
        '/vl/interop/fhir/vl-receive.php',
        '/vl/interop/fhir/vl-send.php',
    ];

    /** Tests whose request form is the same in every country and is not chosen by country. */
    private const array FORMS_FOR_EVERY_COUNTRY = ['generic-tests'];

    /**
     * The request form a test uses in a country, relative to the test's
     * requests folder, as in forms/add-southsudan.php. Null when the test
     * does not choose its form by country, or the country is unknown.
     */
    public static function requestForm(string $module, int $country): ?string
    {
        if (!isset(self::FOLDERS[$module]) || in_array($module, self::FORMS_FOR_EVERY_COUNTRY, true)) {
            return null;
        }
        if (isset(self::SINGLE_FORMS[$module])) {
            return self::SINGLE_FORMS[$module];
        }
        $name = self::COUNTRY_FORM_NAMES[$country] ?? null;
        return $name === null ? null : "forms/add-$name.php";
    }

    /**
     * The tests in $modules that have no request form file for the country.
     * It reads the disk once per test, so call it at sign-in, not per page.
     *
     * @param string[] $modules
     * @return string[]
     */
    public static function modulesWithoutRequestForm(array $modules, int $country, string $appPath): array
    {
        $missing = [];
        foreach ($modules as $module) {
            if (!isset(self::FOLDERS[$module]) || in_array($module, self::FORMS_FOR_EVERY_COUNTRY, true)) {
                continue;
            }
            $form = self::requestForm($module, $country);
            $file = $appPath . '/' . self::FOLDERS[$module] . '/requests/' . $form;
            if ($form === null || !is_file($file)) {
                $missing[] = $module;
            }
        }
        return $missing;
    }

    /**
     * The tests switched on in the config, less those sign-in turned off for
     * the session.
     *
     * @param array<string, mixed> $configModules SYSTEM_CONFIG['modules']
     * @param mixed $offForSession $_SESSION['modulesWithoutForm'], or null before any sign-in
     * @return string[]
     */
    public static function activeTests(array $configModules, mixed $offForSession): array
    {
        $tests = array_keys(array_filter($configModules));
        if (is_array($offForSession) && $offForSession !== []) {
            $tests = array_values(array_diff($tests, $offForSession));
        }
        return $tests;
    }

    /**
     * Whether a user can open a request path, with its query, while only
     * $activeTests are on: a path outside every test folder, a page of an
     * active test, or a page other tests use.
     *
     * @param string[] $activeTests
     */
    public static function isPathAvailable(string $path, array $activeTests): bool
    {
        // The result import pages name their test in ?t=, as in
        // /import-result/import-file.php?t=vl
        if (str_starts_with(self::normalizePath($path), '/import-result/')) {
            parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
            // Cleaned as _sanitizeInput() cleans it for the page
            $test = is_string($query['t'] ?? null) ? MiscUtility::cleanString(MiscUtility::toUtf8($query['t'])) : null;
            if (is_string($test) && isset(self::FOLDERS[$test]) && !in_array($test, $activeTests, true)) {
                return false;
            }
        }
        $module = self::moduleForPath($path);
        return $module === null
            || in_array($module, $activeTests, true)
            || in_array(self::normalizePath($path), self::SHARED_PAGES, true);
    }

    /**
     * The test whose folder a request path is in, as in 'tb' for
     * /tb/requests/tb-requests.php. Null for a path outside every test folder.
     */
    public static function moduleForPath(string $path): ?string
    {
        $folder = explode('/', ltrim(self::normalizePath($path), '/'), 2)[0];
        $module = array_search($folder, self::FOLDERS, true);
        return $module === false ? null : $module;
    }

    /**
     * A request path read the way LegacyRequestHandler::sanitizePath() reads
     * it to find the file: FILTER_SANITIZE_URL, then parse_url(), then "."
     * and ".." resolved as realpath() does. So /vl/../tb/x.php is in the TB
     * folder, as the file the handler loads is. Keep the two in step.
     */
    public static function normalizePath(string $path): string
    {
        $path = (string) filter_var($path, FILTER_SANITIZE_URL);
        $path = (string) parse_url($path, PHP_URL_PATH);
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }
        return '/' . implode('/', $segments);
    }
}
