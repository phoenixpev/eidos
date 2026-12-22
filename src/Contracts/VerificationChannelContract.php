<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Verification\VerificationMessage;

interface VerificationChannelContract
{
    public function name(): string;

    public function normalize(string $value, FieldContract $field): string;

    public function mask(string $normalized): string;

    /**
     * Return a human-readable validation error message when invalid, or null when valid.
     */
    public function validateTarget(string $normalized, FieldContract $field): ?string;

    public function send(VerificationMessage $message): void;
}
