<?php

/**
 * The page a printed report's QR code opens. It shows the STS's own copy of the
 * report, so the reader can check that the paper was not altered.
 *
 * Each module's /<module>/results/view.php sets a $qrView array and requires this
 * file. A GET answers the page. The page then sends a POST to its own address, and
 * that answers the PDF, for the one sample its code names. No other address is open
 * to a reader who has not signed in: see ResultQrCodeService.
 *
 * $qrView keys:
 *   table       string  the module's form table.
 *   primaryKey  string  its primary key column.
 *   pdfPath     string  the module's generate-result-pdf.php, under app/.
 */

use App\Exceptions\SystemException;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\ResultQrCodeService;
use App\Utilities\DownloadTokenUtility;
use App\Utilities\LoggerUtility;
use Psr\Http\Message\ServerRequestInterface;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$invalidRequest = _htmlTranslate("INVALID REQUEST");
$refuse = static function (string $message): never {
    http_response_code(400);
    echo "<br><br><br><br><br><br><h1 style='text-align:center;font-family:arial;font-size:1.3em;'>$message</h1>";
    exit;
};

$uniqueId = CommonService::uniqueIdFromViewQRCode($_GET['q'] ?? null, $general->getGlobalConfig('key'));
if ($uniqueId === null) {
    $refuse($invalidRequest);
}

$db->whereEq("unique_id", $uniqueId);
$res = $db->getOne($qrView['table'], "{$qrView['primaryKey']}, sample_code, result_status");
if (empty($res)) {
    $refuse($invalidRequest);
}

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
// Says why there is no report. The PDF below holds back such a result by itself. A
// signed-in reader of an old code hears nothing about a sample of another lab.
if (ResultQrCodeService::opens($request) && !ResultQrCodeService::isReleased($res)) {
    $refuse(_htmlTranslate('This result has no approved report now. Ask the laboratory.'));
}

if ($request->getMethod() === 'POST') {
    if (ResultQrCodeService::opens($request)) {
        // Every reader sees the same report, signed in or not. The session is saved
        // first, so a signed-in reader keeps their labs and facilities elsewhere.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        unset($_SESSION['facilityMap'], $_SESSION['labId'], $_SESSION['accessType']);
    }

    $id = (int) $res[$qrView['primaryKey']];
    $_POST = ['source' => 'print', 'id' => (string) $id];
    AppRegistry::set('request', ResultQrCodeService::asView($request->withParsedBody($_POST)));
    ob_start();
    (static function (string $page) use ($db, $general): void {
        require $page;
    })(APPLICATION_PATH . $qrView['pdfPath']);
    $file = DownloadTokenUtility::resolve(trim((string) ob_get_clean()));
    if ($file === null) {
        throw new SystemException(_translate('Unable to generate result PDF'), 404);
    }
    try {
        $test = str_replace('form_', '', $qrView['table']);
        $general->trackQRPageViews($test, $id, $res['sample_code']);
    } catch (Throwable $e) {
        // The report still opens when its view cannot be counted
        LoggerUtility::logError('Could not record a QR page view: ' . $e->getMessage());
    }
    header('Content-Type: application/pdf');
    readfile($file);
    unlink($file);
    return;
}
?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
    #pages canvas {
        border: 1px solid black;
        box-sizing: border-box;
        display: block;
        margin: 20px auto;
        max-width: 100%;
    }
</style>

<div id="pages"></div>

<script type="text/javascript">
    // PDF.js draws the report, because most phones do not show a PDF inside a page.
    async function showResult() {
        const answer = await fetch(location.href, {
            method: 'POST',
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: new URLSearchParams({
                csrf_token: <?= _jsEscape($_SESSION['csrf_token'] ?? ''); ?>
            })
        });
        if (!answer.ok) {
            throw new Error(`The server answered ${answer.status}`);
        }
        const data = await answer.arrayBuffer();
        const pdfjs = await import(<?= _jsEscape(_asset('/assets/plugins/pdfjs/pdf.min.js')) ?>);
        pdfjs.GlobalWorkerOptions.workerSrc = <?= _jsEscape(_asset('/assets/plugins/pdfjs/pdf.worker.min.js')) ?>;
        const pdf = await pdfjs.getDocument({
            data
        }).promise;
        for (let number = 1; number <= pdf.numPages; number++) {
            const page = await pdf.getPage(number);
            const viewport = page.getViewport({
                scale: 1.5
            });
            const canvas = document.createElement('canvas');
            canvas.width = viewport.width;
            canvas.height = viewport.height;
            document.getElementById('pages').append(canvas);
            await page.render({
                canvas,
                viewport
            }).promise;
        }
    }

    showResult().catch(function(reason) {
        console.error(reason);
        alert("<?= _jsTranslate('Unable to generate result PDF'); ?>");
    });
</script>
