<?php

namespace App\Services;

use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Create;
use Psr\Http\Message\ResponseInterface;
use Exception;
use Throwable;
use GuzzleHttp\Client;
use JsonMachine\Items;
use JsonMachine\JsonDecoder\ExtJsonDecoder;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use GuzzleHttp\RequestOptions;
use App\Utilities\LoggerUtility;
use App\Exceptions\SystemException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\ConnectException;
use Psr\Http\Message\ServerRequestInterface;

final class ApiService
{
    protected ?Client $client = null;
    protected ?string $bearerToken = null;
    /** @var array<string, mixed> */
    protected array $headers = [];

    public function __construct(protected CommonService $commonService, ?Client $client = null, protected int $maxRetries = 3, protected int $delayMultiplier = 1000, protected float $jitterFactor = 0.2, protected int $maxRetryDelay = 10000)
    {
        // Use the injected client if provided, or create a new one
        $this->client = $client ?? $this->createApiClient();

        // Set default headers
        $this->headers = [
            // A new installation can have no instance ID yet. PSR-7 requires a string.
            'X-Instance-ID' => (string) $this->commonService->getInstanceId(),
            'X-Requestor-Version' => (string) (defined('VERSION') ? VERSION : $this->commonService->getAppVersion())
        ];
    }

    private function logError(Throwable $e, string $message): void
    {
        LoggerUtility::logError("$message: " . $e->getMessage(), [
            'exception' => $e,
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'stacktrace' => $e->getTraceAsString()
        ]);
    }

    /**
     * The server answered with an error status, and the caller asked for the status,
     * so the caller decides what it means and logs it if it matters: an expired
     * token is re-enrolled, a 413 is split and retried. Logged here as an error too,
     * with a trace through the HTTP client, the same failure showed up two or three
     * times over. One warning keeps the answer on record.
     */
    private function logAnswered(string $url, int $status, ?string $body): void
    {
        LoggerUtility::logWarning("$url answered HTTP $status: " . mb_substr((string) ($body ?? ''), 0, 500));
    }

    /** @param array<string, mixed> $headers */
    public function setHeaders(array $headers): void
    {
        // Preserve Guzzle 7's scalar header coercion at our public boundary.
        // Leave invalid values to PSR-7 validation rather than hiding bad input.
        $toString = static fn ($value) => is_scalar($value) || $value === null ? (string) $value : $value;
        foreach ($headers as $name => $value) {
            $headers[$name] = is_array($value) ? array_map($toString, $value) : $toString($value);
        }
        $this->headers = array_merge($this->headers, $headers);
    }

    public function setBearerToken(string $bearerToken): void
    {
        $this->bearerToken = $bearerToken;
    }

    public static function generateAuthToken(string $prefix = 'at', $format = '%s_%s'): string
    {
        return sprintf(
            $format,
            $prefix,
            str_replace('-', '', MiscUtility::generateUUID())
        );
    }

    protected function createApiClient(): Client
    {
        $handlerStack = HandlerStack::create();
        $handlerStack->push(Middleware::retry(
            $this->retryDecider(),
            $this->retryDelay()
        ));

        return new Client([
            'handler' => $handlerStack,
            'connect_timeout' => 10,
            'read_timeout' => 120,
            'timeout' => 120,
            'decode_content' => true, // auto-decodes gzip/br when libcurl supports it
            // Asked for out loud: with decode_content alone, Guzzle stops curl from
            // sending Accept-Encoding, so an STS that compresses JSON never did for
            // a lab, and a page of 500 requests came down as 3.6 MB, not 0.4 MB.
            'headers' => ['Accept-Encoding' => 'gzip'],
            // 'http_errors'  => false, // enable for no exceptions on 4xx/5xx
        ]);
    }


    private function retryDecider(): callable
    {
        return function ($retries, $request, $response, $exception): bool {
            if ($retries >= $this->maxRetries) {
                return false;
            }
            // Retry middleware sees HTTP responses before http_errors turns them
            // into exceptions. Transport rejections may carry a response separately.
            $response ??= $exception instanceof ResponseException ? $exception->getResponse() : null;
            if ($response !== null) {
                $statusCode = $response->getStatusCode();
                return $statusCode >= 500 || $statusCode === 429;
            }
            if ($exception instanceof ConnectException) {
                return true;
            }
            // A lost response does not prove a POST failed to reach the server.
            // Only retry ambiguous network failures for read-only requests.
            if ($exception instanceof NetworkException) {
                return in_array($request->getMethod(), ['GET', 'HEAD'], true);
            }
            return false;
        };
    }

    private function retryDelay(): callable
    {
        return function ($retries) {
            $delay = $this->delayMultiplier * (2 ** $retries);
            $jitter = random_int(0, (int) ($this->jitterFactor * 1000)) / 1000;
            return (int) min($this->maxRetryDelay, $delay * (1 + $jitter));
        };
    }


    public function checkConnectivity(string $url): bool
    {
        try {
            $headers = [
                'X-Request-ID' => MiscUtility::generateULID(),
                'X-Timestamp' => (string) time()
            ];
            $headers = $this->headers === [] ? $headers : array_merge($headers, $this->headers);
            if ($this->bearerToken !== null && $this->bearerToken !== '' && $this->bearerToken !== '0') {
                $headers['Authorization'] = "Bearer $this->bearerToken";
            }

            try {
                $res = $this->client->head($url, [RequestOptions::HEADERS => $headers]);
                return $res->getStatusCode() === 200;
            } catch (Throwable) {
                $res = $this->client->get($url, [RequestOptions::HEADERS => $headers]);
                return $res->getStatusCode() === 200;
            }
        } catch (Throwable $e) {
            LoggerUtility::logError("Unable to connect to $url: " . $e->getMessage(), [ /* … */]);
            return false;
        }
    }


    /**
     * @return array{httpStatusCode: int, body: ?string, headers: array<string, string>}|string|null|PromiseInterface<mixed, mixed>
     */
    /**
     * @param null|callable(int, int, int, int): void $onProgress Guzzle's progress callback
     *     (download total, downloaded, upload total, uploaded), for a console that shows
     *     a wait as it happens: SyncConsoleWait::track()
     */
    public function post(
        $url,
        $payload,
        $gzip = false,
        $returnWithStatusCode = false,
        $async = false,
        ?callable $onProgress = null
    ): array|string|null|PromiseInterface {
        $options = [
            RequestOptions::HEADERS => [
                'X-Request-ID' => MiscUtility::generateULID(),
                'X-Timestamp' => (string) time(),
                'Content-Type' => 'application/json; charset=utf-8',
            ],
        ];

        if ($this->headers !== []) {
            $options[RequestOptions::HEADERS] = array_merge($options[RequestOptions::HEADERS], $this->headers);
        }

        // Add Authorization header if a bearer token is provided
        if ($this->bearerToken !== null && $this->bearerToken !== '' && $this->bearerToken !== '0') {
            $options[RequestOptions::HEADERS]['Authorization'] = "Bearer $this->bearerToken";
        }

        $returnPayload = null;
        try {
            // Ensure payload is JSON-encoded
            $payload = JsonUtility::isJSON($payload) ? $payload : JsonUtility::encodeUtf8Json($payload);

            // 1 KB threshold; can tune if needed
            if ($gzip && strlen((string) $payload) > 1024 && !str_starts_with((string) $payload, "\x1f\x8b")) {
                $payload = gzencode((string) $payload);
                $options[RequestOptions::HEADERS]['Content-Encoding'] = 'gzip';
            }

            $options[RequestOptions::EXPECT] = false;
            $options[RequestOptions::HEADERS]['Accept'] = 'application/json';

            // Set the request body
            $options[RequestOptions::BODY] = $payload;
            if ($onProgress !== null) {
                $options[RequestOptions::PROGRESS] = $onProgress;
            }

            if ($async) {
                // Perform an asynchronous request
                $returnPayload = $this->client->postAsync($url, $options);
            } else {
                // Synchronous request
                $response = $this->client->post($url, $options);
                $responseBody = $response->getBody()->getContents();
                if ($returnWithStatusCode) {
                    $headers = [];
                    foreach ($response->getHeaders() as $name => $values) {
                        $headers[strtolower($name)] = implode(', ', $values);
                    }
                    $returnPayload = [
                        'httpStatusCode' => $response->getStatusCode(),
                        'body'           => $responseBody,
                        'headers'        => $headers,
                    ];
                } else {
                    $returnPayload = $responseBody;
                }
            }
        } catch (RequestException $e) {
            if ($async) {
                return Create::rejectionFor($e);
            }
            // Guzzle 8 only exposes a response on ResponseException.
            $response = $e instanceof ResponseException ? $e->getResponse() : null;
            $responseBody = $response?->getBody()->getContents();
            if ($response !== null && $returnWithStatusCode) {
                $this->logAnswered($url, $response->getStatusCode(), $responseBody);
            } else {
                $this->logError($e, "Unable to post to $url. Server responded with: " . ($responseBody ?? 'No response body'));
            }

            if ($returnWithStatusCode) {
                $headers = [];
                if ($response !== null) {
                    foreach ($response->getHeaders() as $name => $values) {
                        $headers[strtolower($name)] = implode(', ', $values);
                    }
                }
                $returnPayload = [
                    'httpStatusCode' => $response !== null ? $response->getStatusCode() : 500,
                    'body'           => $responseBody,
                    'headers'        => $headers,
                ];
            } else {
                $returnPayload = $responseBody;
            }
        } catch (Throwable $e) {
            // Log other errors
            $this->logError($e, "Unable to post to $url");
            // Async callers attach then()/otherwise() even when request setup fails.
            $returnPayload = $async ? Create::rejectionFor($e) : null;
        }

        return $returnPayload;
    }


    /**
     * Upload a file as multipart/form-data.
     *
     * With $returnWithStatusCode the return is
     * ['httpStatusCode' => int|null, 'body' => string|null] instead of the bare
     * body, matching post() and getHealth(). Callers that need to tell a 401
     * apart from a 413 apart from a success have no other way to do it: a 4xx
     * arrives here as a Guzzle exception, so the status has to be carried out
     * of the catch block rather than read off a response object.
     *
     * The status is null when the request never produced an HTTP response at
     * all (DNS failure, connection refused, timeout).
     */
    public function postFile($url, $fileName, $jsonFilePath, $params = [], $gzip = true, $returnWithStatusCode = false): array|string|null
    {
        // Prepare multipart data
        $multipartData = [];
        $statusCode = null;

        try {

            $fileContents = $gzip ? gzencode(file_get_contents($jsonFilePath)) : fopen($jsonFilePath, 'r');

            // Prepare file content for multipart
            $multipartData = [
                [
                    'name' => $fileName,
                    'contents' => $fileContents,                          // gzencoded bytes
                    'filename' => basename((string) $jsonFilePath) . ($gzip ? '.gz' : ''),
                    'headers' => [
                        'Content-Type' => 'application/json',
                        'Content-Encoding' => $gzip ? 'gzip' : 'identity',
                    ],
                ],
            ];

            // Add additional parameters to multipart data
            // Check if params are in ['name' => 'x','contents' => 'y'] format or associative array
            if (isset($params[0]['contents']) && isset($params[0]['name'])) {
                // Params are in the ['name' => 'x','contents' => 'y'] format, merge them directly
                $multipartData = array_merge($multipartData, $params);
            } else {
                // Params are in associative array format, handle them as key-value pairs
                foreach ($params as $name => $value) {
                    $multipartData[] = [
                        'name' => $name,
                        'contents' => $value
                    ];
                }
            }
            // Prepare headers
            $headers = [
                'X-Timestamp' => (string) time(),
                'X-Request-ID' => MiscUtility::generateULID()
            ];

            // Initialize the options array for multipart form data
            $options = [
                RequestOptions::MULTIPART => $multipartData,
                RequestOptions::HEADERS => $headers
            ];

            if ($this->headers !== []) {
                $options[RequestOptions::HEADERS] = array_merge($options[RequestOptions::HEADERS], $this->headers);
            }

            // Add Authorization header if a bearer token is provided
            if ($this->bearerToken !== null && $this->bearerToken !== '' && $this->bearerToken !== '0') {
                $options[RequestOptions::HEADERS]['Authorization'] = "Bearer $this->bearerToken";
            }

            // Send the request
            $response = $this->client->post($url, $options);

            $statusCode = $response->getStatusCode();
            $apiResponse = $response->getBody()->getContents();
        } catch (RequestException $e) {
            // Extract the response body from the exception, if available
            $response = $e instanceof ResponseException ? $e->getResponse() : null;
            $responseBody = $response?->getBody()->getContents();
            // Only a real response carries a real status. Without one this was a
            // transport failure, and reporting it as 500 would let a caller
            // treat "never left the machine" as "the server said no".
            $statusCode = $response !== null ? $response->getStatusCode() : null;
            if ($statusCode !== null && $returnWithStatusCode) {
                $this->logAnswered($url, $statusCode, $responseBody);
            } else {
                $this->logError($e, "Unable to post to $url. Server responded with " . ($statusCode ?? 'no response') . " : " . ($responseBody ?? 'No response body'));
            }

            $apiResponse = $responseBody ?? null;
        } catch (Throwable $e) {
            $this->logError($e, "Unable to post to $url");
            $statusCode = null;
            $apiResponse = null; // Error occurred while making the request
        }

        if ($returnWithStatusCode) {
            return [
                'httpStatusCode' => $statusCode,
                'body' => $apiResponse,
            ];
        }

        return $apiResponse;
    }

    public function getJsonFromRequest(ServerRequestInterface $request, bool $decode = false): string|array
    {
        try {
            $body = $this->decodedBody($request);
            return $decode ? _sanitizeJson($body, true, true) : _sanitizeJson($body);
        } catch (Throwable $e) {
            $this->logError($e, "Unable to retrieve json");
            return $decode ? [] : '{}';
        }
    }

    /**
     * The request body, decompressed but not cleaned. For a field the input
     * cleaner would damage, read again here and cleaned by the caller. Never
     * use it uncleaned.
     */
    public function getUncleanedJsonFromRequest(ServerRequestInterface $request): string
    {
        try {
            return $this->decodedBody($request);
        } catch (Throwable $e) {
            $this->logError($e, "Unable to retrieve json");
            return '{}';
        }
    }

    /** The request body, gzip or deflate decompressed when it says so. */
    private function decodedBody(ServerRequestInterface $request): string
    {
        $encoding = strtolower(trim($request->getHeaderLine('Content-Encoding')));
        $body = (string) $request->getBody(); // reads full stream; OK for your sizes

        // normalize common tokens
        if (str_contains($encoding, 'gzip') || str_contains($encoding, 'application/gzip')) {
            $decoded = @gzdecode($body);
            if ($decoded !== false) {
                $body = $decoded;
            } else {
                LoggerUtility::logError('Gzip decompression failed; treating as raw JSON');
            }
        } elseif (str_contains($encoding, 'deflate') || str_contains($encoding, 'application/deflate')) {
            // try both possibilities (zlib-wrapped vs raw)
            $decoded = @gzuncompress($body);
            if ($decoded === false) {
                $decoded = @gzinflate($body);
            }
            if ($decoded !== false) {
                $body = $decoded;
            } else {
                LoggerUtility::logError('Deflate decompression failed; treating as raw JSON');
            }
        }

        return $body;
    }


    /**
     * Download a file from a given URL and save it to a specified path.
     *
     * @param string $fileUrl         The URL of the file to download.
     * @param string $downloadPath    The local path with filename where the file should be saved.
     * @param array  $allowedFileTypes List of allowed file extensions (e.g. ['png','pdf']).
     * @param string $safePath        Base directory that $downloadPath must reside under.
     * @param bool   $mustBeImage     Keep the file only if its content is an image.
     * @return int|bool               Number of bytes written on success, false on error.
     *
     * The file is written beside the target and moved over it only once it passes
     * every check, so a failed download keeps the file already there.
     */
    public function downloadFile(string $fileUrl, string $downloadPath, array $allowedFileTypes = [], $safePath = ROOT_PATH, bool $mustBeImage = false): int|bool
    {

        if (!filter_var($fileUrl, FILTER_VALIDATE_URL)) {
            $this->logError(new Exception("Invalid URL"), "Invalid URL provided for downloading");
            return false;
        }

        $urlParts = parse_url($fileUrl);
        if (!is_array($urlParts) || empty($urlParts['host']) || empty($urlParts['scheme']) || !in_array(strtolower($urlParts['scheme']), ['http', 'https'], true)) {
            $this->logError(new Exception("Invalid URL"), "Unsupported or malformed URL provided for downloading");
            return false;
        }

        $downloadFolder = dirname($downloadPath);
        $fileName = basename($downloadPath);
        if ($fileName === '' || $fileName === '0') {
            $fileName = basename($urlParts['path'] ?? '');
        }
        if ($fileName === '' || $fileName === '0') {
            $this->logError(new Exception("Invalid filename"), "Unable to determine filename for downloaded file");
            return false;
        }

        if (!MiscUtility::makeDirectory($downloadFolder) && !is_dir($downloadFolder)) {
            $this->logError(new Exception("Invalid path"), "The download path cannot be created or does not exist");
            return false;
        }

        $resolvedSafePath = realpath($safePath);
        if ($resolvedSafePath === false) {
            if (!MiscUtility::makeDirectory($safePath) && !is_dir($safePath)) {
                $this->logError(new Exception("Invalid path"), "The safe path cannot be resolved");
                return false;
            }
            $resolvedSafePath = realpath($safePath);
        }

        $resolvedDownloadPath = realpath($downloadFolder);
        if ($resolvedDownloadPath === false) {
            $this->logError(new Exception("Invalid path"), "Unable to resolve download directory");
            return false;
        }

        $normalizedSafePath = rtrim($resolvedSafePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $normalizedDownloadPath = rtrim($resolvedDownloadPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strncmp($normalizedDownloadPath, $normalizedSafePath, strlen($normalizedSafePath)) !== 0) {
            $this->logError(new Exception("Invalid path"), "The download path is not within the allowed directory");
            return false;
        }

        $targetFile = $resolvedDownloadPath . DIRECTORY_SEPARATOR . $fileName;
        $allowedMimeTypes = [];
        if ($allowedFileTypes !== []) {
            $extension = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));
            if ($extension === '' || !in_array($extension, $allowedFileTypes, true)) {
                $this->logError(new Exception("Invalid file type"), "File extension '$extension' is not permitted");
                return false;
            }
            $allowedMimeTypes = MiscUtility::getMimeTypeStrings($allowedFileTypes);
        }

        $this->deleteStalePartFiles($resolvedDownloadPath);

        $fileResource = null;
        $partFile = $targetFile . '.' . bin2hex(random_bytes(4)) . '.part';
        try {
            // Not followed: the STS answers a file it does not have with a redirect
            // to its login page, and that page was saved as the lab's logo.
            // http_errors off: Guzzle would throw on a 404 before the check below.
            $response = $this->client->request('GET', $fileUrl, [
                'stream' => true,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
            $statusCode = $response->getStatusCode();
            if ($statusCode === 404 || ($statusCode >= 300 && $statusCode < 400)) {
                LoggerUtility::logInfo('downloadFile: Remote file not found', [
                    'url' => $fileUrl,
                    'destination' => $targetFile,
                    'status_code' => $statusCode,
                ]);
                return false;
            }
            if ($statusCode !== 200) {
                LoggerUtility::logError('downloadFile: HTTP error while downloading', [
                    'url' => $fileUrl,
                    'destination' => $targetFile,
                    'status_code' => $statusCode,
                    'reason' => $response->getReasonPhrase(),
                ]);
                return false;
            }

            if ($allowedMimeTypes !== []) {
                $contentType = strtolower((string) $response->getHeaderLine('Content-Type'));
                if ($contentType !== '' && !in_array($contentType, $allowedMimeTypes, true)) {
                    $this->logError(new Exception("Invalid file type"), "The reported file type '$contentType' is not allowed.");
                    return false;
                }
            }

            $fileResource = fopen($partFile, 'wb');
            if ($fileResource === false) {
                $this->logError(new Exception("Failed to open file"), "Unable to create file at $partFile");
                return false;
            }

            $bodyStream = $response->getBody();
            $bytesWritten = 0;
            while (!$bodyStream->eof()) {
                $chunk = $bodyStream->read(8192);
                if ($chunk === '') {
                    break;
                }
                $written = fwrite($fileResource, $chunk);
                if ($written === false) {
                    throw new Exception("Failed to write chunk to disk");
                }
                $bytesWritten += $written;
            }

            fclose($fileResource);
            $fileResource = null;

            if ($bytesWritten <= 0) {
                throw new Exception("No data was written to disk");
            }

            $detectedMimeType = strtolower((string) (mime_content_type($partFile) ?: ''));
            if ($allowedMimeTypes !== []) {
                if ($detectedMimeType === '' || !in_array($detectedMimeType, $allowedMimeTypes, true)) {
                    throw new Exception("Downloaded file MIME type '$detectedMimeType' is not allowed.");
                }
            }
            // No file the STS shares is a web page: one is an error or login page.
            if ($detectedMimeType === 'text/html') {
                throw new Exception("Downloaded file is a web page, not the file asked for.");
            }
            if ($mustBeImage && !str_starts_with($detectedMimeType, 'image/')) {
                throw new Exception("Downloaded file MIME type '$detectedMimeType' is not an image.");
            }

            if (!rename($partFile, $targetFile)) {
                throw new Exception("Unable to move the downloaded file to $targetFile");
            }

            return $bytesWritten;
        } catch (Throwable $e) {
            if (is_resource($fileResource)) {
                fclose($fileResource);
            }
            if (is_file($partFile)) {
                MiscUtility::deleteFile($partFile);
            }
            LoggerUtility::logError('downloadFile exception: ' . $e->getMessage(), [
                'url' => $fileUrl,
                'destination' => $targetFile ?? $downloadPath,
                'trace' => $e->getTraceAsString(),
            ]);
            return false;
        }
    }

    /**
     * A download killed mid-way leaves its .part file behind. One older than an
     * hour belongs to no download still running.
     */
    private function deleteStalePartFiles(string $folder): void
    {
        $cutoff = time() - 3600;
        foreach (glob($folder . DIRECTORY_SEPARATOR . '*.part') ?: [] as $partFile) {
            $modified = @filemtime($partFile);
            if (is_file($partFile) && $modified !== false && $modified < $cutoff) {
                @unlink($partFile);
            }
        }
    }

    /**
     * The failure an STS endpoint hands to the error handler, which logs it once,
     * with the error ID, and answers the lab.
     *
     * A refusal made with SystemException::refusal() keeps its own message, so the
     * lab sees what to fix: a missing lab ID, a key that is not valid. In
     * production anything else answers with $safeMessage, never its own message:
     * a refusal can name a lab or its token state, which the caller has not shown
     * it may know.
     *
     * @param array<string, mixed> $logContext details for the log, such as the lab
     *   the request named. They come from the request: only an ID-shaped value is
     *   kept, so a request cannot put anything else in the log through them.
     */
    public static function failureForErrorHandler(Throwable $e, string $safeMessage, array $logContext = []): SystemException
    {
        $code = (int) $e->getCode();
        $public = $e instanceof SystemException ? $e->publicMessage() : null;
        $shown = $public !== null && $code >= 400 && $code < 500;
        $_SESSION['errorDisplayMessage'] = $shown ? $public : $safeMessage;

        return (new SystemException($e->getMessage(), $code ?: 500, $e))->withLogContext(self::idsOnly($logContext));
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, int|string|null>
     */
    private static function idsOnly(array $values): array
    {
        $ids = [];
        foreach ($values as $name => $value) {
            $ids[$name] = match (true) {
                is_int($value) => $value,
                is_string($value) && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $value) === 1 => $value,
                default => null,
            };
        }
        return $ids;
    }

    public static function generateJsonResponse(mixed $payload, ServerRequestInterface $request, array $extraHeaders = []): string
    {
        // Always go through JsonUtility so UTF-8 normalization and validation apply
        $jsonPayload = JsonUtility::encodeUtf8Json($payload);

        if ($jsonPayload === null) {
            // We failed to encode or validate JSON on the server side -> 500
            http_response_code(500);
            LoggerUtility::logError('JSON encoding failed in generateJsonResponse');
            $jsonPayload = '{"error":"JSON encoding failed"}';
        }

        self::sendJsonHeaders($request, $extraHeaders);

        return $jsonPayload; // caller echoes
    }

    /** The headers of a JSON answer, for a caller that writes the body itself. */
    public static function sendJsonHeaders(ServerRequestInterface $request, array $extraHeaders = []): void
    {
        // Propagate request id for tracing
        $reqId = $request->getHeaderLine('X-Request-ID');
        if ($reqId !== '') {
            header("X-Request-ID: $reqId");
        }

        // Optional extra response headers (e.g., hints/metrics)
        foreach ($extraHeaders as $headerName => $headerValue) {
            if ($headerName === '' || $headerName === null) {
                continue;
            }
            header("$headerName: $headerValue");
        }

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }





    /**
     * The "capabilities" object a client posts at the top of its payload, e.g.
     * {"supports": ["result-version"]}, read without decoding the whole payload.
     * Empty when the client declares nothing, which is every client built before
     * the capability it would name.
     *
     * @return array<string, mixed>
     */
    public static function payloadCapabilities(string $json): array
    {
        try {
            return iterator_to_array(Items::fromString($json, [
                'pointer' => '/capabilities',
                'decoder' => new ExtJsonDecoder(true),
            ]));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * The capability a client declares to have the country request form fields of a
     * save-request written (postedColumns()). Builds of the app released before
     * the server took these fields already post many of them, some always empty;
     * saving those unasked would change what an old build's re-post does to a
     * sample, so a client that does not declare it is answered as before.
     */
    public const string REQUEST_FORM_FIELDS = 'request-form-fields';

    /** @param array<string, mixed> $capabilities payloadCapabilities() */
    public static function declares(array $capabilities, string $capability): bool
    {
        $supports = $capabilities['supports'] ?? [];
        return is_array($supports) && in_array($capability, $supports, true);
    }

    /**
     * Columns for the keys a posted record carries, for fields a save endpoint took
     * on after clients were already posting to it.
     *
     * Only a key the record carries is written; a key sent empty clears its column.
     * Written as `$data[key] ?? null`, a client that leaves a field out would blank
     * what the web form saved on every re-post.
     *
     * Kinds: 'text' (the default), 'int', 'float', 'date' and 'datetime'. An array
     * is stored comma-separated, as the forms store a multi-select.
     * A number or date that does not parse is not written, and the saved value
     * stands: under the fleet's empty sql_mode MySQL would store 0 or a zero date
     * without a word, and clearing the field would lose a value that was right.
     *
     * @param array<string, mixed> $record one record of the payload
     * @param array<string, array{0: string, 1?: string}> $fields payload key => [column, kind]
     * @return array<string, mixed> column => value
     */
    public static function postedColumns(array $record, array $fields): array
    {
        $columns = [];
        foreach ($fields as $key => $field) {
            if (!array_key_exists($key, $record)) {
                continue;
            }
            [$column, $kind] = [$field[0], $field[1] ?? 'text'];
            $value = $record[$key];

            if (is_array($value)) {
                $value = implode(',', $value);
            }
            if ($value === null || (is_string($value) && trim($value) === '')) {
                $columns[$column] = null;
                continue;
            }

            $parsed = match ($kind) {
                'int' => is_numeric($value) ? (int) $value : null,
                'float' => is_numeric($value) ? (float) $value : null,
                'date' => DateUtility::isoDateFormat($value),
                'datetime' => DateUtility::isoDateFormat($value, true),
                default => is_bool($value) ? ($value ? 'yes' : 'no') : trim((string) $value),
            };
            if ($parsed !== null) {
                $columns[$column] = $parsed;
            }
        }
        return $columns;
    }

    /**
     * Retrieves the bearer token from the Authorization header using ServerRequestInterface.
     *
     * @param ServerRequestInterface $request The request object.
     * @return string|null Returns the bearer token if present, otherwise null.
     */
    public static function extractBearerToken(ServerRequestInterface $request): ?string
    {
        $authorization = $request->getHeaderLine('Authorization');
        if (preg_match('/bearer\s+(\S+)/i', $authorization, $matches)) {
            return $matches[1];
        }

        return null;
    }


    /**
     * Retrieves a specific header value or values from the request.
     *
     * @param ServerRequestInterface $request The request object.
     * @param string $key The header key to retrieve.
     * @return string|array|null Returns the header values as a single string if concatenated, an array if multiple, or null if not present.
     */
    public function getHeader(ServerRequestInterface $request, string $key)
    {
        $headerValues = $request->getHeader($key);
        if ($headerValues === []) {
            return null;
        } elseif (count($headerValues) === 1) {
            return $headerValues[0];
        } else {
            return $headerValues;
        }
    }

   public function getHealth($url, bool $returnWithStatusCode = false): array|string|null
    {
        $returnPayload = null;
        try {
            $response = $this->client->get($url);
            $responseBody = $response->getBody()->getContents();
            $returnPayload = $returnWithStatusCode
                ? ['httpStatusCode' => $response->getStatusCode(), 'body' => $responseBody]
                : $responseBody;
        } catch (RequestException $e) {
            $response = $e instanceof ResponseException ? $e->getResponse() : null;
            $responseBody = $response?->getBody()->getContents();
            $this->logError($e, "Unable to GET $url. Server responded with: " . ($responseBody ?? 'No response body'));

            $returnPayload = $returnWithStatusCode
                ? [
                    'httpStatusCode' => $response !== null ? $response->getStatusCode() : 500,
                    'body' => $responseBody,
                ]
                : $responseBody;
        } catch (Throwable $e) {
            $this->logError($e, "Unable to GET $url");
            $returnPayload = null;
        }
        return $returnPayload;
    }
}
