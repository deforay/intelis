<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\ApiTrackingStorageUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a tracked API body keeps of its secrets: nothing.
 *
 * The mobile login's body held the password in plain text and its response the
 * user's API token, and both were kept for 30 days under var/track-api.
 */
final class ApiTrackingRedactionTest extends TestCase
{
    private const R = ApiTrackingStorageUtility::REDACTED;

    public function testLoginRequestLosesItsPassword(): void
    {
        $kept = ApiTrackingStorageUtility::redactSecrets(
            '{"userName":"labtech","password":"s3cret","appVersion":"2.1.2"}'
        );

        self::assertSame(
            ['userName' => 'labtech', 'password' => self::R, 'appVersion' => '2.1.2'],
            json_decode($kept, true)
        );
    }

    public function testLoginResponseLosesItsTokensAtAnyDepth(): void
    {
        $kept = ApiTrackingStorageUtility::redactSecrets([
            'status' => 1,
            'data' => [
                'user' => ['user_id' => 'u1', 'api_token' => 'abc'],
                'api_token' => 'abc',
                'new_token' => 'def',
            ],
            'token' => 'ghi',
            'token_updated' => true,
        ]);

        self::assertSame([
            'status' => 1,
            'data' => [
                'user' => ['user_id' => 'u1', 'api_token' => self::R],
                'api_token' => self::R,
                'new_token' => self::R,
            ],
            'token' => self::R,
            'token_updated' => true,
        ], $kept);
    }

    public function testOtherSecretKeysAreCaughtWhateverTheirCase(): void
    {
        $kept = ApiTrackingStorageUtility::redactSecrets(
            ['newPassword' => 'a', 'client_secret' => 'b', 'authToken' => 'c', 'list' => [['Password' => 'd']]]
        );

        self::assertSame(
            [
                'newPassword' => self::R,
                'client_secret' => self::R,
                'authToken' => self::R,
                'list' => [['Password' => self::R]],
            ],
            $kept
        );
    }

    /** The v1.1 profile save sends the lab's API key in its body (save-user-profile.php). */
    public function testApiKeysAndLoginHeadersAreCaught(): void
    {
        $kept = ApiTrackingStorageUtility::redactSecrets(
            '{"x-api-key":"k1","apiKey":"k2","api_key":"k3","Authorization":"Bearer t","backupPassphrase":"p",'
            . '"keyword":"kept","monkey":"kept"}'
        );

        self::assertSame([
            'x-api-key' => self::R, 'apiKey' => self::R, 'api_key' => self::R, 'Authorization' => self::R,
            'backupPassphrase' => self::R, 'keyword' => 'kept', 'monkey' => 'kept',
        ], json_decode($kept, true));
    }

    /** Each body holds one kind of secret only, so none is cleaned because of another. */
    #[DataProvider('accountKeys')]
    public function testAnAccountLosesItsLoginIdAndOldToken(string $key): void
    {
        $rest = ['user_name' => 'Lab Tech', 'token_updated' => true, 'api_token_previous_until' => '2026-01-01'];

        self::assertSame(
            ['data' => [[$key => self::R] + $rest]],
            json_decode(ApiTrackingStorageUtility::redactSecrets(
                (string) json_encode(['data' => [[$key => 'abc'] + $rest]])
            ), true)
        );
        self::assertSame(
            "a=1&$key=%5Bredacted%5D",
            ApiTrackingStorageUtility::redactSecrets("a=1&$key=abc")
        );
        self::assertSame(
            '{"' . $key . '":"[redacted]","ext',
            ApiTrackingStorageUtility::redactSecrets('{"' . $key . '":"abc","ext')
        );
    }

    /** @return iterable<string, array{string}> */
    public static function accountKeys(): iterable
    {
        foreach (['login_id', 'loginId', 'api_token_previous', 'previousStsTokenHash', 'release_token_hash'] as $key) {
            yield $key => [$key];
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function formBodies(): iterable
    {
        yield 'plain' => ['userName=labtech&password=s3cret', 'userName=labtech&password=%5Bredacted%5D'];
        yield 'an API key' => ['x-api-key=k1&a=1', 'x-api-key=%5Bredacted%5D&a=1'];
        yield 'a token' => ['token=abc&other=1', 'token=%5Bredacted%5D&other=1'];
        yield 'a trailing &' => ['userName=a&password=p&', 'userName=a&password=%5Bredacted%5D&'];
        yield 'an empty pair' => ['x=1&&password=p', 'x=1&&password=%5Bredacted%5D'];
        yield 'a flag with no value' => ['debug&password=p', 'debug&password=%5Bredacted%5D'];
        yield 'a space in a key' => ['user name=a&password=p', 'user name=a&password=%5Bredacted%5D'];
        yield 'an encoded key' => ['x%2Dapi%2Dkey=k1', 'x%2Dapi%2Dkey=%5Bredacted%5D'];
        yield 'everything else kept as sent' => [
            'sample.code=VL+1&a=1&a=2&password=p&b[c]=1',
            'sample.code=VL+1&a=1&a=2&password=%5Bredacted%5D&b[c]=1',
        ];
    }

    #[DataProvider('formBodies')]
    public function testAFormEncodedBodyLosesOnlyItsSecrets(string $body, string $kept): void
    {
        self::assertSame($kept, ApiTrackingStorageUtility::redactSecrets($body));
    }

    public function testJsonCutOffInTransitStillLosesItsSecrets(): void
    {
        $kept = ApiTrackingStorageUtility::redactSecrets(
            '{"userName":"labtech","password":"s3\\"cret","api_token":"abc","sample":"VL1","ext'
        );

        self::assertSame(
            '{"userName":"labtech","password":"[redacted]","api_token":"[redacted]","sample":"VL1","ext',
            $kept
        );
    }

    public function testCutOffJsonWithALongValueIsKeptWhole(): void
    {
        $long = str_repeat('x', 100000);
        $body = '{"password":"p","signature":"' . $long . '","pin_count":12345,"secret":98765,"next":"a=b&c=d","ext';

        $kept = ApiTrackingStorageUtility::redactSecrets($body);

        self::assertSame(
            '{"password":"[redacted]","signature":"' . $long . '","pin_count":12345,"secret":"[redacted]",'
                . '"next":"a=b&c=d","ext',
            $kept,
            'the long value, the numbers and the URL-like text are kept, the secrets are not'
        );
    }

    public function testAJsonBodyWithAByteOrderMarkLosesItsSecrets(): void
    {
        $kept = ApiTrackingStorageUtility::redactSecrets("\xEF\xBB\xBF" . '{"userName":"a","password":"x"}');

        self::assertSame(['userName' => 'a', 'password' => self::R], json_decode($kept, true));
    }

    public function testASecretCutOffMidValueIsNotKept(): void
    {
        self::assertSame(
            '{"userName":"a","password":"[redacted]"',
            ApiTrackingStorageUtility::redactSecrets('{"userName":"a","password":"hunt')
        );
    }

    public function testASecretCutOffOnABackslashIsNotKept(): void
    {
        self::assertSame(
            '{"a":1,"password":"[redacted]"',
            ApiTrackingStorageUtility::redactSecrets('{"a":1,"password":"ab\\')
        );
    }

    public function testASecretCutOffOnABackslashAndANewlineIsNotKept(): void
    {
        self::assertSame(
            '{"password":"[redacted]"',
            ApiTrackingStorageUtility::redactSecrets("{\"password\":\"sensitive\\\n")
        );
    }

    public function testARedactedValueEndsAtTheLineBreak(): void
    {
        self::assertSame(
            "password=%5Bredacted%5D\nResult: 1000 copies/mL\nSample VL22",
            ApiTrackingStorageUtility::redactSecrets("password=yes\nResult: 1000 copies/mL\nSample VL22")
        );
    }

    public function testCutOffJsonIsNotReadAsAForm(): void
    {
        // Read as a form, "token=abc..." would lose everything after it.
        $body = '{"url":"http://x/?a=1&token=abc","sample":"VL1","ext';

        self::assertSame($body, ApiTrackingStorageUtility::redactSecrets($body));
    }

    /** @return iterable<string, array{string}> */
    public static function textThatIsNotAForm(): iterable
    {
        yield 'a note' => ["The secret note\nresult=<20 copies\nnext line=ok"];
        yield 'a CSV row' => ["VL1,secret=x\nVL2,<20"];
        yield 'an analyzer segment' => ['MSH|^~\\&|password reset note|NTE|x=1&y=2'];
        yield 'a sentence before an equals sign' => ["Please reset password=yes\nResult: 1000 copies/mL\nSample VL22"];
    }

    #[DataProvider('textThatIsNotAForm')]
    public function testTextThatIsNotAFormIsKeptAsItCame(string $text): void
    {
        self::assertSame($text, ApiTrackingStorageUtility::redactSecrets($text));
    }

    public function testALongFormBodyIsCleanedWhole(): void
    {
        $body = implode('&', array_map(fn($i) => "f$i=v", range(1, 1500))) . '&password=p';

        $kept = ApiTrackingStorageUtility::redactSecrets($body);

        self::assertStringEndsWith('&f1500=v&password=%5Bredacted%5D', $kept);
        self::assertSame(1501, substr_count($kept, '='));
    }

    public function testBodiesWithoutSecretsAreKeptAsTheyCame(): void
    {
        $body = '{"sampleCode":"VL001","result":"<20","tokens":3}';

        self::assertSame($body, ApiTrackingStorageUtility::redactSecrets($body));
        // Text that is neither JSON nor form-encoded holds no key to tell a secret by.
        self::assertSame('not json, password', ApiTrackingStorageUtility::redactSecrets('not json, password'));
        self::assertNull(ApiTrackingStorageUtility::redactSecrets(null));
    }

    public function testAnEmptyPasswordStaysEmpty(): void
    {
        self::assertSame(['password' => ''], ApiTrackingStorageUtility::redactSecrets(['password' => '']));
    }
}
