<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

enum AttemptOutcome: string
{
    case Success = 'success';
    case Retryable = 'retryable';
    case Permanent = 'permanent';
    case RateLimited = 'rate_limited';
    case Timeout = 'timeout';
    case NetworkError = 'network_error';
    case Unknown = 'unknown';

    public function isRetryable(): bool
    {
        return match ($this) {
            self::Retryable, self::RateLimited, self::Timeout, self::NetworkError, self::Unknown => true,
            self::Success, self::Permanent => false,
        };
    }
}
