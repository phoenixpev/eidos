<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Spam;

use Eidos\Forms\Contracts\SpamDriverContract;
use Eidos\Forms\Drivers\BotDetection\BotDetectionManager;
use Illuminate\Support\Manager;

/**
 * @deprecated Use {@see BotDetectionManager} (E04) instead.
 *             Retained for full backwards compatibility with `config('form-builder.spam.*')`.
 */
final class SpamManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.spam.default', 'null');

        return is_string($driver) && $driver !== '' ? $driver : 'null';
    }

    public function createNullDriver(): SpamDriverContract
    {
        return new NullSpamDriver;
    }

    public function createHoneypotDriver(): SpamDriverContract
    {
        return new HoneypotSpamDriver(
            defaults: $this->driverDefaults('honeypot'),
        );
    }

    public function createTurnstileDriver(): SpamDriverContract
    {
        return new TurnstileSpamDriver(
            defaults: $this->providerDefaults('turnstile'),
        );
    }

    public function createHcaptchaDriver(): SpamDriverContract
    {
        return new HcaptchaSpamDriver(
            defaults: $this->providerDefaults('hcaptcha'),
        );
    }

    public function createRecaptchaDriver(): SpamDriverContract
    {
        return new RecaptchaSpamDriver(
            defaults: $this->providerDefaults('recaptcha'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function driverDefaults(string $driver): array
    {
        $config = $this->config->get("form-builder.spam.{$driver}", []);

        /** @var array<string, mixed> $normalized */
        $normalized = is_array($config) ? $config : [];

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private function providerDefaults(string $provider): array
    {
        $base = [];

        foreach (['failure_mode', 'timeout_seconds', 'connect_timeout_seconds'] as $key) {
            $value = $this->config->get("form-builder.spam.{$key}");
            if ($value !== null) {
                $base[$key] = $value;
            }
        }

        return [...$base, ...$this->driverDefaults($provider)];
    }
}
