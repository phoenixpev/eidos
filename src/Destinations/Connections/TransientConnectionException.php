<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Connections;

use RuntimeException;
use Throwable;

final class TransientConnectionException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $retryAfterSeconds = null,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
