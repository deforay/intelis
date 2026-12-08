<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\CommitShaUtility;
use PHPUnit\Framework\TestCase;

final class CommitShaUtilityTest extends TestCase
{
    private const string SHA = '0123456789abcdef0123456789abcdef01234567';
    private const string OTHER_SHA = 'fedcba9876543210fedcba9876543210fedcba98';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/commit-sha-test-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/.git/refs/heads', 0777, true);
        CommitShaUtility::useRoot($this->root);
    }

    protected function tearDown(): void
    {
        CommitShaUtility::useRoot(null);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function write(string $path, string $contents): void
    {
        file_put_contents($this->root . '/' . $path, $contents);
    }

    public function testADetachedHeadIsTheCommit(): void
    {
        $this->write('.git/HEAD', self::SHA . "\n");

        $this->assertSame(self::SHA, CommitShaUtility::current());
        $this->assertSame('0123456', CommitShaUtility::short());
    }

    public function testABranchHeadIsReadFromItsRef(): void
    {
        $this->write('.git/HEAD', "ref: refs/heads/stable\n");
        $this->write('.git/refs/heads/stable', self::SHA . "\n");

        $this->assertSame(self::SHA, CommitShaUtility::current());
    }

    public function testABranchHeadIsReadFromPackedRefs(): void
    {
        $this->write('.git/HEAD', "ref: refs/heads/stable\n");
        $this->write('.git/packed-refs', "# pack-refs with: peeled fully-peeled sorted\n"
            . self::OTHER_SHA . " refs/heads/master\n"
            . self::SHA . " refs/heads/stable\n");

        $this->assertSame(self::SHA, CommitShaUtility::current());
    }

    public function testATarballInstallReadsVersionTxt(): void
    {
        rmdir($this->root . '/.git/refs/heads');
        rmdir($this->root . '/.git/refs');
        rmdir($this->root . '/.git');
        $this->write('VERSION.txt', self::SHA . "\n");

        $this->assertSame(self::SHA, CommitShaUtility::current());
    }

    public function testAnUnreadableHeadFallsBackToVersionTxt(): void
    {
        $this->write('.git/HEAD', "ref: refs/heads/missing\n");
        $this->write('VERSION.txt', self::OTHER_SHA);

        $this->assertSame(self::OTHER_SHA, CommitShaUtility::current());
    }

    public function testNoCommitAnywhereIsNull(): void
    {
        $this->write('VERSION.txt', "5.9.7\n");

        $this->assertNull(CommitShaUtility::current());
        $this->assertNull(CommitShaUtility::short());
    }
}
