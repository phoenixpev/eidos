<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Emitted after render-time context variable resolution. Contains keys only — never values.
 */
final readonly class ContextVariablesResolved implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $contextKeys
     * @param  list<string>  $userKeys
     */
    public function __construct(
        public string $formKey,
        public array $contextKeys,
        public array $userKeys = [],
        public bool $perRequest = false,
    ) {}

    /**
     * @return array{formKey: string, contextKeys: list<string>, userKeys: list<string>, perRequest: bool}
     */
    public function toArray(): array
    {
        return [
            'formKey' => $this->formKey,
            'contextKeys' => $this->contextKeys,
            'userKeys' => $this->userKeys,
            'perRequest' => $this->perRequest,
        ];
    }
}
