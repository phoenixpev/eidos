<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms;

use Closure;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class FormChain
{
    /** @var list<string> */
    private const array FORBIDDEN_KEYS = ['__proto__', 'constructor', 'prototype'];

    private const int MAX_PRUNE_PASSES = 16;

    private string $id;

    /**
     * @var list<array{
     *     key: string,
     *     formClass: class-string<AbstractForm>,
     *     label: ?string,
     *     when: ?Closure,
     *     configure: ?Closure,
     * }>
     */
    private array $steps = [];

    private ?int $ttlMinutes = null;

    private int|string|null $subjectId = null;

    private ?CacheRepository $cache = null;

    private ?Closure $onComplete = null;

    private function __construct(string $id)
    {
        $trimmed = trim($id);
        if (
            $trimmed === ''
            || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1
            || in_array($trimmed, self::FORBIDDEN_KEYS, true)
        ) {
            throw new InvalidArgumentException("Invalid form chain identifier [{$id}].");
        }

        $this->id = $trimmed;
    }

    public static function make(string $id): self
    {
        return new self($id);
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     * @param  (Closure(array<string, mixed>): bool)|null  $when
     * @param  (Closure(AbstractForm, array<string, mixed>): void)|null  $configure
     */
    public function step(
        string $key,
        string $formClass,
        ?string $label = null,
        ?Closure $when = null,
        ?Closure $configure = null,
    ): static {
        $trimmedKey = trim($key);
        if (
            $trimmedKey === ''
            || preg_match('/[\x00-\x1F\x7F]/', $trimmedKey) === 1
            || in_array($trimmedKey, self::FORBIDDEN_KEYS, true)
        ) {
            throw new InvalidArgumentException("Invalid form chain step key [{$key}].");
        }

        foreach ($this->steps as $existing) {
            if ($existing['key'] === $trimmedKey) {
                throw new InvalidArgumentException("Duplicate step key [{$trimmedKey}] in form chain [{$this->id}].");
            }
        }

        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            throw new InvalidArgumentException("Form chain step class [{$formClass}] must extend ".AbstractForm::class.'.');
        }

        $this->steps[] = [
            'key' => $trimmedKey,
            'formClass' => $formClass,
            'label' => $label !== null && trim($label) !== '' ? $label : null,
            'when' => $when,
            'configure' => $configure,
        ];

        return $this;
    }

    /**
     * @param  list<class-string<AbstractForm>>  $formClasses
     */
    public function steps(array $formClasses): static
    {
        foreach ($formClasses as $formClass) {
            if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
                throw new InvalidArgumentException("Form chain step class [{$formClass}] must extend ".AbstractForm::class.'.');
            }

            $form = $this->instantiateForm($formClass);
            $this->step($form->id(), $formClass);
        }

        return $this;
    }

    public function ttlMinutes(int $minutes): static
    {
        if ($minutes < 1) {
            throw new InvalidArgumentException('FormChain ttlMinutes must be at least 1.');
        }

        $this->ttlMinutes = $minutes;

        return $this;
    }

    public function forSubject(int|string|null $subjectId): static
    {
        $this->subjectId = $subjectId;

        return $this;
    }

    public function withCache(?CacheRepository $cache): static
    {
        $this->cache = $cache;

        return $this;
    }

    /**
     * @param  Closure(array<string, mixed>, array<string, mixed>): mixed  $callback
     */
    public function onComplete(Closure $callback): static
    {
        $this->onComplete = $callback;

        return $this;
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * @return array{
     *     chainId: string,
     *     currentStepKey: string|null,
     *     completedSteps: list<string>,
     *     context: array<string, mixed>,
     *     completed: bool,
     * }
     */
    public function state(?Request $request = null, bool $redact = true): array
    {
        $scope = $this->resolveScope($request);
        $stored = $this->loadStoredState($scope);
        $context = $this->decryptContext($stored['context'], $scope['encryptionContext']);
        $completedSteps = $stored['completedSteps'];
        $activeSteps = $this->resolveActiveSteps($context);
        $currentStepKey = $this->resolveCurrentStepKey($activeSteps, $completedSteps);

        return [
            'chainId' => $this->id,
            'currentStepKey' => $currentStepKey,
            'completedSteps' => $completedSteps,
            'context' => $redact ? $this->redactContext($context) : $context,
            'completed' => $activeSteps !== [] && $currentStepKey === null,
        ];
    }

    public function currentForm(?Request $request = null, ?string $stepKey = null): AbstractForm
    {
        $this->assertHasSteps();

        $scope = $this->resolveScope($request);
        $stored = $this->loadStoredState($scope);
        $context = $this->decryptContext($stored['context'], $scope['encryptionContext']);
        $completedSteps = $stored['completedSteps'];
        $activeSteps = $this->resolveActiveSteps($context);
        $currentStepKey = $this->resolveCurrentStepKey($activeSteps, $completedSteps);

        $targetKey = $this->resolveAccessibleStepKey($activeSteps, $currentStepKey, $completedSteps, $stepKey);
        $stepDef = $this->findStep($targetKey);

        return $this->instantiateStepForm($stepDef, $context);
    }

    /**
     * @return array{
     *     chain: array{
     *         id: string,
     *         currentStep: string,
     *         currentIndex: int,
     *         totalSteps: int,
     *         completed: bool,
     *         steps: list<array{key: string, formId: string, label: string, status: 'active'|'complete'|'incomplete'|'skipped'}>,
     *     },
     *     form: array<string, mixed>,
     *     context: array<string, mixed>,
     * }
     */
    public function toInertiaProps(?Request $request = null, ?string $stepKey = null): array
    {
        $this->assertHasSteps();

        $request ??= $this->resolveCurrentRequest();
        $scope = $this->resolveScope($request);
        $stored = $this->loadStoredState($scope);
        $context = $this->decryptContext($stored['context'], $scope['encryptionContext']);
        $completedSteps = $stored['completedSteps'];
        $activeSteps = $this->resolveActiveSteps($context);
        $currentStepKey = $this->resolveCurrentStepKey($activeSteps, $completedSteps);

        $targetKey = $this->resolveAccessibleStepKey($activeSteps, $currentStepKey, $completedSteps, $stepKey);
        $stepDef = $this->findStep($targetKey);
        $form = $this->instantiateStepForm($stepDef, $context);

        /** @var array<string, true> $activeKeyMap */
        $activeKeyMap = [];
        $currentIndex = 0;
        foreach ($activeSteps as $index => $activeStep) {
            $activeKeyMap[$activeStep['key']] = true;
            if ($activeStep['key'] === $targetKey) {
                $currentIndex = $index;
            }
        }

        /** @var list<array{key: string, formId: string, label: string, status: 'active'|'complete'|'incomplete'|'skipped'}> $stepsMeta */
        $stepsMeta = [];
        foreach ($this->steps as $declaredStep) {
            $declaredKey = $declaredStep['key'];
            $declaredForm = $declaredKey === $targetKey
                ? $form
                : $this->instantiateForm($declaredStep['formClass']);

            if (! isset($activeKeyMap[$declaredKey])) {
                $status = 'skipped';
            } elseif ($declaredKey === $targetKey) {
                $status = 'active';
            } elseif (in_array($declaredKey, $completedSteps, true)) {
                $status = 'complete';
            } else {
                $status = 'incomplete';
            }

            $stepsMeta[] = [
                'key' => $declaredKey,
                'formId' => $declaredForm->id(),
                'label' => $declaredStep['label'] ?? Str::headline($declaredKey),
                'status' => $status,
            ];
        }

        return [
            'chain' => [
                'id' => $this->id,
                'currentStep' => $targetKey,
                'currentIndex' => $currentIndex,
                'totalSteps' => count($activeSteps),
                'completed' => $currentStepKey === null,
                'steps' => $stepsMeta,
            ],
            'form' => $form->toInertiaProps($request),
            'context' => $this->redactContext($context),
        ];
    }

    /**
     * @return array{
     *     status: 'next_step'|'completed',
     *     chainId: string,
     *     submittedStep: string,
     *     nextStep: string|null,
     *     stepResult: mixed,
     *     completionResult: mixed,
     *     context: array<string, mixed>,
     * }
     */
    public function submitCurrent(Request $request, ?string $stepKey = null): array
    {
        $this->assertHasSteps();

        $scope = $this->resolveScope($request);
        $stored = $this->loadStoredState($scope);
        $context = $this->decryptContext($stored['context'], $scope['encryptionContext']);
        $completedSteps = $stored['completedSteps'];
        $stepResults = $stored['stepResults'];
        $activeSteps = $this->resolveActiveSteps($context);
        $currentStepKey = $this->resolveCurrentStepKey($activeSteps, $completedSteps);

        $targetKey = $this->resolveAccessibleStepKey($activeSteps, $currentStepKey, $completedSteps, $stepKey);
        $stepDef = $this->findStep($targetKey);

        $form = $this->instantiateStepForm($stepDef, $context);

        $stepResult = $form->submit($request);

        if ($stepResult instanceof Response && $stepResult->getStatusCode() >= 400) {
            return [
                'status' => 'next_step',
                'chainId' => $this->id,
                'submittedStep' => $targetKey,
                'nextStep' => $currentStepKey ?? $targetKey,
                'stepResult' => $stepResult,
                'completionResult' => null,
                'context' => $this->redactContext($context),
            ];
        }

        $rawValidated = $form->getLastValidatedData();
        if ($rawValidated === null) {
            $fallback = $context[$targetKey] ?? null;
            if (is_array($fallback)) {
                /** @var array<string, mixed> $fallback */
                $rawValidated = $fallback;
            } else {
                $rawValidated = $form->validateRequest($request, isSubmit: true)['data'];
            }
        }

        $excludedPaths = $form->getExcludedFromDraftPaths();
        $stepPayload = $excludedPaths !== []
            ? PathResolver::forgetAtPaths($rawValidated, $excludedPaths)
            : $rawValidated;

        $strippedPayload = FieldEncryption::stripMarkers($stepPayload);
        /** @var array<string, mixed> $stepPayload */
        $stepPayload = is_array($strippedPayload) ? $strippedPayload : [];

        $context[$targetKey] = $stepPayload;
        if (! in_array($targetKey, $completedSteps, true)) {
            $completedSteps[] = $targetKey;
        }

        $stepResults[$targetKey] = $stepResult;

        $this->pruneInactiveSteps($context, $completedSteps, $stepResults);

        $normalizedResults = $this->normalizeCacheableResults($stepResults);

        $nextActiveSteps = $this->resolveActiveSteps($context);
        $nextStepKey = $this->resolveCurrentStepKey($nextActiveSteps, $completedSteps);

        if ($nextStepKey === null) {
            $completionResult = $this->onComplete !== null
                ? ($this->onComplete)($context, $normalizedResults)
                : null;

            $this->resolveCache()->forget($scope['cacheKey']);

            return [
                'status' => 'completed',
                'chainId' => $this->id,
                'submittedStep' => $targetKey,
                'nextStep' => null,
                'stepResult' => $stepResult,
                'completionResult' => $completionResult,
                'context' => $this->redactContext($context),
            ];
        }

        $this->persistStoredState(
            scope: $scope,
            completedSteps: $completedSteps,
            context: $context,
            stepResults: $normalizedResults,
        );

        return [
            'status' => 'next_step',
            'chainId' => $this->id,
            'submittedStep' => $targetKey,
            'nextStep' => $nextStepKey,
            'stepResult' => $stepResult,
            'completionResult' => null,
            'context' => $this->redactContext($context),
        ];
    }

    public function goToStep(string $stepKey, ?Request $request = null): bool
    {
        if ($this->steps === []) {
            return false;
        }

        $scope = $this->resolveScope($request);
        $stored = $this->loadStoredState($scope);
        $context = $this->decryptContext($stored['context'], $scope['encryptionContext']);
        $completedSteps = $stored['completedSteps'];
        $activeSteps = $this->resolveActiveSteps($context);
        $currentStepKey = $this->resolveCurrentStepKey($activeSteps, $completedSteps);

        return $this->isStepAccessible($activeSteps, $currentStepKey, $completedSteps, $stepKey);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function mergeContext(array $values, ?Request $request = null): static
    {
        $scope = $this->resolveScope($request);
        $stored = $this->loadStoredState($scope);
        $context = $this->decryptContext($stored['context'], $scope['encryptionContext']);
        $completedSteps = $stored['completedSteps'];
        $stepResults = $stored['stepResults'];

        $cleanedValues = FieldEncryption::stripMarkers($values);
        if (! is_array($cleanedValues)) {
            $cleanedValues = [];
        }

        foreach ($cleanedValues as $key => $value) {
            if (! is_string($key) || in_array($key, self::FORBIDDEN_KEYS, true)) {
                continue;
            }

            if (is_array($value) && isset($context[$key]) && is_array($context[$key])) {
                /** @var array<string, mixed> $base */
                $base = $context[$key];
                /** @var array<string, mixed> $overlay */
                $overlay = $value;
                $context[$key] = array_replace_recursive($base, $overlay);
            } else {
                $context[$key] = $value;
            }
        }

        $this->pruneInactiveSteps($context, $completedSteps, $stepResults);

        $this->persistStoredState(
            scope: $scope,
            completedSteps: $completedSteps,
            context: $context,
            stepResults: $stepResults,
        );

        return $this;
    }

    public function reset(?Request $request = null): void
    {
        $scope = $this->resolveScope($request);
        $this->resolveCache()->forget($scope['cacheKey']);
    }

    private function assertHasSteps(): void
    {
        if ($this->steps === []) {
            throw new InvalidArgumentException("Form chain [{$this->id}] has no steps configured.");
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{key: string, formClass: class-string<AbstractForm>, label: ?string, when: ?Closure, configure: ?Closure}>
     */
    private function resolveActiveSteps(array $context): array
    {
        $active = [];

        foreach ($this->steps as $step) {
            if ($step['when'] === null || (bool) ($step['when'])($context)) {
                $active[] = $step;
            }
        }

        return $active;
    }

    /**
     * @param  list<array{key: string, formClass: class-string<AbstractForm>, label: ?string, when: ?Closure, configure: ?Closure}>  $activeSteps
     * @param  list<string>  $completedSteps
     */
    private function resolveCurrentStepKey(array $activeSteps, array $completedSteps): ?string
    {
        foreach ($activeSteps as $step) {
            if (! in_array($step['key'], $completedSteps, true)) {
                return $step['key'];
            }
        }

        return null;
    }

    /**
     * @param  list<array{key: string, formClass: class-string<AbstractForm>, label: ?string, when: ?Closure, configure: ?Closure}>  $activeSteps
     * @param  list<string>  $completedSteps
     */
    private function isStepAccessible(
        array $activeSteps,
        ?string $currentStepKey,
        array $completedSteps,
        string $stepKey,
    ): bool {
        $isActive = false;
        foreach ($activeSteps as $step) {
            if ($step['key'] === $stepKey) {
                $isActive = true;

                break;
            }
        }

        if (! $isActive) {
            return false;
        }

        return $stepKey === $currentStepKey || in_array($stepKey, $completedSteps, true);
    }

    /**
     * @param  list<array{key: string, formClass: class-string<AbstractForm>, label: ?string, when: ?Closure, configure: ?Closure}>  $activeSteps
     * @param  list<string>  $completedSteps
     */
    private function resolveAccessibleStepKey(
        array $activeSteps,
        ?string $currentStepKey,
        array $completedSteps,
        ?string $requestedStepKey,
    ): string {
        if ($activeSteps === []) {
            throw new InvalidArgumentException("Form chain [{$this->id}] has no active steps.");
        }

        if ($requestedStepKey === null) {
            if ($currentStepKey !== null) {
                return $currentStepKey;
            }

            return $activeSteps[count($activeSteps) - 1]['key'];
        }

        if (! $this->isStepAccessible($activeSteps, $currentStepKey, $completedSteps, $requestedStepKey)) {
            throw new FormBuilderException(
                "Form chain step [{$requestedStepKey}] cannot be accessed out of order.",
                'forbidden_chain_step',
                403,
            );
        }

        return $requestedStepKey;
    }

    /**
     * @return array{key: string, formClass: class-string<AbstractForm>, label: ?string, when: ?Closure, configure: ?Closure}
     */
    private function findStep(string $stepKey): array
    {
        foreach ($this->steps as $step) {
            if ($step['key'] === $stepKey) {
                return $step;
            }
        }

        throw new InvalidArgumentException("Form chain step [{$stepKey}] does not exist in chain [{$this->id}].");
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<string>  $completedSteps
     * @param  array<string, mixed>  $stepResults
     */
    private function pruneInactiveSteps(array &$context, array &$completedSteps, array &$stepResults): void
    {
        for ($pass = 0; $pass < self::MAX_PRUNE_PASSES; $pass++) {
            $pruned = false;

            foreach ($this->steps as $step) {
                if ($step['when'] === null) {
                    continue;
                }

                $stepKey = $step['key'];
                if ((bool) ($step['when'])($context)) {
                    continue;
                }

                if (in_array($stepKey, $completedSteps, true)) {
                    $completedSteps = array_values(array_filter(
                        $completedSteps,
                        static fn (string $completed): bool => $completed !== $stepKey,
                    ));
                    $pruned = true;
                }

                if (array_key_exists($stepKey, $context)) {
                    unset($context[$stepKey]);
                    $pruned = true;
                }

                if (array_key_exists($stepKey, $stepResults)) {
                    unset($stepResults[$stepKey]);
                    $pruned = true;
                }
            }

            if (! $pruned) {
                break;
            }
        }
    }

    /**
     * @return array{cacheKey: string, encryptionContext: string}
     */
    private function resolveScope(?Request $request): array
    {
        $request ??= $this->resolveCurrentRequest();
        if ($request === null) {
            throw new InvalidContextTokenException('A request context is required to resolve FormChain scope.');
        }

        $tenantId = $this->resolveTenantContext()->resolveNormalized($request);
        $ownerKey = ContextSigner::resolveOwnerKey($request);
        $subjectId = $this->subjectId !== null ? (string) $this->subjectId : null;
        $scopeHash = ScopeHash::make($tenantId, "chain:{$this->id}", $ownerKey, $subjectId);

        return [
            'cacheKey' => 'fb:chain:'.$scopeHash,
            'encryptionContext' => FieldEncryption::scopeContext($scopeHash),
        ];
    }

    /**
     * @param  array{cacheKey: string, encryptionContext: string}  $scope
     * @return array{completedSteps: list<string>, context: array<string, mixed>, stepResults: array<string, mixed>}
     */
    private function loadStoredState(array $scope): array
    {
        $raw = $this->resolveCache()->get($scope['cacheKey']);
        if (! is_array($raw)) {
            return [
                'completedSteps' => [],
                'context' => [],
                'stepResults' => [],
            ];
        }

        /** @var list<string> $completedSteps */
        $completedSteps = [];
        if (isset($raw['completedSteps']) && is_array($raw['completedSteps'])) {
            foreach ($raw['completedSteps'] as $stepKey) {
                if (is_string($stepKey) && $stepKey !== '') {
                    $completedSteps[] = $stepKey;
                }
            }
        }

        /** @var array<string, mixed> $context */
        $context = isset($raw['context']) && is_array($raw['context']) ? $raw['context'] : [];
        /** @var array<string, mixed> $stepResults */
        $stepResults = isset($raw['stepResults']) && is_array($raw['stepResults']) ? $raw['stepResults'] : [];

        return [
            'completedSteps' => $completedSteps,
            'context' => $context,
            'stepResults' => $stepResults,
        ];
    }

    /**
     * @param  array{cacheKey: string, encryptionContext: string}  $scope
     * @param  list<string>  $completedSteps
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $stepResults
     */
    private function persistStoredState(
        array $scope,
        array $completedSteps,
        array $context,
        array $stepResults,
    ): void {
        $encryptedContext = $this->encryptAndStripContext($context, $scope['encryptionContext']);

        $this->resolveCache()->put(
            $scope['cacheKey'],
            [
                'completedSteps' => array_values(array_unique($completedSteps)),
                'context' => $encryptedContext,
                'stepResults' => $this->normalizeCacheableResults($stepResults),
            ],
            Carbon::now()->addMinutes($this->resolveTtlMinutes()),
        );
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function encryptAndStripContext(array $context, string $encryptionContext): array
    {
        $sanitized = $context;

        foreach ($this->steps as $step) {
            $stepKey = $step['key'];
            if (! isset($sanitized[$stepKey]) || ! is_array($sanitized[$stepKey])) {
                continue;
            }

            $form = $this->instantiateStepForm($step, $context);
            /** @var array<string, mixed> $stepData */
            $stepData = $sanitized[$stepKey];

            $excluded = $form->getExcludedFromDraftPaths();
            if ($excluded !== []) {
                $stepData = PathResolver::forgetAtPaths($stepData, $excluded);
            }

            $encrypted = $form->getEncryptedPaths();
            if ($encrypted !== []) {
                $stepData = FieldEncryption::encryptPayload($stepData, $encrypted, $encryptionContext);
            }

            $sanitized[$stepKey] = $stepData;
        }

        return $sanitized;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function decryptContext(array $context, string $encryptionContext): array
    {
        $decrypted = $context;

        foreach ($this->steps as $step) {
            $stepKey = $step['key'];
            if (! isset($decrypted[$stepKey]) || ! is_array($decrypted[$stepKey])) {
                continue;
            }

            $form = $this->instantiateStepForm($step, $decrypted);
            $encrypted = $form->getEncryptedPaths();
            if ($encrypted === []) {
                continue;
            }

            /** @var array<string, mixed> $stepData */
            $stepData = $decrypted[$stepKey];
            $decrypted[$stepKey] = FieldEncryption::decryptPayload($stepData, $encrypted, $encryptionContext);
        }

        return $decrypted;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function redactContext(array $context): array
    {
        $redacted = $context;

        foreach ($this->steps as $step) {
            $stepKey = $step['key'];
            if (! isset($redacted[$stepKey]) || ! is_array($redacted[$stepKey])) {
                continue;
            }

            $form = $this->instantiateStepForm($step, $context);
            $redactedPaths = $form->getRedactedPaths();
            if ($redactedPaths === []) {
                continue;
            }

            /** @var array<string, mixed> $stepData */
            $stepData = $redacted[$stepKey];
            $redacted[$stepKey] = Redactor::redact($stepData, $redactedPaths);
        }

        return $redacted;
    }

    /**
     * @param  array<string, mixed>  $stepResults
     * @return array<string, mixed>
     */
    private function normalizeCacheableResults(array $stepResults): array
    {
        $normalized = [];

        foreach ($stepResults as $key => $value) {
            if ($value === null || is_scalar($value) || is_array($value)) {
                $normalized[$key] = $value;
            } elseif ($value instanceof JsonResponse) {
                $decoded = $value->getData(true);
                $normalized[$key] = ($decoded === null || is_scalar($decoded) || is_array($decoded)) ? $decoded : null;
            } elseif ($value instanceof Model) {
                $normalized[$key] = $value->toArray();
            } else {
                $normalized[$key] = null;
            }
        }

        return $normalized;
    }

    /**
     * @param  array{key: string, formClass: class-string<AbstractForm>, label: ?string, when: ?Closure, configure: ?Closure}  $step
     * @param  array<string, mixed>  $context
     */
    private function instantiateStepForm(array $step, array $context): AbstractForm
    {
        $form = $this->instantiateForm($step['formClass']);
        if ($step['configure'] !== null) {
            ($step['configure'])($form, $context);
        }

        return $form;
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     */
    private function instantiateForm(string $formClass): AbstractForm
    {
        $form = $this->resolveContainer()->make($formClass);
        if (! $form instanceof AbstractForm) {
            throw new InvalidArgumentException("Form chain class [{$formClass}] did not resolve to an AbstractForm instance.");
        }

        return $form;
    }

    private function resolveCache(): CacheRepository
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $container = $this->resolveContainer();
        $storeName = null;
        if ($container->bound('config')) {
            $rawStore = $container->make('config')->get('form-builder.chains.store');
            $storeName = is_string($rawStore) && $rawStore !== '' ? $rawStore : null;
        }

        /** @var CacheFactory $cacheFactory */
        $cacheFactory = $container->make('cache');

        return $storeName !== null ? $cacheFactory->store($storeName) : $cacheFactory->store();
    }

    private function resolveTtlMinutes(): int
    {
        if ($this->ttlMinutes !== null) {
            return $this->ttlMinutes;
        }

        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return 120;
        }

        $ttl = $container->make('config')->get('form-builder.chains.ttl_minutes', 120);

        return is_int($ttl) && $ttl > 0 ? $ttl : (is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : 120);
    }

    private function resolveTenantContext(): TenantContext
    {
        $container = $this->resolveContainer();
        if ($container->bound(TenantContext::class)) {
            return $container->make(TenantContext::class);
        }

        return new TenantContext($container);
    }

    private function resolveCurrentRequest(): ?Request
    {
        $container = $this->resolveContainer();
        if (! $container->bound('request')) {
            return null;
        }

        $request = $container->make('request');

        return $request instanceof Request ? $request : null;
    }

    private function resolveContainer(): Container
    {
        return IlluminateContainer::getInstance();
    }
}
