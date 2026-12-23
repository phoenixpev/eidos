<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Eidos\Forms\Models\FormSubmission;

final class OptimisticLockException extends FormBuilderException
{
    public const ERROR_CODE = 'optimistic_lock_conflict';

    public const STATUS_CODE = 409;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = 'This record was updated by someone else. Please reload and try again.',
        public readonly ?string $currentUpdatedAt = null,
        array $context = [],
        ?\Throwable $previous = null,
        array $details = [],
    ) {
        parent::__construct($message, self::ERROR_CODE, self::STATUS_CODE, $context, $previous, $details);
    }

    public static function forVersionMismatch(FormSubmission $locked): self
    {
        return new self(
            currentUpdatedAt: $locked->updated_at?->utc()->toIso8601String(),
            context: [
                'submission_id' => $locked->id,
                'current_lock_version' => $locked->lock_version,
            ],
            details: [
                'current_lock_version' => $locked->lock_version,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = parent::toArray();

        if ($this->currentUpdatedAt !== null) {
            $payload['currentUpdatedAt'] = $this->currentUpdatedAt;
        }

        return $payload;
    }
}
