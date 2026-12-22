<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Dsr;

final readonly class DsrVerification
{
    public VerificationMethod $method;

    public function __construct(
        VerificationMethod|string $method,
        public ?string $note = null,
    ) {
        $this->method = $method instanceof VerificationMethod
            ? $method
            : VerificationMethod::from($method);
    }
}
