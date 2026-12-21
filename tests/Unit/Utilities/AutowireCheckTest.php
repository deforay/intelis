<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Services\ManifestMoveService;
use App\Utilities\AutowireCheck;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The DI container compiles every class it registers; one it cannot build broke
 * that compilation in production and took every page down. Such classes are
 * left out of the container.
 */
final class AutowireCheckTest extends TestCase
{
    public function testAValueTheContainerCannotGuessKeepsTheClassOut(): void
    {
        $classes = [
            'a path' => new class ('x') {
                public function __construct(public string $file)
                {
                }
            },
            'a nullable path, no default' => new class (null) {
                public function __construct(public ?string $file)
                {
                }
            },
            'an untyped value' => new class (1) {
                /** @param mixed $value */
                public function __construct(public $value)
                {
                }
            },
            'a list' => new class ([]) {
                public function __construct(public array $items)
                {
                }
            },
        ];
        foreach ($classes as $what => $object) {
            self::assertTrue(AutowireCheck::needsUnguessableArgument(new ReflectionClass($object)), $what);
        }
    }

    public function testClassesItCanBuildAreKept(): void
    {
        $classes = [
            'no constructor' => new class () {
            },
            'a path with a default' => new class () {
                public function __construct(public ?string $file = null)
                {
                }
            },
            'services only' => new ReflectionClass(ManifestMoveService::class),
            'variadic' => new class () {
                public function __construct(string ...$parts)
                {
                }
            },
        ];
        foreach ($classes as $what => $object) {
            $reflection = $object instanceof ReflectionClass ? $object : new ReflectionClass($object);
            self::assertFalse(AutowireCheck::needsUnguessableArgument($reflection), $what);
        }
    }

    public function testEveryClassLeftOutOnPurposeStillNeedsLeavingOut(): void
    {
        // A stale entry would hide the next class that really needs a default.
        foreach (AutowireCheck::LEFT_OUT as $className) {
            self::assertTrue(class_exists($className), $className);
            self::assertTrue(AutowireCheck::needsUnguessableArgument(new ReflectionClass($className)), $className);
        }
    }

    public function testOnlyClassesNotLeftOutOnPurposeAreUnexpected(): void
    {
        self::assertSame(
            ['App\\Services\\SomethingNew'],
            AutowireCheck::unexpected([...AutowireCheck::LEFT_OUT, 'App\\Services\\SomethingNew'])
        );
        self::assertSame([], AutowireCheck::unexpected(AutowireCheck::LEFT_OUT));
    }

    /**
     * Autowiring cannot build an interface, so each one code asks the container
     * for needs a binding. The app's container binds them all; one without a
     * binding is named.
     */
    public function testAnInterfaceWithNoBindingIsNamed(): void
    {
        $bound = new class implements \Psr\Container\ContainerInterface {
            /** @var list<string> */
            public array $ids = [];

            public function get(string $id): mixed
            {
                return null;
            }

            public function has(string $id): bool
            {
                return in_array($id, $this->ids, true);
            }
        };

        $bound->ids = AutowireCheck::BOUND_INTERFACES;
        self::assertSame([], AutowireCheck::unboundInterfaces($bound));

        // Named here, not read from the list: an interface dropped from it fails.
        $needed = [
            \App\Contracts\InterfaceApi\InterfaceInstallationRepositoryInterface::class,
            \App\Helpers\Pdf\PdfJoiner::class,
            \App\Helpers\Pdf\PdfRenderer::class,
        ];
        foreach ($needed as $interface) {
            $bound->ids = array_values(array_diff($needed, [$interface]));
            self::assertSame([$interface], AutowireCheck::unboundInterfaces($bound), "$interface is checked");
        }
    }
}
