<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms\Config;

use InvalidArgumentException;

final readonly class SpamConfig
{
    /** @var list<string> */
    private const ALLOWED_FAILURE_MODES = ['fail_closed', 'fail_open'];

    /**
     * @param  list<string>  $drivers
     * @param  array<string, mixed>  $overrides
     */
    public function __construct(
        public array $drivers,
        public ?string $failureMode = null,
        public array $overrides = [],
    ) {
        if ($this->failureMode !== null && ! in_array($this->failureMode, self::ALLOWED_FAILURE_MODES, true)) {
            throw new InvalidArgumentException(
                "Invalid spam failure mode [{$this->failureMode}]. Expected 'fail_closed' or 'fail_open'.",
            );
        }

        $captchaDrivers = array_values(array_filter(
            $this->drivers,
            static fn (string $driver): bool => $driver !== 'null' && $driver !== 'honeypot',
        ));
        if (count($captchaDrivers) > 1) {
            throw new InvalidArgumentException(
                'At most one non-honeypot spam/CAPTCHA driver may be configured per form. Got: ['.implode(', ', $captchaDrivers).'].',
            );
        }
    }

    /**
     * @param  string|array<array-key, string>  $drivers
     * @param  array<string, mixed>  $overrides
     */
    public static function make(string|array $drivers, ?string $failureMode = null, array $overrides = []): self
    {
        $rawDrivers = is_string($drivers) ? [$drivers] : $drivers;
        $normalized = [];

        foreach ($rawDrivers as $driver) {
            $trimmed = trim($driver);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $normalizedMode = $failureMode !== null ? trim($failureMode) : null;
        if ($normalizedMode === '') {
            $normalizedMode = null;
        }

        return new self(
            drivers: $normalized,
            failureMode: $normalizedMode,
            overrides: $overrides,
        );
    }

    public function hasActiveDrivers(): bool
    {
        foreach ($this->drivers as $driver) {
            if ($driver !== 'null') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function effectiveOverrides(): array
    {
        $merged = $this->overrides;

        if ($this->failureMode !== null) {
            $merged['failure_mode'] = $this->failureMode;
        }

        return $merged;
    }
}
