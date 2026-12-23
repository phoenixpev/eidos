<?php

declare(strict_types=1);

namespace Eidos\Forms\Policies;

use Closure;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Throwable;

final class FormSubmissionPolicy
{
    public const AUTHORIZER_BINDING = 'form-builder.inbox-authorizer';

    /**
     * @param  (Closure(Authenticatable, string, string, ?FormSubmission): ?bool)|null  $authorizer
     */
    public function __construct(
        private readonly ?Closure $authorizer = null,
        private readonly ?Container $container = null,
    ) {}

    public function viewAny(Authenticatable $user, string $formKey): bool
    {
        return $this->decide($user, 'viewAny', $formKey, null, 'view');
    }

    public function view(Authenticatable $user, FormSubmission $submission): bool
    {
        return $this->decide($user, 'view', $submission->form_key, $submission, 'view');
    }

    public function transition(Authenticatable $user, FormSubmission $submission): bool
    {
        return $this->decide($user, 'transition', $submission->form_key, $submission, 'transition');
    }

    public function export(Authenticatable $user, string $formKey): bool
    {
        return $this->decide($user, 'export', $formKey, null, 'export');
    }

    public function exportSensitive(Authenticatable $user, string $formKey): bool
    {
        $custom = $this->runCustomAuthorizer($user, 'exportSensitive', $formKey, null);
        if ($custom !== null) {
            return $custom;
        }

        if (! $this->decideViaGates($user, $formKey, null, 'export')) {
            return false;
        }

        $sensitiveAbility = $this->readStringConfig(
            'form-builder.admin.abilities.privacy.export_sensitive',
            'form-builder.privacy.export-sensitive',
        );

        return $this->allowsGate($user, $sensitiveAbility);
    }

    public function delete(Authenticatable $user, FormSubmission $submission): bool
    {
        return $this->decide($user, 'delete', $submission->form_key, $submission, 'manage');
    }

    public function manageEditLinks(Authenticatable $user, FormSubmission $submission): bool
    {
        return $this->decide($user, 'manageEditLinks', $submission->form_key, $submission, 'manage');
    }

    public function forceTransition(Authenticatable $user, FormSubmission $submission): bool
    {
        $custom = $this->runCustomAuthorizer($user, 'forceTransition', $submission->form_key, $submission);
        if ($custom !== null) {
            return $custom;
        }

        if (! $this->decideViaGates($user, $submission->form_key, $submission, 'transition')) {
            return false;
        }

        return $this->allowsGate($user, 'form-builder.submissions.forceTransition', $submission);
    }

    public function viewRestrictedHistory(Authenticatable $user, FormSubmission $submission): bool
    {
        $custom = $this->runCustomAuthorizer($user, 'viewRestrictedHistory', $submission->form_key, $submission);
        if ($custom !== null) {
            return $custom;
        }

        if (! $this->decideViaGates($user, $submission->form_key, $submission, 'view')) {
            return false;
        }

        return $this->allowsGate($user, 'form-builder.submissions.viewRestrictedHistory', $submission)
            || $this->allowsGate($user, 'viewRestrictedHistory', $submission);
    }

    private function decide(
        Authenticatable $user,
        string $ability,
        string $formKey,
        ?FormSubmission $submission,
        string $adminAbilityKey,
    ): bool {
        $custom = $this->runCustomAuthorizer($user, $ability, $formKey, $submission);
        if ($custom !== null) {
            return $custom;
        }

        return $this->decideViaGates($user, $formKey, $submission, $adminAbilityKey);
    }

    private function decideViaGates(
        Authenticatable $user,
        string $formKey,
        ?FormSubmission $submission,
        string $adminAbilityKey,
    ): bool {
        $adminAbility = $this->readStringConfig(
            "form-builder.admin.abilities.inbox.{$adminAbilityKey}",
            "form-builder.inbox.{$adminAbilityKey}",
        );

        if (! $this->allowsGate($user, $adminAbility, $submission)) {
            return false;
        }

        $formAbility = $this->resolveFormInboxAbility($formKey);
        if ($formAbility === null || $formAbility === '') {
            return true;
        }

        return $this->allowsGate($user, $formAbility, $submission);
    }

    private function runCustomAuthorizer(
        Authenticatable $user,
        string $ability,
        string $formKey,
        ?FormSubmission $submission,
    ): ?bool {
        $callback = $this->authorizer;

        if ($callback === null) {
            $container = $this->resolveContainer();
            if ($container->bound(self::AUTHORIZER_BINDING)) {
                $bound = $container->make(self::AUTHORIZER_BINDING);
                if ($bound instanceof Closure) {
                    $callback = $bound;
                }
            }
        }

        if ($callback === null) {
            return null;
        }

        $result = $callback($user, $ability, $formKey, $submission);

        return is_bool($result) ? $result : null;
    }

    private function allowsGate(Authenticatable $user, string $ability, ?FormSubmission $submission = null): bool
    {
        $container = $this->resolveContainer();
        if (! $container->bound(GateContract::class)) {
            return false;
        }

        $gate = $container->make(GateContract::class)->forUser($user);

        return $submission !== null
            ? $gate->allows($ability, $submission)
            : $gate->allows($ability);
    }

    private function resolveFormInboxAbility(string $formKey): ?string
    {
        $container = $this->resolveContainer();
        if (! $container->bound(FormBuilderRegistry::class)) {
            return null;
        }

        try {
            $registry = $container->make(FormBuilderRegistry::class);
            if (! $registry->hasForm($formKey)) {
                return null;
            }

            return $this->readFormInboxAbility($registry->resolve($formKey)->getConfig());
        } catch (Throwable) {
            return null;
        }
    }

    private function readFormInboxAbility(object $config): ?string
    {
        if (! method_exists($config, 'getInboxAbility')) {
            return null;
        }

        $ability = $config->getInboxAbility();

        return is_string($ability) && trim($ability) !== '' ? trim($ability) : null;
    }

    private function readStringConfig(string $key, string $default): string
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return $default;
        }

        $raw = $container->make('config')->get($key, $default);

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : $default;
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
