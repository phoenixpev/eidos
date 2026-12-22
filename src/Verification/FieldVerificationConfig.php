<?php

declare(strict_types=1);

namespace Eidos\Forms\Verification;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;

final readonly class FieldVerificationConfig
{
    /**
     * @param  list<int>|null  $cooldowns
     * @param  list<string>|null  $allowedCountries
     * @param  (Closure(?Authenticatable, string): bool)|null  $skipWhen
     */
    public function __construct(
        public string $channel,
        public bool $required = true,
        public ?int $codeLength = null,
        public ?int $ttlMinutes = null,
        public ?int $maxAttempts = null,
        public ?int $maxSends = null,
        public ?array $cooldowns = null,
        public ?array $allowedCountries = null,
        public ?Closure $skipWhen = null,
    ) {}

    /**
     * @param  array{value: string, token: string}|null  $preverified
     * @return array{
     *     channel: string,
     *     required: bool,
     *     codeLength: int,
     *     sendEndpoint: string,
     *     confirmEndpoint: string,
     *     preverified: array{value: string, token: string}|null,
     * }
     */
    public function toSchemaArray(
        int $resolvedCodeLength,
        string $sendEndpoint,
        string $confirmEndpoint,
        ?array $preverified = null,
    ): array {
        return [
            'channel' => $this->channel,
            'required' => $this->required,
            'codeLength' => $resolvedCodeLength,
            'sendEndpoint' => $sendEndpoint,
            'confirmEndpoint' => $confirmEndpoint,
            'preverified' => $preverified,
        ];
    }
}
