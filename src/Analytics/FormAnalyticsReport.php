<?php

declare(strict_types=1);

namespace Eidos\Forms\Analytics;

final readonly class FormAnalyticsReport
{
    /**
     * @param  array{
     *     views: int,
     *     starts: int,
     *     submissions: int,
     *     completionRate: float|null,
     *     medianCompletionMs: float|null,
     * }  $summary
     * @param  list<FieldMetric>  $fields
     * @param  list<FunnelStep>  $funnel
     * @param  list<string>  $variants
     */
    public function __construct(
        public string $formKey,
        public int $version,
        public string $from,
        public string $to,
        public array $summary,
        public array $fields,
        public array $funnel,
        public array $variants = [],
        public bool $allVersions = false,
    ) {}

    /**
     * @return array{
     *     formKey: string,
     *     version: int,
     *     from: string,
     *     to: string,
     *     summary: array{
     *         views: int,
     *         starts: int,
     *         submissions: int,
     *         completionRate: float|null,
     *         medianCompletionMs: float|null,
     *     },
     *     fields: list<array<string, mixed>>,
     *     funnel: list<array<string, mixed>>,
     *     variants?: list<string>,
     *     allVersions?: bool,
     * }
     */
    public function toArray(): array
    {
        $payload = [
            'formKey' => $this->formKey,
            'version' => $this->version,
            'from' => $this->from,
            'to' => $this->to,
            'summary' => $this->summary,
            'fields' => array_map(static fn (FieldMetric $field): array => $field->toArray(), $this->fields),
            'funnel' => array_map(static fn (FunnelStep $step): array => $step->toArray(), $this->funnel),
        ];

        if ($this->variants !== []) {
            $payload['variants'] = $this->variants;
        }

        if ($this->allVersions) {
            $payload['allVersions'] = true;
        }

        return $payload;
    }
}
