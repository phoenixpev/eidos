<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Opt-in event emitted when a server condition evaluates. Carries zero field values.
 */
final readonly class ServerConditionEvaluated implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $formKey,
        public string $key,
        public ?string $scope,
        public bool $result,
        public bool $cacheHit,
        public float $durationMs,
    ) {}

    /**
     * @return array{formKey: string, key: string, scope: string|null, result: bool, cacheHit: bool, durationMs: float}
     */
    public function toArray(): array
    {
        return [
            'formKey' => $this->formKey,
            'key' => $this->key,
            'scope' => $this->scope,
            'result' => $this->result,
            'cacheHit' => $this->cacheHit,
            'durationMs' => $this->durationMs,
        ];
    }
}
