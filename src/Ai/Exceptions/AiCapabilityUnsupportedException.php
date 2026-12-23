<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai\Exceptions;

use Eidos\Forms\Support\FormErrorCode;
use RuntimeException;

final class AiCapabilityUnsupportedException extends RuntimeException
{
    public function __construct(string $capability, string $driver)
    {
        parent::__construct("AI driver [{$driver}] does not support capability [{$capability}].");
    }

    public function errorCode(): FormErrorCode
    {
        return FormErrorCode::AiCapabilityUnsupported;
    }

    public function statusCode(): int
    {
        return 501;
    }
}
