<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

final readonly class BotVerificationRequest
{
    public const DEFAULT_MAX_TOKEN_LENGTH = 4096;

    /** @var list<string> */
    public const ALLOWED_CLIENT_ERRORS = [
        'script_blocked',
        'timeout',
        'network',
        'consent_denied',
        'expired',
        'unknown',
    ];

    /**
     * @param  array<string, mixed>  $payload  This detector's slice of the client BotPayload
     */
    public function __construct(
        public array $payload,
        public ?string $remoteIp,
        public ?string $userAgent,
        public int $maxTokenLength = self::DEFAULT_MAX_TOKEN_LENGTH,
    ) {}

    public function token(): ?string
    {
        $raw = $this->payload['token'] ?? null;
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || strlen($trimmed) > $this->maxTokenLength) {
            return null;
        }

        return $trimmed;
    }

    public function hasOversizedToken(): bool
    {
        $raw = $this->payload['token'] ?? null;

        return is_string($raw) && strlen(trim($raw)) > $this->maxTokenLength;
    }

    public function action(): ?string
    {
        $raw = $this->payload['action'] ?? null;
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }

    public function clientError(): ?string
    {
        $raw = $this->payload['error'] ?? null;
        if (! is_string($raw)) {
            return null;
        }

        $normalized = strtolower(trim($raw));

        return in_array($normalized, self::ALLOWED_CLIENT_ERRORS, true) ? $normalized : null;
    }
}
