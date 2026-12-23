<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

final readonly class FieldPrivacyEntry
{
    /**
     * @param  list<string>  $categories
     * @param  list<string>  $destinations
     */
    public function __construct(
        public string $path,
        public array $categories,
        public ?Sensitivity $sensitivity,
        public bool $encrypted,
        public bool $redacted,
        public ?string $masked,
        public ?string $retention,
        public ?string $subjectIdentifier,
        public array $destinations = [],
        public bool $notPii = false,
    ) {}

    /**
     * @return array{
     *     path: string,
     *     categories: list<string>,
     *     sensitivity: string|null,
     *     encrypted: bool,
     *     redacted: bool,
     *     masked: string|null,
     *     retention: string|null,
     *     subjectIdentifier: string|null,
     *     destinations: list<string>,
     *     notPii: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'categories' => $this->categories,
            'sensitivity' => $this->sensitivity?->value,
            'encrypted' => $this->encrypted,
            'redacted' => $this->redacted,
            'masked' => $this->masked,
            'retention' => $this->retention,
            'subjectIdentifier' => $this->subjectIdentifier,
            'destinations' => $this->destinations,
            'notPii' => $this->notPii,
        ];
    }
}
