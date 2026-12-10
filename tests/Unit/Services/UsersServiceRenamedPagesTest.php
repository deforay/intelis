<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Services\UsersService;
use App\Utilities\FileCacheUtility;
use App\Utilities\RenamedPages;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Privileges are read into the session at sign-in. A user signed in before an
 * upgrade renamed a page holds its privilege under the old path; the new path
 * opens for them anyway, and only for the pages they held.
 */
final class UsersServiceRenamedPagesTest extends TestCase
{
    private array $originalSession;
    private string $mapFile;

    protected function setUp(): void
    {
        $this->originalSession = $_SESSION ?? [];
        $this->mapFile = sys_get_temp_dir() . '/renamed-pages-' . getmypid() . '-'
            . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($this->mapFile, '<?php return ' . var_export([
            '/users/editUser.php' => '/users/edit-user.php',
            '/users/addUser.php' => '/users/add-user.php',
            '/roles/old.php' => '/roles/middle.php',
            '/roles/middle.php' => '/roles/new.php',
        ], true) . ';');
        RenamedPages::$file = $this->mapFile;
        RenamedPages::reset();
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->originalSession;
        unlink($this->mapFile);
        RenamedPages::$file = null;
        RenamedPages::reset();
    }

    /** @param array<string, string> $privileges */
    private function service(array $privileges): UsersService
    {
        $_SESSION = [
            'instance' => ['type' => 'vluser'],
            'accessType' => 'testing-lab',
            'roleId' => 2,
            'privileges' => $privileges,
        ];
        $cache = new class extends FileCacheUtility {
            public function __construct()
            {
            }

            public function get(
                string $key,
                callable $computeValueCallback,
                ?array $tags = [],
                int $expiration = 3600
            ): mixed {
                return [];
            }
        };
        $db = (new ReflectionClass(DatabaseService::class))->newInstanceWithoutConstructor();
        $common = new CommonService(
            $db,
            (new ReflectionClass(FacilitiesService::class))->newInstanceWithoutConstructor(),
            $cache
        );
        return new UsersService($db, $common);
    }

    public function testAPrivilegeHeldUnderTheOldPathOpensTheNewOne(): void
    {
        $users = $this->service(['/users/editUser.php' => '/users/editUser.php']);

        self::assertTrue($users->isAllowed('/users/edit-user.php'));
        self::assertTrue($users->isAllowed('/users/edit-user.php?id=MTI='));
        self::assertFalse($users->isAllowed('/users/add-user.php'), 'Not held under either name');
    }

    public function testAPageRenamedTwiceOpensUnderItsFirstName(): void
    {
        self::assertTrue($this->service(['/roles/old.php' => '/roles/old.php'])->isAllowed('/roles/new.php'));
    }

    public function testAQueryInThePrivilegeStillHasToMatch(): void
    {
        $users = $this->service(['/users/editUser.php?mode=x' => '/users/editUser.php?mode=x']);

        self::assertTrue($users->isAllowed('/users/edit-user.php?mode=x'));
        self::assertFalse($users->isAllowed('/users/edit-user.php'));
    }

    public function testThePrivilegeUnderTheNewPathStillWorks(): void
    {
        $users = $this->service(['/users/edit-user.php' => '/users/edit-user.php']);

        self::assertTrue($users->isAllowed('/users/edit-user.php'));
    }
}
