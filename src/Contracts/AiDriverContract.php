<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface AiDriverContract
{
    /**
     * Return supported AI capability names (e.g. 'classify', 'extract', 'scaffold').
     *
     * @return list<string>
     */
    public function capabilities(): array;

    /**
     * Suggest matching candidate option values for already-redacted source text.
     *
     * @param  array{
     *     text: string,
     *     candidates: list<array{value: int|string, label: string, description?: string}>,
     *     maxSuggestions: int,
     *     instructions?: string|null,
     *     locale: string,
     *     timeoutSeconds: int,
     * }  $request
     * @return array{
     *     suggestions: list<array{value: int|string, confidence: float}>,
     *     model: string|null,
     * }
     */
    public function classify(array $request): array;

    /**
     * Extract structured field proposals from a stored document.
     *
     * @param  array{
     *     disk: string,
     *     path: string,
     *     mime: string,
     *     fields: array<string, array{label: string, type: string, enum?: list<string>, hint?: string}>,
     *     locale: string,
     *     timeoutSeconds: int,
     * }  $request
     * @return array{
     *     values: array<string, array{value: mixed, confidence: float}>,
     *     model: string|null,
     * }
     */
    public function extract(array $request): array;

    /**
     * Produce a strictly validated form blueprint proposal from a prompt.
     *
     * @param  array{
     *     prompt: string,
     *     allowedComponents: list<string>,
     *     allowedRules: list<string>,
     *     timeoutSeconds: int,
     * }  $request
     * @return array{
     *     blueprint: array<string, mixed>,
     *     model: string|null,
     * }
     */
    public function scaffold(array $request): array;
}
