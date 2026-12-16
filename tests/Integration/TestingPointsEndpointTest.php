<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Http\WebApp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * POST /internal/testing-points fills the testing point drop-down of the
 * request, result and QC pages with the testing points of one testing lab.
 * It replaced /includes/get-lab-testing-points.php and
 * /includes/get-testing-points.php.
 *
 * The facility form saves each lab's testing points as a JSON list of names.
 * An empty answer tells the page to hide the field.
 *
 * The requests go through the same routes and guard public/index.php uses.
 *
 * Every test runs in its own process.
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TestingPointsEndpointTest extends TestCase
{
    private const DATABASE = 'intelis_testing_points_endpoint_test';

    private const CSRF = 'csrf-token-for-tests';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'facility_details',
        ]);
        // Lab 2 comes first, so a read that loses the lab id gets its points.
        self::addLab(2, json_encode(['Other lab point']));
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => 2, 'privileges' => [], 'csrf_token' => self::CSRF,
        ]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function addLab(int $id, ?string $testingPoints): void
    {
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => $id, 'facility_name' => "Lab $id", 'facility_type' => 2,
            'status' => 'active', 'vlsm_instance_id' => 'test', 'testing_points' => $testingPoints,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers replace the same-origin and CSRF headers a page sends
     * @return array{code: int, body: string, type: string}
     */
    private function post(array $body, array $headers = []): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://localhost/internal/testing-points')
            ->withParsedBody($body);
        $headers += [
            'Host' => 'localhost',
            'Origin' => 'http://localhost',
            'X-CSRF-Token' => self::CSRF,
            'X-Requested-With' => 'XMLHttpRequest',
        ];
        foreach ($headers as $name => $value) {
            $request = $value === '' ? $request->withoutHeader($name) : $request->withHeader($name, $value);
        }

        $response = WebApp::create(new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                TestCase::fail('A path under /internal reached the page route.');
            }
        })->handle($request);

        return [
            'code' => $response->getStatusCode(),
            'body' => (string) $response->getBody(),
            'type' => $response->getHeaderLine('Content-Type'),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return list<string> the option texts offered after "-- Select --"
     */
    private function offered(array $body): array
    {
        $result = $this->post($body);
        self::assertSame(200, $result['code'], $result['body']);
        preg_match_all('/<option value="([^"]*)"[^>]*>([^<]*)<\/option>/', $result['body'], $matches);
        self::assertSame('', $matches[1][0] ?? null, 'a "-- Select --" option first');
        return array_slice($matches[2], 1);
    }

    #[RunInSeparateProcess]
    public function testItOffersTheAskedLabsTestingPointsInTheirSavedOrder(): void
    {
        self::addLab(1, json_encode(['Ward B', 'Ward A', 'Clinic']));

        self::assertSame(['Ward B', 'Ward A', 'Clinic'], $this->offered(['labId' => '1']));
    }

    #[RunInSeparateProcess]
    public function testTheAnswerIsHtmlOptions(): void
    {
        self::addLab(1, json_encode(['Ward A']));

        $result = $this->post(['labId' => '1']);

        self::assertSame('text/html; charset=utf-8', $result['type']);
        self::assertSame(
            '<option value="">-- Select --</option><option value="Ward A">Ward A</option>',
            $result['body']
        );
    }

    /** @return array<string, array{?string}> */
    public static function nothingSaved(): array
    {
        return [
            'no testing points' => [null],
            'an empty list' => ['[]'],
            'a list of blanks' => ['["", "  "]'],
            'one JSON text, not a list' => ['"Ward A"'],
            'a list of lists' => ['[["Ward A"]]'],
            'an object' => ['{"description": "Internal note"}'],
            'an object with gaps in its keys' => ['{"0": "Ward A", "2": "Ward B"}'],
            'an object keyed like a list' => ['{"0": "Ward A", "1": "Ward B"}'],
            'a list of objects' => ['[{"name": "Ward A"}]'],
        ];
    }

    /**
     * The page hides the field when the answer is empty, so a lab with no
     * usable testing point gets nothing, not a lone "-- Select --".
     */
    #[DataProvider('nothingSaved')]
    #[RunInSeparateProcess]
    public function testALabWithNoUsableTestingPointGetsAnEmptyAnswer(?string $saved): void
    {
        self::addLab(1, $saved);

        self::assertSame(
            ['code' => 200, 'body' => '', 'type' => 'text/html; charset=utf-8'],
            $this->post(['labId' => '1'])
        );
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function noLab(): array
    {
        return [
            'no labId' => [[]],
            'an empty labId' => [['labId' => '']],
            'a lab that does not exist' => [['labId' => '99']],
            'a labId that is a list' => [['labId' => ['2']]],
            'a labId written as SQL' => [['labId' => "1' OR '1'='1"]],
            'a labId that only starts with a number' => [['labId' => '1abc']],
            'a negative labId' => [['labId' => '-1']],
            'a decimal labId' => [['labId' => '1.0']],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('noLab')]
    #[RunInSeparateProcess]
    public function testNoLabOrAnUnknownLabGetsAnEmptyAnswer(array $body): void
    {
        self::addLab(1, json_encode(['Ward A']));

        self::assertSame('', $this->post($body)['body']);
    }

    #[RunInSeparateProcess]
    public function testALabIdWithSpacesAroundItIsRead(): void
    {
        self::addLab(1, json_encode(['Ward A']));

        self::assertSame(['Ward A'], $this->offered(['labId' => ' 1 ']));
    }

    #[RunInSeparateProcess]
    public function testOnlyNamesAreOfferedAndEachOnce(): void
    {
        self::addLab(1, json_encode([' Ward A ', 'Ward A', '', ['nested'], 7, null, true, 'Ward B']));

        self::assertSame(['Ward A', '7', 'Ward B'], $this->offered(['labId' => '1']));
    }

    #[RunInSeparateProcess]
    public function testTheAskedTestingPointIsSelected(): void
    {
        self::addLab(1, json_encode(['Ward A', 'Ward B']));

        $body = $this->post(['labId' => '1', 'selectedTestingPoint' => 'Ward B'])['body'];

        self::assertSame(1, substr_count($body, 'selected="selected"'));
        self::assertStringContainsString('<option value="Ward B" selected="selected">', $body);
        self::assertStringContainsString('<option value="Ward A">', $body);
    }

    /**
     * The facility form stores "&" as "&amp;". The saved point, sent as plain
     * text, is still the one selected, and is shown once encoded, not as
     * "&amp;amp;".
     */
    #[RunInSeparateProcess]
    public function testASavedPointWithAnAmpersandIsSelectedAndShownOnce(): void
    {
        self::addLab(1, json_encode(['Ward A &amp; B', 'Ward C']));

        $body = $this->post(['labId' => '1', 'selectedTestingPoint' => 'Ward A & B'])['body'];

        // The saved point itself, not a second copy kept for it
        $option = '<option value="Ward A &amp; B" selected="selected">Ward A &amp; B</option>';
        self::assertSame(
            '<option value="">-- Select --</option>' . $option . '<option value="Ward C">Ward C</option>',
            $body
        );
    }

    /**
     * A point typed as "Ward &lt;" is stored as "Ward &amp;lt;". The page sends
     * it as typed, which is selected, not read as "Ward <".
     */
    #[RunInSeparateProcess]
    public function testAPointTypedWithEntityTextIsSelected(): void
    {
        self::addLab(1, json_encode(['Ward &amp;lt;', 'Ward &lt;']));

        $body = $this->post(['labId' => '1', 'selectedTestingPoint' => 'Ward &lt;'])['body'];

        self::assertStringContainsString('<option value="Ward &amp;lt;" selected="selected">', $body);
        self::assertSame(1, substr_count($body, 'selected="selected"'));
    }

    /**
     * Sent "A &amp; B" is the plain text of the point typed as "A &amp; B", and
     * also the stored form of the point typed as "A & B". Only plain text is
     * matched, so only the first is selected.
     */
    #[RunInSeparateProcess]
    public function testThePlainTextMatchIsChosenOverTheStoredForm(): void
    {
        self::addLab(1, json_encode(['A &amp; B', 'A &amp;amp; B']));

        $body = $this->post(['labId' => '1', 'selectedTestingPoint' => 'A &amp; B'])['body'];

        self::assertSame(
            '<option value="">-- Select --</option><option value="A &amp; B">A &amp; B</option>'
                . '<option value="A &amp;amp; B" selected="selected">A &amp;amp; B</option>',
            $body
        );
    }

    /**
     * The facility form keeps "&#65;" as typed. The option posts it back as
     * typed, not as "A", which the browser would make of it unescaped.
     */
    #[RunInSeparateProcess]
    public function testANumericEntityInANameIsPostedBackAsTyped(): void
    {
        self::addLab(1, json_encode(['Ward &#65;', 'Ward A']));

        $body = $this->post(['labId' => '1', 'selectedTestingPoint' => 'Ward &#65;'])['body'];

        self::assertSame(
            '<option value="">-- Select --</option>'
                . '<option value="Ward &amp;#65;" selected="selected">Ward &amp;#65;</option>'
                . '<option value="Ward A">Ward A</option>',
            $body
        );
    }

    /** "A & B" and "A &amp; B" read the same, so they are one option */
    #[RunInSeparateProcess]
    public function testANameStoredInTwoFormsIsOfferedOnce(): void
    {
        self::addLab(1, json_encode(['A & B', 'A &amp; B', 'C']));

        $body = $this->post(['labId' => '1', 'selectedTestingPoint' => 'A & B'])['body'];

        self::assertSame(
            '<option value="">-- Select --</option>'
                . '<option value="A &amp; B" selected="selected">A &amp; B</option>'
                . '<option value="C">C</option>',
            $body
        );
    }

    /** @return array<string, array{string, ?string}> asked, the one selected */
    public static function numberLikeNames(): array
    {
        return [
            'one' => ['1', '1'],
            'one with a zero before it' => ['01', '01'],
            'one with a decimal, kept as its own option' => ['1.0', '1.0'],
            'zero, which PHP calls empty' => ['0', '0'],
        ];
    }

    /** Names are matched exactly: "1" is not "01" */
    #[DataProvider('numberLikeNames')]
    #[RunInSeparateProcess]
    public function testNumberLikeNamesAreMatchedExactly(string $asked, ?string $selected): void
    {
        self::addLab(1, json_encode(['01', '1', '0']));

        $body = $this->post(['labId' => '1', 'selectedTestingPoint' => $asked])['body'];
        // Each listed name is offered, once, whatever is asked
        foreach (['01', '1', '0'] as $listed) {
            self::assertSame(1, substr_count($body, "<option value=\"$listed\""), $body);
        }

        self::assertSame($selected === null ? 0 : 1, substr_count($body, 'selected="selected"'), $body);
        if ($selected !== null) {
            self::assertStringContainsString("<option value=\"$selected\" selected=\"selected\">", $body);
        }
    }

    /** A change on the facility page shows on the next request, not 20 seconds later. */
    #[RunInSeparateProcess]
    public function testAnEditedListShowsOnTheNextRequest(): void
    {
        self::addLab(1, json_encode(['Ward A']));
        self::assertSame(['Ward A'], $this->offered(['labId' => '1']));

        LegacyAppHarness::db()->rawQuery(
            "UPDATE facility_details SET testing_points = ? WHERE facility_id = 1",
            [json_encode(['Ward B'])]
        );

        self::assertSame(['Ward B'], $this->offered(['labId' => '1']));
    }

    #[RunInSeparateProcess]
    public function testNoOptionIsSelectedWhenNoneIsAsked(): void
    {
        self::addLab(1, json_encode(['Ward A', 'Ward B']));

        self::assertStringNotContainsString(
            'selected',
            $this->post(['labId' => '1', 'selectedTestingPoint' => ''])['body']
        );
    }

    /**
     * @return array<string, array{?string, string, list<string>}> the lab's saved
     * list, the point asked, the lab's points the answer still lists
     */
    public static function pointsTheLabNoLongerLists(): array
    {
        return [
            'one the list does not have' => ['["Ward A", "Ward B"]', 'Ward C', ['Ward A', 'Ward B']],
            'one in another case' => ['["Ward A", "Ward B"]', 'ward a', ['Ward A', 'Ward B']],
            'a lab with no list' => [null, 'Ward C', []],
            'a list that is not a list' => ['{"0": "Ward C", "2": "Ward D"}', 'Ward C', []],
        ];
    }

    /**
     * A record's saved point the lab no longer lists is kept, last and
     * selected. Without it the page empties the field, and a save erases it.
     */
    #[DataProvider('pointsTheLabNoLongerLists')]
    #[RunInSeparateProcess]
    public function testASavedPointTheLabNoLongerListsIsKept(?string $saved, string $asked, array $listed): void
    {
        self::addLab(1, $saved);

        $body = $this->post(['labId' => '1', 'selectedTestingPoint' => $asked])['body'];

        $expected = '<option value="">-- Select --</option>';
        foreach ($listed as $point) {
            $expected .= '<option value="' . $point . '">' . $point . '</option>';
        }
        $expected .= '<option value="' . $asked . '" selected="selected">' . $asked . '</option>';
        self::assertSame($expected, $body);
    }

    /** A kept point is plain text, so entity text in it is shown as typed */
    #[RunInSeparateProcess]
    public function testAKeptPointWithEntityTextIsShownAsTyped(): void
    {
        self::addLab(1, json_encode(['Ward A']));

        $body = $this->post(['labId' => '1', 'selectedTestingPoint' => 'Ward &lt;'])['body'];

        self::assertSame(
            '<option value="">-- Select --</option><option value="Ward A">Ward A</option>'
                . '<option value="Ward &amp;lt;" selected="selected">Ward &amp;lt;</option>',
            $body
        );
    }

    /**
     * A QC record saved through the old script holds "A &amp; B", the name as
     * the facility form stored it. It is the lab's "A & B", not a second
     * option.
     */
    #[RunInSeparateProcess]
    public function testAnOldQcRecordsStoredNameIsTheLabsPoint(): void
    {
        self::addLab(1, json_encode(['A &amp; B', 'C']));

        $body = $this->post(['labId' => '1', 'selectedTestingPoint' => 'A &amp; B'])['body'];

        self::assertSame(
            '<option value="">-- Select --</option>'
                . '<option value="A &amp; B" selected="selected">A &amp; B</option>'
                . '<option value="C">C</option>',
            $body
        );
    }

    /** A point kept is escaped like any other */
    #[RunInSeparateProcess]
    public function testAKeptPointIsEscaped(): void
    {
        self::addLab(1, null);

        $body = $this->post(['labId' => '1', 'selectedTestingPoint' => '<b>"A"</b>'])['body'];

        $text = '&lt;b&gt;&quot;A&quot;&lt;/b&gt;';
        $kept = '<option value="' . $text . '" selected="selected">' . $text . '</option>';
        self::assertStringEndsWith($kept, $body);
    }

    /** No point is kept for a lab id that is not a whole number */
    #[RunInSeparateProcess]
    public function testNoPointIsKeptForALabIdThatIsNotANumber(): void
    {
        self::addLab(1, null);

        self::assertSame('', $this->post(['labId' => '1abc', 'selectedTestingPoint' => 'Ward C'])['body']);
    }

    #[RunInSeparateProcess]
    public function testATestingPointNameIsEscaped(): void
    {
        self::addLab(1, json_encode(['<b>Ward</b> & "A"']));

        $body = $this->post(['labId' => '1'])['body'];

        self::assertStringContainsString('&lt;b&gt;Ward&lt;/b&gt; &amp; &quot;A&quot;', $body);
        self::assertStringNotContainsString('<b>', $body);
    }

    /** A quote is escaped in the value as well as in the text. */
    #[RunInSeparateProcess]
    public function testAQuoteIsEscapedInTheValueAndTheText(): void
    {
        self::addLab(1, json_encode(['Ward "A"']));

        $body = $this->post(['labId' => '1', 'selectedTestingPoint' => 'Ward "A"'])['body'];

        $option = '<option value="Ward &quot;A&quot;" selected="selected">Ward &quot;A&quot;</option>';
        self::assertSame('<option value="">-- Select --</option>' . $option, $body);
    }

    #[RunInSeparateProcess]
    public function testAUserWhoMustChangeTheirPasswordIsRefused(): void
    {
        self::addLab(1, json_encode(['Ward A']));
        $_SESSION['forcePasswordReset'] = 1;

        $result = $this->post(['labId' => '1']);

        self::assertSame(403, $result['code']);
        self::assertStringNotContainsString('Ward A', $result['body']);
    }

    #[RunInSeparateProcess]
    public function testARequestWithoutTheTokenOrFromAnotherSiteIsRefused(): void
    {
        self::addLab(1, json_encode(['Ward A']));

        $noToken = $this->post(['labId' => '1'], ['X-CSRF-Token' => '']);
        $otherSite = $this->post(['labId' => '1'], ['Origin' => 'http://evil.test']);

        self::assertSame(403, $noToken['code']);
        self::assertSame(403, $otherSite['code']);
        self::assertStringNotContainsString('Ward A', $noToken['body'] . $otherSite['body']);
    }

    #[RunInSeparateProcess]
    public function testARequestWithNoSessionIsRefused(): void
    {
        self::addLab(1, json_encode(['Ward A']));
        $_SESSION = [];

        $result = $this->post(['labId' => '1']);

        self::assertSame(401, $result['code']);
        self::assertStringNotContainsString('Ward A', $result['body']);
    }
}
