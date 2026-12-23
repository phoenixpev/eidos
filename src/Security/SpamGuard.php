<?php

declare(strict_types=1);

namespace Eidos\Forms\Security;

use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\Contracts\SpamDriverContract;
use Eidos\Forms\Drivers\Spam\HoneypotSpamDriver;
use Eidos\Forms\Drivers\Spam\SpamManager;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Forms\FormConfig;
use Illuminate\Http\Request;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * @deprecated Use {@see BotDetectionGuard} (E04) instead.
 *             Retained for full backwards compatibility with `FormConfig::spamProtection()`.
 */
final class SpamGuard
{
    private const DEFAULT_HONEYPOT_FIELD = '_fb_hp_website';

    private const DEFAULT_HONEYPOT_TOKEN_FIELD = '_fb_hp_token';

    private const DEFAULT_FAILURE_MESSAGE = 'Spam verification failed. Please try again.';

    /** @var array<string, string> */
    private const OVERRIDE_ALIASES = [
        'failureMode' => 'failure_mode',
        'minFillSeconds' => 'min_fill_seconds',
        'maxAgeSeconds' => 'max_age_seconds',
        'fieldName' => 'field_name',
        'tokenField' => 'token_field',
        'timeoutSeconds' => 'timeout_seconds',
        'connectTimeoutSeconds' => 'connect_timeout_seconds',
        'minScore' => 'min_score',
        'siteKey' => 'site_key',
    ];

    /** @var array<string, true> */
    private const ALLOWED_OVERRIDES = [
        'failure_mode' => true,
        'min_fill_seconds' => true,
        'max_age_seconds' => true,
        'field_name' => true,
        'token_field' => true,
        'timeout_seconds' => true,
        'connect_timeout_seconds' => true,
        'min_score' => true,
        'site_key' => true,
        'version' => true,
        'action' => true,
    ];

    public function __construct(
        private readonly SpamManager $manager,
    ) {}

    /**
     * @param  list<string>  $drivers
     * @param  array<string, mixed>  $overrides
     *
     * @throws FormValidationException
     */
    public function verify(
        Request $request,
        string $formKey,
        array $drivers,
        array $overrides = [],
        bool $isPrecognition = false,
        string $errorBag = 'default',
        bool $asJsonResponse = false,
        bool $consumeHoneypot = true,
    ): void {
        if ($isPrecognition) {
            return;
        }

        $normalizedDrivers = $this->normalizeDrivers($drivers);
        if ($normalizedDrivers === []) {
            return;
        }

        $driverConfig = $this->normalizeOverrides($overrides);
        $driverConfig['form_key'] = $formKey;

        foreach ($normalizedDrivers as $driverName) {
            if ($driverName === 'null') {
                continue;
            }

            $driver = $this->resolveDriver($driverName);
            $result = $driver instanceof HoneypotSpamDriver
                ? $driver->verify($request, $driverConfig, $consumeHoneypot)
                : $driver->verify($request, $driverConfig);

            if (! $result->passed) {
                $message = is_string($result->message) && trim($result->message) !== ''
                    ? $result->message
                    : self::DEFAULT_FAILURE_MESSAGE;

                throw FormValidationException::fromFeedback(
                    errors: ['_spam' => [$message]],
                    errorBag: $errorBag,
                    asJsonResponse: $asJsonResponse,
                    formId: $formKey,
                );
            }
        }
    }

    /**
     * Consume the honeypot nonce after validation, soft-warning acknowledgement, and submission commit succeed.
     *
     * @param  list<string>  $drivers
     * @param  array<string, mixed>  $overrides
     */
    public function consumeHoneypot(
        Request $request,
        string $formKey,
        array $drivers,
        array $overrides = [],
    ): void {
        $normalizedDrivers = $this->normalizeDrivers($drivers);
        if (! in_array('honeypot', $normalizedDrivers, true)) {
            return;
        }

        $driverConfig = $this->normalizeOverrides($overrides);
        $driverConfig['form_key'] = $formKey;

        $driver = $this->resolveDriver('honeypot');
        if ($driver instanceof HoneypotSpamDriver) {
            $driver->consumeNonceFromRequest($request, $driverConfig);
        }
    }

    /**
     * @param  list<string>  $drivers
     * @param  array<string, mixed>  $overrides
     * @return array{
     *     drivers: list<string>,
     *     honeypot: array{fieldName: string, tokenField: string, token: string}|null,
     *     captcha: array{provider: string, siteKey: string, version?: 'v2'|'v3', action?: string}|null
     * }|null
     */
    public function serializeClientConfig(string $formKey, array $drivers, array $overrides = []): ?array
    {
        $activeDrivers = array_values(array_filter(
            $this->normalizeDrivers($drivers),
            static fn (string $driver): bool => $driver !== 'null',
        ));

        if ($activeDrivers === []) {
            return null;
        }

        $driverConfig = $this->normalizeOverrides($overrides);
        $honeypot = null;
        $captcha = null;

        foreach ($activeDrivers as $driverName) {
            $payload = $this->resolveDriver($driverName)->clientPayload($formKey, $driverConfig);

            if ($driverName === 'honeypot') {
                $fieldName = $payload['fieldName'] ?? null;
                $tokenField = $payload['tokenField'] ?? null;
                $token = $payload['token'] ?? null;

                if (is_string($fieldName) && is_string($tokenField) && is_string($token)) {
                    $honeypot = [
                        'fieldName' => $fieldName,
                        'tokenField' => $tokenField,
                        'token' => $token,
                    ];
                }

                continue;
            }

            $provider = $payload['provider'] ?? null;
            $siteKey = $payload['siteKey'] ?? null;

            if (is_string($provider) && $provider !== '' && is_string($siteKey)) {
                $entry = [
                    'provider' => $provider,
                    'siteKey' => $siteKey,
                ];

                $version = $payload['version'] ?? null;
                if ($version === 'v2' || $version === 'v3') {
                    $entry['version'] = $version;
                }

                $action = $payload['action'] ?? null;
                if (is_string($action) && $action !== '') {
                    $entry['action'] = $action;
                }

                $captcha = $entry;
            }
        }

        return [
            'drivers' => $activeDrivers,
            'honeypot' => $honeypot,
            'captcha' => $captcha,
        ];
    }

    /**
     * Resolve active spam drivers for a form, falling back to global config when unconfigured on the form.
     *
     * @return list<string>
     */
    public function resolveEffectiveDrivers(FormConfig $config): array
    {
        $spamConfig = $config->getSpamConfig();
        if ($spamConfig !== null) {
            return $spamConfig->hasActiveDrivers() ? $this->normalizeDrivers($spamConfig->drivers) : [];
        }

        $container = $this->manager->getContainer();
        if (! $container->bound('config')) {
            return [];
        }

        $defaultDriver = $container->make('config')->get('form-builder.spam.default', 'null');
        if (is_string($defaultDriver)) {
            $trimmed = trim($defaultDriver);
            if ($trimmed !== '' && $trimmed !== 'null') {
                return [$trimmed];
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return list<string>
     */
    public function internalKeys(array $overrides = []): array
    {
        $normalized = $this->normalizeOverrides($overrides);
        $configured = $this->readHoneypotConfig();

        $fieldName = $this->resolveKeyName(
            $normalized['field_name'] ?? $configured['field_name'] ?? null,
            self::DEFAULT_HONEYPOT_FIELD,
        );
        $tokenField = $this->resolveKeyName(
            $normalized['token_field'] ?? $configured['token_field'] ?? null,
            self::DEFAULT_HONEYPOT_TOKEN_FIELD,
        );

        return array_values(array_unique([
            $fieldName,
            $tokenField,
            self::DEFAULT_HONEYPOT_FIELD,
            self::DEFAULT_HONEYPOT_TOKEN_FIELD,
            '_spam_token',
            'cf-turnstile-response',
            'h-captcha-response',
            'g-recaptcha-response',
        ]));
    }

    /**
     * @param  list<string>  $drivers
     * @return list<string>
     */
    private function normalizeDrivers(array $drivers): array
    {
        $normalized = [];

        foreach ($drivers as $driver) {
            $trimmed = trim($driver);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $captchaDrivers = array_values(array_filter(
            $normalized,
            static fn (string $driver): bool => $driver !== 'null' && $driver !== 'honeypot',
        ));
        if (count($captchaDrivers) > 1) {
            throw new InvalidArgumentException(
                'At most one non-honeypot spam/CAPTCHA driver may be configured per form. Got: ['.implode(', ', $captchaDrivers).'].',
            );
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function normalizeOverrides(array $overrides): array
    {
        $normalized = [];

        foreach ($overrides as $key => $value) {
            if (array_key_exists($key, self::OVERRIDE_ALIASES)) {
                $canonical = self::OVERRIDE_ALIASES[$key];
                if (! array_key_exists($canonical, $overrides)) {
                    $normalized[$canonical] = $value;
                }

                continue;
            }

            if (isset(self::ALLOWED_OVERRIDES[$key])) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    private function resolveDriver(string $driverName): SpamDriverContract
    {
        $driver = $this->manager->driver($driverName);

        if (! $driver instanceof SpamDriverContract) {
            throw new UnexpectedValueException("Spam driver [{$driverName}] must implement ".SpamDriverContract::class.'.');
        }

        return $driver;
    }

    /**
     * @return array<string, mixed>
     */
    private function readHoneypotConfig(): array
    {
        $container = $this->manager->getContainer();
        if (! $container->bound('config')) {
            return [];
        }

        $config = $container->make('config');

        $raw = $config->get('form-builder.spam.honeypot', []);

        /** @var array<string, mixed> $honeypot */
        $honeypot = is_array($raw) ? $raw : [];

        return $honeypot;
    }

    private function resolveKeyName(mixed $value, string $default): string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }
}
