<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows\Resolvers;

use Closure;
use Eidos\Forms\Contracts\ApproverResolverContract;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;

final readonly class CallbackApproverResolver implements ApproverResolverContract
{
    /**
     * @param  Closure(FormSubmission): iterable<Authenticatable>  $callback
     */
    public function __construct(
        private Closure $callback,
    ) {}

    public function canApprove(Authenticatable $user, FormSubmission $submission): bool
    {
        $target = AbilityApproverResolver::actorIdentity($user);
        if ($target['id'] === '') {
            return false;
        }

        foreach ($this->candidates($submission) as $candidate) {
            $candidateIdentity = AbilityApproverResolver::actorIdentity($candidate);
            if ($candidateIdentity['type'] === $target['type'] && hash_equals($candidateIdentity['id'], $target['id'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<Authenticatable>
     */
    public function candidates(FormSubmission $submission): iterable
    {
        $resolved = ($this->callback)($submission);
        $list = [];
        foreach ($resolved as $candidate) {
            if ($candidate instanceof Authenticatable) {
                $list[] = $candidate;
            }
        }

        return $list;
    }
}
