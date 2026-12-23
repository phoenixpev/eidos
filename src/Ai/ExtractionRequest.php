<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

final readonly class ExtractionRequest
{
    /**
     * @param  array<string, array{label: string, type: string, enum?: list<string>, hint?: string}>  $fields
     */
    public function __construct(
        public string $disk,
        public string $path,
        public string $mime,
        public array $fields,
        public string $locale,
        public int $timeoutSeconds,
    ) {}

    /**
     * @return array{
     *     disk: string,
     *     path: string,
     *     mime: string,
     *     fields: array<string, array{label: string, type: string, enum?: list<string>, hint?: string}>,
     *     locale: string,
     *     timeoutSeconds: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'disk' => $this->disk,
            'path' => $this->path,
            'mime' => $this->mime,
            'fields' => $this->fields,
            'locale' => $this->locale,
            'timeoutSeconds' => $this->timeoutSeconds,
        ];
    }
}
