<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows\Resolvers;

use Closure;
use Eidos\Forms\Contracts\ApproverResolverContract;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;

final readonly class UsersApproverResolver implements ApproverResolverContract
{
    /** @var (Closure(FormSubmission): iterable<Authenticatable>)|null */
    private ?Closure $resolver;

    /** @var list<Authenticatable> */
    private array $users;

    /**
     * @param  iterable<Authenticatable>|(Closure(FormSubmission): iterable<Authenticatable>)  $users
     */
    public function __construct(iterable|Closure $users)
    {
        if ($users instanceof Closure) {
            $this->resolver = $users;
            $this->users = [];

            return;
        }

        $this->resolver = null;
        $list = [];
        foreach ($users as $user) {
            if ($user instanceof Authenticatable) {
                $list[] = $user;
            }
        }
        $this->users = $list;
    }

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
        if ($this->resolver === null) {
            return $this->users;
        }

        $resolved = ($this->resolver)($submission);
        $list = [];
        foreach ($resolved as $user) {
            if ($user instanceof Authenticatable) {
                $list[] = $user;
            }
        }

        return $list;
    }
}
