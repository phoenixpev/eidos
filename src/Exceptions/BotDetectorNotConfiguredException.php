<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

final class BotDetectorNotConfiguredException extends FormBuilderException
{
    public const ERROR_CODE = 'bot_detector_not_configured';

    public const STATUS_CODE = 500;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = 'Bot detector is not configured.',
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous);
    }

    public static function forDetector(string $detector): self
    {
        return new self(
            message: "Bot detector [{$detector}] is not configured.",
            context: ['detector' => $detector],
        );
    }
}
