<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Drivers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\OutboundDestinationContract;
use Eidos\Forms\Destinations\DeliveryContext;
use Eidos\Forms\Destinations\DeliveryResponseClassifier;
use Eidos\Forms\Destinations\DeliveryResult;
use Eidos\Forms\Destinations\DeliverySnapshot;
use Eidos\Forms\Destinations\DestinationEvent;
use Eidos\Forms\Destinations\DestinationHttpClientFactory;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Destinations\EndpointConfig;
use Eidos\Forms\Destinations\IdempotencyStrategy;
use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Eidos\Forms\Destinations\OutgoingDelivery;
use Eidos\Forms\Exceptions\InvalidDestinationConfigException;
use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Webhooks\WebhookSignature;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Throwable;

final class OutboundWebhookDriver implements OutboundDestinationContract
{
    public const USER_AGENT = 'FormBuilder-Webhooks/2.0';

    /** @var list<string> */
    private const PROTECTED_HEADERS = [
        'host',
        'content-length',
        'transfer-encoding',
        'connection',
        'proxy-authorization',
        'x-form-builder-signature',
        'x-form-builder-timestamp',
        'x-form-builder-delivery',
        'x-form-builder-event',
        'idempotency-key',
    ];

    public function __construct(
        private readonly DestinationHttpClientFactory $httpFactory,
        private readonly DeliveryResponseClassifier $classifier,
    ) {}

    public function driver(): string
    {
        return 'webhook';
    }

    public function validateConfig(EndpointConfig $config): void
    {
        if ($config->url === null || trim($config->url) === '') {
            throw new InvalidDestinationConfigException("Webhook endpoint [{$config->key}] requires a URL.");
        }

        try {
            $this->httpFactory->validateUrl($config->url, $this->guardOptions($config));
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
        $deliveryId = $payload->deliveryId ?? '';
        $envelope = $payload->toWebhookEnvelope($deliveryId, []);
        if ($payload->files !== []) {
            $envelope['_file_descriptors'] = $payload->files;
        }
        $body = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $headers = [
            ...$this->filterCustomHeaders($config->headers),
            'Content-Type' => 'application/json',
            'User-Agent' => self::USER_AGENT,
            'X-Form-Builder-Event' => $payload->event->value,
        ];

        $target = $config->url !== null ? DestinationHttpClientFactory::maskTarget($config->url) : '****';

        return new DeliverySnapshot(
            method: 'POST',
            target: $target,
            body: $body,
            headers: $headers,
            meta: [
                'event' => $payload->event->value,
                'payload_version' => DestinationPayloadSnapshot::PAYLOAD_VERSION,
            ],
            files: $payload->files,
        );
    }

    public function attempt(DeliveryContext $context): DeliveryResult
    {
        $url = $context->endpoint->url;
        if ($url === null || trim($url) === '') {
            return DeliveryResult::permanent('missing_url', 'Webhook endpoint URL is missing.');
        }

        $body = $this->regenerateFileUrlsIfPresent($context->snapshot, $context->delivery);
        $maxBytes = $this->readIntConfig('form-builder.integrations.webhooks.max_payload_bytes', 1_048_576);
        if (strlen($body) > $maxBytes) {
            return DeliveryResult::permanent(
                errorCode: FormErrorCode::PayloadTooLarge->value,
                errorMessage: "Webhook payload exceeds maximum of {$maxBytes} bytes.",
            );
        }

        $timestamp = time();
        $signatureHeaderName = $this->readStringConfig('form-builder.integrations.webhooks.signature_header', WebhookSignature::HEADER);

        $headers = [
            ...$this->filterCustomHeaders($context->snapshot->headers),
            ...$this->filterCustomHeaders($context->endpoint->headers),
            'Content-Type' => 'application/json',
            'User-Agent' => self::USER_AGENT,
            'X-Form-Builder-Delivery' => $context->delivery->id,
            'X-Form-Builder-Event' => $context->delivery->event,
            WebhookSignature::TIMESTAMP_HEADER => (string) $timestamp,
            'Idempotency-Key' => $context->delivery->idempotency_key,
        ];

        if ($context->endpoint->secret !== null && $context->endpoint->secret !== '') {
            $headers[$signatureHeaderName] = WebhookSignature::sign(
                payload: $body,
                timestamp: $timestamp,
                secret: $context->endpoint->secret,
                previousSecret: $context->endpoint->previousSecret,
                previousExpiresAt: $context->endpoint->previousSecretExpiresAt,
                now: CarbonImmutable::createFromTimestampUTC($timestamp),
            );
        }

        $method = $context->snapshot->method !== '' ? strtoupper($context->snapshot->method) : 'POST';
        $targetUrl = $url;

        if ($context->endpoint->beforeSend !== null) {
            $outgoing = new OutgoingDelivery(
                method: $method,
                url: $targetUrl,
                headers: $headers,
                body: $body,
                deliveryId: $context->delivery->id,
                endpointKey: $context->endpoint->key,
                driver: $this->driver(),
                event: DestinationEvent::tryFrom($context->delivery->event)
                    ?? DestinationEvent::SubmissionCreated,
            );
            $mutated = ($context->endpoint->beforeSend)($outgoing);
            $method = strtoupper($mutated->method);
            $targetUrl = $mutated->url;
            $headers = $mutated->headers;
            $body = $mutated->body;
        }

        $startNs = hrtime(true);

        try {
            $bundle = $this->httpFactory->create(
                url: $targetUrl,
                timeoutSeconds: $context->endpoint->timeoutSeconds,
                connectTimeoutSeconds: $context->endpoint->connectTimeoutSeconds,
                options: $this->guardOptions($context->endpoint),
            );
        } catch (WebhookSecurityException $exception) {
            $isBlocked = $exception->errorCode === FormErrorCode::WebhookSecurityError->value;

            return DeliveryResult::permanent(
                errorCode: $exception->errorCode,
                errorMessage: $exception->getMessage(),
                disableEndpoint: $isBlocked,
                disableReason: $isBlocked ? 'ssrf_blocked' : null,
            );
        }

        try {
            $response = $bundle['client']
                ->withHeaders($headers)
                ->withBody($body, 'application/json')
                ->send($method, $bundle['safe']['url']);

            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

            return $this->classifier->classifyResponse($response, $latencyMs, $context->scrubStrings);
        } catch (Throwable $exception) {
            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

            return $this->classifier->classifyException($exception, $latencyMs);
        }
    }

    public function idempotency(): IdempotencyStrategy
    {
        return IdempotencyStrategy::Header;
    }

    private function regenerateFileUrlsIfPresent(DeliverySnapshot $snapshot, ?FormWebhookDelivery $delivery = null): string
    {
        $decoded = $snapshot->decodedBody();
        if ($decoded === []) {
            return $snapshot->body;
        }

        $hasEmbeddedDescriptors = array_key_exists('_file_descriptors', $decoded);
        $descriptors = $snapshot->files;

        if ($descriptors === [] && is_array($decoded['_file_descriptors'] ?? null)) {
            /** @var list<array{field: string, index: int, disk: string, path: string, name: string, mime: string, size: int}> $embedded */
            $embedded = array_values(array_filter(
                $decoded['_file_descriptors'],
                static fn (mixed $item): bool => is_array($item) && isset($item['disk'], $item['path']),
            ));
            $descriptors = $embedded;
        }

        if ($descriptors === [] && ! $hasEmbeddedDescriptors) {
            return $snapshot->body;
        }

        // Never leak internal storage disk/path descriptors onto the wire.
        unset($decoded['_file_descriptors']);

        if ($descriptors !== []) {
            $ttlMinutes = max(1, $this->readIntConfig('form-builder.integrations.webhooks.file_url_ttl_minutes', 1440));
            $expiresAt = CarbonImmutable::now('UTC')->addMinutes($ttlMinutes);
            $rawSubmission = $decoded['submission'] ?? null;
            $submissionId = is_array($rawSubmission) ? $this->nonEmptyString($rawSubmission['id'] ?? null) : null;
            $submissionId ??= $this->nonEmptyString($delivery?->submission_id);
            $tenantId = $this->nonEmptyString($decoded['tenant_id'] ?? null)
                ?? $this->nonEmptyString($delivery?->tenant_id);
            $resolvedFiles = [];

            foreach ($descriptors as $file) {
                $url = $this->buildFileUrl($file, $expiresAt, $submissionId, $tenantId);
                $resolvedFiles[] = [
                    'field' => $file['field'],
                    'index' => $file['index'],
                    'name' => $file['name'],
                    'mime' => $file['mime'],
                    'size' => $file['size'],
                    'url' => $url,
                    'url_expires_at' => $expiresAt->toIso8601ZuluString(),
                ];
            }

            $decoded['files'] = $resolvedFiles;
        }

        return json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array{field: string, index: int, disk: string, path: string, name: string, mime: string, size: int}  $file
     */
    private function buildFileUrl(
        array $file,
        CarbonImmutable $expiresAt,
        ?string $submissionId = null,
        ?string $tenantId = null,
    ): string {
        $container = IlluminateContainer::getInstance();

        try {
            $token = $file['path'] !== ''
                ? rtrim(strtr(base64_encode($file['disk'].'|'.$file['path']), '+/', '-_'), '=')
                : '';

            if ($container->bound('url') && $token !== '') {
                $parameters = ['token' => $token];
                if ($submissionId !== null && $submissionId !== '') {
                    $parameters['submission_id'] = $submissionId;
                }
                if ($tenantId !== null && $tenantId !== '') {
                    $parameters['tenant_id'] = $tenantId;
                }

                return URL::temporarySignedRoute('form-builder.files.download', $expiresAt, $parameters);
            }
        } catch (Throwable) {
            // Fall back to storage temporaryUrl when the named package route is not registered.
        }

        try {
            return Storage::disk($file['disk'])->temporaryUrl($file['path'], $expiresAt);
        } catch (Throwable) {
            return '';
        }
    }

    private function nonEmptyString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function filterCustomHeaders(array $headers): array
    {
        $filtered = [];

        foreach ($headers as $name => $value) {
            if (preg_match('/[\r\n\0]/', $name) === 1 || preg_match('/[\r\n\0]/', $value) === 1) {
                continue;
            }

            if (in_array(strtolower($name), self::PROTECTED_HEADERS, true)) {
                continue;
            }

            $filtered[$name] = $value;
        }

        return $filtered;
    }

    /**
     * @return array<string, mixed>
     */
    private function guardOptions(EndpointConfig $config): array
    {
        $options = [];
        foreach (['allow_http', 'allow_private_networks', 'allowed_hosts', 'blocked_cidrs', 'allowed_ports'] as $key) {
            if (array_key_exists($key, $config->options)) {
                $options[$key] = $config->options[$key];
            }
        }

        return $options;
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

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
