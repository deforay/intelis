<?php

namespace App\Interop;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use App\Utilities\LoggerUtility;
use GuzzleHttp\Exception\GuzzleException;

class Dhis2
{
    private const string DEFAULT_CONTENT_TYPE = 'application/json';
    private readonly Client $httpClient;
    private bool $authenticated = false;

    public function __construct(
        public string $currentRequestUrl,
        string $username,
        string $password,
        private string $contentType = self::DEFAULT_CONTENT_TYPE,
        ?Client $httpClient = null
    ) {
        $this->httpClient = $httpClient ?? new Client([
            'base_uri' => rtrim($this->currentRequestUrl, '/'),
            'auth' => [$username, $password],
            'headers' => ['Content-Type' => $this->contentType]
        ]);

        try {
            $response = $this->httpClient->get('/api/33/system/ping');
            $this->authenticated = $response->getStatusCode() === 200;
        } catch (GuzzleException) {
            $this->authenticated = false;
        }
    }

    public function isAuthenticated(): bool
    {
        return $this->authenticated;
    }

    public function setContentType(string $contentType): void
    {
        $this->contentType = $contentType;
    }

    public function getContentType(): string
    {
        return $this->contentType;
    }


    // Returns all orgs if $orgUnitID is not specified
    public function getOrgUnits($orgUnitID = null): false|Response|null
    {
        if (!$this->isAuthenticated()) {
            return false;
        }

        $urlParams[] = "paging=false";

        $path = $orgUnitID == null ? "/api/organisationUnits" : "/api/organisationUnits/" . $orgUnitID;


        return $this->get($path, $urlParams);
    }

    // Returns all programs if programId is not specified
    public function getPrograms($orgUnitID, $programId = null): false|Response|null
    {
        if (!$this->isAuthenticated() || empty($orgUnitID)) {
            return false;
        }

        $urlParams[] = "paging=false";

        if ($programId == null) {
            $urlParams[] = "fields=programs[:all]";
            $path = "/api/organisationUnits/$orgUnitID";
        } else {
            $path = "/api/$orgUnitID/programs/$programId";
        }

        return $this->get($path, $urlParams);
    }

    //Get all data sets for specified orgUnit
    public function getDataSets($orgUnitID, $dataSetId = ""): false|Response|null
    {

        if (!$this->isAuthenticated() || empty($orgUnitID)) {
            return false;
        }


        $urlParams[] = "paging=false";

        if ($dataSetId == null) {
            $urlParams[] = "fields=dataSets[:all]";
            $path = "/api/organisationUnits/$orgUnitID";
        } else {
            $path = "/api/$orgUnitID/dataSets/$dataSetId";
        }

        return $this->get($path, $urlParams);
    }

    //Get all data set elements for specified data set
    public function getDataElements(?string $dataSetID): false|Response|null
    {

        if (!$this->isAuthenticated() || ($dataSetID === null || $dataSetID === '' || $dataSetID === '0')) {
            return false;
        }

        $urlParams[] = "paging=false";
        $urlParams[] = "filter=dataSetElements.dataSet.id:eq:" . $dataSetID;
        $path = "/api/dataElements";

        return $this->get($path, $urlParams);
    }

    public function getCurrentRequestUrl(): string
    {
        return $this->currentRequestUrl;
    }

    //Get all data set elements combo for specified data set element
    public function getDataElementsCombo($dataElementID): false|Response|null
    {

        if (!$this->isAuthenticated() || empty($dataElementID)) {
            return false;
        }

        $urlParams[] = "paging=false";
        $urlParams[] = "fields=categoryCombo[:all,categoryOptionCombos[:all]]";
        $path = "/api/dataElements/$dataElementID";

        return $this->get($path, $urlParams);
    }

    public function sendDataValueSets($orgUnitId, $dataSetId, $period, $completeDate, $dataValues): ?Response
    {

        if (!empty($orgUnitId)) {
            $data['orgUnit'] = $orgUnitId;
        }
        if (!empty($dataSetId)) {
            $data['dataSet'] = $dataSetId;
        }
        if (!empty($completeDate)) {
            $data['completeDate'] = $completeDate;
        }
        if (!empty($period)) {
            $data['period'] = $period;
        }

        $data['dataValues'] = $dataValues;

        return $this->post("/api/dataValueSets", $data);
    }


    // Get data value sets from Dhis2
    public function getDataValueSets(
        $orgUnitId,
        $dataSetId,
        $period = null,
        $startDate = null,
        $endDate = null
    ): false|Response|null {

        if (empty($orgUnitId) || empty($dataSetId)) {
            return false;
        }

        $urlParams[] = "dataSet=$dataSetId";
        $urlParams[] = "orgUnit=$orgUnitId";

        if (!empty($startDate) && !empty($endDate)) {
            $urlParams[] = "startDate=$startDate";
            $urlParams[] = "endDate=$endDate";
        } elseif (!empty($period)) {
            $urlParams[] = "period=$period";
        } else {
            // Either period or startDate/endDate need to be present
            return false;
        }

        return $this->get("/api/dataValueSets", $urlParams);
    }

    // Send GET request to DHIS2
    public function get(string $path, array $urlParams = []): ?Response
    {
        $queryString = $urlParams === [] ? '' : '?' . implode('&', $urlParams);

        try {
            return $this->httpClient->get($this->currentRequestUrl . $path . $queryString);
        } catch (GuzzleException $e) {
            LoggerUtility::logError($e->getMessage(), [
                'url' => $this->currentRequestUrl . $path . $queryString
            ]);
            return null;
        }
    }

    // Send POST request to DHIS2
    public function post(string $path, array $data, array $urlParams = []): ?Response
    {
        if (!$this->isAuthenticated()) {
            return null;
        }

        $queryString = $urlParams === [] ? '' : '?' . implode('&', $urlParams);

        try {
            return $this->httpClient->post($this->currentRequestUrl . $path . $queryString, [
                'json' => $data
            ]);
        } catch (GuzzleException $e) {
            LoggerUtility::logError($e->getMessage(), [
                'url' => $this->currentRequestUrl . $path . $queryString,
                'data' => $data
            ]);
            return null;
        }
    }

    // Send PUT request to DHIS2
    public function put(string $path, array $data, array $urlParams = []): ?Response
    {
        if (!$this->isAuthenticated()) {
            return null;
        }

        $queryString = $urlParams === [] ? '' : '?' . implode('&', $urlParams);

        try {
            return $this->httpClient->put($path . $queryString, [
                'json' => $data
            ]);
        } catch (GuzzleException $e) {
            LoggerUtility::logError($e->getMessage(), [
                'url' => $this->currentRequestUrl . $path . $queryString,
                'data' => $data
            ]);
            return null;
        }
    }

    /**
     * The events a lookup on /api/events found, or null when the reply cannot
     * be trusted: no reply, an error status, a body that is not JSON, or a body
     * with no "events" list. An empty array means DHIS2 answered and has no
     * event yet. Callers must not treat null as "no event", or they create a
     * second event for a result DHIS2 already holds.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public static function eventsFromLookup(?ResponseInterface $response): ?array
    {
        if (!self::isSuccessStatus($response)) {
            return null;
        }

        $body = json_decode((string) $response->getBody(), true);
        if (!is_array($body) || !isset($body['events']) || !is_array($body['events'])) {
            return null;
        }

        return array_values(array_filter($body['events'], is_array(...)));
    }

    /**
     * True only when DHIS2 confirms it stored the event: a 2xx reply whose
     * import summary says SUCCESS, with at least one event imported or updated
     * and none ignored. No reply, an error status, a WARNING or ERROR summary,
     * or a body that cannot be read all return false, so the result is sent
     * again on the next run instead of being marked as sent.
     */
    public static function eventImportSucceeded(?ResponseInterface $response): bool
    {
        if (!self::isSuccessStatus($response)) {
            return false;
        }

        $body = json_decode((string) $response->getBody(), true);
        if (!is_array($body)) {
            return false;
        }

        // DHIS2 wraps the summary in a WebMessage ("response"); accept a bare one too.
        $summary = isset($body['response']) && is_array($body['response']) ? $body['response'] : $body;
        if (($summary['status'] ?? null) !== 'SUCCESS') {
            return false;
        }

        // ImportSummaries carries the counts at its top level; a single ImportSummary under importCount.
        $counts = isset($summary['importCount']) && is_array($summary['importCount'])
            ? $summary['importCount']
            : $summary;
        $stored = (int) ($counts['imported'] ?? 0) + (int) ($counts['updated'] ?? 0);
        if ($stored < 1 || (int) ($counts['ignored'] ?? 0) > 0) {
            return false;
        }

        foreach ($summary['importSummaries'] ?? [] as $eventSummary) {
            if (!is_array($eventSummary) || ($eventSummary['status'] ?? null) !== 'SUCCESS') {
                return false;
            }
        }

        return true;
    }

    /**
     * The ORDER BY for a result send queue. Results not yet tried come first,
     * in id order. Results DHIS2 refused ('failed') follow in random order,
     * so no fixed set of refused results can fill every batch and hold up
     * the results behind them. Column names come from the caller's code,
     * never from a request.
     */
    public static function sendQueueOrder(string $statusColumn, string $idColumn): string
    {
        // IFNULL: a bare NULL = 'failed' is NULL, which sorts before false and
        // would put never-tried NULL rows ahead of older 'pending' ones.
        $failed = "IFNULL($statusColumn, '') = 'failed'";

        return "ORDER BY $failed, IF($failed, RAND(), 0), $idColumn";
    }

    /**
     * Creates or updates events under the ids the caller gave them. Every
     * event must carry a valid id: DHIS2 then updates an event it already
     * stored instead of adding a copy, so a retry after a lost reply or a
     * partial import cannot duplicate events.
     *
     * @param array<int, array<string, mixed>> $events
     * @throws \InvalidArgumentException when an event has no valid id
     */
    public function upsertEvents(array $events): ?Response
    {
        foreach ($events as $event) {
            if (!is_string($event['event'] ?? null) || !preg_match('/^[a-zA-Z][a-zA-Z0-9]{10}$/', $event['event'])) {
                throw new \InvalidArgumentException('Every DHIS2 event needs a fixed id, or a retry duplicates it');
            }
        }

        return $this->post(
            '/api/33/events/',
            ['events' => array_values($events)],
            ['importStrategy=CREATE_AND_UPDATE']
        );
    }

    /**
     * A valid DHIS2 UID (a letter, then 10 letters or digits) that is always
     * the same for the same seed. Sending an event under it with
     * importStrategy=CREATE_AND_UPDATE makes a retry update the event DHIS2
     * already stored instead of adding a second one.
     */
    public static function stableUid(string $seed): string
    {
        $letters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $alphanumeric = $letters . '0123456789';
        $bytes = hash('sha256', $seed, true);

        $uid = $letters[ord($bytes[0]) % 52];
        for ($i = 1; $i < 11; $i++) {
            $uid .= $alphanumeric[ord($bytes[$i]) % 62];
        }

        return $uid;
    }

    private static function isSuccessStatus(?ResponseInterface $response): bool
    {
        return $response instanceof ResponseInterface
            && $response->getStatusCode() >= 200
            && $response->getStatusCode() < 300;
    }

    public function addDataValuesToEventPayload($eventPayload, $inputArray)
    {

        $dataValues = [];
        if (empty($inputArray)) {
            return $eventPayload;
        }
        foreach ($inputArray as $name => $value) {
            $dataValues[] = ["dataElement" => $name, "value" => $value, "providedElsewhere" => false];
        }

        if (!empty($eventPayload['dataValues'])) {
            $eventPayload['dataValues'] = array_merge($eventPayload['dataValues'], $dataValues);
        } else {
            $eventPayload['dataValues'] = $dataValues;
        }

        return $eventPayload;
    }
}
