<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;

interface ApproverResolverContract
{
    public function canApprove(Authenticatable $user, FormSubmission $submission): bool;

    /**
     * Return enumerable candidate approvers, or null when the resolver is check-only.
     *
     * @return iterable<Authenticatable>|null
     */
    public function candidates(FormSubmission $submission): ?iterable;
}
