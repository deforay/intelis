<?php

declare(strict_types=1);

namespace App\Helpers\Pdf;

use App\Utilities\LoggerUtility;
use Mpdf\Http\ClientInterface;
use Mpdf\PsrHttpMessageShim\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Stands in for mPDF's web client, so that no address in the HTML or CSS of a
 * report makes the server send a request. The report prints without that file.
 */
final class NoWebClient implements ClientInterface
{
    #[\Override]
    public function sendRequest(RequestInterface $request): Response
    {
        // The address stays out of the log: a stored value can be part of it.
        LoggerUtility::logWarning('A PDF asked for a file from the web. It printed without the file.');
        return new Response(403);
    }
}
