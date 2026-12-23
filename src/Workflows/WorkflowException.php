<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows;

use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;
use Throwable;

final class WorkflowException extends FormBuilderException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public static function guardDenied(string $reason, array $details = [], ?Throwable $previous = null): self
    {
        return new self(
            message: $reason !== '' ? $reason : 'This transition is denied by workflow rules.',
            errorCode: FormErrorCode::GuardDenied->value,
            statusCode: 422,
            previous: $previous,
            details: $details,
        );
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function transitionNotAllowed(string $transition, ?string $status = null, array $details = []): self
    {
        $mergedDetails = ['transition' => $transition, ...$details];
        if ($status !== null) {
            $mergedDetails['status'] = $status;
        }

        return new self(
            message: 'This transition is not available.',
            errorCode: FormErrorCode::TransitionNotAllowed->value,
            statusCode: 422,
            details: $mergedDetails,
        );
    }

    public static function commentRequired(string $transition): self
    {
        return new self(
            message: 'A comment is required for this transition.',
            errorCode: FormErrorCode::CommentRequired->value,
            statusCode: 422,
            details: ['transition' => $transition],
        );
    }

    public static function alreadyDecided(string $stage, int $round): self
    {
        return new self(
            message: 'You have already recorded a decision for this stage.',
            errorCode: FormErrorCode::AlreadyDecided->value,
            statusCode: 422,
            details: ['stage' => $stage, 'round' => $round],
        );
    }

    public static function selfApprovalForbidden(): self
    {
        return new self(
            message: 'Submitters cannot approve their own submissions.',
            errorCode: FormErrorCode::SelfApprovalForbidden->value,
            statusCode: 422,
        );
    }

    public static function submissionNotProcessed(string $processingStatus): self
    {
        return new self(
            message: 'Transitions cannot run until submission processing completes.',
            errorCode: FormErrorCode::SubmissionNotProcessed->value,
            statusCode: 422,
            details: ['processingStatus' => $processingStatus],
        );
    }

    public static function forbidden(string $message = 'You are not allowed to perform this transition.'): self
    {
        return new self(
            message: $message,
            errorCode: FormErrorCode::Forbidden->value,
            statusCode: 403,
        );
    }

    public static function submissionLocked(string $reason = 'submission_locked'): self
    {
        return new self(
            message: 'This submission can no longer be modified.',
            errorCode: FormErrorCode::SubmissionLocked->value,
            statusCode: 409,
            details: ['reason' => $reason],
        );
    }
}
