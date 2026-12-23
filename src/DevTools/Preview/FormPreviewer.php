<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Preview;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Events\DevTools\FormPreviewedAsSubject;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use ReflectionObject;
use Throwable;

final class FormPreviewer
{
    public function __construct(
        private readonly Container $container,
        private readonly SchemaSerializer $serializer,
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * Compile a read-only preview of `$form` as `$subject` without persisting anything
     * or altering the caller's session.
     *
     * @param  array<string, mixed>  $values
     */
    public function preview(
        AbstractForm $form,
        ?Authenticatable $subject,
        array $values,
        PreviewTarget $target,
        ?Request $request = null,
        ?Authenticatable $viewer = null,
        ?string $ownerKey = null,
    ): PreviewResult {
        $viewer ??= $this->currentUser();
        $formKey = $form->id();
        $tenantId = $this->tenantContext->resolveNormalized($request, enforceStrict: false);

        /** @var list<string> $notes */
        $notes = [];

        $viewerEval = $this->evaluateNodesForUser($form, $viewer, $notes, collectErrors: false);
        $subjectEval = $this->evaluateNodesForUser($form, $subject, $notes, collectErrors: true);

        $hiddenForSubject = [];
        $visibleOnlyForSubject = [];
        $readonlyForSubject = [];

        $allPaths = array_values(array_unique([
            ...array_keys($viewerEval['visible']),
            ...array_keys($subjectEval['visible']),
        ]));
        sort($allPaths);

        foreach ($allPaths as $path) {
            $vVisible = $viewerEval['visible'][$path] ?? false;
            $sVisible = $subjectEval['visible'][$path] ?? false;
            $vEditable = $viewerEval['editable'][$path] ?? false;
            $sEditable = $subjectEval['editable'][$path] ?? false;

            if ($vVisible && ! $sVisible) {
                $hiddenForSubject[] = $path;
            } elseif (! $vVisible && $sVisible) {
                $visibleOnlyForSubject[] = $path;
            }

            if ($sVisible && $vEditable && ! $sEditable) {
                $readonlyForSubject[] = $path;
            }
        }

        /** @var array<string, array{viewer: mixed, subject: mixed}> $featureDifferences */
        $featureDifferences = [];
        $allFeatures = array_values(array_unique([
            ...array_keys($viewerEval['features']),
            ...array_keys($subjectEval['features']),
        ]));
        sort($allFeatures);

        foreach ($allFeatures as $feature) {
            $vVal = $viewerEval['features'][$feature] ?? null;
            $sVal = $subjectEval['features'][$feature] ?? null;
            if ($vVal !== $sVal) {
                $featureDifferences[$feature] = [
                    'viewer' => $vVal,
                    'subject' => $sVal,
                ];
            }
        }

        $resolvedOwnerKey = $ownerKey ?? $this->resolveOwnerKey($request, $viewer);
        $now = CarbonImmutable::now('UTC')->getTimestamp();

        /** @var array<string, class-string<OptionProviderContract>> $allowedProviders */
        $allowedProviders = [];
        $this->collectProviders($form->resolvedSchema(), '', $allowedProviders);

        $previewToken = ContextSigner::issue(new ContextTokenPayload(
            v: 1,
            purpose: 'preview',
            formClass: $form::class,
            formId: $formKey,
            version: $form->version(),
            subjectType: $form->getRecord() !== null ? $form->getRecord()::class : null,
            subjectId: $form->getRecord()?->getKey(),
            tenantId: $tenantId,
            ownerKey: $resolvedOwnerKey,
            idempotencyKey: 'preview_'.Str::random(24),
            optimisticLockHash: null,
            allowedProviders: $allowedProviders,
            allowedUploads: [],
            issuedAt: $now,
            expiresAt: $now + 1800,
            meta: [
                'previewTarget' => $target->label,
                'previewKind' => $target->kind,
                'readOnly' => true,
            ],
        ));

        $schema = $this->withSwappedUser($subject, function () use ($form, $request, $values, $previewToken, $target): array {
            $serialized = $this->serializer->serialize($form, $request);
            $serialized['contextToken'] = $previewToken;
            $serialized['readOnly'] = true;
            $serialized['mode'] = 'view';
            $serialized['preview'] = [
                'active' => true,
                'kind' => $target->kind,
                'key' => $target->key,
                'label' => $target->label,
                'isolatedFeatures' => true,
            ];
            if ($values !== []) {
                $serialized['initialValues'] = $values;
            }

            return $serialized;
        });

        $this->dispatchAuditEvent($formKey, $viewer, $subject, $target, $tenantId);

        return new PreviewResult(
            schema: $schema,
            previewToken: $previewToken,
            hiddenForSubject: $hiddenForSubject,
            visibleOnlyForSubject: $visibleOnlyForSubject,
            readonlyForSubject: $readonlyForSubject,
            featureDifferences: $featureDifferences,
            notes: $notes,
        );
    }

    /**
     * @param  list<string>  $notes
     * @return array{visible: array<string, bool>, editable: array<string, bool>, features: array<string, bool|null>}
     */
    private function evaluateNodesForUser(
        AbstractForm $form,
        ?Authenticatable $user,
        array &$notes,
        bool $collectErrors,
    ): array {
        $visible = [];
        $editable = [];
        $features = [];

        $authContext = [
            'user' => $user,
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => null,
        ];

        $this->withSwappedUser($user, function () use ($form, $user, $authContext, $collectErrors, &$visible, &$editable, &$features, &$notes): void {
            $this->walkEvaluation(
                nodes: $form->resolvedSchema(),
                prefix: '',
                user: $user,
                authContext: $authContext,
                ancestorVisible: true,
                ancestorEditable: true,
                visible: $visible,
                editable: $editable,
                features: $features,
                notes: $notes,
                collectErrors: $collectErrors,
            );
        });

        return [
            'visible' => $visible,
            'editable' => $editable,
            'features' => $features,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, bool>  $visible
     * @param  array<string, bool>  $editable
     * @param  array<string, bool|null>  $features
     * @param  list<string>  $notes
     */
    private function walkEvaluation(
        array $nodes,
        string $prefix,
        ?Authenticatable $user,
        array $authContext,
        bool $ancestorVisible,
        bool $ancestorEditable,
        array &$visible,
        array &$editable,
        array &$features,
        array &$notes,
        bool $collectErrors,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $name = $node->getName();
                $containerPath = $node instanceof Group && $node->getPrefix() !== null && $node->getPrefix() !== ''
                    ? $this->joinPath($prefix, $node->getPrefix())
                    : ($name !== '' ? $this->joinPath($prefix, $name) : $prefix);

                $canSee = $ancestorVisible && $this->evalNodeRule($node, 'canSeeRule', $authContext, $user, $containerPath, $notes, $collectErrors);
                $canEdit = $ancestorEditable && $this->evalNodeRule($node, 'canEditRule', $authContext, $user, $containerPath, $notes, $collectErrors);
                $featureAllowed = $this->evalFeatureFlag($node, $user, $features);

                $childPrefix = match (true) {
                    $node instanceof Repeater => $containerPath.'.*',
                    $node instanceof Group && $node->getPrefix() !== null && $node->getPrefix() !== '' => $containerPath,
                    default => $prefix,
                };

                $this->walkEvaluation(
                    nodes: $node->getChildren(),
                    prefix: $childPrefix,
                    user: $user,
                    authContext: $authContext,
                    ancestorVisible: $canSee && $featureAllowed,
                    ancestorEditable: $canEdit,
                    visible: $visible,
                    editable: $editable,
                    features: $features,
                    notes: $notes,
                    collectErrors: $collectErrors,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $segment = $node->getPath() !== '' ? $node->getPath() : $node->getName();
            $path = $this->joinPath($prefix, $segment);

            $canSee = $ancestorVisible && $this->evalNodeRule($node, 'canSeeRule', $authContext, $user, $path, $notes, $collectErrors);
            $canEdit = $ancestorEditable && $this->evalNodeRule($node, 'canEditRule', $authContext, $user, $path, $notes, $collectErrors);
            $featureAllowed = $this->evalFeatureFlag($node, $user, $features);

            $visible[$path] = $canSee && $featureAllowed;
            $editable[$path] = $canSee && $featureAllowed && $canEdit;
        }
    }

    /**
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $notes
     */
    private function evalNodeRule(
        object $node,
        string $property,
        array $authContext,
        ?Authenticatable $user,
        string $path,
        array &$notes,
        bool $collectErrors,
    ): bool {
        $rule = $this->readProperty($node, $property);
        if ($rule === null || $rule === true) {
            return true;
        }
        if ($rule === false) {
            return false;
        }

        try {
            if ($rule instanceof Closure) {
                return (bool) $rule($authContext);
            }

            if (is_string($rule) && str_starts_with($rule, 'ability:') && $this->container->bound('Illuminate\Contracts\Auth\Access\Gate')) {
                $ability = substr($rule, 8);
                $gate = $this->container->make('Illuminate\Contracts\Auth\Access\Gate');

                return (bool) $gate->forUser($user)->allows($ability);
            }
        } catch (Throwable $exception) {
            if ($collectErrors) {
                $exceptionClass = $exception::class;
                $notes[] = "policy threw for subject on [{$path}]: {$exceptionClass}";
                Log::debug('FormPreviewer policy threw while previewing as subject.', [
                    'path' => $path,
                    'property' => $property,
                    'exception' => $exceptionClass,
                ]);
            }

            return false;
        }

        return true;
    }

    /**
     * Evaluate Pennant feature flag(s) in the isolated configured store (default: 'array').
     *
     * @param  array<string, bool|null>  $features
     */
    private function evalFeatureFlag(object $node, ?Authenticatable $user, array &$features): bool
    {
        if (! $node instanceof AbstractField && ! $node instanceof AbstractContainer) {
            return true;
        }

        $flag = $node->getFeatureFlag();
        if ($flag === null || $flag === []) {
            return true;
        }

        $names = is_string($flag) ? [$flag] : $flag;
        $negated = $node->isFeatureFlagNegated();
        $storeName = $this->featureStoreName();

        $allActive = true;
        foreach ($names as $name) {
            if (! is_string($name) || trim($name) === '') {
                $allActive = false;
                continue;
            }

            $active = $this->checkPennantFlag($name, $user, $storeName);
            $features[$name] = $active;
            if ($active !== true) {
                $allActive = false;
            }
        }

        return $negated ? ! $allActive : $allActive;
    }

    private function checkPennantFlag(string $flag, ?Authenticatable $user, string $storeName): ?bool
    {
        $featureClass = 'Laravel\\Pennant\\Feature';
        if (class_exists($featureClass) && is_callable([$featureClass, 'store'])) {
            try {
                $store = call_user_func([$featureClass, 'store'], $storeName);
                if (is_object($store) && is_callable([$store, 'for'])) {
                    $scoped = call_user_func([$store, 'for'], $user);
                    if (is_object($scoped) && is_callable([$scoped, 'active'])) {
                        return (bool) call_user_func([$scoped, 'active'], $flag);
                    }
                }
            } catch (Throwable) {
                return null;
            }
        }

        if ($this->container->bound('config')) {
            $configured = $this->container->make('config')->get("form-builder.features.flags.{$flag}");
            if (is_bool($configured)) {
                return $configured;
            }
        }

        return null;
    }

    /**
     * Swap the guard user in-memory ONLY (never writes session) and restore unconditionally in finally.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withSwappedUser(?Authenticatable $subject, Closure $callback): mixed
    {
        if (! $this->container->bound(AuthFactory::class) && ! $this->container->bound('auth')) {
            return $callback();
        }

        $auth = $this->container->bound(AuthFactory::class)
            ? $this->container->make(AuthFactory::class)
            : $this->container->make('auth');

        $guard = $auth->guard();
        $original = $guard->user();

        try {
            if ($subject !== null) {
                $guard->setUser($subject);
            } elseif ($guard instanceof StatefulGuard) {
                $guard->forgetUser();
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }

            return $callback();
        } finally {
            if ($original instanceof Authenticatable) {
                $guard->setUser($original);
            } elseif ($guard instanceof StatefulGuard) {
                $guard->forgetUser();
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, class-string<OptionProviderContract>>  $allowedProviders
     */
    private function collectProviders(array $nodes, string $prefix, array &$allowedProviders): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $childPrefix = $node instanceof Repeater
                    ? $this->joinPath($prefix, $node->getName()).'.*'
                    : ($node instanceof Group && $node->getPrefix() !== null && $node->getPrefix() !== ''
                        ? $this->joinPath($prefix, $node->getPrefix())
                        : $prefix);
                $this->collectProviders($node->getChildren(), $childPrefix, $allowedProviders);

                continue;
            }

            if ($node instanceof AbstractOptionField) {
                $provider = $node->getOptionProvider();
                if ($provider !== null) {
                    $path = $this->joinPath($prefix, $node->getPath() !== '' ? $node->getPath() : $node->getName());
                    $allowedProviders[$path] = $provider instanceof OptionProviderContract ? $provider::class : $provider;
                }
            }
        }
    }

    private function dispatchAuditEvent(
        string $formKey,
        ?Authenticatable $viewer,
        ?Authenticatable $subject,
        PreviewTarget $target,
        ?string $tenantId,
    ): void {
        if (! $this->container->bound(EventDispatcher::class) && ! $this->container->bound('events')) {
            return;
        }

        $dispatcher = $this->container->bound(EventDispatcher::class)
            ? $this->container->make(EventDispatcher::class)
            : $this->container->make('events');

        $viewerId = $viewer?->getAuthIdentifier();
        $subjectId = $subject?->getAuthIdentifier();

        $dispatcher->dispatch(new FormPreviewedAsSubject(
            formKey: $formKey,
            viewerType: $viewer !== null ? $viewer::class : null,
            viewerId: is_int($viewerId) || is_string($viewerId) ? $viewerId : null,
            subjectType: $subject !== null ? $subject::class : null,
            subjectId: is_int($subjectId) || is_string($subjectId) ? $subjectId : null,
            persona: $target->kind === 'persona' ? $target->key : null,
            tenantId: $tenantId,
            at: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
        ));
    }

    private function resolveOwnerKey(?Request $request, ?Authenticatable $viewer): string
    {
        if ($request !== null) {
            return ContextSigner::resolveOwnerKey($request);
        }

        if ($viewer !== null) {
            $id = $viewer->getAuthIdentifier();

            return 'user:'.(is_int($id) || is_string($id) ? (string) $id : '');
        }

        return 'preview:anonymous';
    }

    private function currentUser(): ?Authenticatable
    {
        if (! $this->container->bound(AuthFactory::class) && ! $this->container->bound('auth')) {
            return null;
        }

        $auth = $this->container->bound(AuthFactory::class)
            ? $this->container->make(AuthFactory::class)
            : $this->container->make('auth');
        $user = $auth->guard()->user();

        return $user instanceof Authenticatable ? $user : null;
    }

    private function featureStoreName(): string
    {
        if (! $this->container->bound('config')) {
            return 'array';
        }

        $configured = $this->container->make('config')->get('form-builder.dev_tooling.preview_as.feature_store', 'array');

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : 'array';
    }

    private function readProperty(object $target, string $property): mixed
    {
        $reflection = new ReflectionObject($target);
        while ($reflection !== false) {
            if ($reflection->hasProperty($property)) {
                $prop = $reflection->getProperty($property);

                return $prop->isInitialized($target) ? $prop->getValue($target) : null;
            }
            $reflection = $reflection->getParentClass();
        }

        return null;
    }

    private function joinPath(string $prefix, string $segment): string
    {
        if ($prefix === '') {
            return $segment;
        }

        if ($segment === '') {
            return $prefix;
        }

        return $prefix.'.'.$segment;
    }
}
