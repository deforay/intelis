<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Utilities\MiscUtility;

/** Users with signatures of their own, and the approved stamp, for a PdfOutputTestCase. */
trait PrintsSigners
{
    /** @var list<string> the files the test made */
    private array $files = [];

    /** @return list<string> the pixel hash of each image on the page, in order */
    protected function imageHashes(string $pdf, int $page): array
    {
        $images = array_filter(
            PdfFingerprint::of($pdf)['images'],
            static fn(string $image): bool => (int) $image === $page
        );
        return array_map(static fn(string $image): string => explode(' ', $image)[5], array_values($images));
    }

    /** The test web folder starts without the application's images. */
    protected function approvedStampReady(): void
    {
        $file = WEB_ROOT . '/assets/img/approved.png';
        MiscUtility::makeDirectory(dirname($file), 0777);
        copy(ROOT_PATH . '/public/assets/img/approved.png', $file);
        $this->files[] = $file;
    }

    /** Adds a user with a signature of their own, and returns its pixel hash. */
    protected function addSigner(string $id, string $name): string
    {
        $file = UPLOAD_PATH . "/users-signature/signer-$id-" . getmypid() . '.png';
        MiscUtility::makeDirectory(dirname($file), 0777, true);
        $picture = imagecreatetruecolor(40, 40);
        for ($i = 0; $i < 1600; $i++) {
            $colour = (int) imagecolorallocate($picture, ($i * 3) % 256, intdiv($i, 7), (int) $id * 25);
            imagesetpixel($picture, $i % 40, intdiv($i, 40), $colour);
        }
        imagepng($picture, $file);
        $this->files[] = $file;
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => $id, 'user_name' => $name, 'login_id' => "signer$id", 'status' => 'active',
            'role_id' => 1, 'user_signature' => basename($file),
        ]);
        return PdfFingerprint::pixelHash($file);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
        parent::tearDown();
    }
}
