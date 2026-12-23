<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\PaymentGatewayContract;
use Eidos\Forms\Enums\PaymentStatus;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidWebhookSignatureException;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

/**
 * Zero-dependency Stripe PaymentIntent gateway using Laravel's Http facade
 * and native HMAC-SHA256 `Stripe-Signature` verification.
 */
final class StripeGateway implements PaymentGatewayContract
{
    private const string DEFAULT_BASE_URL = 'https://api.stripe.com/v1';

    /**
     * @param  list<string>  $webhookSecrets
     */
    public function __construct(
        #[SensitiveParameter]
        private readonly string $secret = '',
        private readonly string $publishableKey = '',
        #[SensitiveParameter]
        private readonly array $webhookSecrets = [],
        private readonly ?string $stripeVersion = null,
        private readonly int $webhookTolerance = 300,
        private readonly int $timeoutSeconds = 10,
        private readonly int $maxNetworkRetries = 2,
        private readonly string $baseUrl = self::DEFAULT_BASE_URL,
    ) {}

    public function name(): string
    {
        return 'stripe';
    }

    public function isLiveMode(): bool
    {
        return str_starts_with($this->secret, 'sk_live_') || str_starts_with($this->secret, 'rk_live_');
    }

    public function upsertIntent(PaymentAttempt $attempt, IntentRequest $request): GatewayIntent
    {
        if ($this->secret === '') {
            throw new FormBuilderException(
                'Payments are temporarily unavailable.',
                FormErrorCode::PaymentGatewayError->value,
                502,
            );
        }

        $isUpdate = $attempt->gatewayIntentId !== null
            && $attempt->gatewayIntentId !== ''
            && $attempt->status->isUpdatable();

        if ($isUpdate) {
            $intentId = (string) $attempt->gatewayIntentId;
            $idempotencyKey = "fb_pi_{$attempt->id}_u_{$request->amount}_{$request->currency}";
            $payload = [
                'amount' => $request->amount,
                'currency' => strtolower($request->currency),
            ];
            if ($request->description !== '') {
                $payload['description'] = $request->description;
            }

            $response = $this->post('/payment_intents/'.rawurlencode($intentId), $payload, $idempotencyKey, 'update_intent');

            return $this->mapIntent($response);
        }

        $idempotencyKey = "fb_pi_{$attempt->id}";
        $params = $request->extraParams;

        // Always re-apply protected security-critical parameters after intentParamsUsing().
        $params['amount'] = $request->amount;
        $params['currency'] = strtolower($request->currency);
        $params['automatic_payment_methods'] = [
            'enabled' => 'true',
            'allow_redirects' => $request->allowRedirects ? 'always' : 'never',
        ];
        $params['capture_method'] = $request->captureLater ? 'manual' : 'automatic';

        if ($request->description !== '') {
            $params['description'] = $request->description;
        }
        if ($request->receiptEmail !== null && $request->receiptEmail !== '') {
            $params['receipt_email'] = $request->receiptEmail;
        }
        if ($request->customerId !== null && $request->customerId !== '') {
            $params['customer'] = $request->customerId;
        }

        $existingMetadata = isset($params['metadata']) && is_array($params['metadata']) ? $params['metadata'] : [];
        $params['metadata'] = array_merge($existingMetadata, $request->metadata, [
            'fb_payment_id' => $attempt->id,
            'fb_form_key' => $attempt->formKey,
            'fb_tenant_id' => $attempt->tenantId !== null ? (string) $attempt->tenantId : '',
            'fb_context_hash' => $attempt->contextHash,
        ]);

        $response = $this->post('/payment_intents', $params, $idempotencyKey, 'create_intent');

        return $this->mapIntent($response);
    }

    public function retrieveIntent(string $intentId): GatewayIntent
    {
        if ($this->secret === '') {
            throw new FormBuilderException(
                'Payments are temporarily unavailable.',
                FormErrorCode::PaymentGatewayError->value,
                502,
            );
        }

        try {
            $response = $this->client()
                ->get(rtrim($this->baseUrl, '/').'/payment_intents/'.rawurlencode($intentId));
        } catch (ConnectionException $exception) {
            Log::warning('Stripe gateway request failed.', [
                'provider' => 'stripe',
                'operation' => 'retrieve_intent',
                'http_status' => null,
                'request_id' => null,
                'gateway_error_type' => null,
                'gateway_error_code' => null,
                'error_class' => $exception::class,
            ]);

            throw new FormBuilderException(
                'Payments are temporarily unavailable.',
                FormErrorCode::PaymentGatewayError->value,
                502,
            );
        }

        $data = $this->unwrapResponse($response, 'retrieve_intent');

        return $this->mapIntent($data);
    }

    public function cancelIntent(string $intentId, string $idempotencyKey): GatewayIntent
    {
        if ($this->secret === '') {
            throw new FormBuilderException(
                'Payments are temporarily unavailable.',
                FormErrorCode::PaymentGatewayError->value,
                502,
            );
        }

        $data = $this->post('/payment_intents/'.rawurlencode($intentId).'/cancel', [], $idempotencyKey, 'cancel_intent');

        return $this->mapIntent($data);
    }

    public function refund(string $intentId, ?int $amountMinor, string $idempotencyKey): GatewayRefund
    {
        if ($this->secret === '') {
            throw new FormBuilderException(
                'Payments are temporarily unavailable.',
                FormErrorCode::PaymentGatewayError->value,
                502,
            );
        }

        $params = ['payment_intent' => $intentId];
        if ($amountMinor !== null && $amountMinor > 0) {
            $params['amount'] = $amountMinor;
        }

        $data = $this->post('/refunds', $params, $idempotencyKey, 'refund');

        return new GatewayRefund(
            id: isset($data['id']) && is_string($data['id']) ? $data['id'] : '',
            intentId: $intentId,
            amount: isset($data['amount']) && is_numeric($data['amount']) ? (int) $data['amount'] : ($amountMinor ?? 0),
            currency: isset($data['currency']) && is_string($data['currency']) ? strtolower($data['currency']) : '',
            status: isset($data['status']) && is_string($data['status']) ? $data['status'] : 'succeeded',
        );
    }

    /**
     * Verify HMAC-SHA256 `Stripe-Signature` with multi-secret rotation and 300s tolerance.
     * Fails closed (HTTP 500) when `webhook_secrets` is empty.
     *
     * @throws InvalidWebhookSignatureException
     */
    public function parseWebhook(Request $request): GatewayEvent
    {
        $secrets = array_values(array_filter(
            array_map(static fn (string $s): string => trim($s), $this->webhookSecrets),
            static fn (string $s): bool => $s !== '',
        ));

        if ($secrets === []) {
            throw InvalidWebhookSignatureException::misconfigured(
                'Stripe webhook secrets are not configured; verification failed closed.'
            );
        }

        $signatureHeader = $request->header('Stripe-Signature');
        if (! is_string($signatureHeader) || trim($signatureHeader) === '') {
            throw InvalidWebhookSignatureException::invalidSignature('Missing Stripe-Signature header.');
        }

        $rawBody = $request->getContent();
        $parsedHeader = $this->parseSignatureHeader($signatureHeader);
        if ($parsedHeader === null) {
            throw InvalidWebhookSignatureException::invalidSignature('Malformed Stripe-Signature header.');
        }

        $timestamp = $parsedHeader['timestamp'];
        $signatures = $parsedHeader['v1'];

        if (abs(time() - $timestamp) > max(1, $this->webhookTolerance)) {
            throw InvalidWebhookSignatureException::invalidSignature('Webhook signature timestamp is outside tolerance.');
        }

        $signedPayload = "{$timestamp}.{$rawBody}";
        $verified = false;
        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha256', $signedPayload, $secret);
            foreach ($signatures as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    $verified = true;

                    break 2;
                }
            }
        }

        if (! $verified) {
            throw InvalidWebhookSignatureException::invalidSignature('Stripe webhook signature verification failed.');
        }

        try {
            $decoded = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw InvalidWebhookSignatureException::invalidSignature('Webhook payload is not valid JSON.');
        }

        if (! is_array($decoded)) {
            throw InvalidWebhookSignatureException::invalidSignature('Webhook payload must be a JSON object.');
        }

        $eventId = $decoded['id'] ?? null;
        $eventType = $decoded['type'] ?? null;
        if (! is_string($eventId) || $eventId === '' || ! is_string($eventType) || $eventType === '') {
            throw InvalidWebhookSignatureException::invalidSignature('Webhook payload is missing event id or type.');
        }

        $createdTs = isset($decoded['created']) && is_numeric($decoded['created']) ? (int) $decoded['created'] : time();
        $object = isset($decoded['data']) && is_array($decoded['data']) && isset($decoded['data']['object']) && is_array($decoded['data']['object'])
            ? $decoded['data']['object']
            : [];

        $intentId = $this->extractIntentId($eventType, $object);
        $amountRefunded = isset($object['amount_refunded']) && is_numeric($object['amount_refunded'])
            ? (int) $object['amount_refunded']
            : null;
        $errorCode = null;
        if (isset($object['last_payment_error']) && is_array($object['last_payment_error']) && isset($object['last_payment_error']['code']) && is_string($object['last_payment_error']['code'])) {
            $errorCode = $object['last_payment_error']['code'];
        }

        /** @var array<string, mixed> $metadata */
        $metadata = isset($object['metadata']) && is_array($object['metadata']) ? $object['metadata'] : [];

        return new GatewayEvent(
            gateway: $this->name(),
            eventId: $eventId,
            type: $eventType,
            intentId: $intentId,
            amountRefunded: $amountRefunded,
            errorCode: $errorCode,
            createdAt: CarbonImmutable::createFromTimestampUTC($createdTs),
            payload: $decoded,
            metadata: $metadata,
        );
    }

    /**
     * @return array{publishableKey: string, locale?: string}
     */
    public function clientConfig(PaymentContext $context): array
    {
        $config = ['publishableKey' => $this->publishableKey];
        if ($context->locale !== null && $context->locale !== '') {
            $config['locale'] = $context->locale;
        }

        return $config;
    }

    public static function signPayload(string $payload, string $secret, ?int $timestamp = null): string
    {
        $ts = $timestamp ?? time();
        $signature = hash_hmac('sha256', "{$ts}.{$payload}", $secret);

        return "t={$ts},v1={$signature}";
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function post(string $path, array $params, string $idempotencyKey, string $operation): array
    {
        $headers = ['Idempotency-Key' => substr($idempotencyKey, 0, 255)];

        try {
            $response = $this->client($headers)
                ->asForm()
                ->post(rtrim($this->baseUrl, '/').$path, $params);
        } catch (ConnectionException $exception) {
            Log::warning('Stripe gateway request failed.', [
                'provider' => 'stripe',
                'operation' => $operation,
                'http_status' => null,
                'request_id' => null,
                'gateway_error_type' => null,
                'gateway_error_code' => null,
                'error_class' => $exception::class,
            ]);

            throw new FormBuilderException(
                'Payments are temporarily unavailable.',
                FormErrorCode::PaymentGatewayError->value,
                502,
            );
        }

        return $this->unwrapResponse($response, $operation);
    }

    /**
     * @param  array<string, string>  $extraHeaders
     */
    private function client(array $extraHeaders = []): PendingRequest
    {
        $headers = $extraHeaders;
        if ($this->stripeVersion !== null && $this->stripeVersion !== '') {
            $headers['Stripe-Version'] = $this->stripeVersion;
        }

        $request = Http::withToken($this->secret)
            ->withHeaders($headers)
            ->timeout($this->timeoutSeconds);

        if ($this->maxNetworkRetries > 0) {
            $sleep = static fn (int $attempt): int => (100 << min(max(0, $attempt - 1), 6)) + random_int(0, 50);
            $when = static function (Throwable $exception): bool {
                if ($exception instanceof ConnectionException) {
                    return true;
                }

                if ($exception instanceof RequestException) {
                    $status = $exception->response->status();

                    return $status === 429 || $status >= 500;
                }

                return false;
            };

            $request = $request->retry($this->maxNetworkRetries, $sleep, $when, throw: false);
        }

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrapResponse(Response $response, string $operation): array
    {
        $data = $response->json();

        if (! $response->successful()) {
            $error = is_array($data) && isset($data['error']) && is_array($data['error']) ? $data['error'] : [];
            $gatewayType = isset($error['type']) && is_string($error['type']) ? $error['type'] : null;
            $gatewayCode = isset($error['code']) && is_string($error['code']) ? $error['code'] : null;
            $requestId = $response->header('Request-Id');

            Log::warning('Stripe gateway request returned error.', [
                'provider' => 'stripe',
                'operation' => $operation,
                'http_status' => $response->status(),
                'request_id' => $requestId !== '' ? $requestId : null,
                'gateway_error_type' => $gatewayType,
                'gateway_error_code' => $gatewayCode,
                'error_class' => null,
            ]);

            throw new FormBuilderException(
                'Payments are temporarily unavailable.',
                FormErrorCode::PaymentGatewayError->value,
                502,
                details: $gatewayCode !== null ? ['gatewayCode' => $gatewayCode] : [],
            );
        }

        if (! is_array($data)) {
            $requestId = $response->header('Request-Id');

            Log::warning('Stripe gateway returned invalid JSON payload.', [
                'provider' => 'stripe',
                'operation' => $operation,
                'http_status' => $response->status(),
                'request_id' => $requestId !== '' ? $requestId : null,
                'gateway_error_type' => null,
                'gateway_error_code' => 'invalid_json_response',
                'error_class' => null,
            ]);

            throw new FormBuilderException(
                'Payments are temporarily unavailable.',
                FormErrorCode::PaymentGatewayError->value,
                502,
            );
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function mapIntent(array $data): GatewayIntent
    {
        $rawStatus = isset($data['status']) && is_string($data['status']) ? $data['status'] : 'requires_payment_method';
        $parsedStatus = PaymentStatus::tryFrom($rawStatus);
        $status = $parsedStatus !== null ? $parsedStatus->value : $rawStatus;

        $lastErrorCode = null;
        if (isset($data['last_payment_error']) && is_array($data['last_payment_error']) && isset($data['last_payment_error']['code']) && is_string($data['last_payment_error']['code'])) {
            $lastErrorCode = $data['last_payment_error']['code'];
        }

        /** @var array<string, mixed> $metadata */
        $metadata = isset($data['metadata']) && is_array($data['metadata']) ? $data['metadata'] : [];

        return new GatewayIntent(
            id: isset($data['id']) && is_string($data['id']) ? $data['id'] : '',
            status: $status,
            amount: isset($data['amount']) && is_numeric($data['amount']) ? (int) $data['amount'] : 0,
            currency: isset($data['currency']) && is_string($data['currency']) ? strtolower($data['currency']) : '',
            metadata: $metadata,
            clientSecret: isset($data['client_secret']) && is_string($data['client_secret']) ? $data['client_secret'] : null,
            lastErrorCode: $lastErrorCode,
            livemode: ($data['livemode'] ?? false) === true,
        );
    }

    /**
     * @return array{timestamp: int, v1: list<string>}|null
     */
    private function parseSignatureHeader(string $header): ?array
    {
        $timestamp = null;
        $v1 = [];

        foreach (explode(',', $header) as $part) {
            $eq = strpos($part, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($part, 0, $eq));
            $val = trim(substr($part, $eq + 1));

            if ($key === 't' && preg_match('/\A\d+\z/', $val) === 1) {
                $timestamp = (int) $val;
            } elseif ($key === 'v1' && preg_match('/\A[a-f0-9]{64}\z/i', $val) === 1) {
                $v1[] = strtolower($val);
            }
        }

        if ($timestamp === null || $v1 === []) {
            return null;
        }

        return ['timestamp' => $timestamp, 'v1' => $v1];
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function extractIntentId(string $eventType, array $object): ?string
    {
        if (str_starts_with($eventType, 'payment_intent.')) {
            return isset($object['id']) && is_string($object['id']) && $object['id'] !== '' ? $object['id'] : null;
        }

        if (isset($object['payment_intent']) && is_string($object['payment_intent']) && $object['payment_intent'] !== '') {
            return $object['payment_intent'];
        }

        return null;
    }
}
