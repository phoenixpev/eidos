<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Observability;

final readonly class OptionsResolved
{
    /**
     * @param  'search'|'resolve_selected'|'resolve_selected_batch'  $operation
     * @param  'hit'|'miss'|'not_modified'  $cacheOutcome
     */
    public function __construct(
        public string $formKey,
        public string $field,
        public string $providerId,
        public string $providerClass,
        public string $operation,
        public int $durationMs,
        public int $resultCount,
        public string $cacheOutcome = 'miss',
        public bool $error = false,
    ) {}
}
