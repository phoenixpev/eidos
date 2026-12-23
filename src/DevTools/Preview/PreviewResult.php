<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Preview;

final readonly class PreviewResult
{
    /**
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $hiddenForSubject
     * @param  list<string>  $visibleOnlyForSubject
     * @param  list<string>  $readonlyForSubject
     * @param  array<string, array{viewer: mixed, subject: mixed}>  $featureDifferences
     * @param  list<string>  $notes
     */
    public function __construct(
        public array $schema,
        public string $previewToken,
        public array $hiddenForSubject,
        public array $visibleOnlyForSubject,
        public array $readonlyForSubject,
        public array $featureDifferences,
        public array $notes = [],
    ) {}

    /**
     * @return array{
     *     schema: array<string, mixed>,
     *     previewToken: string,
     *     diff: array{
     *         hiddenForSubject: list<string>,
     *         visibleOnlyForSubject: list<string>,
     *         readonlyForSubject: list<string>,
     *         featureDifferences: array<string, array{viewer: mixed, subject: mixed}>,
     *         notes?: list<string>,
     *     },
     * }
     */
    public function toArray(): array
    {
        $diff = [
            'hiddenForSubject' => $this->hiddenForSubject,
            'visibleOnlyForSubject' => $this->visibleOnlyForSubject,
            'readonlyForSubject' => $this->readonlyForSubject,
            'featureDifferences' => $this->featureDifferences,
        ];

        if ($this->notes !== []) {
            $diff['notes'] = $this->notes;
        }

        return [
            'schema' => $this->schema,
            'previewToken' => $this->previewToken,
            'diff' => $diff,
        ];
    }
}
