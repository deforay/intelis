<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\TestModuleUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sign-in turns off a test that has no request form for the instance's
 * country. These tests read the real form files under app/.
 */
final class TestModuleUtilityTest extends TestCase
{
    private const array COUNTRIES = [
        'SOUTH_SUDAN' => \COUNTRY\SOUTH_SUDAN,
        'SIERRA_LEONE' => \COUNTRY\SIERRA_LEONE,
        'DRC' => \COUNTRY\DRC,
        'CAMEROON' => \COUNTRY\CAMEROON,
        'PNG' => \COUNTRY\PNG,
        'RWANDA' => \COUNTRY\RWANDA,
        'BURKINA_FASO' => \COUNTRY\BURKINA_FASO,
    ];

    /** Each test's add-request page, which loads the country's request form. */
    private const array ADD_PAGES = [
        'vl' => 'vl/requests/add-vl-request.php',
        'eid' => 'eid/requests/eid-add-request.php',
        'covid19' => 'covid-19/requests/covid-19-add-request.php',
        'hepatitis' => 'hepatitis/requests/hepatitis-add-request.php',
        'tb' => 'tb/requests/tb-add-request.php',
        'cd4' => 'cd4/requests/cd4-add-request.php',
    ];

    public static function formCases(): array
    {
        return [
            'TB has no DRC form' => ['tb', \COUNTRY\DRC, true],
            'TB has a South Sudan form' => ['tb', \COUNTRY\SOUTH_SUDAN, false],
            'Hepatitis has no South Sudan form' => ['hepatitis', \COUNTRY\SOUTH_SUDAN, true],
            'Hepatitis has a Rwanda form' => ['hepatitis', \COUNTRY\RWANDA, false],
            'COVID-19 has no Burkina Faso form' => ['covid19', \COUNTRY\BURKINA_FASO, true],
            'VL has a Burkina Faso form' => ['vl', \COUNTRY\BURKINA_FASO, false],
            'CD4 has one form for every country' => ['cd4', \COUNTRY\DRC, false],
            'Custom Tests do not choose a form by country' => ['generic-tests', \COUNTRY\DRC, false],
            'VL has no form for an unknown country' => ['vl', 0, true],
            'Custom Tests work with no country set' => ['generic-tests', 0, false],
        ];
    }

    #[DataProvider('formCases')]
    public function testFindsTheTestsWithoutARequestForm(string $module, int $country, bool $missing): void
    {
        $this->assertSame(
            $missing ? [$module] : [],
            TestModuleUtility::modulesWithoutRequestForm([$module], $country, APPLICATION_PATH)
        );
    }

    public function testIgnoresAConfigKeyThatIsNotATest(): void
    {
        $missing = TestModuleUtility::modulesWithoutRequestForm(['recency'], \COUNTRY\DRC, APPLICATION_PATH);
        $this->assertSame([], $missing);
    }

    /**
     * The page must load the form sign-in checked. Where the page has an
     * entry for a country, it names the same file. Where it has none, the
     * file sign-in checks is missing, so the test is off and the page never
     * runs for that country.
     */
    public function testEachAddPageLoadsTheFormSignInChecks(): void
    {
        foreach (self::ADD_PAGES as $module => $page) {
            $source = self::codeWithoutComments((string) file_get_contents(APPLICATION_PATH . '/' . $page));
            $pageForms = [];
            $mapPattern = "/COUNTRY\\\\([A-Z_]+)\\s*=>\\s*'(forms\\/[^']+)'/";
            if (preg_match_all($mapPattern, $source, $matches, PREG_SET_ORDER) > 0) {
                foreach ($matches as [, $name, $form]) {
                    $pageForms[self::COUNTRIES[$name]] = $form;
                }
            } elseif (preg_match("/\\\$cd4Form = '(forms\\/[^']+)'/", $source, $single) === 1) {
                $pageForms = array_fill_keys(self::COUNTRIES, $single[1]);
            }
            $this->assertNotSame([], $pageForms, "$page: no request form map found");
            $this->assertTrue(self::loadsTheCountryForm($module, $source), "$page loads the country's form");

            foreach (self::COUNTRIES as $name => $country) {
                $form = TestModuleUtility::requestForm($module, $country);
                if (isset($pageForms[$country])) {
                    $this->assertSame($pageForms[$country], $form, "$page, $name");
                } else {
                    $this->assertSame(
                        [$module],
                        TestModuleUtility::modulesWithoutRequestForm([$module], $country, APPLICATION_PATH),
                        "$page has no $name form, so sign-in must turn $module off"
                    );
                }
            }
        }
    }

    /** A page's PHP source with its comments taken out, so a commented-out line does not count. */
    private static function codeWithoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        return $code;
    }

    /**
     * The page includes the form its map gives for the instance's country
     * (vl_form), and no form file by name.
     */
    private static function loadsTheCountryForm(string $module, string $source): bool
    {
        // Any include or require of a form file named in the code, as in
        // include 'forms/add-rwanda.php' or require_once APPLICATION_PATH . '/tb/requests/forms/add-rwanda.php'
        if (preg_match('/\b(require|include)(_once)?\b[^;]*[\'"][^\'"]*\bforms\//', $source) === 1) {
            return false;
        }
        if ($module === 'cd4') {
            return str_contains($source, 'require_once($cd4Form);');
        }
        // With or without brackets: require_once($fileArray[$arr['vl_form']]);
        if (preg_match('/require_once\s*\(?\$fileArray\[\$arr\[\'vl_form\'\]\]\)?;/', $source) === 1) {
            return true;
        }
        return str_contains($source, 'require_once($fileArray[$formId]);')
            && str_contains($source, "\$formId = (int) \$general->getGlobalConfig('vl_form');");
    }

    public function testActiveTestsLeaveOutThoseTurnedOffForTheSession(): void
    {
        $config = ['vl' => true, 'eid' => true, 'tb' => true, 'cd4' => false];

        $this->assertSame(['vl', 'eid', 'tb'], TestModuleUtility::activeTests($config, null));
        $this->assertSame(['vl', 'eid', 'tb'], TestModuleUtility::activeTests($config, []));
        $this->assertSame(['vl', 'eid'], TestModuleUtility::activeTests($config, ['tb']));
        $this->assertSame(['vl', 'eid', 'tb'], TestModuleUtility::activeTests($config, 'tb'));
    }

    /** Each path is read the way LegacyRequestHandler finds the file it loads. */
    public static function pathCases(): array
    {
        return [
            ['/tb/requests/tb-requests.php', 'tb'],
            ['/covid-19/results/covid-19-update-result.php', 'covid19'],
            ['/generic-tests/requests/add-request.php', 'generic-tests'],
            ['/tb//requests/tb-requests.php', 'tb'],
            ['/tb/requests/tb-requests.php?id=1', 'tb'],
            ['/tb', 'tb'],
            // "." and ".." resolved, as realpath() does in the handler
            ['/vl/../tb/requests/tb-requests.php', 'tb'],
            ['/./tb/requests/tb-requests.php', 'tb'],
            ['/tb/../vl/requests/vl-requests.php', 'vl'],
            // parse_url() reads "//vl" as a host, so the handler loads the TB page
            ['//vl/tb/requests/tb-requests.php', 'tb'],
            // FILTER_SANITIZE_URL drops the space, so the handler loads the TB page
            ['/t b/requests/tb-requests.php', 'tb'],
            // The handler does not decode, so no file matches and it answers 404
            ['/t%62/requests/tb-requests.php', null],
            ['/tbx/requests/tb-requests.php', null],
            ['/dashboard/index.php', null],
            ['/vl-tb/index.php', null],
            ['/', null],
        ];
    }

    #[DataProvider('pathCases')]
    public function testFindsTheTestOfARequestPath(string $path, ?string $module): void
    {
        $this->assertSame($module, TestModuleUtility::moduleForPath($path));
    }

    public function testAPathIsAvailableOutsideTestFoldersInActiveTestsAndForSharedPages(): void
    {
        $this->assertTrue(TestModuleUtility::isPathAvailable('/dashboard/index.php', []));
        $this->assertTrue(TestModuleUtility::isPathAvailable('/tb/requests/tb-requests.php', ['tb']));
        $this->assertFalse(TestModuleUtility::isPathAvailable('/tb/requests/tb-requests.php', ['vl']));
        $this->assertFalse(TestModuleUtility::isPathAvailable('/vl/../tb/requests/tb-requests.php', ['vl']));
        $province = '/covid-19/requests/get-province-district-list.php';
        $this->assertTrue(TestModuleUtility::isPathAvailable($province, ['vl']));
        $sameProvince = '/covid-19/requests/../requests/get-province-district-list.php';
        $this->assertTrue(TestModuleUtility::isPathAvailable($sameProvince, []));
        $this->assertFalse(TestModuleUtility::isPathAvailable('/covid-19/requests/covid-19-add-request.php', ['vl']));
        // The result import pages name their test in ?t=
        $this->assertFalse(TestModuleUtility::isPathAvailable('/import-result/import-file.php?t=tb', ['vl']));
        $this->assertTrue(TestModuleUtility::isPathAvailable('/import-result/import-file.php?t=vl', ['vl']));
        $this->assertFalse(TestModuleUtility::isPathAvailable('/import-result/import-file.php?t=tb%20', ['vl']));
        $this->assertFalse(TestModuleUtility::isPathAvailable('/import-result/import-file.php?t=tb%C2%A0', ['vl']));
        // Refused unless it is exactly an active test's key
        foreach (['vl%20', '%3Cb%3Evl%3C%2Fb%3E', 'VL', '', 'recency'] as $value) {
            $page = "/import-result/import-file.php?t=$value";
            $this->assertFalse(TestModuleUtility::isPathAvailable($page, ['vl']), $page);
        }
        $this->assertFalse(TestModuleUtility::isPathAvailable('/import-result/import-file.php?t[]=vl', ['vl']));
        $this->assertTrue(TestModuleUtility::isPathAvailable('/import-result/import-file.php', ['vl']));
        $this->assertTrue(TestModuleUtility::isPathAvailable('/dashboard/index.php?t=tb', ['vl']));
    }
}
