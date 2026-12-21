<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

use stdClass;

final readonly class LookupResult
{
    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public array $values = [],
        public bool $found = true,
        public ?string $message = null,
        public array $meta = [],
    ) {}

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $meta
     */
    public static function found(array $values, array $meta = [], ?string $message = null): self
    {
        return new self(
            values: $values,
            found: true,
            message: $message,
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function notFound(?string $message = null, array $meta = []): self
    {
        return new self(
            values: [],
            found: false,
            message: $message,
            meta: $meta,
        );
    }

    /**
     * @return array{found: bool, values: array<string, mixed>|stdClass, message: string|null, meta: array<string, mixed>|stdClass}
     */
    public function toArray(): array
    {
        return [
            'found' => $this->found,
            'values' => $this->values === [] ? new stdClass : $this->values,
            'message' => $this->message,
            'meta' => $this->meta === [] ? new stdClass : $this->meta,
        ];
    }
}
