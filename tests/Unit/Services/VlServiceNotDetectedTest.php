<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\VlServiceFactory;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\REJECTED;

/**
 * GeneXpert can answer "HIV-1 Not Detected". The form then asks for no number, so that
 * answer is the whole result. The sample stayed at Registered at Testing Lab, and its
 * result had no category.
 */
final class VlServiceNotDetectedTest extends TestCase
{
    /** @return array<string, array{array<string, string>, ?int}> */
    public static function entries(): array
    {
        $post = ['isSampleRejected' => 'no', 'vlResult' => '', 'vlLog' => ''];
        return [
            'not detected' => [['hivDetection' => 'HIV-1 Not Detected'] + $post, PENDING_APPROVAL],
            'detected, with a number' => [
                ['hivDetection' => 'HIV-1 Detected', 'vlResult' => '2500'] + $post, PENDING_APPROVAL,
            ],
            'detected, number still missing' => [['hivDetection' => 'HIV-1 Detected'] + $post, null],
            'nothing entered' => [['hivDetection' => ''] + $post, null],
            'rejected' => [['hivDetection' => 'HIV-1 Not Detected', 'isSampleRejected' => 'yes'] + $post, REJECTED],
        ];
    }

    /** @param array<string, string> $post */
    #[DataProvider('entries')]
    public function testNotDetectedAwaitsApprovalLikeAnyResult(array $post, ?int $expected): void
    {
        $processed = VlServiceFactory::build()->processViralLoadResultFromForm($post);
        self::assertSame($expected, $processed['resultStatus']);
    }

    /** @return array<string, array{string, ?string}> */
    public static function results(): array
    {
        return [
            'as the form writes it' => ['HIV-1 Not Detected', 'suppressed'],
            'another spelling' => ['HIV1 NotDetected', 'suppressed'],
            'detected below the limit' => ['HIV-1 Detected Below Detection Level', 'suppressed'],
            'detected with a high number' => ['HIV-1 Detected 2500', 'not suppressed'],
            'detected, number missing' => ['HIV-1 Detected', null],
            'no result' => ['', null],
        ];
    }

    #[DataProvider('results')]
    public function testNotDetectedCountsAsSuppressed(string $result, ?string $expected): void
    {
        self::assertSame($expected, VlServiceFactory::build()->getVLResultCategory(ACCEPTED, $result));
    }
}
