<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use DI\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * "Encrypt PII": a row is marked encrypted only when its patient columns really are.
 */
final class EncryptPatientDetailsTest extends TestCase
{
    private const array PATIENT = [
        'sample_code' => 'TB-1', 'is_encrypted' => 'no',
        'patient_id' => 'P-7', 'patient_name' => 'Example Name', 'patient_surname' => '',
    ];

    public function testAValidKeyEncryptsTheFilledColumnsAndMarksTheRow(): void
    {
        $key = str_repeat('k', 32);
        $row = CommonService::encryptPatientDetails(self::PATIENT, 'form_tb', $key);
        $part = CommonService::encryptPatientDetails(['patient_id' => 'P-7'], 'form_tb', $key);

        self::assertSame('yes', $row['is_encrypted']);
        self::assertSame('TB-1', $row['sample_code']);
        self::assertSame('', $row['patient_surname']);
        self::assertArrayNotHasKey('patient_name', $part, 'a column the page did not send stays out');
        self::assertNotSame('P-7', $row['patient_id']);
        self::assertSame('P-7', CommonService::crypto('decrypt', $row['patient_id'], $key));
        self::assertSame('Example Name', CommonService::crypto('decrypt', $row['patient_name'], $key));
        self::assertSame('', CommonService::crypto('decrypt', $row['patient_name'], str_repeat('x', 32)));
    }

    public function testARowWithNoPatientIsNotMarked(): void
    {
        $row = ['is_encrypted' => null, 'patient_id' => '', 'patient_name' => null];

        self::assertEquals(
            ['is_encrypted' => 'no'] + $row,
            CommonService::encryptPatientDetails($row, 'form_tb', str_repeat('k', 32))
        );
    }

    /** @return iterable<string, array{string}> */
    public static function invalidKeys(): iterable
    {
        yield 'no key' => [''];
        yield 'too short' => ['short'];
        yield 'base64 of 31 bytes' => [base64_encode(str_repeat('k', 31))];
    }

    #[DataProvider('invalidKeys')]
    #[RunInSeparateProcess]
    public function testARowIsNotMarkedEncryptedWithoutAValidKey(string $key): void
    {
        foreach (['1' => 'no', '4' => 'yes'] as $form => $mark) {
            $general = new class ((string) $form) {
                public function __construct(private readonly string $form)
                {
                }

                public function getGlobalConfig(string $name): ?string
                {
                    return $name === 'vl_form' ? $this->form : null;
                }
            };
            ContainerRegistry::setContainer(new Container([CommonService::class => $general]));

            $row = CommonService::encryptPatientDetails(['is_encrypted' => null] + self::PATIENT, 'form_tb', $key);

            self::assertEquals(['is_encrypted' => $mark] + self::PATIENT, $row, "form $form");
        }
    }

    /** The script saves the key as base64. A key set by hand can be the 32 characters. */
    public function testAKeyOpensTheTextInBothForms(): void
    {
        $key = random_bytes(32);
        $row = CommonService::encryptPatientDetails(self::PATIENT, 'form_tb', base64_encode($key));

        self::assertSame('yes', $row['is_encrypted']);
        foreach ([$key, base64_encode($key)] as $form) {
            self::assertSame('P-7', CommonService::crypto('decrypt', $row['patient_id'], $form));
        }
    }

    /** Migration 5.9.37 tells an encrypted text by its length: the shortest has 56 characters. */
    public function testAnEncryptedTextNeverShowsAsItIs(): void
    {
        $shortest = CommonService::encrypt('a', str_repeat('k', 32));

        self::assertSame(56, strlen($shortest));
        self::assertSame('', CommonService::crypto('decrypt', $shortest, ''));
        $cut = substr(CommonService::encrypt('A long example name', str_repeat('k', 32)), 0, 64);
        self::assertSame('', CommonService::crypto('decrypt', $cut, str_repeat('k', 32)));
    }

    /** With no key a marked row holds plain text. A list that then skips crypto() shows it on the STS. */
    public function testNoPageShowsAMarkedRowAsStoredWhenThereIsNoKey(): void
    {
        $files = new \RegexIterator(
            new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(ROOT_PATH . '/app')),
            '/\.php$/'
        );
        $found = [];
        foreach ($files as $file) {
            if (preg_match('/is_encrypted[^\n]*!empty\(\$key\)/', (string) file_get_contents((string) $file)) === 1) {
                $found[] = (string) $file;
            }
        }

        self::assertSame([], $found);
    }

    /** A form that forgets the saved choice takes the encryption off on the next save. */
    public function testEveryEditFormKeepsAnEncryptedPatientEncrypted(): void
    {
        $tests = '/app/{vl,cd4,eid,hepatitis,tb,covid-19}/requests/forms/edit-*.php';
        $forms = [
            ...(glob(ROOT_PATH . $tests, GLOB_BRACE) ?: []),
            ROOT_PATH . '/app/patients/edit-patient.php',
        ];
        self::assertGreaterThan(25, count($forms));
        foreach ($forms as $form) {
            // The first form of the page is the one it saves. A pop-up can hold another.
            $code = explode('</form>', (string) file_get_contents($form))[0];
            self::assertMatchesRegularExpression(
                '/<select name="encryptPII"(?:(?!<\/select>).)*value="yes"[^\n]*is_encrypted[^\n]*===? ?'
                    . '["\']yes["\']\)? \? ["\']selected'
                    . '|<input type="hidden" name="encryptPII"(?: id="encryptPII")? value="[^\n]*is_encrypted[^\n]*'
                    . '=== \'yes\' \? \'yes\' : \'no\'/s',
                $code,
                basename(dirname($form, 3)) . '/' . basename($form)
            );
        }
    }

    /** Every page saves through encryptPatientDetails(), so none can mark a plain row. */
    public function testNoPageMarksARowEncryptedByItself(): void
    {
        $files = new \RegexIterator(
            new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(ROOT_PATH . '/app')),
            '/\.php$/'
        );
        $found = [];
        $callers = 0;
        foreach ($files as $file) {
            $code = (string) file_get_contents((string) $file);
            $callers += substr_count($code, 'CommonService::encryptPatientDetails(');
            // CommonService sets the mark for the pages.
            if (basename((string) $file) === 'CommonService.php') {
                continue;
            }
            if (preg_match('/\[[\'"]is_encrypted[\'"]\]\s*=\s*[\'"]yes/', $code) === 1) {
                $found[] = (string) $file;
            }
        }

        self::assertSame([], $found);
        self::assertSame(14, $callers);
    }
}
