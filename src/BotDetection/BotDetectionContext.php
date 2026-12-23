<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

final readonly class BotDetectionContext
{
    /**
     * @param  array<string, mixed>  $detectorConfig  Merged config for this detector at this level
     */
    public function __construct(
        public string $formKey,
        public string $formClass,
        public string $endpoint,
        public ?string $expectedAction,
        public string|int|null $tenantId,
        public ?Authenticatable $user,
        public Request $request,
        public ?string $contextFingerprint,
        public array $detectorConfig = [],
        public bool $offlineReplay = false,
        public ?int $contextTtlSeconds = null,
    ) {}

    /**
     * @param  array<string, mixed>  $detectorConfig
     */
    public function withDetector(?string $expectedAction, array $detectorConfig): self
    {
        return new self(
            formKey: $this->formKey,
            formClass: $this->formClass,
            endpoint: $this->endpoint,
            expectedAction: $expectedAction,
            tenantId: $this->tenantId,
            user: $this->user,
            request: $this->request,
            contextFingerprint: $this->contextFingerprint,
            detectorConfig: $detectorConfig,
            offlineReplay: $this->offlineReplay,
            contextTtlSeconds: $this->contextTtlSeconds,
        );
    }
}
