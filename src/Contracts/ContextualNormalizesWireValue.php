<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Support\NormalizationContext;

interface ContextualNormalizesWireValue
{
    /**
     * Convert the client wire value into the canonical stored value.
     *
     * Runs after declared sanitizers and before Laravel validation.
     * Must be pure and deterministic and must return a \Eidos\Forms\Support\WireNormalizationFailure
     * instead of throwing for malformed user input.
     */
    public function normalizeWireValueWithContext(mixed $wire, NormalizationContext $context): mixed;

    /**
     * Convert a canonical value (from model, draft, or default) into the wire value sent to the client.
     */
    public function toWireValue(mixed $canonical, NormalizationContext $context): mixed;
}
