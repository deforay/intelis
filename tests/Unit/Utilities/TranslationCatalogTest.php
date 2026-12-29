<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Services\SystemService;
use App\Utilities\TranslationCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Translations come from a cached PHP file, not from the session.
 */
final class TranslationCatalogTest extends TestCase
{
    private const string ORIGINAL = 'Result to store for Target Not Detected';
    private const string FRENCH = 'Résultat à enregistrer pour Target Not Detected';

    private array $session = [];

    protected function setUp(): void
    {
        $this->session = $_SESSION ?? [];
        // As a web request: those use the cache. One test below runs as the command line.
        TranslationCatalog::reset(cli: false);
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session;
        TranslationCatalog::reset();
    }

    /** With OPcache on, a rewritten file is otherwise served as it was compiled. */
    private static function forgetCompiled(string $file): void
    {
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
    }

    public function testAFrenchTextIsTranslatedFromTheCachedCatalogue(): void
    {
        foreach (glob(CACHE_PATH . '/translations/fr_FR-*.php') ?: [] as $file) {
            unlink($file);
        }

        $this->assertSame(self::FRENCH, TranslationCatalog::get('fr_FR')[self::ORIGINAL] ?? null);

        $files = glob(CACHE_PATH . '/translations/fr_FR-*.php') ?: [];
        $this->assertCount(1, $files);
        $this->assertSame(self::FRENCH, (include $files[0])[self::ORIGINAL]);
    }

    public function testTheNextRequestReadsTheCacheFileNotTheMoFile(): void
    {
        TranslationCatalog::get('fr_FR');
        $files = glob(CACHE_PATH . '/translations/fr_FR-*.php') ?: [];
        $this->assertCount(1, $files);

        // Prove the cache is what is read: change it and see the change.
        $original = file_get_contents($files[0]);
        file_put_contents($files[0], "<?php return ['" . self::ORIGINAL . "' => 'from the cache'];");
        self::forgetCompiled($files[0]);
        try {
            TranslationCatalog::reset(cli: false);
            $this->assertSame('from the cache', TranslationCatalog::get('fr_FR')[self::ORIGINAL]);
        } finally {
            file_put_contents($files[0], $original);
            self::forgetCompiled($files[0]);
        }
    }

    /** A file cut short, by a power cut say, must not stop every page in that language. */
    #[DataProvider('damagedCacheFiles')]
    public function testADamagedCacheFileIsRebuiltFromTheMoFile(string $damaged): void
    {
        $catalogue = TranslationCatalog::get('fr_FR');
        $files = glob(CACHE_PATH . '/translations/fr_FR-*.php') ?: [];
        $this->assertCount(1, $files);
        file_put_contents($files[0], $damaged);
        self::forgetCompiled($files[0]);

        try {
            TranslationCatalog::reset(cli: false);
            $this->assertSame(self::FRENCH, TranslationCatalog::get('fr_FR')[self::ORIGINAL] ?? null);

            // The next request finds a valid file.
            self::forgetCompiled($files[0]);
            $this->assertSame($catalogue, include $files[0]);
        } finally {
            // If the rebuild failed, leave no damaged file for the other tests.
            self::forgetCompiled($files[0]);
            @unlink($files[0]);
        }
    }

    /** @return array<string, array{string}> */
    public static function damagedCacheFiles(): array
    {
        return [
            'cut short' => ['<?php return ['],
            'not an array' => ['<?php return 1;'],
        ];
    }

    /**
     * A command-line run often runs as root (sudo intelis sts-setup, root's crontab).
     * A cache file or folder it made could not be replaced by the web server.
     */
    public function testTheCommandLineReadsTheMoFileAndWritesNoCache(): void
    {
        foreach (glob(CACHE_PATH . '/translations/fr_FR-*.php') ?: [] as $file) {
            unlink($file);
        }
        // PHPUnit runs on the command line: the default decides, as in production.
        TranslationCatalog::reset();

        $this->assertSame(self::FRENCH, TranslationCatalog::get('fr_FR')[self::ORIGINAL] ?? null);
        $this->assertSame([], glob(CACHE_PATH . '/translations/fr_FR-*.php') ?: []);
    }

    public function testTheCommandLineIgnoresACacheFileThatExists(): void
    {
        TranslationCatalog::reset(cli: false);
        TranslationCatalog::get('fr_FR');
        $files = glob(CACHE_PATH . '/translations/fr_FR-*.php') ?: [];
        $this->assertCount(1, $files);
        $original = (string) file_get_contents($files[0]);
        $planted = "<?php return ['" . self::ORIGINAL . "' => 'from the cache'];";
        file_put_contents($files[0], $planted);
        self::forgetCompiled($files[0]);
        try {
            TranslationCatalog::reset();
            $this->assertSame(self::FRENCH, TranslationCatalog::get('fr_FR')[self::ORIGINAL]);
            $this->assertSame($planted, file_get_contents($files[0]));
        } finally {
            file_put_contents($files[0], $original);
            self::forgetCompiled($files[0]);
        }
    }

    /** A cached empty catalogue would hide the translations until the .mo changed. */
    public function testACatalogueThatCannotBeReadIsNotCached(): void
    {
        // A locale of its own, so two test runs never share the fixture.
        $letters = static fn(string $from, int $n): string => implode('', array_map(
            static fn(): string => $from[random_int(0, 25)],
            range(1, $n)
        ));
        $locale = $letters('abcdefghijklmnopqrstuvwxyz', 3) . '_' . $letters('ABCDEFGHIJKLMNOPQRSTUVWXYZ', 2);
        $dir = APPLICATION_PATH . "/locales/$locale/LC_MESSAGES";
        $this->assertDirectoryDoesNotExist(dirname($dir));
        mkdir($dir, 0775, true);
        file_put_contents("$dir/messages.mo", 'not a catalogue');
        try {
            $this->assertSame([], TranslationCatalog::get($locale));
            $this->assertSame([], glob(CACHE_PATH . "/translations/$locale-*.php") ?: []);
        } finally {
            unlink("$dir/messages.mo");
            rmdir($dir);
            rmdir(dirname($dir));
            foreach (glob(CACHE_PATH . "/translations/$locale-*.php") ?: [] as $file) {
                unlink($file);
            }
        }
    }

    public function testALocaleThatIsNotALocaleCodeLoadsNothing(): void
    {
        foreach (['../../../etc/passwd', 'en_US/../fr_FR', 'fr_FR/../fr_FR', 'fr_FR.php', '', 'FR'] as $locale) {
            $this->assertSame([], TranslationCatalog::get($locale), $locale);
        }
        $this->assertSame([], TranslationCatalog::get('xx_XX'));
    }

    public function testTranslateUsesTheSessionLocale(): void
    {
        $_SESSION['APP_LOCALE'] = 'fr_FR';
        $this->assertSame(self::FRENCH, SystemService::translate(self::ORIGINAL));

        $_SESSION['APP_LOCALE'] = 'en_US';
        $this->assertSame(self::ORIGINAL, SystemService::translate(self::ORIGINAL));

        $_SESSION['APP_LOCALE'] = 'fr_FR';
        $this->assertSame('No such text anywhere', SystemService::translate('No such text anywhere'));
    }

    public function testSetLocaleKeepsTheCatalogueOutOfTheSession(): void
    {
        $_SESSION['translations'] = str_repeat('x', 1000);
        $system = (new ReflectionClass(SystemService::class))->newInstanceWithoutConstructor();

        $system->setLocale('fr_FR');

        $this->assertSame('fr_FR', $_SESSION['APP_LOCALE']);
        $this->assertArrayNotHasKey('translations', $_SESSION);
        $this->assertSame(self::FRENCH, SystemService::translate(self::ORIGINAL));
    }
}
