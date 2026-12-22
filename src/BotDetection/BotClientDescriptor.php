<?php

declare(strict_types=1);

namespace Eidos\Forms\BotDetection;

final readonly class BotClientDescriptor
{
    /**
     * @param  array<string, mixed>  $props  JSON-serializable, secret-free descriptor properties
     */
    public function __construct(
        public string $name,
        public string $driver,
        public array $props,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'driver' => $this->driver,
            ...$this->props,
        ];
    }
}
