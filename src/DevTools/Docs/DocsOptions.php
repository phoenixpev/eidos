<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Docs;

final readonly class DocsOptions
{
    public function __construct(
        public string $format = 'markdown',
        public ?string $output = null,
        public ?string $locale = null,
        public bool $singleFile = false,
        public bool $includeGraph = true,
        public int $maxGraphNodes = 150,
        public bool $withTimestamp = false,
    ) {}

    /**
     * @return array{
     *     locale: string|null,
     *     singleFile: bool,
     *     includeGraph: bool,
     *     maxGraphNodes: int,
     *     withTimestamp: bool,
     *     output: string|null,
     * }
     */
    public function toContractArray(): array
    {
        return [
            'locale' => $this->locale,
            'singleFile' => $this->singleFile,
            'includeGraph' => $this->includeGraph,
            'maxGraphNodes' => $this->maxGraphNodes,
            'withTimestamp' => $this->withTimestamp,
            'output' => $this->output,
        ];
    }
}
