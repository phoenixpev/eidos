<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface DataDictionaryRendererContract
{
    /**
     * Return the renderer output format identifier (e.g. 'markdown' or 'html').
     */
    public function format(): string;

    /**
     * Render compiled form dictionaries into relative-path => file-contents pairs.
     *
     * @param  list<array<string, mixed>>  $forms
     * @param  array{
     *     locale?: string|null,
     *     singleFile?: bool,
     *     includeGraph?: bool,
     *     maxGraphNodes?: int,
     *     withTimestamp?: bool,
     *     output?: string|null,
     * }  $options
     * @return array<string, string>
     */
    public function render(array $forms, array $options): array;
}
