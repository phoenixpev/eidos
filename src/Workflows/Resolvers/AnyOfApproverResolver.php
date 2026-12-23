<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows\Resolvers;

use Eidos\Forms\Contracts\ApproverResolverContract;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;

final readonly class AnyOfApproverResolver implements ApproverResolverContract
{
    /** @var list<ApproverResolverContract> */
    public array $resolvers;

    public function __construct(ApproverResolverContract ...$resolvers)
    {
        $this->resolvers = array_values($resolvers);
    }

    public function canApprove(Authenticatable $user, FormSubmission $submission): bool
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver->canApprove($user, $submission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Enumerable only when every inner resolver is enumerable.
     *
     * @return list<Authenticatable>|null
     */
    public function candidates(FormSubmission $submission): ?iterable
    {
        /** @var array<string, Authenticatable> $unique */
        $unique = [];

        foreach ($this->resolvers as $resolver) {
            $batch = $resolver->candidates($submission);
            if ($batch === null) {
                return null;
            }

            foreach ($batch as $candidate) {
                $identity = AbilityApproverResolver::actorIdentity($candidate);
                $unique[$identity['type'].'|'.$identity['id']] = $candidate;
            }
        }

        return array_values($unique);
    }

    public function isCheckOnly(): bool
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver instanceof AbilityApproverResolver) {
                return true;
            }
            if ($resolver instanceof self && $resolver->isCheckOnly()) {
                return true;
            }
        }

        return false;
    }
}
