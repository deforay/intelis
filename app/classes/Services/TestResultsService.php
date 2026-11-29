<?php

namespace App\Services;

use DateTimeImmutable;
use App\Utilities\DateUtility;
use App\Utilities\MemoUtility;
use App\Utilities\MiscUtility;
use App\Utilities\MailAttachmentUtility;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

final class TestResultsService
{
    public function __construct(protected ?DatabaseService $db)
    {
    }
    public function clearPreviousImportsByUser($userId = null, $module = null)
    {
        $userId ??= $_SESSION['userId'] ?? null;
        // Without a user there is no import to clear.
        if ($userId === null || (string) $userId === '') {
            return false;
        }
        $this->db->whereEq('imported_by', (string) $userId);
        if (!empty($module)) {
            $this->db->whereEq('module', (string) $module);
        }
        return $this->db->delete('temp_sample_import');
    }

    public function getMaxIDForHoldingSamples()
    {
        $bquery = "SELECT IFNULL(MAX(import_batch_tracking), 0) + 1 AS maxId FROM `hold_sample_import`";
        $result = $this->db->rawQueryOne($bquery);
        return $result['maxId'];
    }


    // This function removes control characters from the strings in the CSV file.
    // https://en.wikipedia.org/wiki/Control_character#ASCII_control_characters
    // Also checks UTF-8 encoding and converts if needed
    public function removeControlCharsAndEncode($inputString, $encodeToUTF8 = true): string
    {
        return MemoUtility::remember(
            function () use ($inputString, $encodeToUTF8): string|object|int|float|bool|array|null {
                $inputString = preg_replace('/[[:cntrl:]]/', '', (string) $inputString);
                if ($encodeToUTF8 === true && mb_detect_encoding((string) $inputString, 'UTF-8', true) === false) {
                    $inputString = MiscUtility::toUtf8($inputString);
                }
                return $inputString;
            }
        );
    }

    public function abbottDateFormatter($testDate, $testDateFormat, $interpretFormat = true): ?array
    {

        if (empty($testDate) || empty($testDateFormat)) {
            return null;
        }

        $testDateFormat = trim((string) $testDateFormat);

        if ($interpretFormat === true) {
            $find = ['am', 'pm', 'dd', 'mm', 'yyyy', 'yy'];
            $replace = ['', '', 'd', 'm', 'Y', 'y'];
            $testDateFormat = trim(str_ireplace($find, $replace, strtolower($testDateFormat)));
        }

        $testingDateFormat = substr_count((string) $testDate, ':') === 1
            ? "$testDateFormat h:i"
            : "$testDateFormat H:i:s";

        if (stripos((string) $testDate, 'am') !== false || stripos((string) $testDate, 'pm') !== false) {
            $testingDateFormat .= ' A';
        }

        $timestamp = DateTimeImmutable::createFromFormat("!$testingDateFormat", $testDate);
        $testingDate = $timestamp ? $timestamp->format('Y-m-d H:i') : null;

        return [
            'testingDate' => $testingDate,
            'dateFormat' => $testDateFormat,
        ];
    }

    public function resultImportStats($numberOfResults, $importMode, $importedBy): void
    {

        $data = [
            'no_of_results_imported' => $numberOfResults,
            'imported_on' => DateUtility::getCurrentDateTime(),
            'import_mode' => $importMode,
            'imported_by' => $importedBy
        ];

        $this->db->insert('result_import_stats', $data);
    }

    public function updateEmailTestResultsInfo($testType, array $emailInfo): void
    {
        $testName = TestsService::getTestTypes();
        $tableName = $testName[$testType]['tableName'];
        $primaryKey = $testName[$testType]['primaryKey'];
        $ids = self::sampleIds($emailInfo['samples'] ?? null);
        if ($ids === []) {
            return;
        }
        $this->db->whereIn($primaryKey, $ids);
        $result = $this->db->get(
            $tableName,
            null,
            "$primaryKey,result_dispatched_datetime,form_attributes,is_result_mail_sent"
        );
        foreach ($result as $val) {
            $formAttributes = json_decode((string) ($val['form_attributes'] ?? ''), true);
            if (!is_array($formAttributes) || array_is_list($formAttributes)) {
                $formAttributes = [];
            }
            $formAttributes['email_sent_to'] = $emailInfo['to_mail'];

            $data = ['is_result_mail_sent' => 'yes', 'form_attributes' => json_encode($formAttributes)];

            if ($val['result_dispatched_datetime'] == "") {
                $data['result_dispatched_datetime'] = DateUtility::getCurrentDateTime();
            }

            // get() clears the where(), so each update names its own row; without
            // this, one emailed sample marked every sample in the table.
            $this->db->whereEq($primaryKey, (int) $val[$primaryKey]);
            $this->db->update($tableName, $data);
        }
    }

    /**
     * Queue the result email the Email Results page posted, for
     * bin/send-email.php. Queued only with a PDF inside the allowed folders, a
     * recipient, and samples that canEmailResults() allows. The row records
     * who queued it, which the sender requires. Returns false when nothing was
     * queued.
     *
     * @param array<string, mixed> $post toEmail, reportEmail, subject, message,
     *                                   pdfFile1 and sample from the page
     */
    public function queueResultEmail(string $testType, array $post): bool
    {
        $userId = trim((string) ($_SESSION['userId'] ?? ''));
        $toMail = trim((string) ($post['toEmail'] ?? ''));
        $attachment = MailAttachmentUtility::queueValue($post['pdfFile1'] ?? null);
        $sampleIds = self::sampleIds($post['sample'] ?? '');
        if (
            $userId === '' || $toMail === '' || $attachment === null
            || !$this->canEmailResults($testType, $sampleIds)
        ) {
            return false;
        }

        $samples = implode(',', $sampleIds);
        $queued = $this->db->insert('temp_mail', [
            'test_type' => $testType,
            'samples' => $samples,
            'to_mail' => $toMail,
            'report_email' => trim((string) ($post['reportEmail'] ?? '')),
            'subject' => (string) ($post['subject'] ?? ''),
            'text_message' => (string) ($post['message'] ?? ''),
            'attachment' => $attachment,
            'status' => ResultEmailService::PENDING,
            'queued_by' => $userId,
        ]);
        if (!$queued) {
            return false;
        }
        $this->updateEmailTestResultsInfo($testType, ['samples' => $samples, 'to_mail' => $toMail]);
        return true;
    }

    /**
     * True when every listed sample may be emailed: approved, or rejected, and
     * one the user may open (their facilities, and on cloud-LIS their lab). The
     * email page only offers those, but the list comes back from the browser,
     * so the send path checks it again before queuing the mail.
     */
    public function canEmailResults(string $testType, mixed $sampleIds): bool
    {
        $ids = self::sampleIds($sampleIds);
        if ($ids === []) {
            return false;
        }
        $testName = TestsService::getTestTypes();
        $tableName = $testName[$testType]['tableName'];
        $primaryKey = $testName[$testType]['primaryKey'];
        $this->db->whereIn($primaryKey, $ids);
        $this->db->whereIn('result_status', [ACCEPTED, REJECTED]);
        $samples = $this->db->get($tableName) ?: [];
        if (count($samples) !== count($ids)) {
            return false;
        }
        $access = ContainerRegistry::get(SampleAccessService::class);
        foreach ($samples as $sample) {
            try {
                $access->assertCanOpen($sample);
            } catch (SystemException) {
                return false;
            }
        }
        return true;
    }

    /**
     * The distinct sample ids in a posted list: an array, or a comma-separated
     * string. Empty when any entry is not a positive whole number, so a list is
     * used whole or not at all. Dropping an entry would check a different list
     * from the one queued: MySQL reads "3e0" as 3.
     *
     * @return list<int>
     */
    public static function sampleIds(mixed $sampleIds): array
    {
        $values = is_array($sampleIds) ? $sampleIds : explode(',', (string) $sampleIds);
        $ids = [];
        foreach ($values as $value) {
            $value = is_scalar($value) ? trim((string) $value) : '';
            if (!ctype_digit($value) || (int) $value <= 0) {
                return [];
            }
            $ids[(int) $value] = (int) $value;
        }
        return array_values($ids);
    }
}
