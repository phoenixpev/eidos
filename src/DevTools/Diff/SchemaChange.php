<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Diff;

final readonly class SchemaChange
{
    /**
     * @param  list<Recommendation>  $recommendations
     * @param  'certain'|'probable'|null  $confidence
     */
    public function __construct(
        public string $code,
        public ChangeSeverity $severity,
        public bool $handled,
        public ?string $path,
        public ?string $previousPath,
        public string $message,
        public array $recommendations = [],
        public ?string $confidence = null,
        public ?int $line = null,
    ) {}

    /**
     * @return array{
     *     code: string,
     *     severity: string,
     *     handled: bool,
     *     path: string|null,
     *     previousPath: string|null,
     *     message: string,
     *     confidence: string|null,
     *     line: int|null,
     *     recommendations: list<array{kind: string, snippet: string, message?: string}>,
     * }
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'severity' => $this->severity->value,
            'handled' => $this->handled,
            'path' => $this->path,
            'previousPath' => $this->previousPath,
            'message' => $this->message,
            'confidence' => $this->confidence,
            'line' => $this->line,
            'recommendations' => array_map(
                static fn (Recommendation $r): array => $r->toArray(),
                $this->recommendations,
            ),
        ];
    }
}
