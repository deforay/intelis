<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\MiscUtility;
use PHPUnit\Framework\TestCase;

/**
 * Lab syncs saved the STS's login page as facility logos. The metadata sync now
 * removes a logo that is not an image, and keeps one that is.
 */
final class MiscUtilityDeleteIfNotAnImageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/intelis-logo-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testALoginPageSavedAsALogoIsDeleted(): void
    {
        $path = $this->dir . '/logo-ab.png';
        file_put_contents($path, "<!-- LOGIN PAGE -->\n<!DOCTYPE html><html><body><form></form></body></html>");

        self::assertTrue(MiscUtility::deleteIfNotAnImage($path));
        self::assertFileDoesNotExist($path);
    }

    public function testAnImageIsKept(): void
    {
        $path = $this->dir . '/logo-ab.png';
        imagepng(imagecreatetruecolor(2, 2), $path);

        self::assertFalse(MiscUtility::deleteIfNotAnImage($path));
        self::assertFileExists($path);
    }

    public function testAMissingFileIsLeftAlone(): void
    {
        self::assertFalse(MiscUtility::deleteIfNotAnImage($this->dir . '/none.png'));
    }
}
