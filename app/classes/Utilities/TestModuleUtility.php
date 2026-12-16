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
     * The test whose folder a request path is in, as in 'tb' for
     * /tb/requests/tb-requests.php. Null for a path outside every test folder.
     */
    public static function moduleForPath(string $path): ?string
    {
        $path = self::normalizePath($path);
        $folder = explode('/', ltrim($path, '/'), 2)[0];
        $module = array_search($folder, self::FOLDERS, true);
        return $module === false ? null : $module;
    }

    /** A request path decoded once, with repeated slashes made one, as the router reads it. */
    public static function normalizePath(string $path): string
    {
        return (string) preg_replace('#/+#', '/', rawurldecode($path));
    }
}
