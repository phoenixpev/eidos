<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Drivers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\OutboundDestinationContract;
use Eidos\Forms\Destinations\AttemptOutcome;
use Eidos\Forms\Destinations\Connections\ConnectionCredentials;
use Eidos\Forms\Destinations\Connections\ConnectionManager;
use Eidos\Forms\Destinations\Connections\TransientConnectionException;
use Eidos\Forms\Destinations\DeliveryContext;
use Eidos\Forms\Destinations\DeliveryResponseClassifier;
use Eidos\Forms\Destinations\DeliveryResult;
use Eidos\Forms\Destinations\DeliverySnapshot;
use Eidos\Forms\Destinations\DestinationEvent;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Destinations\EndpointConfig;
use Eidos\Forms\Destinations\EndpointHealthTracker;
use Eidos\Forms\Destinations\IdempotencyStrategy;
use Eidos\Forms\Destinations\Mapping\Map;
use Eidos\Forms\Destinations\Mapping\MappingEvaluator;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Destinations\OutgoingDelivery;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Redactor;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use stdClass;
use Throwable;

final class SalesforceDestinationDriver implements OutboundDestinationContract
{
    public const string DEFAULT_API_VERSION = '64.0';

    public const int MAX_EXTERNAL_ID_LENGTH = 255;

    public const float DEFAULT_PAUSE_USAGE_RATIO = 0.9;

    public const int USAGE_PAUSE_SECONDS = 3600;

    /** @var list<string> */
    public const array ALLOWED_INSTANCE_HOSTS = [
        '*.salesforce.com',
        '*.my.salesforce.com',
        '*.sandbox.my.salesforce.com',
    ];

    private const string SOBJECT_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,80}\z/';

    private const string API_VERSION_PATTERN = '/^\d{2,3}\.\d\z/';

    public function __construct(
        private readonly DestinationHttpClientFactory $httpFactory,
        private readonly DeliveryResponseClassifier $classifier,
        private readonly ConnectionManager $connectionManager,
        private readonly MappingEvaluator $mappingEvaluator = new MappingEvaluator,
    ) {}

    public function driver(): string
    {
        return 'salesforce';
    }

    public function validateConfig(EndpointConfig $config): void
    {
        $object = $config->stringOption('object');
        if ($object === null || preg_match(self::SOBJECT_PATTERN, $object) !== 1) {
            throw new InvalidDestinationConfigException("Salesforce endpoint [{$config->key}] requires a valid SObject API name.");
        }

        if ($config->connectionKey === null || trim($config->connectionKey) === '') {
            throw new InvalidDestinationConfigException("Salesforce endpoint [{$config->key}] requires a Salesforce connection key.");
        }

        $createOnly = $config->boolOption('create_only', false);
        $allowDuplicates = $config->boolOption('allow_duplicates', false);
        $externalIdField = $config->stringOption('external_id_field');

        if (! $createOnly && ($externalIdField === null || preg_match(self::SOBJECT_PATTERN, $externalIdField) !== 1)) {
            throw new InvalidDestinationConfigException(
                "Salesforce endpoint [{$config->key}] requires a valid external_id_field unless createOnly()->allowDuplicates() is enabled.",
                errorCode: FormErrorCode::MissingIdValue->value,
            );
        }

        if ($createOnly && ! $allowDuplicates) {
            throw new InvalidDestinationConfigException(
                "Salesforce endpoint [{$config->key}] with createOnly() requires allowDuplicates(true).",
            );
        }

        $apiVersion = $this->resolveApiVersion($config);
        if (preg_match(self::API_VERSION_PATTERN, $apiVersion) !== 1) {
            throw new InvalidDestinationConfigException("Salesforce endpoint [{$config->key}] has an invalid api_version.");
        }

        $instanceUrl = $config->stringOption('instance_url');
        if ($instanceUrl !== null) {
            try {
                self::validateInstanceUrl($instanceUrl, $this->httpFactory);
            } catch (WebhookSecurityException $exception) {
                throw new InvalidDestinationConfigException(
                    $exception->getMessage(),
                    errorCode: $exception->errorCode,
                    previous: $exception,
                );
            }
        }
    }

    public function buildSnapshot(DestinationPayloadSnapshot $payload, EndpointConfig $config): DeliverySnapshot
    {
        $object = $config->stringOption('object', 'Lead') ?? 'Lead';
        $createOnly = $config->boolOption('create_only', false);
        $skipEmpty = $config->boolOption('skip_empty', true);
        $externalIdField = $config->stringOption('external_id_field');
        $apiVersion = $this->resolveApiVersion($config);

        $rawMapping = $config->option('mapping', []);
        $fields = [];
        if (is_array($rawMapping)) {
            /** @var array<string, Map|string> $typedMapping */
            $typedMapping = [];
            foreach ($rawMapping as $target => $entry) {
                if (is_string($target) && ($entry instanceof Map || is_string($entry))) {
                    $typedMapping[$target] = $entry;
                }
            }
            $fields = $this->mappingEvaluator->evaluate($typedMapping, $payload, skipEmpty: $skipEmpty);
        }

        $externalIdValue = null;
        if (! $createOnly) {
            $idMapping = $config->option('external_id_mapping');
            if ($idMapping instanceof Map || is_string($idMapping)) {
                $externalIdValue = self::normalizeExternalId($this->mappingEvaluator->evaluateEntry($idMapping, $payload));
            } elseif ($externalIdField !== null && array_key_exists($externalIdField, $fields)) {
                $externalIdValue = self::normalizeExternalId($fields[$externalIdField]);
            }

            if ($externalIdField !== null && array_key_exists($externalIdField, $fields)) {
                unset($fields[$externalIdField]);
            }
        }

        $maskedTarget = $createOnly
            ? "/services/data/v{$apiVersion}/sobjects/".rawurlencode($object)
            : "/services/data/v{$apiVersion}/sobjects/".rawurlencode($object).'/'.rawurlencode($externalIdField ?? '').'/****';

        $body = [
            'object' => $object,
            'external_id_field' => $externalIdField,
            'external_id_value' => $externalIdValue,
            'fields' => $fields === [] ? new stdClass : $fields,
            'create_only' => $createOnly,
        ];

        return new DeliverySnapshot(
            method: $createOnly ? 'POST' : 'PATCH',
            target: $maskedTarget,
            body: json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            headers: [
                'Content-Type' => 'application/json',
                'User-Agent' => OutboundWebhookDriver::USER_AGENT,
            ],
            meta: [
                'object' => $object,
                'external_id_field' => $externalIdField,
                'create_only' => $createOnly,
                'api_version' => $apiVersion,
            ],
        );
    }

    public function attempt(DeliveryContext $context): DeliveryResult
    {
        $decoded = $context->snapshot->decodedBody();
        $meta = $context->snapshot->meta;
        $object = is_string($decoded['object'] ?? null) && $decoded['object'] !== ''
            ? $decoded['object']
            : ($context->endpoint->stringOption('object') ?? '');
        $createOnly = ($decoded['create_only'] ?? $meta['create_only'] ?? $context->endpoint->boolOption('create_only', false)) === true;
        $externalIdField = is_string($decoded['external_id_field'] ?? null) && $decoded['external_id_field'] !== ''
            ? $decoded['external_id_field']
            : ($context->endpoint->stringOption('external_id_field') ?? '');
        $externalIdValue = self::normalizeExternalId($decoded['external_id_value'] ?? null);
        $fields = is_array($decoded['fields'] ?? null) ? $decoded['fields'] : [];
        $apiVersion = is_string($meta['api_version'] ?? null) && preg_match(self::API_VERSION_PATTERN, $meta['api_version']) === 1
            ? $meta['api_version']
            : $this->resolveApiVersion($context->endpoint);

        if ($object === '' || preg_match(self::SOBJECT_PATTERN, $object) !== 1) {
            return DeliveryResult::permanent(
                FormErrorCode::InvalidDestinationConfig->value,
                'Salesforce destination requires a valid SObject API name.',
            );
        }

        if (preg_match(self::API_VERSION_PATTERN, $apiVersion) !== 1) {
            return DeliveryResult::permanent(
                FormErrorCode::InvalidDestinationConfig->value,
                'Salesforce destination has an invalid api_version.',
            );
        }

        if (! $createOnly) {
            if ($externalIdField === '' || preg_match(self::SOBJECT_PATTERN, $externalIdField) !== 1 || $externalIdValue === null || $externalIdValue === '') {
                return DeliveryResult::permanent(
                    FormErrorCode::MissingIdValue->value,
                    'Salesforce upsert requires a non-empty external ID field and value.',
                );
            }

            if (mb_strlen($externalIdValue, 'UTF-8') > self::MAX_EXTERNAL_ID_LENGTH) {
                return DeliveryResult::permanent(
                    FormErrorCode::ExternalIdTooLong->value,
                    'Salesforce external ID value exceeds the maximum length of 255 characters.',
                );
            }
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
            return DeliveryResult::permanent('auth_failed', 'Salesforce connection access token is unavailable.');
        }

        // Enforce daily API allocation pause even when attempt() is invoked directly outside EndpointHealthTracker.
        if ($this->isUsagePaused($credentials->meta, $credentials->connectionId)) {
            return new DeliveryResult(
                outcome: AttemptOutcome::RateLimited,
                retryAfterSeconds: self::USAGE_PAUSE_SECONDS,
                errorCode: 'salesforce_api_limit_paused',
                errorMessage: 'Salesforce daily API usage has reached the configured pause threshold.',
            );
        }

        $scrubValues = [$credentials->accessToken, ...$context->scrubStrings];
        $rawInstanceUrl = $credentials->meta['instance_url'] ?? $context->endpoint->stringOption('instance_url');
        if (! is_string($rawInstanceUrl) || trim($rawInstanceUrl) === '') {
            return DeliveryResult::permanent(
                FormErrorCode::InvalidDestinationConfig->value,
                'Salesforce connection is missing a valid instance_url.',
            );
        }

        try {
            $safeInstance = self::validateInstanceUrl($rawInstanceUrl, $this->httpFactory);
        } catch (WebhookSecurityException $exception) {
            $isBlocked = $exception->errorCode === FormErrorCode::WebhookSecurityError->value;

            return DeliveryResult::permanent(
                errorCode: $exception->errorCode,
                errorMessage: mb_substr(Redactor::scrub($exception->getMessage(), $scrubValues), 0, 500, 'UTF-8'),
                disableEndpoint: $isBlocked,
                disableReason: $isBlocked ? 'ssrf_blocked' : null,
            );
        }

        $baseUrl = rtrim($safeInstance['url'], '/');
        $url = $createOnly
            ? "{$baseUrl}/services/data/v{$apiVersion}/sobjects/".rawurlencode($object)
            : "{$baseUrl}/services/data/v{$apiVersion}/sobjects/".rawurlencode($object).'/'.rawurlencode($externalIdField).'/'.rawurlencode($externalIdValue);
        $method = $createOnly ? 'POST' : 'PATCH';
        $payloadBody = json_encode($fields === [] ? new stdClass : $fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $startNs = hrtime(true);

        try {
            return $this->executeWithCredentials(
                context: $context,
                credentials: $credentials,
                method: $method,
                url: $url,
                body: $payloadBody,
                externalIdFallback: $createOnly ? null : $externalIdValue,
                startNs: $startNs,
                allowRefreshRetry: true,
            );
        } catch (WebhookSecurityException $exception) {
            $isBlocked = $exception->errorCode === FormErrorCode::WebhookSecurityError->value;

            return DeliveryResult::permanent(
                errorCode: $exception->errorCode,
                errorMessage: mb_substr(Redactor::scrub($exception->getMessage(), $scrubValues), 0, 500, 'UTF-8'),
                disableEndpoint: $isBlocked,
                disableReason: $isBlocked ? 'ssrf_blocked' : null,
            );
        } catch (Throwable $exception) {
            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

            return $this->classifier->classifyException($exception, $latencyMs);
        }
    }

    public function idempotency(): IdempotencyStrategy
    {
        return IdempotencyStrategy::NaturalKey;
    }

    /**
     * Strictly validate a Salesforce instance URL against HTTPS-only port-443 Salesforce domains,
     * rejecting userinfo, non-443 ports, private IPs, query/fragment injection, and DNS label spoofing.
     *
     * @return array{url: string, scheme: string, host: string, port: int, pinnedIp: string}
     *
     * @throws WebhookSecurityException
     */
    public static function validateInstanceUrl(
        string $instanceUrl,
        ?DestinationHttpClientFactory $httpFactory = null,
    ): array {
        $trimmed = trim($instanceUrl);
        if ($trimmed === '') {
            throw new WebhookSecurityException('Salesforce instance_url cannot be empty.');
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            throw new WebhookSecurityException('Salesforce instance_url is malformed.');
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new WebhookSecurityException('Salesforce instance_url must not contain a query string or fragment.');
        }

        $path = $parts['path'] ?? '';
        if ($path !== '' && $path !== '/') {
            throw new WebhookSecurityException('Salesforce instance_url must not contain a path component.');
        }

        $factory = $httpFactory ?? new DestinationHttpClientFactory;
        $safe = $factory->validateUrl($trimmed, [
            'allow_http' => false,
            'allow_private_networks' => false,
            'allowed_ports' => [443],
            'allowed_hosts' => self::ALLOWED_INSTANCE_HOSTS,
        ]);

        return [
            'url' => rtrim($safe['url'], '/'),
            'scheme' => $safe['scheme'],
            'host' => $safe['host'],
            'port' => $safe['port'],
            'pinnedIp' => $safe['pinnedIp'],
        ];
    }

    /**
     * Parse the Salesforce `Sforce-Limit-Info` response header (`api-usage=used/limit`).
     *
     * @return array{used: int, limit: int}|null
     */
    public static function parseLimitInfo(?string $header): ?array
    {
        if ($header === null || trim($header) === '') {
            return null;
        }

        if (preg_match('/\bapi-usage\s*=\s*(\d+)\s*\/\s*(\d+)\b/i', $header, $matches) !== 1) {
            return null;
        }

        $used = filter_var($matches[1], FILTER_VALIDATE_INT);
        $limit = filter_var($matches[2], FILTER_VALIDATE_INT);
        if (! is_int($used) || ! is_int($limit) || $used < 0 || $limit <= 0) {
            return null;
        }

        return [
            'used' => $used,
            'limit' => $limit,
        ];
    }

    private function executeWithCredentials(
        DeliveryContext $context,
        ConnectionCredentials $credentials,
        string $method,
        string $url,
        string $body,
        ?string $externalIdFallback,
        int $startNs,
        bool $allowRefreshRetry,
    ): DeliveryResult {
        $token = $credentials->accessToken ?? '';
        $scrubValues = [$token, ...$context->scrubStrings];
        $headers = [
            'Authorization' => "Bearer {$token}",
            'Content-Type' => 'application/json',
            'User-Agent' => OutboundWebhookDriver::USER_AGENT,
        ];

        $requestMethod = $method;
        $targetUrl = $url;
        $requestBody = $body;

        if ($context->endpoint->beforeSend !== null) {
            $outgoing = new OutgoingDelivery(
                method: $requestMethod,
                url: $targetUrl,
                headers: $headers,
                body: $requestBody,
                deliveryId: $context->delivery->id,
                endpointKey: $context->endpoint->key,
                driver: $this->driver(),
                event: DestinationEvent::tryFrom($context->delivery->event) ?? DestinationEvent::SubmissionCreated,
            );
            $mutated = ($context->endpoint->beforeSend)($outgoing);
            $requestMethod = strtoupper($mutated->method);
            $targetUrl = $mutated->url;
            $headers = $mutated->headers;
            $requestBody = $mutated->body;
        }

        $response = $this->sendRequest($context, $token, $requestMethod, $targetUrl, $headers, $requestBody);
        $this->recordApiUsage($context, $credentials, $response->header('Sforce-Limit-Info'));

        $status = $response->status();
        if ($status === 401) {
            return $this->handleUnauthorized(
                context: $context,
                credentials: $credentials,
                method: $method,
                url: $url,
                body: $body,
                externalIdFallback: $externalIdFallback,
                startNs: $startNs,
                allowRefreshRetry: $allowRefreshRetry,
            );
        }

        $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
        $filteredHeaders = $this->classifier->filterHeaders($response);

        if (in_array($status, [200, 201, 204], true)) {
            $rawId = $response->json('id');
            $externalId = is_string($rawId) && $rawId !== '' ? mb_substr($rawId, 0, 255, 'UTF-8') : $externalIdFallback;

            return DeliveryResult::success(
                httpStatus: $status,
                latencyMs: $latencyMs,
                externalId: $externalId,
                responseHeaders: $filteredHeaders,
                responseExcerpt: $this->scrubExcerpt($response, $scrubValues),
            );
        }

        if ($status === 300) {
            return DeliveryResult::permanent(
                errorCode: FormErrorCode::SalesforceAmbiguousExternalId->value,
                errorMessage: 'Multiple Salesforce records matched the external ID value.',
                httpStatus: 300,
                latencyMs: $latencyMs,
                responseHeaders: $filteredHeaders,
                responseExcerpt: $this->scrubExcerpt($response, $scrubValues),
            );
        }

        if ($status === 403 && $this->extractSalesforceErrorCode($response) === 'REQUEST_LIMIT_EXCEEDED') {
            return new DeliveryResult(
                outcome: AttemptOutcome::RateLimited,
                httpStatus: 403,
                latencyMs: $latencyMs,
                retryAfterSeconds: self::USAGE_PAUSE_SECONDS,
                errorCode: 'salesforce_request_limit_exceeded',
                errorMessage: 'Salesforce API request limit exceeded; deferred for retry.',
                responseHeaders: $filteredHeaders,
                responseExcerpt: $this->scrubExcerpt($response, $scrubValues),
            );
        }

        if ($status === 400 || $status === 403 || $status === 404) {
            $sfCode = $this->extractSalesforceErrorCode($response);
            $errorCode = $sfCode !== null && preg_match('/^[A-Z0-9_]{1,48}\z/', $sfCode) === 1
                ? 'salesforce_'.strtolower($sfCode)
                : match ($status) {
                    404 => 'salesforce_not_found',
                    403 => 'salesforce_forbidden',
                    default => 'salesforce_bad_request',
                };

            return DeliveryResult::permanent(
                errorCode: $errorCode,
                errorMessage: $this->scrubErrorMessage($response, $scrubValues, "Salesforce rejected request with HTTP {$status}."),
                httpStatus: $status,
                latencyMs: $latencyMs,
                responseHeaders: $filteredHeaders,
                responseExcerpt: $this->scrubExcerpt($response, $scrubValues),
            );
        }

        $classified = $this->classifier->classifyResponse($response, $latencyMs, $scrubValues);

        return new DeliveryResult(
            outcome: $classified->outcome,
            httpStatus: $classified->httpStatus,
            latencyMs: $classified->latencyMs,
            externalId: $classified->externalId,
            retryAfterSeconds: $classified->retryAfterSeconds,
            errorCode: $classified->errorCode,
            errorMessage: $classified->errorMessage !== null ? Redactor::scrub($classified->errorMessage, $scrubValues) : null,
            responseHeaders: $classified->responseHeaders,
            responseExcerpt: $classified->responseExcerpt !== null ? Redactor::scrub($classified->responseExcerpt, $scrubValues) : null,
            disableEndpoint: $classified->disableEndpoint,
            outcomeUncertain: $classified->outcomeUncertain,
            disableReason: $classified->disableReason,
        );
    }

    private function handleUnauthorized(
        DeliveryContext $context,
        ConnectionCredentials $credentials,
        string $method,
        string $url,
        string $body,
        ?string $externalIdFallback,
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

            return DeliveryResult::permanent('auth_failed', 'Salesforce rejected authentication token.', 401, $latencyMs);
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

            return DeliveryResult::permanent('auth_failed', 'Failed to refresh Salesforce authentication token.', 401, $latencyMs);
        }

        return $this->executeWithCredentials(
            context: $context,
            credentials: $newCredentials,
            method: $method,
            url: $url,
            body: $body,
            externalIdFallback: $externalIdFallback,
            startNs: $startNs,
            allowRefreshRetry: false,
        );
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function sendRequest(
        DeliveryContext $context,
        #[SensitiveParameter] string $token,
        string $method,
        string $url,
        array $headers,
        string $body,
    ): Response {
        $bundle = $this->httpFactory->create(
            url: $url,
            timeoutSeconds: $context->endpoint->timeoutSeconds,
            connectTimeoutSeconds: $context->endpoint->connectTimeoutSeconds,
            options: [
                'allow_http' => false,
                'allow_private_networks' => false,
                'allowed_ports' => [443],
                'allowed_hosts' => self::ALLOWED_INSTANCE_HOSTS,
                'max_response_bytes' => 2_097_152,
            ],
        );

        $headers['Authorization'] = "Bearer {$token}";

        return $bundle['client']
            ->withHeaders($headers)
            ->withBody($body, 'application/json')
            ->send($method, $bundle['safe']['url']);
    }

    private function recordApiUsage(DeliveryContext $context, ConnectionCredentials $credentials, ?string $header): void
    {
        $parsed = self::parseLimitInfo($header);
        if ($parsed === null) {
            return;
        }

        $now = CarbonImmutable::now('UTC');
        $pauseRatio = $this->readFloatConfig(
            'form-builder.integrations.drivers.salesforce.pause_at_usage_ratio',
            self::DEFAULT_PAUSE_USAGE_RATIO,
        );
        $newRatio = $parsed['limit'] > 0 ? ((float) $parsed['used'] / (float) $parsed['limit']) : 0.0;
        $isNowPaused = $parsed['limit'] > 0 && $newRatio >= $pauseRatio;

        try {
            $connection = $context->endpoint->connectionKey !== null
                ? $this->connectionManager->resolveModel($context->endpoint->connectionKey, $context->delivery->tenant_id)
                : FormDestinationConnection::query()->find($credentials->connectionId);

            if (! $connection instanceof FormDestinationConnection) {
                return;
            }

            $meta = is_array($connection->meta) ? $connection->meta : [];
            $previousUsage = is_array($meta['api_usage'] ?? null) ? $meta['api_usage'] : null;
            $previousRatio = ($previousUsage !== null && is_numeric($previousUsage['used'] ?? null) && is_numeric($previousUsage['limit'] ?? null) && (float) $previousUsage['limit'] > 0.0)
                ? ((float) $previousUsage['used'] / (float) $previousUsage['limit'])
                : 0.0;
            $wasPaused = $previousRatio >= $pauseRatio;

            // Throttle telemetry writes unless pause threshold is crossed or 60s elapsed.
            $elapsed = $this->secondsSince($previousUsage['updated_at'] ?? null, $now);
            $crossedThreshold = $wasPaused !== $isNowPaused;
            if (! $crossedThreshold && $elapsed !== null && $elapsed < 60) {
                return;
            }

            $meta['api_usage'] = [
                'used' => $parsed['used'],
                'limit' => $parsed['limit'],
                'updated_at' => $now->toIso8601ZuluString(),
            ];
            $connection->meta = $meta;
            $connection->save();

            // Clear half-open probe locks once fresh limit info has been persisted.
            $this->forgetUsageProbeKeys($connection->id);

            if (! $wasPaused && $isNowPaused) {
                $this->logWarning('form_builder.salesforce.api_usage_paused', [
                    'connection_id' => $connection->id,
                    'used' => $parsed['used'],
                    'limit' => $parsed['limit'],
                    'ratio' => round($newRatio, 4),
                    'pause_ratio' => $pauseRatio,
                ]);
            }
        } catch (Throwable $exception) {
            // Usage telemetry persistence must never fail the delivery attempt itself.
            $this->logWarning('form_builder.salesforce.api_usage_persist_failed', [
                'connection_id' => $credentials->connectionId,
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function isUsagePaused(array $meta, ?string $connectionId = null): bool
    {
        $usage = $meta['api_usage'] ?? null;
        if (! is_array($usage) || ! is_numeric($usage['used'] ?? null) || ! is_numeric($usage['limit'] ?? null)) {
            return false;
        }

        $limit = (float) $usage['limit'];
        if ($limit <= 0.0) {
            return false;
        }

        $pauseRatio = $this->readFloatConfig(
            'form-builder.integrations.drivers.salesforce.pause_at_usage_ratio',
            self::DEFAULT_PAUSE_USAGE_RATIO,
        );

        if (((float) $usage['used'] / $limit) < $pauseRatio) {
            return false;
        }

        $elapsed = $this->secondsSince($usage['updated_at'] ?? null, CarbonImmutable::now('UTC'));
        if ($elapsed !== null && $elapsed >= self::USAGE_PAUSE_SECONDS && $connectionId !== null && $connectionId !== '') {
            $container = IlluminateContainer::getInstance();
            if ($container->bound('cache')) {
                try {
                    $cache = Cache::store();
                    // Consume a probe permit already granted by EndpointHealthTracker::admit().
                    if ($cache->pull(EndpointHealthTracker::salesforceUsageProbePendingKey($connectionId)) === '1') {
                        return false;
                    }

                    // Otherwise gate direct attempt() callers with the same atomic probe lock.
                    if ($cache->add(EndpointHealthTracker::salesforceUsageProbeCacheKey($connectionId), '1', self::USAGE_PAUSE_SECONDS)) {
                        return false;
                    }
                } catch (Throwable $exception) {
                    $this->logWarning('form_builder.salesforce.api_usage_probe_cache_failed', [
                        'connection_id' => $connectionId,
                        'exception' => $exception::class,
                    ]);
                }
            }
        }

        return true;
    }

    private function secondsSince(mixed $timestamp, CarbonImmutable $now): ?int
    {
        if (! is_string($timestamp) || trim($timestamp) === '') {
            return null;
        }

        try {
            return $now->getTimestamp() - CarbonImmutable::parse($timestamp, 'UTC')->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    private function forgetUsageProbeKeys(string $connectionId): void
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('cache')) {
            return;
        }

        try {
            $cache = Cache::store();
            $cache->forget(EndpointHealthTracker::salesforceUsageProbeCacheKey($connectionId));
            $cache->forget(EndpointHealthTracker::salesforceUsageProbePendingKey($connectionId));
        } catch (Throwable) {
            // Probe keys expire naturally after USAGE_PAUSE_SECONDS.
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        try {
            $container = IlluminateContainer::getInstance();
            if ($container->bound('log')) {
                Log::warning($message, $context);
            }
        } catch (Throwable) {
            // Logging failures must never fail delivery attempts.
        }
    }

    private function extractSalesforceErrorCode(Response $response): ?string
    {
        $json = $response->json();
        if (! is_array($json)) {
            return null;
        }

        if (is_array($json[0] ?? null) && is_string($json[0]['errorCode'] ?? null)) {
            return trim($json[0]['errorCode']);
        }

        if (is_string($json['errorCode'] ?? null)) {
            return trim($json['errorCode']);
        }

        return null;
    }

    /**
     * @param  list<string>  $scrubValues
     */
    private function scrubErrorMessage(Response $response, array $scrubValues, string $fallback): string
    {
        $json = $response->json();
        $raw = '';
        if (is_array($json) && is_array($json[0] ?? null) && is_string($json[0]['message'] ?? null)) {
            $raw = $json[0]['message'];
        } elseif (is_array($json) && is_string($json['message'] ?? null)) {
            $raw = $json['message'];
        } else {
            $raw = $response->body();
        }

        if (trim($raw) === '') {
            return $fallback;
        }

        return mb_substr(Redactor::scrub($raw, $scrubValues), 0, 500, 'UTF-8');
    }

    /**
     * @param  list<string>  $scrubValues
     */
    private function scrubExcerpt(Response $response, array $scrubValues): ?string
    {
        $excerpt = $this->classifier->truncateExcerpt($response->body());
        if ($excerpt === null) {
            return null;
        }

        return Redactor::scrub($excerpt, $scrubValues);
    }

    private function resolveApiVersion(EndpointConfig $config): string
    {
        $override = $config->stringOption('api_version');
        if ($override !== null) {
            return $override;
        }

        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_API_VERSION;
        }

        $configured = $container->make('config')->get('form-builder.integrations.drivers.salesforce.api_version', self::DEFAULT_API_VERSION);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_API_VERSION;
    }

    private function readFloatConfig(string $key, float $default): float
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_float($value) || is_int($value) ? (float) $value : (is_numeric($value) ? (float) $value : $default);
    }

    private static function normalizeExternalId(mixed $value): ?string
    {
        if ($value === null || is_bool($value) || is_array($value) || is_object($value)) {
            return null;
        }

        $text = (string) $value;

        return trim($text) !== '' ? $text : null;
    }
}
