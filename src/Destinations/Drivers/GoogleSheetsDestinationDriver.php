<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Drivers;

use Eidos\Forms\Contracts\OutboundDestinationContract;
use Eidos\Forms\Destinations\AttemptOutcome;
use Eidos\Forms\Destinations\Connections\ConnectionCredentials;
use Eidos\Forms\Destinations\Connections\ConnectionManager;
use Eidos\Forms\Destinations\Connections\TransientConnectionException;
use Eidos\Forms\Destinations\DeliveryContext;
use Eidos\Forms\Destinations\DeliveryResponseClassifier;
use Eidos\Forms\Destinations\DeliveryResult;
use Eidos\Forms\Destinations\DeliverySnapshot;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Destinations\EndpointConfig;
use Eidos\Forms\Destinations\IdempotencyStrategy;
use Eidos\Forms\Destinations\Mapping\Map;
use Eidos\Forms\Destinations\Mapping\MappingEvaluator;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Throwable;

final class GoogleSheetsDestinationDriver implements OutboundDestinationContract
{
    public const API_BASE = 'https://sheets.googleapis.com/v4/spreadsheets';

    public const MAX_CELL_CHARS = 50_000;

    public function __construct(
        private readonly DestinationHttpClientFactory $httpFactory,
        private readonly DeliveryResponseClassifier $classifier,
        private readonly ConnectionManager $connectionManager,
        private readonly MappingEvaluator $mappingEvaluator = new MappingEvaluator,
    ) {}

    public function driver(): string
    {
        return 'google_sheets';
    }

    public function validateConfig(EndpointConfig $config): void
    {
        $spreadsheetId = $config->stringOption('spreadsheet_id');
        if ($spreadsheetId === null) {
            throw new InvalidDestinationConfigException("Google Sheets endpoint [{$config->key}] requires a spreadsheet_id.");
        }

        $sheet = $config->stringOption('sheet');
        if ($sheet === null) {
            throw new InvalidDestinationConfigException("Google Sheets endpoint [{$config->key}] requires a sheet tab name.");
        }

        $allowDuplicates = $config->boolOption('allow_duplicates', false);
        $keyColumn = $config->stringOption('key_column');
        if (! $allowDuplicates && $keyColumn === null) {
            throw new InvalidDestinationConfigException("Google Sheets endpoint [{$config->key}] requires keyColumn() unless allowDuplicates() is enabled.");
        }

        if ($config->connectionKey === null || trim($config->connectionKey) === '') {
            throw new InvalidDestinationConfigException("Google Sheets endpoint [{$config->key}] requires a Google connection key.");
        }
    }

    public function buildSnapshot(DestinationPayloadSnapshot $payload, EndpointConfig $config): DeliverySnapshot
    {
        $valueInput = $this->resolveValueInput($config);
        $rawColumns = $config->option('columns', $config->option('mapping', []));
        $headers = [];
        $rowValues = [];

        if (is_array($rawColumns)) {
            /** @var array<string, Map|string> $rawColumns */
            $evaluated = $this->mappingEvaluator->evaluate($rawColumns, $payload, skipEmpty: false);
            foreach ($evaluated as $header => $value) {
                $headers[] = (string) $header;
                $rowValues[] = self::sanitizeCellValue($value, $valueInput);
            }
        }

        $keyMapping = $config->option('key_mapping');
        $keyValue = null;
        if ($keyMapping instanceof Map || is_string($keyMapping)) {
            $evaluatedKey = $this->mappingEvaluator->evaluateEntry($keyMapping, $payload);
            if ($evaluatedKey !== null && $evaluatedKey !== '') {
                $keyValue = (string) self::sanitizeCellValue($evaluatedKey, SheetsValueInput::Raw);
            }
        }

        $spreadsheetId = $config->stringOption('spreadsheet_id') ?? '';
        $sheet = $config->stringOption('sheet') ?? 'Sheet1';
        $target = self::API_BASE.'/'.rawurlencode($spreadsheetId).'/values/'.rawurlencode($sheet);

        $body = [
            'spreadsheet_id' => $spreadsheetId,
            'sheet' => $sheet,
            'headers' => $headers,
            'row' => $rowValues,
            'key_column' => $config->stringOption('key_column'),
            'key_value' => $keyValue,
            'value_input' => $valueInput->value,
        ];

        return new DeliverySnapshot(
            method: 'POST',
            target: $target,
            body: json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            headers: [
                'Content-Type' => 'application/json',
                'User-Agent' => OutboundWebhookDriver::USER_AGENT,
            ],
            meta: [
                'spreadsheet_id' => $spreadsheetId,
                'sheet' => $sheet,
            ],
        );
    }

    public function attempt(DeliveryContext $context): DeliveryResult
    {
        $decoded = $context->snapshot->decodedBody();
        $spreadsheetId = is_string($decoded['spreadsheet_id'] ?? null) ? $decoded['spreadsheet_id'] : ($context->endpoint->stringOption('spreadsheet_id') ?? '');
        $sheet = is_string($decoded['sheet'] ?? null) ? $decoded['sheet'] : ($context->endpoint->stringOption('sheet') ?? '');
        $row = is_array($decoded['row'] ?? null) ? array_values($decoded['row']) : [];
        $headers = is_array($decoded['headers'] ?? null) ? array_values(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $decoded['headers'])) : [];
        $keyColumn = is_string($decoded['key_column'] ?? null) ? strtoupper($decoded['key_column']) : $context->endpoint->stringOption('key_column');
        $keyValue = is_string($decoded['key_value'] ?? null) ? $decoded['key_value'] : null;
        $valueInput = SheetsValueInput::tryFrom(is_string($decoded['value_input'] ?? null) ? $decoded['value_input'] : '') ?? $this->resolveValueInput($context->endpoint);
        $mode = SheetsMode::tryFrom($context->endpoint->stringOption('mode') ?? '') ?? SheetsMode::Append;
        $headersMode = SheetsHeaders::tryFrom($context->endpoint->stringOption('headers_mode') ?? '') ?? SheetsHeaders::WriteIfEmpty;

        if ($spreadsheetId === '' || $sheet === '') {
            return DeliveryResult::permanent('invalid_destination_config', 'Google Sheets spreadsheet_id and sheet are required.');
        }

        $credentials = $context->connection;
        if ($credentials === null && $context->endpoint->connectionKey !== null) {
            try {
                $credentials = $this->connectionManager->credentialsFor(
                    $context->endpoint->connectionKey,
                    $context->delivery->tenant_id,
                );
            } catch (TransientConnectionException|LockTimeoutException|ConnectionException $exception) {
                return new DeliveryResult(
                    outcome: AttemptOutcome::Retryable,
                    retryAfterSeconds: $exception instanceof TransientConnectionException ? $exception->retryAfterSeconds : null,
                    errorCode: 'connection_refresh_failed',
                    errorMessage: $exception::class,
                );
            } catch (Throwable $exception) {
                return DeliveryResult::permanent('auth_failed', $exception::class);
            }
        }

        if ($credentials === null || $credentials->accessToken === null || $credentials->accessToken === '') {
            return DeliveryResult::permanent('auth_failed', 'Google Sheets connection access token is unavailable.');
        }

        $startNs = hrtime(true);

        try {
            $result = $this->executeWithCredentials(
                context: $context,
                credentials: $credentials,
                spreadsheetId: $spreadsheetId,
                sheet: $sheet,
                headers: $headers,
                row: $row,
                keyColumn: $keyColumn,
                keyValue: $keyValue,
                valueInput: $valueInput,
                mode: $mode,
                headersMode: $headersMode,
                startNs: $startNs,
                allowRefreshRetry: true,
            );

            return $result;
        } catch (WebhookSecurityException $exception) {
            return DeliveryResult::permanent(
                errorCode: $exception->errorCode,
                errorMessage: $exception->getMessage(),
                disableEndpoint: true,
                disableReason: 'ssrf_blocked',
            );
        } catch (Throwable $exception) {
            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

            return $this->classifier->classifyException($exception, $latencyMs);
        }
    }

    public function idempotency(): IdempotencyStrategy
    {
        return IdempotencyStrategy::LookupBeforeWrite;
    }

    /**
     * Encode cell values for Google Sheets, applying leading apostrophe formula-injection
     * neutralization whenever `USER_ENTERED` mode is explicitly opted into.
     */
    public static function sanitizeCellValue(mixed $value, SheetsValueInput $valueInput): string|int|float
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }

        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $parts[] = is_bool($item) ? ($item ? 'TRUE' : 'FALSE') : (string) $item;
                } elseif ($item !== null) {
                    $parts[] = json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
            }
            $text = implode(', ', $parts);
        } else {
            $text = is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        if ($valueInput === SheetsValueInput::UserEntered && $text !== '') {
            if (
                in_array($text[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true)
                || preg_match('/\A\s+[=+\-@]/u', $text) === 1
            ) {
                $text = "'".$text;
            }
        }

        if (mb_strlen($text, 'UTF-8') > self::MAX_CELL_CHARS) {
            $suffix = '…[truncated]';
            $text = mb_substr($text, 0, self::MAX_CELL_CHARS - mb_strlen($suffix, 'UTF-8'), 'UTF-8').$suffix;
        }

        return $text;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<mixed>  $row
     */
    private function executeWithCredentials(
        DeliveryContext $context,
        ConnectionCredentials $credentials,
        string $spreadsheetId,
        string $sheet,
        array $headers,
        array $row,
        ?string $keyColumn,
        ?string $keyValue,
        SheetsValueInput $valueInput,
        SheetsMode $mode,
        SheetsHeaders $headersMode,
        int $startNs,
        bool $allowRefreshRetry,
    ): DeliveryResult {
        $token = $credentials->accessToken ?? '';

        // 1. Handle header row verification or initialization.
        if ($headers !== [] && $headersMode !== SheetsHeaders::None) {
            $headerResponse = $this->sheetsRequest($context, $token, 'GET', $this->rangeUrl($spreadsheetId, "{$sheet}!1:1"));
            if ($headerResponse->status() === 401) {
                return $this->handleUnauthorized($context, $credentials, $spreadsheetId, $sheet, $headers, $row, $keyColumn, $keyValue, $valueInput, $mode, $headersMode, $startNs, $allowRefreshRetry);
            }

            if (! $headerResponse->successful()) {
                return $this->classifySheetsError($headerResponse, $credentials, $startNs, $context->scrubStrings);
            }

            $existingValues = $headerResponse->json('values.0');
            if ($headersMode === SheetsHeaders::Verify) {
                if (! is_array($existingValues) || array_values($existingValues) !== $headers) {
                    $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

                    return DeliveryResult::permanent('header_mismatch', 'Existing Google Sheet header row does not match configured columns.', $headerResponse->status(), $latencyMs);
                }
            } elseif (! is_array($existingValues) || $existingValues === []) {
                $putHeader = $this->sheetsRequest(
                    $context,
                    $token,
                    'PUT',
                    $this->rangeUrl($spreadsheetId, "{$sheet}!1:1").'?valueInputOption=RAW',
                    ['values' => [$headers]],
                );
                if ($putHeader->status() === 401) {
                    return $this->handleUnauthorized($context, $credentials, $spreadsheetId, $sheet, $headers, $row, $keyColumn, $keyValue, $valueInput, $mode, $headersMode, $startNs, $allowRefreshRetry);
                }

                if (! $putHeader->successful()) {
                    return $this->classifySheetsError($putHeader, $credentials, $startNs, $context->scrubStrings);
                }
            }
        }

        // 2. LookupBeforeWrite on uncertain retries OR Upsert lookup.
        $existingRowNumber = null;
        $shouldLookup = $keyColumn !== null && $keyValue !== null && (
            $mode === SheetsMode::Upsert
            || ($context->attemptNumber > 1 && $context->previousOutcomeUncertain)
        );

        if ($shouldLookup) {
            $lookupResponse = $this->sheetsRequest($context, $token, 'GET', $this->rangeUrl($spreadsheetId, "{$sheet}!{$keyColumn}:{$keyColumn}"));
            if ($lookupResponse->status() === 401) {
                return $this->handleUnauthorized($context, $credentials, $spreadsheetId, $sheet, $headers, $row, $keyColumn, $keyValue, $valueInput, $mode, $headersMode, $startNs, $allowRefreshRetry);
            }

            if (! $lookupResponse->successful()) {
                return $this->classifySheetsError($lookupResponse, $credentials, $startNs, $context->scrubStrings);
            }

            $existingRowNumber = $this->findKeyRowNumber($lookupResponse->json('values'), $keyValue);

            if ($existingRowNumber !== null && $mode === SheetsMode::Append) {
                $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

                return DeliveryResult::success(
                    httpStatus: 200,
                    latencyMs: $latencyMs,
                    externalId: "{$sheet}!{$keyColumn}{$existingRowNumber}",
                    responseHeaders: $this->classifier->filterHeaders($lookupResponse),
                );
            }
        }

        // 3. Perform update (Upsert hit) or append.
        if ($existingRowNumber !== null) {
            $range = "{$sheet}!A{$existingRowNumber}";
            $url = $this->rangeUrl($spreadsheetId, $range).'?valueInputOption='.rawurlencode($valueInput->value);
            $response = $this->sheetsRequest($context, $token, 'PUT', $url, ['values' => [$row]]);
        } else {
            $url = $this->rangeUrl($spreadsheetId, $sheet).':append?valueInputOption='.rawurlencode($valueInput->value).'&insertDataOption=INSERT_ROWS';
            $response = $this->sheetsRequest($context, $token, 'POST', $url, ['values' => [$row]]);
        }

        if ($response->status() === 401) {
            return $this->handleUnauthorized($context, $credentials, $spreadsheetId, $sheet, $headers, $row, $keyColumn, $keyValue, $valueInput, $mode, $headersMode, $startNs, $allowRefreshRetry);
        }

        if (! $response->successful()) {
            return $this->classifySheetsError($response, $credentials, $startNs, $context->scrubStrings);
        }

        $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
        $updatedRange = $response->json('updates.updatedRange') ?? $response->json('updatedRange');
        $externalId = is_string($updatedRange) && $updatedRange !== '' ? $updatedRange : null;

        return $this->classifier->classifyResponse($response, $latencyMs, $context->scrubStrings, $externalId);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<mixed>  $row
     */
    private function handleUnauthorized(
        DeliveryContext $context,
        ConnectionCredentials $credentials,
        string $spreadsheetId,
        string $sheet,
        array $headers,
        array $row,
        ?string $keyColumn,
        ?string $keyValue,
        SheetsValueInput $valueInput,
        SheetsMode $mode,
        SheetsHeaders $headersMode,
        int $startNs,
        bool $allowRefreshRetry,
    ): DeliveryResult {
        $connection = $context->endpoint->connectionKey !== null
            ? $this->connectionManager->resolveModel($context->endpoint->connectionKey, $context->delivery->tenant_id)
            : null;

        if (! $allowRefreshRetry || $connection === null) {
            if ($connection !== null) {
                $this->connectionManager->markNeedsReauth($connection, 'auth_failed');
            }

            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

            return DeliveryResult::permanent('auth_failed', 'Google Sheets rejected authentication token.', 401, $latencyMs);
        }

        try {
            $refreshed = $this->connectionManager->refreshFor(
                $connection,
                force: true,
                rejectedToken: $credentials->accessToken,
            );
            $newCredentials = new ConnectionCredentials(
                connectionId: $refreshed->id,
                driver: $refreshed->driver,
                authType: $refreshed->auth_type,
                accessToken: $refreshed->access_token,
                expiresAt: $refreshed->token_expires_at,
                meta: is_array($refreshed->meta) ? $refreshed->meta : [],
            );
        } catch (TransientConnectionException|LockTimeoutException|ConnectionException $exception) {
            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

            return new DeliveryResult(
                outcome: AttemptOutcome::Retryable,
                httpStatus: 401,
                latencyMs: $latencyMs,
                retryAfterSeconds: $exception instanceof TransientConnectionException ? $exception->retryAfterSeconds : null,
                errorCode: 'connection_refresh_failed',
                errorMessage: $exception::class,
            );
        } catch (Throwable) {
            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

            return DeliveryResult::permanent('auth_failed', 'Failed to refresh Google Sheets authentication token.', 401, $latencyMs);
        }

        return $this->executeWithCredentials(
            context: $context,
            credentials: $newCredentials,
            spreadsheetId: $spreadsheetId,
            sheet: $sheet,
            headers: $headers,
            row: $row,
            keyColumn: $keyColumn,
            keyValue: $keyValue,
            valueInput: $valueInput,
            mode: $mode,
            headersMode: $headersMode,
            startNs: $startNs,
            allowRefreshRetry: false,
        );
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function sheetsRequest(
        DeliveryContext $context,
        string $token,
        string $method,
        string $url,
        ?array $payload = null,
    ): Response {
        $bundle = $this->httpFactory->create(
            url: $url,
            timeoutSeconds: $context->endpoint->timeoutSeconds,
            connectTimeoutSeconds: $context->endpoint->connectTimeoutSeconds,
            options: [
                'allowed_hosts' => ['sheets.googleapis.com'],
                'max_response_bytes' => 5_242_880,
            ],
        );

        $request = $bundle['client']->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Content-Type' => 'application/json',
            'User-Agent' => OutboundWebhookDriver::USER_AGENT,
        ]);

        if ($payload !== null) {
            $request = $request->withBody(
                json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'application/json',
            );
        }

        return $request->send($method, $bundle['safe']['url']);
    }

    /**
     * @param  list<string>  $scrubStrings
     */
    private function classifySheetsError(
        Response $response,
        ConnectionCredentials $credentials,
        int $startNs,
        array $scrubStrings,
    ): DeliveryResult {
        $status = $response->status();
        $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

        if ($status === 403) {
            $email = $credentials->serviceAccountEmail();
            $hint = $email !== null
                ? " Share the spreadsheet with [{$email}]."
                : '';

            return DeliveryResult::permanent(
                errorCode: 'sheets_permission_denied',
                errorMessage: 'Google Sheets permission denied.'.$hint,
                httpStatus: 403,
                latencyMs: $latencyMs,
                responseHeaders: $this->classifier->filterHeaders($response),
            );
        }

        if ($status === 404) {
            return DeliveryResult::permanent(
                errorCode: 'sheets_not_found',
                errorMessage: 'Google Sheet or tab was not found.',
                httpStatus: 404,
                latencyMs: $latencyMs,
                responseHeaders: $this->classifier->filterHeaders($response),
            );
        }

        if ($status === 400) {
            $message = DeliveryResponseClassifier::scrubMessage(
                $response->body(),
                $scrubStrings,
            );

            return DeliveryResult::permanent(
                errorCode: 'sheets_bad_range',
                errorMessage: $message !== '' ? $message : 'Google Sheets range or payload rejected.',
                httpStatus: 400,
                latencyMs: $latencyMs,
                responseHeaders: $this->classifier->filterHeaders($response),
            );
        }

        return $this->classifier->classifyResponse($response, $latencyMs, $scrubStrings);
    }

    private function findKeyRowNumber(mixed $values, string $keyValue): ?int
    {
        if (! is_array($values)) {
            return null;
        }

        foreach ($values as $index => $row) {
            if (is_array($row) && isset($row[0]) && is_scalar($row[0]) && (string) $row[0] === $keyValue) {
                return ((int) $index) + 1;
            }
        }

        return null;
    }

    private function rangeUrl(string $spreadsheetId, string $range): string
    {
        return self::API_BASE.'/'.rawurlencode($spreadsheetId).'/values/'.rawurlencode($range);
    }

    private function resolveValueInput(EndpointConfig $config): SheetsValueInput
    {
        $configured = $config->option('value_input', SheetsValueInput::Raw->value);
        if ($configured instanceof SheetsValueInput) {
            return $configured;
        }

        if (is_string($configured)) {
            return SheetsValueInput::tryFrom(strtoupper($configured)) ?? SheetsValueInput::Raw;
        }

        return SheetsValueInput::Raw;
    }
}
