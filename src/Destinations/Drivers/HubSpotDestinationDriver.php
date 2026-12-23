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
use Eidos\Forms\Destinations\IdempotencyStrategy;
use Eidos\Forms\Destinations\Mapping\Map;
use Eidos\Forms\Destinations\Mapping\MappingEvaluator;
use Eidos\Forms\Destinations\OutgoingDelivery;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Redactor;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use SensitiveParameter;
use stdClass;
use Throwable;

final class HubSpotDestinationDriver implements OutboundDestinationContract
{
    public const string DEFAULT_BASE_URL = 'https://api.hubapi.com';

    public const string DEFAULT_API_VERSION = '2026-09';

    public const string DEFAULT_PATH_TEMPLATE = '/crm/objects/{version}/{object}/batch/upsert';

    public const string DEFAULT_CREATE_PATH_TEMPLATE = '/crm/objects/{version}/{object}';

    public const int MAX_PROPERTY_CHARS = 65_536;

    /** @var list<string> */
    public const array DEFAULT_ALLOWED_HOSTS = ['api.hubapi.com', '*.hubapi.com'];

    private const string OBJECT_NAME_PATTERN = '/^[A-Za-z0-9_.\-]{1,64}\z/';

    private const string API_VERSION_PATTERN = '/^[A-Za-z0-9.\-]{1,32}\z/';

    private const string PROPERTY_NAME_PATTERN = '/^[A-Za-z0-9_]{1,100}\z/';

    public function __construct(
        private readonly DestinationHttpClientFactory $httpFactory,
        private readonly DeliveryResponseClassifier $classifier,
        private readonly ConnectionManager $connectionManager,
        private readonly MappingEvaluator $mappingEvaluator = new MappingEvaluator,
    ) {}

    public function driver(): string
    {
        return 'hubspot';
    }

    public function validateConfig(EndpointConfig $config): void
    {
        $object = $config->stringOption('object');
        if ($object === null || preg_match(self::OBJECT_NAME_PATTERN, $object) !== 1) {
            throw new InvalidDestinationConfigException("HubSpot endpoint [{$config->key}] requires a valid object name.");
        }

        if ($config->connectionKey === null || trim($config->connectionKey) === '') {
            throw new InvalidDestinationConfigException("HubSpot endpoint [{$config->key}] requires a HubSpot connection key.");
        }

        $createOnly = $config->boolOption('create_only', false);
        $allowDuplicates = $config->boolOption('allow_duplicates', false);
        $idProperty = $config->stringOption('id_property');

        if (! $createOnly && $idProperty === null) {
            throw new InvalidDestinationConfigException(
                "HubSpot endpoint [{$config->key}] requires idProperty() unless createOnly()->allowDuplicates() is enabled.",
                errorCode: FormErrorCode::MissingIdValue->value,
            );
        }

        if ($createOnly && ! $allowDuplicates) {
            throw new InvalidDestinationConfigException(
                "HubSpot endpoint [{$config->key}] with createOnly() requires allowDuplicates(true).",
            );
        }

        if ($idProperty !== null && preg_match(self::PROPERTY_NAME_PATTERN, $idProperty) !== 1) {
            throw new InvalidDestinationConfigException("HubSpot endpoint [{$config->key}] has an invalid id_property name.");
        }

        $apiVersion = $this->resolveApiVersion($config);
        if (preg_match(self::API_VERSION_PATTERN, $apiVersion) !== 1) {
            throw new InvalidDestinationConfigException("HubSpot endpoint [{$config->key}] has an invalid api_version.");
        }

        $pathTemplate = $this->resolvePathTemplate($config, $createOnly);
        if (
            ! str_starts_with($pathTemplate, '/')
            || str_contains($pathTemplate, '..')
            || str_contains($pathTemplate, '://')
            || preg_match('/[\r\n\0]/', $pathTemplate) === 1
        ) {
            throw new InvalidDestinationConfigException("HubSpot endpoint [{$config->key}] has an invalid path_template.");
        }

        $baseUrl = $this->resolveBaseUrl($config);
        try {
            $this->httpFactory->validateUrl($baseUrl, $this->ssrfOptions());
        } catch (WebhookSecurityException $exception) {
            throw new InvalidDestinationConfigException(
                $exception->getMessage(),
                errorCode: $exception->errorCode,
                previous: $exception,
            );
        }
    }

    public function buildSnapshot(DestinationPayloadSnapshot $payload, EndpointConfig $config): DeliverySnapshot
    {
        $object = $config->stringOption('object', 'contacts') ?? 'contacts';
        $createOnly = $config->boolOption('create_only', false);
        $skipEmpty = $config->boolOption('skip_empty', true);
        $idProperty = $config->stringOption('id_property');

        $rawMapping = $config->option('mapping', []);
        $properties = [];
        if (is_array($rawMapping)) {
            /** @var array<string, Map|string> $typedMapping */
            $typedMapping = [];
            foreach ($rawMapping as $target => $entry) {
                if (is_string($target) && ($entry instanceof Map || is_string($entry))) {
                    $typedMapping[$target] = $entry;
                }
            }
            $evaluated = $this->mappingEvaluator->evaluate($typedMapping, $payload, skipEmpty: $skipEmpty);
            foreach ($evaluated as $property => $value) {
                $normalized = self::normalizePropertyValue($value);
                if ($skipEmpty && $normalized === '') {
                    continue;
                }
                $properties[$property] = $normalized;
            }
        }

        $idValue = null;
        if (! $createOnly) {
            $idMapping = $config->option('id_mapping');
            if ($idMapping instanceof Map || is_string($idMapping)) {
                $rawId = $this->mappingEvaluator->evaluateEntry($idMapping, $payload);
                $idValue = self::normalizeIdValue($rawId);
            } elseif ($idProperty !== null && array_key_exists($idProperty, $properties)) {
                $idValue = self::normalizeIdValue($properties[$idProperty]);
            }
        }

        $url = $this->buildTargetUrl($config, $object, $createOnly);

        $body = $createOnly
            ? [
                'properties' => $properties === [] ? new stdClass : $properties,
            ]
            : [
                'inputs' => [[
                    'idProperty' => $idProperty,
                    'id' => $idValue,
                    'properties' => $properties === [] ? new stdClass : $properties,
                ]],
            ];

        return new DeliverySnapshot(
            method: 'POST',
            target: DestinationHttpClientFactory::maskTarget($url),
            body: json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            headers: [
                'Content-Type' => 'application/json',
                'User-Agent' => OutboundWebhookDriver::USER_AGENT,
            ],
            meta: [
                'object' => $object,
                'id_property' => $idProperty,
                'create_only' => $createOnly,
            ],
        );
    }

    public function attempt(DeliveryContext $context): DeliveryResult
    {
        $decoded = $context->snapshot->decodedBody();
        $meta = $context->snapshot->meta;
        $object = is_string($meta['object'] ?? null) && $meta['object'] !== ''
            ? $meta['object']
            : ($context->endpoint->stringOption('object') ?? '');
        $createOnly = ($meta['create_only'] ?? $context->endpoint->boolOption('create_only', false)) === true;

        if ($object === '' || preg_match(self::OBJECT_NAME_PATTERN, $object) !== 1) {
            return DeliveryResult::permanent(
                FormErrorCode::InvalidDestinationConfig->value,
                'HubSpot destination requires a valid object name.',
            );
        }

        if (! $createOnly) {
            $firstInput = is_array($decoded['inputs'] ?? null) ? ($decoded['inputs'][0] ?? null) : null;
            $idProperty = is_array($firstInput) && is_string($firstInput['idProperty'] ?? null)
                ? trim($firstInput['idProperty'])
                : ($context->endpoint->stringOption('id_property') ?? '');
            $idValue = is_array($firstInput) ? self::normalizeIdValue($firstInput['id'] ?? null) : null;

            if ($idProperty === '' || $idValue === null || $idValue === '') {
                return DeliveryResult::permanent(
                    FormErrorCode::MissingIdValue->value,
                    'HubSpot upsert requires a non-empty id value for idProperty.',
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
            return DeliveryResult::permanent('auth_failed', 'HubSpot connection access token is unavailable.');
        }

        $url = $this->buildTargetUrl($context->endpoint, $object, $createOnly);
        $body = $context->snapshot->body;
        $startNs = hrtime(true);
        $scrubValues = [$credentials->accessToken, ...$context->scrubStrings];

        try {
            return $this->executeWithCredentials(
                context: $context,
                credentials: $credentials,
                url: $url,
                body: $body,
                createOnly: $createOnly,
                startNs: $startNs,
                allowRefreshRetry: $credentials->authType === 'oauth',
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
     * Detect the HubSpot partial-upsert caveat: `idProperty=email` combined with conditional `when()` mapping.
     */
    public static function hasConditionalEmailPartialUpsertWarning(EndpointConfig $config): bool
    {
        if (strtolower($config->stringOption('id_property') ?? '') !== 'email') {
            return false;
        }

        $rawMapping = $config->option('mapping', []);
        if (! is_array($rawMapping)) {
            return false;
        }

        foreach ($rawMapping as $entry) {
            if ($entry instanceof Map && $entry->getWhenAst() !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compute seconds remaining until the next UTC midnight, capped at `retry.max_window_hours`.
     */
    public static function secondsUntilUtcMidnight(?CarbonImmutable $now = null, int $maxWindowHours = 72): int
    {
        $current = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');
        $nextMidnight = $current->addDay()->startOfDay();
        $seconds = max(1, $nextMidnight->getTimestamp() - $current->getTimestamp());
        $cap = max(1, $maxWindowHours) * 3600;

        return min($seconds, $cap);
    }

    private function executeWithCredentials(
        DeliveryContext $context,
        ConnectionCredentials $credentials,
        string $url,
        string $body,
        bool $createOnly,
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

        $method = 'POST';
        $targetUrl = $url;
        $requestBody = $body;

        if ($context->endpoint->beforeSend !== null) {
            $outgoing = new OutgoingDelivery(
                method: $method,
                url: $targetUrl,
                headers: $headers,
                body: $requestBody,
                deliveryId: $context->delivery->id,
                endpointKey: $context->endpoint->key,
                driver: $this->driver(),
                event: DestinationEvent::tryFrom($context->delivery->event) ?? DestinationEvent::SubmissionCreated,
            );
            $mutated = ($context->endpoint->beforeSend)($outgoing);
            $method = strtoupper($mutated->method);
            $targetUrl = $mutated->url;
            $headers = $mutated->headers;
            $requestBody = $mutated->body;
        }

        $response = $this->sendRequest($context, $token, $method, $targetUrl, $headers, $requestBody);
        $status = $response->status();

        if ($status === 401) {
            return $this->handleUnauthorized(
                context: $context,
                credentials: $credentials,
                url: $url,
                body: $body,
                createOnly: $createOnly,
                startNs: $startNs,
                allowRefreshRetry: $allowRefreshRetry,
            );
        }

        $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

        if ($response->successful()) {
            $externalId = $this->extractExternalId($response, $createOnly);
            $result = $this->classifier->classifyResponse($response, $latencyMs, $scrubValues, $externalId);

            return new DeliveryResult(
                outcome: $result->outcome,
                httpStatus: $result->httpStatus,
                latencyMs: $result->latencyMs,
                externalId: $result->externalId,
                retryAfterSeconds: $result->retryAfterSeconds,
                errorCode: $result->errorCode,
                errorMessage: $result->errorMessage !== null ? Redactor::scrub($result->errorMessage, $scrubValues) : null,
                responseHeaders: $result->responseHeaders,
                responseExcerpt: $result->responseExcerpt !== null ? Redactor::scrub($result->responseExcerpt, $scrubValues) : null,
                disableEndpoint: $result->disableEndpoint,
                outcomeUncertain: $result->outcomeUncertain,
                disableReason: $result->disableReason,
            );
        }

        if ($status === 403) {
            $connection = $context->endpoint->connectionKey !== null
                ? $this->connectionManager->resolveModel($context->endpoint->connectionKey, $context->delivery->tenant_id)
                : null;
            if ($connection !== null) {
                $this->connectionManager->markNeedsReauth($connection, 'hubspot_forbidden');
            }

            return DeliveryResult::permanent(
                errorCode: 'hubspot_forbidden',
                errorMessage: $this->scrubErrorMessage($response, $scrubValues, 'HubSpot rejected request due to missing scope or permissions.'),
                httpStatus: 403,
                latencyMs: $latencyMs,
                responseHeaders: $this->classifier->filterHeaders($response),
                responseExcerpt: $this->scrubExcerpt($response, $scrubValues),
            );
        }

        if ($status === 429) {
            return $this->classifyRateLimit($response, $latencyMs, $scrubValues);
        }

        if ($status === 400 || $status === 409) {
            $errorCode = $this->resolveHubSpotErrorCode($response, $status);

            return DeliveryResult::permanent(
                errorCode: $errorCode,
                errorMessage: $this->scrubErrorMessage($response, $scrubValues, "HubSpot rejected payload with HTTP {$status}."),
                httpStatus: $status,
                latencyMs: $latencyMs,
                responseHeaders: $this->classifier->filterHeaders($response),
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
        string $url,
        string $body,
        bool $createOnly,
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

            return DeliveryResult::permanent('auth_failed', 'HubSpot rejected authentication token.', 401, $latencyMs);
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

            return DeliveryResult::permanent('auth_failed', 'Failed to refresh HubSpot authentication token.', 401, $latencyMs);
        }

        return $this->executeWithCredentials(
            context: $context,
            credentials: $newCredentials,
            url: $url,
            body: $body,
            createOnly: $createOnly,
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
                ...$this->ssrfOptions(),
                'max_response_bytes' => 2_097_152,
            ],
        );

        $headers['Authorization'] = "Bearer {$token}";

        return $bundle['client']
            ->withHeaders($headers)
            ->withBody($body, 'application/json')
            ->send($method, $bundle['safe']['url']);
    }

    /**
     * @param  list<string>  $scrubValues
     */
    private function classifyRateLimit(Response $response, int $latencyMs, array $scrubValues): DeliveryResult
    {
        $json = $response->json();
        $policyName = is_array($json) && is_string($json['policyName'] ?? null)
            ? strtoupper(trim($json['policyName']))
            : '';

        if ($policyName === 'DAILY' || str_starts_with($policyName, 'DAILY_')) {
            $maxWindowHours = max(1, $this->readIntConfig('form-builder.integrations.retry.max_window_hours', 72));
            $untilMidnight = self::secondsUntilUtcMidnight(maxWindowHours: $maxWindowHours);
            $headerRetryAfter = $this->classifier->parseRetryAfter($response->header('Retry-After'));
            $capSeconds = $maxWindowHours * 3600;
            $retryAfter = $headerRetryAfter !== null
                ? min(max($untilMidnight, $headerRetryAfter), $capSeconds)
                : $untilMidnight;

            return new DeliveryResult(
                outcome: AttemptOutcome::RateLimited,
                httpStatus: 429,
                latencyMs: max(0, $latencyMs),
                retryAfterSeconds: $retryAfter,
                errorCode: 'hubspot_daily_limit',
                errorMessage: 'HubSpot daily API rate limit reached; deferred until UTC midnight.',
                responseHeaders: $this->classifier->filterHeaders($response),
                responseExcerpt: $this->scrubExcerpt($response, $scrubValues),
            );
        }

        $classified = $this->classifier->classifyResponse($response, $latencyMs, $scrubValues);

        return new DeliveryResult(
            outcome: AttemptOutcome::RateLimited,
            httpStatus: 429,
            latencyMs: $classified->latencyMs,
            retryAfterSeconds: $classified->retryAfterSeconds,
            errorCode: $classified->errorCode,
            errorMessage: $classified->errorMessage !== null ? Redactor::scrub($classified->errorMessage, $scrubValues) : null,
            responseHeaders: $classified->responseHeaders,
            responseExcerpt: $classified->responseExcerpt !== null ? Redactor::scrub($classified->responseExcerpt, $scrubValues) : null,
        );
    }

    private function extractExternalId(Response $response, bool $createOnly): ?string
    {
        $raw = $createOnly ? $response->json('id') : $response->json('results.0.id');

        if (is_string($raw) && $raw !== '') {
            return mb_substr($raw, 0, 255, 'UTF-8');
        }

        if (is_int($raw)) {
            return (string) $raw;
        }

        return null;
    }

    private function resolveHubSpotErrorCode(Response $response, int $status): string
    {
        $json = $response->json();
        $category = is_array($json) && is_string($json['category'] ?? null)
            ? strtolower(trim($json['category']))
            : '';

        if ($category !== '' && preg_match('/^[a-z0-9_]{1,48}\z/', $category) === 1) {
            return 'hubspot_'.$category;
        }

        return $status === 409 ? 'hubspot_conflict' : 'hubspot_validation_error';
    }

    /**
     * @param  list<string>  $scrubValues
     */
    private function scrubErrorMessage(Response $response, array $scrubValues, string $fallback): string
    {
        $json = $response->json();
        $raw = is_array($json) && is_string($json['message'] ?? null) && trim($json['message']) !== ''
            ? $json['message']
            : $response->body();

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

    private function buildTargetUrl(EndpointConfig $config, string $object, bool $createOnly): string
    {
        $baseUrl = rtrim($this->resolveBaseUrl($config), '/');
        $version = $this->resolveApiVersion($config);
        $template = $this->resolvePathTemplate($config, $createOnly);
        $path = str_replace(
            ['{version}', '{object}'],
            [rawurlencode($version), rawurlencode($object)],
            $template,
        );

        return $baseUrl.$path;
    }

    private function resolveBaseUrl(EndpointConfig $config): string
    {
        $override = $config->stringOption('base_url');
        if ($override !== null) {
            return $override;
        }

        return $this->readStringConfig('form-builder.integrations.drivers.hubspot.base_url', self::DEFAULT_BASE_URL);
    }

    private function resolveApiVersion(EndpointConfig $config): string
    {
        $override = $config->stringOption('api_version');
        if ($override !== null) {
            return $override;
        }

        return $this->readStringConfig('form-builder.integrations.drivers.hubspot.api_version', self::DEFAULT_API_VERSION);
    }

    private function resolvePathTemplate(EndpointConfig $config, bool $createOnly): string
    {
        if ($createOnly) {
            return $config->stringOption('create_path_template')
                ?? $this->readStringConfig('form-builder.integrations.drivers.hubspot.create_path_template', self::DEFAULT_CREATE_PATH_TEMPLATE);
        }

        return $config->stringOption('path_template')
            ?? $this->readStringConfig('form-builder.integrations.drivers.hubspot.path_template', self::DEFAULT_PATH_TEMPLATE);
    }

    /**
     * @return array<string, mixed>
     */
    private function ssrfOptions(): array
    {
        $allowedHosts = self::DEFAULT_ALLOWED_HOSTS;
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.integrations.drivers.hubspot.allowed_hosts');
            if (is_array($configured) && $configured !== []) {
                $filtered = [];
                foreach ($configured as $host) {
                    if (is_string($host) && trim($host) !== '') {
                        $filtered[] = strtolower(trim($host));
                    }
                }
                if ($filtered !== []) {
                    $allowedHosts = $filtered;
                }
            }
        }

        return [
            'allow_http' => false,
            'allow_private_networks' => false,
            'allowed_ports' => [443],
            'allowed_hosts' => $allowedHosts,
        ];
    }

    private static function normalizePropertyValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $str = is_bool($item) ? ($item ? 'true' : 'false') : trim((string) $item);
                    if ($str !== '') {
                        $parts[] = $str;
                    }
                }
            }
            $text = implode(';', $parts);
        } else {
            $text = is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        if (mb_strlen($text, 'UTF-8') > self::MAX_PROPERTY_CHARS) {
            $text = mb_substr($text, 0, self::MAX_PROPERTY_CHARS, 'UTF-8');
        }

        return $text;
    }

    private static function normalizeIdValue(mixed $value): ?string
    {
        if ($value === null || is_bool($value) || is_array($value) || is_object($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function readIntConfig(string $key, int $default): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }

    private function readStringConfig(string $key, string $default): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $value = $container->make('config')->get($key, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }
}
