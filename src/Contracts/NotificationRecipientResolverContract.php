<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Notifications\AnonymousRoute;
use Eidos\Forms\Notifications\NotificationTriggerContext;
use Illuminate\Contracts\Auth\Authenticatable;

interface NotificationRecipientResolverContract
{
    /**
     * @return iterable<Authenticatable|AnonymousRoute>
     */
    public function resolve(FormSubmission $submission, NotificationTriggerContext $context): iterable;
}
