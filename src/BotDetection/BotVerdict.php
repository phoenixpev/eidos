<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

final readonly class BotVerdict
{
    /**
     * @param  list<string>  $reasons  Namespaced codes, e.g. "recaptcha.low_score", "honeypot.filled"
     * @param  array<string, mixed>  $meta  Safe metadata (assessment id, challenge_ts, hostname). Never tokens/IPs.
     */
    public function __construct(
        public string $detector,
        public string $driver,
        public BotOutcome $outcome,
        public ?float $score = null,
        public bool $hard = false,
        public array $reasons = [],
        public ?string $action = null,
        public ?BotErrorKind $error = null,
        public int $latencyMs = 0,
        public array $meta = [],
    ) {}

    /**
     * @param  list<string>  $reasons
     * @param  array<string, mixed>  $meta
     */
    public static function pass(
        string $detector,
        string $driver,
        ?float $score = null,
        array $reasons = [],
        array $meta = [],
        ?string $action = null,
        int $latencyMs = 0,
    ): self {
        return new self(
            detector: $detector,
            driver: $driver,
            outcome: BotOutcome::Pass,
            score: $score,
            hard: false,
            reasons: $reasons,
            action: $action,
            latencyMs: $latencyMs,
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<string>  $extraReasons
     */
    public static function fail(
        string $detector,
        string $driver,
        string $reason,
        bool $hard = false,
        ?float $score = null,
        array $meta = [],
        ?string $action = null,
        int $latencyMs = 0,
        array $extraReasons = [],
    ): self {
        return new self(
            detector: $detector,
            driver: $driver,
            outcome: BotOutcome::Fail,
            score: $score,
            hard: $hard,
            reasons: [$reason, ...$extraReasons],
            action: $action,
            latencyMs: $latencyMs,
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<string>  $extraReasons
     */
    public static function challenge(
        string $detector,
        string $driver,
        float $score,
        string $reason,
        array $meta = [],
        ?string $action = null,
        int $latencyMs = 0,
        array $extraReasons = [],
    ): self {
        return new self(
            detector: $detector,
            driver: $driver,
            outcome: BotOutcome::Challenge,
            score: $score,
            hard: false,
            reasons: [$reason, ...$extraReasons],
            action: $action,
            latencyMs: $latencyMs,
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function error(
        string $detector,
        string $driver,
        BotErrorKind $kind,
        string $reason,
        int $latencyMs = 0,
        array $meta = [],
    ): self {
        return new self(
            detector: $detector,
            driver: $driver,
            outcome: BotOutcome::Error,
            hard: false,
            reasons: [$reason],
            error: $kind,
            latencyMs: $latencyMs,
            meta: $meta,
        );
    }

    public static function skipped(string $detector, string $driver, string $reason): self
    {
        return new self(
            detector: $detector,
            driver: $driver,
            outcome: BotOutcome::Skipped,
            reasons: [$reason],
        );
    }

    public function primaryReason(): ?string
    {
        return $this->reasons[0] ?? null;
    }

    public function isScoreBasedFailure(): bool
    {
        if ($this->outcome !== BotOutcome::Fail || $this->hard) {
            return false;
        }

        $primary = $this->primaryReason();
        if ($primary === null) {
            return false;
        }

        return str_ends_with($primary, '.low_score')
            || $primary === 'honeypot.too_fast'
            || str_ends_with($primary, '.high_risk');
    }

    public function isClientError(): bool
    {
        $primary = $this->primaryReason();
        if ($primary === null) {
            return false;
        }

        return str_contains($primary, '.client_');
    }

    public function withLatency(int $latencyMs): self
    {
        return new self(
            detector: $this->detector,
            driver: $this->driver,
            outcome: $this->outcome,
            score: $this->score,
            hard: $this->hard,
            reasons: $this->reasons,
            action: $this->action,
            error: $this->error,
            latencyMs: max(0, $latencyMs),
            meta: $this->meta,
        );
    }

    /**
     * @param  list<string>  $reasons
     */
    public function withReasons(array $reasons): self
    {
        return new self(
            detector: $this->detector,
            driver: $this->driver,
            outcome: $this->outcome,
            score: $this->score,
            hard: $this->hard,
            reasons: $reasons,
            action: $this->action,
            error: $this->error,
            latencyMs: $this->latencyMs,
            meta: $this->meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function withMeta(array $meta): self
    {
        return new self(
            detector: $this->detector,
            driver: $this->driver,
            outcome: $this->outcome,
            score: $this->score,
            hard: $this->hard,
            reasons: $this->reasons,
            action: $this->action,
            error: $this->error,
            latencyMs: $this->latencyMs,
            meta: $meta,
        );
    }

    public function withAction(?string $action): self
    {
        return new self(
            detector: $this->detector,
            driver: $this->driver,
            outcome: $this->outcome,
            score: $this->score,
            hard: $this->hard,
            reasons: $this->reasons,
            action: $action,
            error: $this->error,
            latencyMs: $this->latencyMs,
            meta: $this->meta,
        );
    }
}
