<?php

declare(strict_types=1);

namespace Eidos\Forms\Support\Graph;

final readonly class GraphEdge
{
    public function __construct(
        public string $from,
        public string $to,
        public EdgeKind $kind,
    ) {}

    /**
     * @return array{from: string, to: string, kind: string}
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'kind' => $this->kind->value,
        ];
    }
}
