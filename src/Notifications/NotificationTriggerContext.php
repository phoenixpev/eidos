<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

use Eidos\Forms\Models\FormSubmission;

final readonly class NotificationTriggerContext
{
    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $contextVariables
     * @param  array<string, mixed>  $userVariables
     */
    public function __construct(
        public NotificationTrigger $trigger,
        public int $round = 0,
        public ?string $locale = null,
        public array $meta = [],
        public array $contextVariables = [],
        public array $userVariables = [],
        public ?string $viewUrl = null,
        public ?string $editUrl = null,
        public ?string $inboxUrl = null,
        public bool $isResend = false,
        public ?int $resendSequence = null,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function forSubmission(
        FormSubmission $submission,
        NotificationTrigger $trigger,
        array $meta = [],
        ?string $viewUrl = null,
        ?string $editUrl = null,
        ?string $inboxUrl = null,
    ): self {
        return new self(
            trigger: $trigger,
            round: max(0, $submission->workflow_round),
            locale: $submission->locale,
            meta: $meta,
            viewUrl: $viewUrl,
            editUrl: $editUrl,
            inboxUrl: $inboxUrl,
        );
    }
}
