<?php

declare(strict_types=1);

namespace Eidos\Forms\Documents;

final readonly class DocumentData
{
    /**
     * @param  array<string, string>  $scalars
     * @param  array<string, list<array<string, string>>>  $loops
     * @param  array<string, array{disk: string, path: string, width?: int|null, height?: int|null}>  $images
     * @param  array<string, bool>  $blocks
     */
    public function __construct(
        public array $scalars = [],
        public array $loops = [],
        public array $images = [],
        public array $blocks = [],
    ) {}

    /**
     * @return array{
     *     scalars: array<string, string>,
     *     loops: array<string, list<array<string, string>>>,
     *     images: array<string, array{disk: string, path: string, width?: int|null, height?: int|null}>,
     *     blocks: array<string, bool>,
     * }
     */
    public function toDriverArray(): array
    {
        return [
            'scalars' => $this->scalars,
            'loops' => $this->loops,
            'images' => $this->images,
            'blocks' => $this->blocks,
        ];
    }
}
