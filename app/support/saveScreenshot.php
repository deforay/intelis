<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\MailService;
use Symfony\Component\Mime\Email;
use App\Registries\ContainerRegistry;


$tableName = "support";

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$response = ['status' => 0, 'message' => ''];
$supportId = '';

try {
	// File upload folder
	$uploadDir = UPLOAD_PATH . DIRECTORY_SEPARATOR . "support";
	if (isset($_POST['image']) && trim((string) $_POST['image']) !== "" && trim((string) $_POST['supportId']) !== "") {
		$supportId = base64_decode((string) $_POST['supportId']);

		MiscUtility::makeDirectory($uploadDir . DIRECTORY_SEPARATOR . $supportId);

		$data = $_POST['image'];
		$fileName = 'screenshot-' . uniqid() . '.png';
		$uploadPath = realpath($uploadDir . DIRECTORY_SEPARATOR . $supportId . DIRECTORY_SEPARATOR . $fileName);

		// remove "data:image/png;base64,"
		$uri = substr((string) $data, strpos((string) $data, ",", 1));
		// save to file
		file_put_contents($uploadPath, base64_decode($uri));

		$fData = ['screenshot_file_name' => $fileName];
		$db->where('support_id', $supportId);
		$db->update($tableName, $fData);
		$response['message'] = _translate("Thank you. Your message has been submitted.");
	} elseif (trim((string) $_POST['supportId']) !== "") {
		$supportId = base64_decode((string) $_POST['supportId']);
		$response['message'] = _translate("Thank you. Your message has been submitted.");
	}

	//Send mail to support
	$supportEmail = $general->getGlobalConfig('support_email');
	if (!empty($supportEmail)) {
		$sQuery = "SELECT * FROM support WHERE support_id = ?";
		$sResult = $db->rawQuery($sQuery, [$supportId]);
		if (isset($sResult[0]['support_id']) && trim((string) $sResult[0]['support_id']) !== "") {
			$feedback = $sResult[0]['feedback'];
			$feedbackUrl = $sResult[0]['feedback_url'];

			//get system config values
			$smtpEmail = $general->getSystemConfig('sup_email');
			$smtpPassword = $general->getSystemConfig('sup_password');

			if (isset($smtpEmail) && trim((string) $smtpEmail) !== "" && trim((string) $smtpPassword) !== "") {
				// The support form sends from its own Gmail account (sup_email),
				// not the lab's result-email server.
				$mailer = new MailService([
					'host' => 'smtp.gmail.com',
					'port' => 587,
					'encryption' => 'tls',
					'username' => $smtpEmail,
					'password' => $smtpPassword,
				]);
				$email = (new Email())->from($smtpEmail)->subject('Support');
				foreach (explode(',', (string) $supportEmail) as $address) {
					if (trim($address) !== '') {
						$email->addTo(trim($address));
					}
				}

				if (trim((string) $sResult[0]['upload_file_name']) !== "") {
					$file_to_attach = $uploadDir . DIRECTORY_SEPARATOR . $supportId . DIRECTORY_SEPARATOR . $sResult[0]['upload_file_name'];
					if (file_exists($file_to_attach)) {
						$email->attachFromPath($file_to_attach);
					}
				}
				if (trim((string) $sResult[0]['screenshot_file_name']) !== "") {
					$uploadPath = $uploadDir . DIRECTORY_SEPARATOR . $supportId . DIRECTORY_SEPARATOR . $sResult[0]['screenshot_file_name'];
					if (file_exists($uploadPath)) {
						$email->attachFromPath($uploadPath);
					}
				}

				$message = '';
				if (isset($feedback) && trim((string) $feedback) !== "") {
					$feedback = (nl2br((string) $feedback));
					$url = htmlspecialchars((string) $feedbackUrl, ENT_QUOTES, 'UTF-8', false);
					$message = "<table cellpadding='0' cellspacing='0' style='width:95%;' border='1'>";
					$message .= "<tr>";
					$message .= "<th style='width:15%;'>Feedback</th>";
					$message .= "<td>" . $feedback . "</td>";
					$message .= "</tr>";
					$message .= "<tr>";
					$message .= "<th>Feedback Url</th>";
					$message .= "<td><a href='" . $url . "'>" . $url . "</a></td>";
					$message .= "</tr>";
					$message .= "</table>";
				}
				$email->html($message);

				try {
					$mailer->send($email);
					$sent = true;
				} catch (Throwable $e) {
					LoggerUtility::logError('Support email not sent: ' . $e->getMessage());
					$sent = false;
				}
				if ($sent) {
					$db->where('support_id', $supportId);
					$db->update($tableName, ['status' => 'sent']);
					$response['status'] = 1;
					$response['message'] = _translate("Thank you. Your message has been submitted.");
				}
			}
		}
	}
	// Return response
	echo json_encode($response);
} catch (Exception $e) {
	LoggerUtility::log("error", $e->getMessage(), [
		'file' => $e->getFile(),
		'line' => $e->getLine(),
		'trace' => $e->getTraceAsString(),
	]);
	throw $e;
}
