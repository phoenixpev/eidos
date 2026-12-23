<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface DocumentTemplateDriverContract
{
    /**
     * @param  array{
     *     key: string,
     *     sourceType: string,
     *     disk: string,
     *     path: string,
     *     flatten?: bool,
     *     options?: array<string, mixed>,
     * }  $template
     */
    public function supports(array $template): bool;

    /**
     * Return placeholder or AcroForm field names discovered in the template.
     *
     * @param  array{
     *     key: string,
     *     sourceType: string,
     *     disk: string,
     *     path: string,
     *     flatten?: bool,
     *     options?: array<string, mixed>,
     * }  $template
     * @return list<string>
     */
    public function inspect(array $template): array;

    /**
     * Render a template with already-formatted document data.
     *
     * @param  array{
     *     key: string,
     *     sourceType: string,
     *     disk: string,
     *     path: string,
     *     flatten?: bool,
     *     options?: array<string, mixed>,
     * }  $template
     * @param  array{
     *     scalars: array<string, string>,
     *     loops?: array<string, list<array<string, string>>>,
     *     images?: array<string, array{disk: string, path: string, width?: int|null, height?: int|null}>,
     *     blocks?: array<string, bool>,
     * }  $data
     * @return array{
     *     contents: string,
     *     mime: string,
     *     extension: string,
     *     filename: string,
     * }
     */
    public function render(array $template, array $data): array;
}
