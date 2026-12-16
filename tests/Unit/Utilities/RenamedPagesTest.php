<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Middlewares\RenamedPageMiddleware;
use App\Utilities\RenamedPages;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * A renamed page keeps working at its old path: a bookmark, an open tab or a
 * form opened before the upgrade is sent to the new path, method and body
 * kept. Nothing in the code or in a fresh install names the old path.
 */
final class RenamedPagesTest extends TestCase
{
    private ?string $mapFile = null;

    protected function tearDown(): void
    {
        if ($this->mapFile !== null) {
            unlink($this->mapFile);
        }
        RenamedPages::$file = null;
        RenamedPages::reset();
    }

    /** @param array<string, string> $map */
    private function useMap(array $map): void
    {
        $this->mapFile = sys_get_temp_dir() . '/renamed-pages-' . getmypid() . '-'
            . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($this->mapFile, '<?php return ' . var_export($map, true) . ';');
        RenamedPages::$file = $this->mapFile;
        RenamedPages::reset();
    }

    private function send(string $method, string $uri): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $uri);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response(200))->withHeader('X-Reached', $request->getUri()->getPath());
            }
        };
        return (new RenamedPageMiddleware())->process($request, $handler);
    }

    public function testAPageRenamedTwiceLeadsToItsLastName(): void
    {
        $this->useMap([
            '/a/oneName.php' => '/a/one-name.php',
            '/a/one-name.php' => '/a/final.php',
            '/b/x.php' => '/b/y.php',
        ]);

        self::assertSame('/a/final.php', RenamedPages::currentPath('/a/oneName.php'));
        self::assertSame('/a/final.php', RenamedPages::currentPath('/a/one-name.php'));
        self::assertNull(RenamedPages::currentPath('/a/final.php'));
        self::assertSame(['/a/one-name.php', '/a/oneName.php'], RenamedPages::previousPaths('/a/final.php'));
        self::assertSame([], RenamedPages::previousPaths('/b/x.php'));
    }

    /**
     * The sidebar draws menu links from the session and the database, which
     * can still hold old paths; it highlights the item whose link is the page.
     */
    public function testAMenuLinkToARenamedPageGetsTheCurrentPath(): void
    {
        $this->useMap(['/demo/editThing.php' => '/demo/edit-thing.php']);

        self::assertSame('/demo/edit-thing.php', RenamedPages::currentLink('/demo/editThing.php'));
        self::assertSame('/demo/edit-thing.php?t=vl', RenamedPages::currentLink('/demo/editThing.php?t=vl'));
        self::assertSame('/demo/edit-thing.php#top', RenamedPages::currentLink('/demo/editThing.php#top'));
        self::assertSame('/demo/edit-thing.php', RenamedPages::currentLink('/demo/edit-thing.php'));
        self::assertSame('#cd4-config', RenamedPages::currentLink('#cd4-config'));
        self::assertSame('', RenamedPages::currentLink(''));
    }

    public function testALoopInTheMapEnds(): void
    {
        $this->useMap(['/a/x.php' => '/a/y.php', '/a/y.php' => '/a/x.php']);

        self::assertNotNull(RenamedPages::currentPath('/a/x.php'));
        self::assertSame(['/a/x.php'], RenamedPages::previousPaths('/a/y.php'));
    }

    public function testAnOldPathIsSentToTheNewOneWithItsQuery(): void
    {
        $this->useMap(['/demo/editThing.php' => '/demo/edit-thing.php']);

        $response = $this->send('GET', 'https://lab.example/demo/editThing.php?id=MTI%3D&x=1');
        self::assertSame(308, $response->getStatusCode());
        self::assertSame('/demo/edit-thing.php?id=MTI%3D&x=1', $response->getHeaderLine('Location'));

        $response = $this->send('GET', 'https://lab.example//demo//editThing.php');
        self::assertSame(308, $response->getStatusCode(), 'Doubled slashes are folded first');
        self::assertSame('/demo/edit-thing.php', $response->getHeaderLine('Location'));
    }

    public function testAFormPostedToTheOldPathKeepsItsMethod(): void
    {
        $this->useMap(['/demo/saveThingHelper.php' => '/demo/save-thing-helper.php']);

        $response = $this->send('POST', 'https://lab.example/demo/saveThingHelper.php');
        // 301 and 302 let a browser repost as GET, which loses the form
        self::assertSame(308, $response->getStatusCode());
        self::assertSame('/demo/save-thing-helper.php', $response->getHeaderLine('Location'));
    }

    public function testAnyOtherPathGoesOn(): void
    {
        $this->useMap(['/demo/editThing.php' => '/demo/edit-thing.php']);

        foreach (['/demo/edit-thing.php', '/vl/demo/editThing.php', '/demo/editThing.php.bak'] as $path) {
            $response = $this->send('GET', "https://lab.example$path");
            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertSame($path, $response->getHeaderLine('X-Reached'));
        }
    }

    public function testEveryRenamedPageExistsUnderItsNewNameOnly(): void
    {
        $map = RenamedPages::all();
        self::assertNotEmpty($map);
        foreach ($map as $old => $new) {
            if (RenamedPages::currentPath($old) === $new) {
                self::assertFileExists(APPLICATION_PATH . $new, "$old was renamed to $new");
            }
            self::assertFileDoesNotExist(
                APPLICATION_PATH . $old,
                "$old was renamed; a file there would never be reached"
            );
        }
    }

    /**
     * Migrations, translations and test fixtures record what was, so they keep
     * the old names. sql/init.sql is a fresh install: it must not.
     */
    public function testNothingNamesARenamedPageByItsOldPath(): void
    {
        $root = dirname(APPLICATION_PATH);
        $olds = array_map(static fn(string $old): string => ltrim($old, '/'), array_keys(RenamedPages::all()));
        // Written plainly or as a regular expression: demo/editThing\.php
        $names = implode('|', array_map(static fn($o) => preg_quote(substr($o, 0, -4), '#') . '\\\\?\\.php', $olds));
        // Not the end of a longer path: setup/x.php is not /system-admin/setup/x.php
        $pattern = "#(^|[^A-Za-z0-9_./-]|(^|[^A-Za-z0-9_-])/|app/)($names)([^A-Za-z0-9_]|\$)#";
        $excluded = [
            'sys/migrations',
            'app/locales',
            'tests/Fixtures',
            // Replays old migrations on a menu from before them
            'tests/Integration/AdminMenuHubTest.php',
            'tests/Integration/PrivilegePageRepairTest.php',
            'tests/Integration/PrivilegeDataRepairTest.php',
            'vendor',
            'app/system/renamed-pages.php',
            'bin/dev/rename-pages.php',
        ];
        // Two steps, because git grep runs one regular expression with an
        // alternative per renamed page very slowly (89 s for 229 pages). A
        // fixed-string search finds every line naming an old path without its
        // .php, and the full pattern then checks only those lines.
        $candidates = tempnam(sys_get_temp_dir(), 'renamed-pages');
        file_put_contents($candidates, implode("\n", array_map(static fn($o) => substr($o, 0, -4), $olds)) . "\n");
        // --no-color: a color.grep setting would put escape codes inside a match
        $command = 'git -C ' . escapeshellarg($root) . ' grep --no-color -nIF -f ' . escapeshellarg($candidates)
            . ' -- . '
            . implode(' ', array_map(static fn($p) => escapeshellarg(":!$p"), $excluded)) . ' 2>&1';
        exec($command, $found, $code);
        unlink($candidates);
        self::assertContains($code, [0, 1], "git grep failed:\n" . implode("\n", $found));

        // Each line is path:line:text, and the pattern reads the text only
        $lines = array_values(array_filter(
            $found,
            static fn(string $line): bool
                => preg_match($pattern, (string) preg_replace('/^[^:]*:\d+:/', '', $line)) === 1
        ));
        self::assertSame([], $lines, "Old paths still named:\n" . implode("\n", $lines));
    }
}
