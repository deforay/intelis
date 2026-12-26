<?php

declare(strict_types=1);

namespace App\Services;

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use Psr\Http\Message\ServerRequestInterface;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

/**
 * What someone who scans the QR code of a printed report may see.
 *
 * The code opens the STS's own copy of the report, so the reader can check that
 * the paper was not altered. It needs no sign-in: whoever holds the paper has
 * the report already. The copy hides most of the patient's name and contact
 * details. See app/includes/_view-result-by-qr.php.
 */
final readonly class ResultQrCodeService
{
    /** The pages the printed codes point to. Custom Tests and TB reports have no such code. */
    private const array PAGES = [
        '/vl/results/view.php',
        '/eid/results/view.php',
        '/cd4/results/view.php',
        '/covid-19/results/view.php',
        '/hepatitis/results/view.php',
    ];

    /**
     * A unique ID made by MiscUtility::generateULID() or generateUUID(), which nobody
     * can guess. An old upgrade made others from the sample code (sys/migrations/4.4.3.sql).
     * Anyone who knows the sample code can work those out, so they need a sign-in.
     */
    private const string RANDOM_ID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}(-[0-9a-z]{6})?$/Di';

    private const string VIEW = 'resultQrView';
    private const string MASKED = 'masked';
    private const string FULL = 'full';

    private const array NAMES = [
        'patient_first_name', 'patient_middle_name', 'patient_last_name', 'patient_name', 'patient_surname',
        'patient_responsible_person', 'child_name', 'child_surname', 'mother_name', 'mother_surname',
    ];
    private const array PHONES = [
        'patient_mobile_number', 'patient_phone_number', 'caretaker_phone_number', 'infant_phone',
    ];
    private const array HIDDEN = [
        'patient_address', 'patient_location', 'patient_province', 'patient_district', 'patient_zone', 'patient_city',
        'patient_email', 'patient_passport_number', 'caretaker_address', 'infant_email',
    ];

    public function __construct(private CommonService $general)
    {
    }

    /** Whether the request opens a report by its code, and needs no sign-in. */
    public static function opens(ServerRequestInterface $request): bool
    {
        // Every request asks this, so the service is made only for these pages.
        return in_array($request->getUri()->getPath(), self::PAGES, true)
            && ContainerRegistry::get(self::class)->isOpenCode($request->getQueryParams()['q'] ?? null);
    }

    private function isOpenCode(mixed $code): bool
    {
        if (!$this->general->isSTSInstance()) {
            return false;
        }
        $uniqueId = is_string($code)
            ? CommonService::uniqueIdFromViewQRCode($code, $this->general->getGlobalConfig('key'))
            : null;

        return $uniqueId !== null && preg_match(self::RANDOM_ID, $uniqueId) === 1;
    }

    /**
     * The request for the PDF page, marked as made for someone who reads the report and
     * does not print it. $masked: as for someone who scanned a code, and not for a user
     * of the app, who has signed in and sees these details in the sample itself.
     */
    public static function asView(ServerRequestInterface $request, bool $masked = true): ServerRequestInterface
    {
        return $request->withAttribute(self::VIEW, $masked ? self::MASKED : self::FULL);
    }

    /**
     * Whether the PDF being made is to be read and not printed. Nothing the browser
     * sends can set this, so a print cannot pass as a view and stay out of the print history.
     */
    public static function isView(): bool
    {
        return self::viewed() !== null;
    }

    private static function viewed(): ?string
    {
        $request = AppRegistry::get('request');

        return $request instanceof ServerRequestInterface ? $request->getAttribute(self::VIEW) : null;
    }

    /**
     * The samples as the report prints them: as they are for a print. A reader gets
     * only approved and rejected results, and someone who scanned a code gets the
     * patient's details masked. A result can change after its report was printed, and whoever
     * holds the old paper may not see the new one before it is approved.
     *
     * @param list<array<string, mixed>> $samples
     * @return list<array<string, mixed>>
     */
    public function forReader(array $samples): array
    {
        if (!self::isView()) {
            return $samples;
        }
        $released = array_map(
            // A report prints the first print date as its release date, and the time now when
            // there is none. A reader does not release a result, so they get the approval date.
            static fn(array $sample): array => ['result_printed_datetime' => $sample['result_printed_datetime']
                ?? $sample['result_approved_datetime'] ?? $sample['last_modified_datetime'] ?? null] + $sample,
            array_values(array_filter($samples, self::isReleased(...)))
        );
        if (self::viewed() === self::FULL) {
            return $released;
        }
        $key = PatientKeyService::bytes($this->general->getGlobalConfig('key')) ?? '';

        return array_map(static fn(array $sample): array => self::masked($sample, $key), $released);
    }

    /** @param array<string, mixed> $sample a row with its result_status */
    public static function isReleased(array $sample): bool
    {
        return in_array((int) ($sample['result_status'] ?? 0), [ACCEPTED, REJECTED], true);
    }

    /**
     * @param array<string, mixed> $sample
     * @return array<string, mixed>
     */
    private static function masked(array $sample, string $key): array
    {
        $encrypted = ($sample['is_encrypted'] ?? '') === 'yes';
        foreach (self::NAMES as $column) {
            $value = trim((string) ($sample[$column] ?? ''));
            if ($value === '') {
                continue;
            }
            // The form decrypts an encrypted name, so the masked one goes back encrypted.
            $sample[$column] = $encrypted
                ? CommonService::crypto('encrypt', self::name(CommonService::decrypt($value, $key)), $key)
                : self::name($value);
        }
        foreach (self::PHONES as $column) {
            if (trim((string) ($sample[$column] ?? '')) !== '') {
                $sample[$column] = self::phone((string) $sample[$column]);
            }
        }
        foreach (self::HIDDEN as $column) {
            if (trim((string) ($sample[$column] ?? '')) !== '') {
                $sample[$column] = '*****';
            }
        }

        return $sample;
    }

    /** "Ada Lovelace" is "A***** L*****": enough to compare with the paper, too little to learn it. */
    private static function name(string $name): string
    {
        $words = preg_split('/\s+/u', html_entity_decode($name, ENT_QUOTES), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_map(static fn(string $word): string => mb_substr($word, 0, 1) . '*****', $words));
    }

    /** The last three digits, of a number long enough to hide the rest. */
    private static function phone(string $phone): string
    {
        $digits = (string) preg_replace('/\D/', '', $phone);

        return '******' . (strlen($digits) > 6 ? substr($digits, -3) : '');
    }
}
