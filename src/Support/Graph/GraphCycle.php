<?php

declare(strict_types=1);

namespace Eidos\Forms\Support\Graph;

final readonly class GraphCycle
{
    /**
     * @param  list<string>  $nodeIds
     * @param  'error'|'warning'  $severity
     */
    public function __construct(
        public array $nodeIds,
        public string $severity,
    ) {}

    /**
     * @return array{nodeIds: list<string>, severity: 'error'|'warning'}
     */
    public function toArray(): array
    {
        return [
            'nodeIds' => $this->nodeIds,
            'severity' => $this->severity,
        ];
    }
}
