<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Preview;

final readonly class PreviewTarget
{
    /**
     * @param  'persona'|'subject'  $kind
     */
    public function __construct(
        public string $kind,
        public string $key,
        public string $label,
    ) {}
}
