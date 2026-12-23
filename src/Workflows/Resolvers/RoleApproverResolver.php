<?php

declare(strict_types=1);

namespace Eidos\Forms\Workflows\Resolvers;

use Eidos\Forms\Contracts\ApproverResolverContract;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;

final readonly class RoleApproverResolver implements ApproverResolverContract
{
    public function __construct(
        public string $role,
    ) {}

    public function canApprove(Authenticatable $user, FormSubmission $submission): bool
    {
        unset($submission);

        $resolver = $this->resolveBackend();
        if (method_exists($resolver, 'hasRole')) {
            return (bool) $resolver->hasRole($user, $this->role);
        }

        return false;
    }

    /**
     * @return iterable<Authenticatable>|null
     */
    public function candidates(FormSubmission $submission): ?iterable
    {
        $resolver = $this->resolveBackend();
        if (method_exists($resolver, 'candidates')) {
            $result = $resolver->candidates($this->role, $submission);
            if ($result === null) {
                return null;
            }

            if (is_iterable($result)) {
                $list = [];
                foreach ($result as $item) {
                    if ($item instanceof Authenticatable) {
                        $list[] = $item;
                    }
                }

                return $list;
            }
        }

        return null;
    }

    private function resolveBackend(): object
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.workflows.role_resolver');
            if (is_string($configured) && $configured !== '' && class_exists($configured)) {
                $instance = $container->make($configured);
                if (is_object($instance)) {
                    return $instance;
                }
            }
        }

        return new HasRoleMethodResolver;
    }
}
