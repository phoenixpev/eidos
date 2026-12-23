<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Closure;
use Eidos\Forms\Verification\FieldVerificationConfig;
use Eidos\Forms\Verification\VerificationChannel;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;

trait HasVerification
{
    protected ?FieldVerificationConfig $verificationConfig = null;

    /**
     * @var list<string>|null
     */
    protected ?array $verificationAllowedCountries = null;

    public function verify(VerificationChannel|string $channel, bool $required = true): static
    {
        $channelName = $channel instanceof VerificationChannel
            ? $channel->value
            : trim($channel);

        if ($channelName === '') {
            throw new InvalidArgumentException('Verification channel name must not be empty.');
        }

        $existing = $this->verificationConfig;

        $this->verificationConfig = new FieldVerificationConfig(
            channel: $channelName,
            required: $required,
            codeLength: $existing?->codeLength,
            ttlMinutes: $existing?->ttlMinutes,
            maxAttempts: $existing?->maxAttempts,
            maxSends: $existing?->maxSends,
            cooldowns: $existing?->cooldowns,
            allowedCountries: $this->verificationAllowedCountries ?? $existing?->allowedCountries,
            skipWhen: $existing?->skipWhen,
        );

        return $this;
    }

    /**
     * @param  list<int>|null  $cooldowns
     */
    public function verificationOptions(
        ?int $codeLength = null,
        ?int $ttlMinutes = null,
        ?int $maxAttempts = null,
        ?int $maxSends = null,
        ?array $cooldowns = null,
    ): static {
        if ($codeLength !== null && ($codeLength < 4 || $codeLength > 10)) {
            throw new InvalidArgumentException('Verification code length must be between 4 and 10 digits.');
        }

        if ($ttlMinutes !== null && $ttlMinutes < 1) {
            throw new InvalidArgumentException('Verification TTL must be at least 1 minute.');
        }

        if ($maxAttempts !== null && $maxAttempts < 1) {
            throw new InvalidArgumentException('Verification maxAttempts must be at least 1.');
        }

        if ($maxSends !== null && $maxSends < 1) {
            throw new InvalidArgumentException('Verification maxSends must be at least 1.');
        }

        $normalizedCooldowns = null;
        if ($cooldowns !== null) {
            $normalizedCooldowns = [];
            foreach ($cooldowns as $seconds) {
                if ($seconds < 0) {
                    throw new InvalidArgumentException('Verification cooldown values must be non-negative integers.');
                }
                $normalizedCooldowns[] = $seconds;
            }
        }

        $existing = $this->verificationConfig;
        $channel = $existing !== null ? $existing->channel : VerificationChannel::Email->value;

        $this->verificationConfig = new FieldVerificationConfig(
            channel: $channel,
            required: $existing !== null ? $existing->required : true,
            codeLength: $codeLength ?? $existing?->codeLength,
            ttlMinutes: $ttlMinutes ?? $existing?->ttlMinutes,
            maxAttempts: $maxAttempts ?? $existing?->maxAttempts,
            maxSends: $maxSends ?? $existing?->maxSends,
            cooldowns: $normalizedCooldowns ?? $existing?->cooldowns,
            allowedCountries: $this->verificationAllowedCountries ?? $existing?->allowedCountries,
            skipWhen: $existing?->skipWhen,
        );

        return $this;
    }

    /**
     * Restrict SMS verification destinations to the intersection with the global allowlist.
     *
     * @param  list<string>  $countries  ISO 3166-1 alpha-2 codes
     */
    public function verificationAllowedCountries(array $countries): static
    {
        $normalized = [];
        foreach ($countries as $country) {
            $code = strtoupper(trim($country));
            if ($code !== '' && ! in_array($code, $normalized, true)) {
                $normalized[] = $code;
            }
        }

        $this->verificationAllowedCountries = $normalized;

        if ($this->verificationConfig !== null) {
            $existing = $this->verificationConfig;
            $this->verificationConfig = new FieldVerificationConfig(
                channel: $existing->channel,
                required: $existing->required,
                codeLength: $existing->codeLength,
                ttlMinutes: $existing->ttlMinutes,
                maxAttempts: $existing->maxAttempts,
                maxSends: $existing->maxSends,
                cooldowns: $existing->cooldowns,
                allowedCountries: $normalized,
                skipWhen: $existing->skipWhen,
            );
        }

        return $this;
    }

    /**
     * @param  Closure(?Authenticatable, string): bool  $callback
     */
    public function skipVerificationWhen(Closure $callback): static
    {
        $existing = $this->verificationConfig;
        $channel = $existing !== null ? $existing->channel : VerificationChannel::Email->value;

        $this->verificationConfig = new FieldVerificationConfig(
            channel: $channel,
            required: $existing !== null ? $existing->required : true,
            codeLength: $existing?->codeLength,
            ttlMinutes: $existing?->ttlMinutes,
            maxAttempts: $existing?->maxAttempts,
            maxSends: $existing?->maxSends,
            cooldowns: $existing?->cooldowns,
            allowedCountries: $this->verificationAllowedCountries ?? $existing?->allowedCountries,
            skipWhen: $callback,
        );

        return $this;
    }

    public function getVerificationConfig(): ?FieldVerificationConfig
    {
        return $this->verificationConfig;
    }

    public function isVerificationEnabled(): bool
    {
        return $this->verificationConfig !== null;
    }

    public function isVerificationRequired(): bool
    {
        return $this->verificationConfig !== null && $this->verificationConfig->required;
    }
}
