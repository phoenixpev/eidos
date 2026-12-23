<?php

declare(strict_types=1);

namespace Eidos\Forms\Events\Observability;

final readonly class SubmissionFailed
{
    /**
     * @param  'validation'|'transaction'|'pipeline'|'destination'  $stage
     * @param  class-string<\Throwable>|string  $exceptionClass
     */
    public function __construct(
        public string $formKey,
        public int $version,
        public string $transport,
        public string $stage,
        public string $exceptionClass,
    ) {}
}
