<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\LegacyAppHarness;
use Tests\Support\SampleLabScopeTestCase;

/**
 * The "Manifest Code" box on the sample lists offers only manifests with samples
 * of the user's facilities and lab.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ManifestCodeLookupScopeTest extends SampleLabScopeTestCase
{
    protected static function databaseName(): string
    {
        return 'intelis_manifest_code_lookup_test';
    }

    /** @param array<string, mixed> $sample */
    private static function manifest(string $testType, string $code, int $labId, array $sample = []): void
    {
        LegacyAppHarness::db()->insert('specimen_manifests', [
            'manifest_code' => $code, 'added_by' => 'u1', 'module' => $testType, 'manifest_type' => 'collection',
        ]);
        self::seed($testType, $labId, $sample + ['sample_package_code' => $code]);
    }

    /** @return list<string> */
    private static function offered(string $testType, string $search = '', string $type = 'collection'): array
    {
        $request = LegacyAppHarness::withPost(
            ['module' => $testType, 'manifestType' => $type, 'search' => $search],
            '/manifests/get-manifest-code.php'
        );
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        return json_decode((string) $handler->handle($request)->getBody(), true);
    }

    /** @return iterable<string, array{string}> */
    public static function everyTestType(): iterable
    {
        foreach (array_keys(self::MODULES) as $testType) {
            yield $testType => [$testType];
        }
    }

    #[DataProvider('everyTestType')]
    #[RunInSeparateProcess]
    public function testALabIsOfferedItsOwnManifestsOnly(string $testType): void
    {
        self::manifest($testType, 'M-OWN', self::LAB);
        // More than the limit, and newer: they must not push out the lab's own.
        for ($i = 0; $i < 26; $i++) {
            self::manifest($testType, "M-THEIRS-$i", self::OTHER_LAB);
        }
        self::signIn();

        self::assertSame(['M-OWN'], self::offered($testType));
    }

    #[RunInSeparateProcess]
    public function testALabIsOfferedTheReferralManifestsItSentOrGets(): void
    {
        $manifests = [
            'R-SENT' => [self::LAB, self::OTHER_LAB],
            'R-THEIRS' => [self::OTHER_LAB, self::OTHER_LAB + 1],
            'R-GOT' => [self::OTHER_LAB, self::LAB],
        ];
        foreach ($manifests as $code => [$from, $to]) {
            LegacyAppHarness::db()->insert('specimen_manifests', [
                'manifest_code' => $code, 'added_by' => 'u1', 'module' => 'tb', 'manifest_type' => 'referral',
            ]);
            self::seed('tb', $from, ['referral_manifest_code' => $code, 'referred_to_lab_id' => $to]);
        }
        self::signIn();

        self::assertSame(['R-GOT', 'R-SENT'], self::offered('tb', type: 'referral'));
    }

    #[RunInSeparateProcess]
    public function testACollectionSiteUserIsOfferedManifestsOfTheirFacilitiesOnly(): void
    {
        self::manifest('vl', 'M-OWN', self::LAB);
        self::manifest('vl', 'M-THEIRS', self::LAB, ['facility_id' => self::CLINIC + 900]);
        self::signIn();
        $_SESSION['accessType'] = 'collection-site';
        $_SESSION['facilityMap'] = (string) self::CLINIC;

        self::assertSame(['M-OWN'], self::offered('vl'));
    }

    #[RunInSeparateProcess]
    public function testTheAdminIsOfferedEveryManifestNewestFirst(): void
    {
        self::manifest('vl', 'M-1', self::LAB);
        self::manifest('vl', 'M-2', self::OTHER_LAB);
        self::signIn(roleId: 1);
        $_SESSION['accessType'] = 'collection-site';

        self::assertSame(['M-2', 'M-1'], self::offered('vl'));
    }

    #[RunInSeparateProcess]
    public function testAnUnknownTestTypeOffersNothing(): void
    {
        self::manifest('vl', 'M-OWN', self::LAB);
        self::signIn();

        self::assertSame([], self::offered('no-such-test'));
    }

    #[RunInSeparateProcess]
    public function testAPercentSignIsSearchedAsTyped(): void
    {
        self::manifest('vl', 'M-OWN', self::LAB);
        self::signIn();

        self::assertSame([], self::offered('vl', '%'));
    }

    /** A page that names another test type is never offered a manifest. */
    public function testEveryPageNamesAKnownTestType(): void
    {
        $known = array_keys(self::MODULES);
        $pages = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(ROOT_PATH . '/app'));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/<\?= _manifestFilter\(\'\w+\', \'([^\']+)\'/', $source, $found);
            self::assertCount(substr_count($source, '<?= _manifestFilter('), $found[1], $file->getPathname());
            foreach ($found[1] as $testType) {
                self::assertContains($testType, $known, $file->getPathname());
                $pages++;
            }
        }
        self::assertGreaterThan(40, $pages);
    }
}
