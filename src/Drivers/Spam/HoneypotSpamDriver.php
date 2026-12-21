<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Spam;

use Eidos\Forms\Contracts\SpamDriverContract;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;
use Throwable;

final class HoneypotSpamDriver implements SpamDriverContract
{
    private const DEFAULT_FIELD_NAME = '_fb_hp_website';

    private const DEFAULT_TOKEN_FIELD = '_fb_hp_token';

    private const DEFAULT_MIN_FILL_SECONDS = 2;

    private const DEFAULT_MAX_AGE_SECONDS = 14400;

    private const DEFAULT_FAILURE_MODE = 'fail_closed';

    private const MAX_TOKEN_BYTES = 1024;

    private const SAFE_FAILURE_MESSAGE = 'Spam verification failed. Please try again.';

    private const SAFE_NOT_CONFIGURED_MESSAGE = 'The spam verification check could not be completed. Please try again.';

    /** @var array<string, string> */
    private const KEY_ALIASES = [
        'fieldName' => 'field_name',
        'tokenField' => 'token_field',
        'minFillSeconds' => 'min_fill_seconds',
        'maxAgeSeconds' => 'max_age_seconds',
        'formKey' => 'form_key',
    ];

    /**
     * @param  array<string, mixed>  $defaults
     */
    public function __construct(
        private readonly array $defaults = [],
        private readonly ?string $signingKey = null,
    ) {}

    public function name(): string
    {
        return 'honeypot';
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function verify(Request $request, array $config = [], bool $consume = true): SpamVerificationResult
    {
        $validated = $this->validateAndExtractToken($request, $config);
        if ($validated instanceof SpamVerificationResult) {
            return $validated;
        }

        $consumed = $this->isNonceConsumed($validated['nonce'], $validated['failureMode']);
        if ($consumed instanceof SpamVerificationResult) {
            return $consumed;
        }

        if ($consumed) {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_token_replayed',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        if (! $consume) {
            return SpamVerificationResult::pass($this->name());
        }

        $added = $this->consumeNonce($validated['nonce'], $validated['remainingTtl'], $validated['failureMode']);
        if ($added instanceof SpamVerificationResult) {
            return $added;
        }

        if (! $added) {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_token_replayed',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        return SpamVerificationResult::pass($this->name());
    }

    /**
     * Mark a validated honeypot token nonce as consumed without throwing on cache outages.
     *
     * @param  array<string, mixed>  $config
     */
    public function consumeNonceFromRequest(Request $request, array $config = []): void
    {
        $validated = $this->validateAndExtractToken($request, $config);
        if ($validated instanceof SpamVerificationResult) {
            return;
        }

        $this->consumeNonce($validated['nonce'], $validated['remainingTtl'], $validated['failureMode']);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return SpamVerificationResult|array{nonce: string, remainingTtl: int, failureMode: 'fail_closed'|'fail_open'}
     */
    private function validateAndExtractToken(Request $request, array $config): SpamVerificationResult|array
    {
        $effective = $this->mergeConfig($config);
        $fieldName = $this->resolveString($effective['field_name'] ?? null, self::DEFAULT_FIELD_NAME);
        $tokenField = $this->resolveString($effective['token_field'] ?? null, self::DEFAULT_TOKEN_FIELD);
        $minFillSeconds = $this->resolveNonNegativeInt($effective['min_fill_seconds'] ?? null, self::DEFAULT_MIN_FILL_SECONDS);
        $maxAgeSeconds = $this->resolvePositiveInt($effective['max_age_seconds'] ?? null, self::DEFAULT_MAX_AGE_SECONDS);
        $expectedFormKey = $effective['form_key'] ?? null;
        $failureMode = $this->resolveFailureMode($effective);

        if ($this->isDecoyFilled($request->input($fieldName))) {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_filled',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        $rawToken = $request->input($tokenField);
        if (! is_string($rawToken) || $rawToken === '') {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_token_missing',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        if (strlen($rawToken) > self::MAX_TOKEN_BYTES) {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_token_invalid',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        $parts = explode('.', $rawToken);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_token_invalid',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        $signingKey = $this->resolveSigningKey();
        if ($signingKey === '') {
            return SpamVerificationResult::fail(
                $this->name(),
                'spam_not_configured',
                self::SAFE_NOT_CONFIGURED_MESSAGE,
            );
        }

        $expectedSignature = hash_hmac('sha256', $parts[0], $signingKey);
        if (! hash_equals($expectedSignature, $parts[1])) {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_token_invalid',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        $json = $this->base64UrlDecode($parts[0]);
        if ($json === null) {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_token_invalid',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_token_invalid',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        if (! is_array($payload)) {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_token_invalid',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        $issuedAt = $payload['t'] ?? null;
        $nonce = $payload['n'] ?? null;
        $tokenFormKey = $payload['f'] ?? null;

        if (! is_int($issuedAt) || ! is_string($nonce) || $nonce === '' || ! is_string($tokenFormKey)) {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_token_invalid',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        if (is_string($expectedFormKey) && $expectedFormKey !== '' && ! hash_equals($expectedFormKey, $tokenFormKey)) {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_form_mismatch',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        $elapsed = Carbon::now()->getTimestamp() - $issuedAt;
        if ($elapsed < 0 || $elapsed < $minFillSeconds) {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_too_fast',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        if ($elapsed > $maxAgeSeconds) {
            return SpamVerificationResult::fail(
                $this->name(),
                'honeypot_token_expired',
                self::SAFE_FAILURE_MESSAGE,
            );
        }

        return [
            'nonce' => $nonce,
            'remainingTtl' => max(1, $maxAgeSeconds - $elapsed),
            'failureMode' => $failureMode,
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{fieldName: string, tokenField: string, token: string}
     */
    public function clientPayload(string $formKey, array $config = []): array
    {
        $signingKey = $this->resolveSigningKey();
        if ($signingKey === '') {
            throw new RuntimeException('Application key is required to mint honeypot spam tokens.');
        }

        $effective = $this->mergeConfig($config);
        $fieldName = $this->resolveString($effective['field_name'] ?? null, self::DEFAULT_FIELD_NAME);
        $tokenField = $this->resolveString($effective['token_field'] ?? null, self::DEFAULT_TOKEN_FIELD);

        $data = [
            't' => Carbon::now()->getTimestamp(),
            'n' => bin2hex(random_bytes(16)),
            'f' => $formKey,
        ];

        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Unable to encode honeypot spam token payload.', previous: $exception);
        }

        $encoded = $this->base64UrlEncode($json);
        $signature = hash_hmac('sha256', $encoded, $signingKey);

        return [
            'fieldName' => $fieldName,
            'tokenField' => $tokenField,
            'token' => "{$encoded}.{$signature}",
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function mergeConfig(array $config): array
    {
        $base = $this->defaults === []
            ? $this->normalizeConfigKeys($this->readConfigDefaults())
            : $this->normalizeConfigKeys($this->defaults);

        return [...$base, ...$this->normalizeConfigKeys($config)];
    }

    /**
     * @return array<string, mixed>
     */
    private function readConfigDefaults(): array
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return [];
        }

        $config = $container->make('config');

        $raw = $config->get('form-builder.spam.honeypot', []);

        /** @var array<string, mixed> $normalized */
        $normalized = is_array($raw) ? $raw : [];

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function normalizeConfigKeys(array $config): array
    {
        $normalized = [];

        foreach ($config as $key => $value) {
            if (array_key_exists($key, self::KEY_ALIASES)) {
                $canonical = self::KEY_ALIASES[$key];
                if (! array_key_exists($canonical, $config)) {
                    $normalized[$canonical] = $value;
                }

                continue;
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }

    private function resolveSigningKey(): string
    {
        if ($this->signingKey !== null) {
            if ($this->signingKey === '') {
                $this->logMissingKeyWarning();
            }

            return $this->signingKey;
        }

        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            $this->logMissingKeyWarning();

            return '';
        }

        $config = $container->make('config');

        $appKey = $config->get('app.key');
        $resolved = is_string($appKey) ? $appKey : '';

        if ($resolved === '') {
            $this->logMissingKeyWarning();
        }

        return $resolved;
    }

    /**
     * @param  'fail_closed'|'fail_open'  $failureMode
     */
    private function isNonceConsumed(string $nonce, string $failureMode): bool|SpamVerificationResult
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('cache')) {
            return false;
        }

        try {
            return Cache::has('fb:hp:'.hash('sha256', $nonce));
        } catch (Throwable $exception) {
            $this->logCacheFailureWarning($exception, 'has', $failureMode);

            if ($failureMode === 'fail_open') {
                return SpamVerificationResult::pass($this->name());
            }

            return SpamVerificationResult::fail(
                $this->name(),
                'spam_backend_unavailable',
                self::SAFE_NOT_CONFIGURED_MESSAGE,
            );
        }
    }

    /**
     * @param  'fail_closed'|'fail_open'  $failureMode
     */
    private function consumeNonce(string $nonce, int $remainingTtl, string $failureMode): bool|SpamVerificationResult
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('cache')) {
            return true;
        }

        try {
            return Cache::add('fb:hp:'.hash('sha256', $nonce), 1, $remainingTtl);
        } catch (Throwable $exception) {
            $this->logCacheFailureWarning($exception, 'add', $failureMode);

            if ($failureMode === 'fail_open') {
                return true;
            }

            return SpamVerificationResult::fail(
                $this->name(),
                'spam_backend_unavailable',
                self::SAFE_NOT_CONFIGURED_MESSAGE,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $effective
     * @return 'fail_closed'|'fail_open'
     */
    private function resolveFailureMode(array $effective): string
    {
        $raw = $effective['failure_mode'] ?? null;
        if (! is_string($raw)) {
            $container = IlluminateContainer::getInstance();
            if ($container->bound('config')) {
                $configured = $container->make('config')->get('form-builder.spam.failure_mode', self::DEFAULT_FAILURE_MODE);
                if (is_string($configured)) {
                    $raw = $configured;
                }
            }
        }

        return $raw === 'fail_open' ? 'fail_open' : self::DEFAULT_FAILURE_MODE;
    }

    /**
     * @param  'fail_closed'|'fail_open'  $failureMode
     */
    private function logCacheFailureWarning(Throwable $exception, string $operation, string $failureMode): void
    {
        try {
            if (IlluminateContainer::getInstance()->bound('log')) {
                Log::warning('Honeypot replay cache check failed.', [
                    'driver' => $this->name(),
                    'operation' => $operation,
                    'failure_mode' => $failureMode,
                    'exception' => $exception::class,
                ]);
            }
        } catch (Throwable) {
            // Logging failure must never break spam verification handling.
        }
    }

    private function logMissingKeyWarning(): void
    {
        try {
            if (IlluminateContainer::getInstance()->bound('log')) {
                Log::warning('Honeypot spam driver requires a non-empty app.key.', [
                    'driver' => $this->name(),
                ]);
            }
        } catch (Throwable) {
            // Logging failure must never break spam verification handling.
        }
    }

    private function isDecoyFilled(mixed $value): bool
    {
        if ($value === null || $value === false) {
            return false;
        }

        if (is_string($value)) {
            return trim($value) !== '';
        }

        if (is_array($value)) {
            return $value !== [];
        }

        return true;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): ?string
    {
        $base64 = strtr($value, '-_', '+/');
        $remainder = strlen($base64) % 4;
        if ($remainder !== 0) {
            $base64 .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($base64, true);

        return $decoded === false ? null : $decoded;
    }

    private function resolveString(mixed $value, string $default): string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private function resolveNonNegativeInt(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_numeric($value)) {
            return max(0, (int) $value);
        }

        return $default;
    }

    private function resolvePositiveInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }
}
