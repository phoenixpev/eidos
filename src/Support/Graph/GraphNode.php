<?php

declare(strict_types=1);

namespace Eidos\Forms\Support\Graph;

final readonly class GraphNode
{
    /**
     * @param  'field'|'computed'|'container'  $type
     */
    public function __construct(
        public string $id,
        public string $type,
        public string $label,
        public bool $ghost = false,
    ) {}

    /**
     * @return array{id: string, type: 'field'|'computed'|'container', label: string, ghost?: true}
     */
    public function toArray(): array
    {
        $data = [
            'id' => $this->id,
            'type' => $this->type,
            'label' => $this->label,
        ];

        if ($this->ghost) {
            $data['ghost'] = true;
        }

        return $data;
    }
}
