<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Utilities\Cd4ResultBandUtility as Band;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The CD4 band SQL, run on a real MySQL server.
 *
 * Every case runs the expression on one literal result, so the test needs no
 * table. The edges are the cases that matter: 199/200 and 499/500, plus the
 * "<N" and ">N" forms that are safe to band and the ones that are not.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Cd4ResultBandTest extends TestCase
{
    private static ?mysqli $db = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('INTELIS_TEST_DB_HOST');
        $user = getenv('INTELIS_TEST_DB_USER');
        if ($host === false || $host === '' || $user === false || $user === '') {
            return;
        }
        self::$db = new mysqli(
            $host,
            $user,
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            null,
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
    }

    protected function setUp(): void
    {
        if (!self::$db instanceof mysqli) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
    }

    /** @return array<string, array{0: string|null, 1: string|null}> */
    public static function results(): array
    {
        return [
            'no result' => [null, null],
            'empty' => ['', null],
            'spaces only' => ['   ', null],
            'zero' => ['0', Band::BELOW_200],
            '199' => ['199', Band::BELOW_200],
            '199.9' => ['199.9', Band::BELOW_200],
            '200' => ['200', Band::FROM_200_TO_499],
            '499' => ['499', Band::FROM_200_TO_499],
            '500' => ['500', Band::FROM_500],
            '1200' => ['1200', Band::FROM_500],
            'thousands comma' => ['1,200', Band::FROM_500],
            'padded' => ['  350 ', Band::FROM_200_TO_499],
            'below 50' => ['<50', Band::BELOW_200],
            'below 200 with space' => ['< 200', Band::BELOW_200],
            'below 300 is either band' => ['<300', Band::OTHER],
            'above 499' => ['>499', Band::FROM_500],
            'above 2000' => ['>2000', Band::FROM_500],
            'at least 500' => ['>=500', Band::FROM_500],
            'at least 499 is either band' => ['>=499', Band::OTHER],
            'above 100 is any band' => ['>100', Band::OTHER],
            'word' => ['Invalid', Band::OTHER],
            'unit after a space' => ['436 c/ul', Band::FROM_200_TO_499],
            'unit with micro sign' => ["318c/\u{00b5}L", Band::FROM_200_TO_499],
            'unit with Greek mu' => ["199c/\u{03bc}L", Band::BELOW_200],
            'unit typed as c/ml' => ['501 C/ml', Band::FROM_500],
            'unit spelled out' => ['418C/Microliter', Band::FROM_200_TO_499],
            'unit in words' => ['196 copies per microliter', Band::BELOW_200],
            'cells per mm3' => ['650 cells/mm3', Band::FROM_500],
            'unit then more text' => ['87C/ml CRAG :NEGATIVE', Band::BELOW_200],
            'below 50 with unit' => ['<50 c/ul', Band::BELOW_200],
            'above 499 with unit' => ['>499c/ul', Band::FROM_500],
            'below 300 with unit is either band' => ['<300 c/ul', Band::OTHER],
            'percentage' => ['23%', Band::OTHER],
            'percentage after a space' => ['23 %', Band::OTHER],
            'range' => ['350-400', Band::OTHER],
            'dot only' => ['.', Band::OTHER],
            'dash only' => ['-', Band::OTHER],
            'no sample' => ['NO SAMPLE', Band::OTHER],
            'negative' => ['-5', Band::OTHER],
        ];
    }

    #[DataProvider('results')]
    public function testEachResultFallsInItsBand(?string $result, ?string $expected): void
    {
        $sql = 'SELECT ' . Band::sqlBand('sample') . ' AS band FROM (SELECT ? AS cd4_result) AS sample';
        $stmt = self::$db->prepare($sql);
        $stmt->bind_param('s', $result);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();

        $this->assertSame($expected, $row['band']);
    }

    public function testAnUnsafeAliasIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Band::sqlBand('sample; DROP TABLE x');
    }
}
