<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Observability;

final readonly class ExperimentVariantResolved
{
    /**
     * Emitted without user or session identifiers.
     *
     * @param  'user'|'guest'|'session'  $scopeType
     */
    public function __construct(
        public string $key,
        public string $variant,
        public string $scopeType,
    ) {}
}
