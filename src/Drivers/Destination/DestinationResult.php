<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Destination;

final readonly class DestinationResult
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $driver,
        public bool $ok,
        public ?int $statusCode = null,
        public ?string $message = null,
        public ?string $externalId = null,
        public array $meta = [],
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function success(
        string $driver,
        ?int $statusCode = null,
        ?string $externalId = null,
        array $meta = [],
    ): self {
        return new self(
            driver: $driver,
            ok: true,
            statusCode: $statusCode,
            externalId: $externalId,
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function failure(
        string $driver,
        string $message,
        ?int $statusCode = null,
        array $meta = [],
    ): self {
        return new self(
            driver: $driver,
            ok: false,
            statusCode: $statusCode,
            message: $message,
            meta: $meta,
        );
    }
}
