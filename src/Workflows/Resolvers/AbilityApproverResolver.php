<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows\Resolvers;

use Eidos\Forms\Contracts\ApproverResolverContract;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final readonly class AbilityApproverResolver implements ApproverResolverContract
{
    public function __construct(
        public string $ability,
    ) {}

    public function canApprove(Authenticatable $user, FormSubmission $submission): bool
    {
        return Gate::forUser($user)->allows($this->ability, $submission)
            || Gate::forUser($user)->allows($this->ability);
    }

    /**
     * Check-only resolver: candidates cannot be enumerated.
     *
     * @return iterable<Authenticatable>|null
     */
    public function candidates(FormSubmission $submission): ?iterable
    {
        return null;
    }

    /**
     * Helper to extract consistent morph identity from an authenticatable actor.
     *
     * @return array{type: string, id: string}
     */
    public static function actorIdentity(Authenticatable $user): array
    {
        if ($user instanceof Model) {
            $key = $user->getKey();

            return [
                'type' => $user->getMorphClass(),
                'id' => is_int($key) || is_string($key) ? (string) $key : '',
            ];
        }

        $identifier = $user->getAuthIdentifier();

        return [
            'type' => $user::class,
            'id' => is_int($identifier) || is_string($identifier) ? (string) $identifier : '',
        ];
    }
}
