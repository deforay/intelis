<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\PageCallerScanner;
use PHPUnit\Framework\TestCase;

/**
 * The scanner links each page to the files that name it, resolving names the
 * way the browser and PHP do.
 */
final class PageCallerScannerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/page-callers-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $files = [
            'app/vl/results/vl-results.php' => '<script>$.post("get-results.php", {id: 1});</script>'
                . '<a href="/eid/results/eid-results.php?t=1">EID</a><?php include "_modal.php"; ?>',
            'app/vl/results/get-results.php' => '<?php echo "ok";',
            'app/vl/results/_modal.php' => '<form action="../requests/save-request.php"></form>',
            'app/vl/requests/save-request.php' => '<?php $x = "save-request.php";',
            'app/eid/results/eid-results.php' => '<script src="/assets/js/eid.js"></script>',
            'app/classes/Ignored.php' => '<?php "/vl/results/get-results.php";',
            'app/footer.php' => '<?php require "/assets/js/main.js.php"; echo "missing.php";',
            'js/eid.js' => '$.post("/eid/results/get-eid.php");',
            'js/main.js.php' => '$.post("/includes/heartbeat.php");',
            'app/eid/results/get-eid.php' => '<?php',
            'app/includes/heartbeat.php' => '<?php',
        ];
        foreach ($files as $name => $content) {
            $path = $this->root . '/' . $name;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $content);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return array<string, list<string>> */
    private function scan(): array
    {
        return (new PageCallerScanner($this->root . '/app', $this->root . '/js'))->scan();
    }

    public function testARelativeAjaxUrlResolvesInThePagesFolder(): void
    {
        self::assertSame(['/vl/results/vl-results.php'], $this->scan()['/vl/results/get-results.php']);
    }

    public function testAnIncludedPartialHasThePageAsCaller(): void
    {
        self::assertSame(['/vl/results/vl-results.php'], $this->scan()['/vl/results/_modal.php']);
    }

    public function testADotDotNameResolvesToTheParentFolder(): void
    {
        self::assertSame(['/vl/results/_modal.php'], $this->scan()['/vl/requests/save-request.php']);
    }

    public function testAnAbsoluteLinkWithAQueryStringCounts(): void
    {
        self::assertSame(['/vl/results/vl-results.php'], $this->scan()['/eid/results/eid-results.php']);
    }

    public function testAScriptIsACallerNamedByThePageThatLoadsIt(): void
    {
        $map = $this->scan();

        self::assertSame(['/eid/results/eid-results.php'], $map['/assets/js/eid.js']);
        self::assertSame(['/assets/js/eid.js'], $map['/eid/results/get-eid.php']);
        self::assertSame(['/footer.php'], $map['/assets/js/main.js.php']);
        self::assertSame(['/assets/js/main.js.php'], $map['/includes/heartbeat.php']);
    }

    public function testAFileNamingItselfAndNamesOfMissingFilesAreIgnored(): void
    {
        $map = $this->scan();

        self::assertArrayNotHasKey('/missing.php', $map);
        self::assertSame(['/vl/results/_modal.php'], $map['/vl/requests/save-request.php']);
    }

    public function testFilesUnderClassesAreNotCallers(): void
    {
        self::assertNotContains('/classes/Ignored.php', $this->scan()['/vl/results/get-results.php']);
    }

    public function testResolveRefusesToClimbAboveTheRoot(): void
    {
        self::assertNull(PageCallerScanner::resolve('/vl', '../../etc/passwd.php'));
    }
}
