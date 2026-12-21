<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Eidos\Forms\Availability\AvailabilityState;
use Throwable;

final class FormClosedException extends FormBuilderException
{
    public const ERROR_CODE = 'form_closed';

    public const STATUS_CODE = 410;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly AvailabilityState $state,
        ?string $message = null,
        array $context = [],
        ?Throwable $previous = null,
    ) {
        $closedMessage = $state->closedView !== null ? $state->closedView['message'] : null;
        $resolvedMessage = $message ?? $closedMessage ?? (
            $state->status === AvailabilityState::STATUS_NOT_YET_OPEN
                ? 'This form is not yet open for submissions.'
                : 'This form is closed and no longer accepting submissions.'
        );

        parent::__construct($resolvedMessage, self::ERROR_CODE, self::STATUS_CODE, $context, $previous);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = parent::toArray();
        $payload['availability'] = $this->state->toArray();

        return $payload;
    }
}
