<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows;

final readonly class WorkflowState
{
    public function __construct(
        public string $name,
        public string $label,
        public bool $isTerminal = false,
        public bool $isInitial = false,
    ) {}

    /**
     * @return array{name: string, label: string, isTerminal: bool, isInitial: bool}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'label' => $this->label,
            'isTerminal' => $this->isTerminal,
            'isInitial' => $this->isInitial,
        ];
    }
}
