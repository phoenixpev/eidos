<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Ux;

final readonly class EmbedSessionStarted
{
    public function __construct(
        public string $formKey,
        public string $origin,
        public int|string|null $tenantId,
        public string $mode,
    ) {}
}
