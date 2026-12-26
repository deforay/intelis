<?php

namespace App\Services;

use App\Registries\AppRegistry;
use App\Services\DatabaseService;
use App\Utilities\DownloadTokenUtility;
use App\Utilities\MiscUtility;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final class ResultPdfService
{
    public function __construct(protected DatabaseService $db)
    {
    }

    /**
     * The report of one sample as its module prints it, for someone who reads it and
     * does not print it: no print is recorded, and no file stays on the server. Null
     * when there is no report to show, such as for a result that is not approved.
     *
     * @param string $page the module's generate-result-pdf.php, under app/
     * @param bool $masked whether to hide most of the patient's details
     */
    public function view(string $page, int $id, bool $masked): ?string
    {
        /** @var ServerRequestInterface $request */
        $request = AppRegistry::get('request');
        $_POST = ['source' => 'print', 'id' => (string) $id];
        AppRegistry::set('request', ResultQrCodeService::asView($request->withParsedBody($_POST), $masked));
        ob_start();
        try {
            (static function (string $page): void {
                require $page;
            })(APPLICATION_PATH . $page);
            $token = trim((string) ob_get_clean());
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            AppRegistry::set('request', $request);
        }
        $file = DownloadTokenUtility::resolve($token);
        if ($file === null) {
            return null;
        }
        try {
            return (string) file_get_contents($file);
        } finally {
            unlink($file);
        }
    }

    public function getReportTemplate(?string $labId): ?string
    {
        if ($labId === null || $labId === '' || $labId === '0') {
            return null;
        }
        $sql = "SELECT facility_attributes->>'$.report_template' as `report_template` FROM facility_details WHERE facility_id = ?";
        $params = [$labId];
        $result = $this->db->rawQueryOne($sql, $params);
        $reportTemplate = $result['report_template'] ?? null;
        $reportTemplatePath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "labs"  . DIRECTORY_SEPARATOR . $labId  . DIRECTORY_SEPARATOR . "report-template" . DIRECTORY_SEPARATOR . $reportTemplate;
        if (!empty($reportTemplate) && MiscUtility::fileExists($reportTemplatePath)) {
            return $reportTemplatePath;
        } else {
            return null;
        }
    }
}
