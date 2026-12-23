<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class BotDetectionMisconfiguredException extends FormBuilderException
{
    public const ERROR_CODE = 'bot_detection_misconfigured';

    public const STATUS_CODE = 500;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'Bot detection is misconfigured.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous);
    }

    public static function forDetector(string $detector, string $reason = 'invalid_configuration'): self
    {
        return new self(
            message: "Bot detector [{$detector}] is misconfigured: {$reason}.",
            context: ['detector' => $detector, 'reason' => $reason],
        );
    }
}
