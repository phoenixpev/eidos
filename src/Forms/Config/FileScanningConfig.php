<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms\Config;

use Eidos\Forms\Enums\OversizePolicy;
use Eidos\Forms\Enums\ScanMode;
use InvalidArgumentException;

final readonly class FileScanningConfig
{
    /** @var list<string> */
    private const ALLOWED_ON_ERROR = ['reject', 'allow'];

    /** @var list<string> */
    private const ALLOWED_SCAN_ON = ['temp', 'promotion', 'both'];

    public ?string $driver;

    public ?string $queue;

    public ?string $onError;

    public ?string $scanOn;

    public function __construct(
        public ?bool $enabled = null,
        ?string $driver = null,
        public ?ScanMode $mode = null,
        public ?int $syncMaxBytes = null,
        public ?int $timeoutSeconds = null,
        ?string $queue = null,
        public ?int $maxAttempts = null,
        public ?bool $requireClean = null,
        ?string $onError = null,
        public ?OversizePolicy $onOversize = null,
        ?string $scanOn = null,
        public ?int $rescanAfterMinutes = null,
        public ?int $promotionWaitSeconds = null,
    ) {
        if ($driver !== null && trim($driver) === '') {
            throw new InvalidArgumentException('File scanning driver name cannot be empty.');
        }

        $normalizedOnError = $onError !== null ? trim($onError) : null;
        if ($normalizedOnError === '') {
            $normalizedOnError = null;
        }
        if ($normalizedOnError !== null && ! in_array($normalizedOnError, self::ALLOWED_ON_ERROR, true)) {
            throw new InvalidArgumentException(
                "Invalid file scanning on_error policy [{$normalizedOnError}]. Expected 'reject' or 'allow'.",
            );
        }

        $normalizedScanOn = $scanOn !== null ? trim($scanOn) : null;
        if ($normalizedScanOn === '') {
            $normalizedScanOn = null;
        }
        if ($normalizedScanOn !== null && ! in_array($normalizedScanOn, self::ALLOWED_SCAN_ON, true)) {
            throw new InvalidArgumentException(
                "Invalid file scanning scan_on policy [{$normalizedScanOn}]. Expected 'temp', 'promotion', or 'both'.",
            );
        }

        if ($this->syncMaxBytes !== null && $this->syncMaxBytes < 0) {
            throw new InvalidArgumentException('File scanning sync_max_bytes must be non-negative.');
        }

        if ($this->timeoutSeconds !== null && $this->timeoutSeconds < 1) {
            throw new InvalidArgumentException('File scanning timeout_seconds must be at least 1.');
        }

        if ($this->maxAttempts !== null && $this->maxAttempts < 1) {
            throw new InvalidArgumentException('File scanning max_attempts must be at least 1.');
        }

        if ($this->rescanAfterMinutes !== null && $this->rescanAfterMinutes < 0) {
            throw new InvalidArgumentException('File scanning rescan_after_minutes must be non-negative.');
        }

        if ($this->promotionWaitSeconds !== null && $this->promotionWaitSeconds < 0) {
            throw new InvalidArgumentException('File scanning promotion_wait_seconds must be non-negative.');
        }

        $normalizedQueue = $queue !== null ? trim($queue) : null;

        $this->driver = $driver !== null ? trim($driver) : null;
        $this->queue = $normalizedQueue === '' ? null : $normalizedQueue;
        $this->onError = $normalizedOnError;
        $this->scanOn = $normalizedScanOn;
    }

    public static function make(
        ?bool $enabled = null,
        ?string $driver = null,
        ScanMode|string|null $mode = null,
        ?int $syncMaxBytes = null,
        ?int $timeoutSeconds = null,
        ?string $queue = null,
        ?int $maxAttempts = null,
        ?bool $requireClean = null,
        ?string $onError = null,
        OversizePolicy|string|null $onOversize = null,
        ?string $scanOn = null,
        ?int $rescanAfterMinutes = null,
        ?int $promotionWaitSeconds = null,
    ): self {
        $resolvedMode = match (true) {
            $mode === null, $mode instanceof ScanMode => $mode,
            default => ScanMode::from(trim($mode)),
        };

        $resolvedOversize = match (true) {
            $onOversize === null, $onOversize instanceof OversizePolicy => $onOversize,
            default => OversizePolicy::from(trim($onOversize)),
        };

        return new self(
            enabled: $enabled,
            driver: $driver,
            mode: $resolvedMode,
            syncMaxBytes: $syncMaxBytes,
            timeoutSeconds: $timeoutSeconds,
            queue: $queue,
            maxAttempts: $maxAttempts,
            requireClean: $requireClean,
            onError: $onError,
            onOversize: $resolvedOversize,
            scanOn: $scanOn,
            rescanAfterMinutes: $rescanAfterMinutes,
            promotionWaitSeconds: $promotionWaitSeconds,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toOverrides(): array
    {
        $overrides = [];

        if ($this->enabled !== null) {
            $overrides['enabled'] = $this->enabled;
        }
        if ($this->driver !== null) {
            $overrides['driver'] = $this->driver;
        }
        if ($this->mode !== null) {
            $overrides['mode'] = $this->mode->value;
        }
        if ($this->syncMaxBytes !== null) {
            $overrides['sync_max_bytes'] = $this->syncMaxBytes;
        }
        if ($this->timeoutSeconds !== null) {
            $overrides['timeout_seconds'] = $this->timeoutSeconds;
        }
        if ($this->queue !== null) {
            $overrides['queue'] = $this->queue;
        }
        if ($this->maxAttempts !== null) {
            $overrides['max_attempts'] = $this->maxAttempts;
        }
        if ($this->requireClean !== null) {
            $overrides['require_clean'] = $this->requireClean;
        }
        if ($this->onError !== null) {
            $overrides['on_error'] = $this->onError;
        }
        if ($this->onOversize !== null) {
            $overrides['on_oversize'] = $this->onOversize->value;
        }
        if ($this->scanOn !== null) {
            $overrides['scan_on'] = $this->scanOn;
        }
        if ($this->rescanAfterMinutes !== null) {
            $overrides['rescan_after_minutes'] = $this->rescanAfterMinutes;
        }
        if ($this->promotionWaitSeconds !== null) {
            $overrides['promotion_wait_seconds'] = $this->promotionWaitSeconds;
        }

        return $overrides;
    }
}
