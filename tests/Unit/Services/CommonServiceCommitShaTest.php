<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Utilities\CommitShaUtility;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The footer and the status sent to STS show getCommitSha(). After a git pull or a
 * branch switch they must show the new commit, not one remembered from before.
 */
final class CommonServiceCommitShaTest extends TestCase
{
    private const string OLD_SHA = '0123456789abcdef0123456789abcdef01234567';
    private const string NEW_SHA = 'fedcba9876543210fedcba9876543210fedcba98';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/commonservice-sha-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/.git', 0777, true);
        CommitShaUtility::useRoot($this->root);
    }

    protected function tearDown(): void
    {
        CommitShaUtility::useRoot(null);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** A cache that keeps every value it is given, as the file cache does for an hour. */
    private function service(): CommonService
    {
        $cache = new class extends FileCacheUtility {
            private array $kept = [];

            public function __construct()
            {
                // Skips parent::__construct(): no filesystem adapters needed.
            }

            public function get(
                string $key,
                callable $computeValueCallback,
                ?array $tags = [],
                int $expiration = 3600
            ): mixed {
                if (!array_key_exists($key, $this->kept)) {
                    $this->kept[$key] = $computeValueCallback();
                }
                return $this->kept[$key];
            }
        };

        return new CommonService(
            (new ReflectionClass(DatabaseService::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(FacilitiesService::class))->newInstanceWithoutConstructor(),
            $cache
        );
    }

    public function testTheCommitAfterAPullIsTheNewOne(): void
    {
        $general = $this->service();

        file_put_contents($this->root . '/.git/HEAD', self::OLD_SHA . "\n");
        $this->assertSame(self::OLD_SHA, $general->getCommitSha());

        // The next request, after a git pull moved HEAD.
        file_put_contents($this->root . '/.git/HEAD', self::NEW_SHA . "\n");
        CommitShaUtility::useRoot($this->root);

        $this->assertSame(self::NEW_SHA, $general->getCommitSha());
        $this->assertSame('fedcba9', $general->getCommitShaShort());
    }
}
