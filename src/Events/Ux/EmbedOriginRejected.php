<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Ux;

final readonly class EmbedOriginRejected
{
    public function __construct(
        public string $formKey,
        public string $origin,
        public int|string|null $tenantId = null,
        public string $reason = 'origin_not_allowed',
    ) {}
}
