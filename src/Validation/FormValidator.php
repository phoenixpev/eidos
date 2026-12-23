<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\ContextualNormalizesWireValue;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\NormalizesWireValue;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Engine\DependencyGraphCompiler;
use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Engine\LocaleData;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Enums\SoftValidationMode;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\Calculated;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Fields\MorphToSelect;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\PaymentField;
use Eidos\Forms\Fields\PhoneInput;
use Eidos\Forms\Formulas\FormulaAst;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Logic\LookupTable;
use Eidos\Forms\Logic\RepeaterCountValidator;
use Eidos\Forms\Moderation\ModerationAction;
use Eidos\Forms\Moderation\ModerationContext;
use Eidos\Forms\Moderation\ModerationOutcome;
use Eidos\Forms\Moderation\ModerationService;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Payments\Models\FormPayment;
use Eidos\Forms\Payments\PaymentContext;
use Eidos\Forms\Payments\PaymentManager;
use Eidos\Forms\Payments\PaymentService;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Support\NormalizationContext;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\Sanitizer;
use Eidos\Forms\Support\WireNormalizationFailure;
use Eidos\Forms\Validation\Rules\PaymentSettled;
use Eidos\Forms\Validation\Rules\UnitBounds;
use Eidos\Forms\Validation\Rules\ValidAnnotationLayer;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator as IlluminateValidator;

final class FormValidator
{
    public function __construct(
        private readonly RuleCompiler $compiler = new RuleCompiler,
        private readonly Sanitizer $sanitizer = new Sanitizer,
        private readonly HiddenStateCleaner $cleaner = new HiddenStateCleaner,
        private readonly ?ValidatorFactory $validatorFactory = null,
        private readonly ?Container $container = null,
        private readonly ?FormulaParser $formulaParser = null,
        private readonly ?FormulaEvaluator $formulaEvaluator = null,
        private readonly ?SoftValidator $softValidator = null,
    ) {}

    /**
     * Clean, sanitize, evaluate authoritative formulas, and validate form state, optionally scoped to Precognition-Validate-Only keys.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $formMessages
     * @param  array<string, mixed>  $originalState
     * @param  array<string, mixed>  $context
     * @param  list<string>|null  $onlyKeys  Field or container paths (null validates all).
     * @param  array<string, string>  $computedVariables  Map of variable name (without `$`) => formula expression.
     * @param  array<string, string|list<mixed>>  $formSoftRules
     * @param  array<string, string>  $formSoftMessages
     * @param  array<string, ActionableError|Closure>  $formActionableMessages
     * @param  (Closure(array<string, mixed>, list<string>|null, array<string, list<string>>): array{positive?: array<string, string>, info?: array<string, string>})|null  $feedbackResolver
     * @param  array<string, ModerationOutcome>|null  $moderationOutcomes
     * @param  list<string>|null  $moderationRedactedPaths
     * @return array{
     *     data: array<string, mixed>,
     *     errors: array<string, list<string>>,
     *     valid: bool,
     *     warnings: array<string, list<string>>,
     *     requiredWarnings: list<string>,
     *     warningModes: array<string, string>,
     *     positive: array<string, string>,
     *     info: array<string, string>,
     *     actionableErrors: array<string, list<array{message: string, action: array{label: string, url: string|null, method: string, event: string|null, external: bool}|null}>>,
     *     normalized?: array<string, mixed>,
     *     verifiedPayments?: array<string, FormPayment>,
     *     droppedFields?: list<string>,
     * }
     */
    public function validate(
        array $nodes,
        array $data,
        string $formId,
        array $formMessages = [],
        array $originalState = [],
        array $context = [],
        ?array $onlyKeys = null,
        bool $bailByDefault = false,
        ?OptionContext $optionContext = null,
        bool $isSubmit = true,
        array $computedVariables = [],
        ?string $today = null,
        array $formSoftRules = [],
        array $formSoftMessages = [],
        array $formActionableMessages = [],
        SoftValidationMode $softValidationMode = SoftValidationMode::Informational,
        ?Closure $feedbackResolver = null,
        ?ModerationService $moderationService = null,
        ?ModerationContext $moderationContext = null,
        ?array &$moderationOutcomes = null,
        ?array &$moderationRedactedPaths = null,
    ): array {
        if (! array_key_exists('engine_version', $context)) {
            $resolvedEngineVersion = $this->resolveEngineVersion();
            if ($resolvedEngineVersion >= 2) {
                $context['engine_version'] = $resolvedEngineVersion;
            }
        }

        $normalizedInput = $this->cleaner->cleanAuthorized(
            nodes: $nodes,
            state: $data,
            originalState: $originalState,
            context: $context,
        );
        /** @var array<string, mixed> $normalizedMap */
        $normalizedMap = [];
        /** @var array<string, list<string>> $normalizationErrors */
        $normalizationErrors = [];
        /** @var array<string, string> $submittedUnits */
        $submittedUnits = [];
        $this->normalizeWireValues(
            nodes: $nodes,
            state: $normalizedInput,
            currentPrefix: null,
            context: $context,
            normalizedMap: $normalizedMap,
            normalizationErrors: $normalizationErrors,
            submittedUnits: $submittedUnits,
        );
        $calculatedPaths = $this->stripCalculatedFieldValues($nodes, $normalizedInput);

        $hasFormulas = $computedVariables !== [] || $this->hasFormulaFields($nodes);
        /** @var array<string, mixed> $variables */
        $variables = [];

        if ($hasFormulas) {
            $preEvaluated = $this->evaluateFormulas(
                nodes: $nodes,
                state: $normalizedInput,
                computedVariables: $computedVariables,
                context: $context,
                today: $today,
            );

            $variables = $preEvaluated['variables'];
        }

        $cleaned = $this->cleaner->clean(
            nodes: $nodes,
            state: $normalizedInput,
            originalState: $originalState,
            context: $context,
            isSubmit: $isSubmit,
            variables: $variables,
        );

        $compiled = $this->compiler->compile(
            nodes: $nodes,
            state: $cleaned,
            formId: $formId,
            formMessages: $formMessages,
            context: $context,
            bailByDefault: $bailByDefault,
            variables: $variables,
            formSoftRules: $formSoftRules,
            formSoftMessages: $formSoftMessages,
            formActionableMessages: $formActionableMessages,
        );

        $sanitized = $this->sanitizer->sanitizePayload($cleaned, $compiled['sanitizers']);

        if ($hasFormulas) {
            $evaluated = $this->evaluateFormulas(
                nodes: $nodes,
                state: $sanitized,
                computedVariables: $computedVariables,
                context: $context,
                today: $today,
            );
            $sanitized = $evaluated['state'];

            if ($evaluated['variables'] !== $variables) {
                $variables = $evaluated['variables'];
                $cleaned = $this->cleaner->clean(
                    nodes: $nodes,
                    state: $normalizedInput,
                    originalState: $originalState,
                    context: $context,
                    isSubmit: $isSubmit,
                    variables: $variables,
                );
                $compiled = $this->compiler->compile(
                    nodes: $nodes,
                    state: $cleaned,
                    formId: $formId,
                    formMessages: $formMessages,
                    context: $context,
                    bailByDefault: $bailByDefault,
                    variables: $variables,
                    formSoftRules: $formSoftRules,
                    formSoftMessages: $formSoftMessages,
                    formActionableMessages: $formActionableMessages,
                );
                $sanitized = $this->sanitizer->sanitizePayload($cleaned, $compiled['sanitizers']);

                if ($sanitized !== $evaluated['state']) {
                    $finalEvaluated = $this->evaluateFormulas(
                        nodes: $nodes,
                        state: $sanitized,
                        computedVariables: $computedVariables,
                        context: $context,
                        today: $today,
                    );
                    $sanitized = $finalEvaluated['state'];
                }
            }
        }

        /** @var array<string, PaymentSettled> $paymentRules */
        $paymentRules = [];
        $this->applyWave4ERules(
            compiledRules: $compiled['rules'],
            fields: $compiled['fields'],
            sanitized: $sanitized,
            formId: $formId,
            context: $context,
            submittedUnits: $submittedUnits,
            isSubmit: $isSubmit,
            paymentRules: $paymentRules,
            optionContext: $optionContext,
        );

        $validator = $this->resolveValidatorFactory()->make(
            $sanitized,
            $compiled['rules'],
            $compiled['messages'],
            $compiled['attributes'],
        );

        /** @var array<string, list<string>> $errors */
        $errors = [];
        foreach ($validator->errors()->messages() as $key => $messages) {
            if ($this->matchesOnlyKeys($key, $onlyKeys)) {
                $errors[$key] = array_values(array_map('strval', $messages));
            }
        }

        foreach ($normalizationErrors as $normPath => $normMessages) {
            if ($this->matchesOnlyKeys($normPath, $onlyKeys)) {
                $errors[$normPath] = array_values(array_unique([...$normMessages, ...($errors[$normPath] ?? [])]));
            }
        }

        /** @var array<string, FormPayment> $verifiedPayments */
        $verifiedPayments = [];
        foreach ($paymentRules as $paymentPath => $paymentRule) {
            if (! isset($errors[$paymentPath]) && $paymentRule->verifiedPayment instanceof FormPayment) {
                $verifiedPayments[$paymentPath] = $paymentRule->verifiedPayment;
            }
        }

        /** @var array<string, array<string, mixed>> $failedRulesMap */
        $failedRulesMap = $validator instanceof IlluminateValidator ? $validator->failed() : [];

        $actionableErrors = $this->resolveActionableErrors(
            failedRulesMap: $failedRulesMap,
            actionableMessages: $compiled['actionableMessages'],
            compiledMessages: $compiled['messages'],
            sanitized: $sanitized,
            errors: $errors,
        );

        $this->validateOptionExtensions(
            fields: $compiled['fields'],
            sanitized: $sanitized,
            onlyKeys: $onlyKeys,
            errors: $errors,
        );

        $this->validateRemoteOptions(
            remoteProviders: $compiled['remoteProviders'],
            fields: $compiled['fields'],
            sanitized: $sanitized,
            formId: $formId,
            onlyKeys: $onlyKeys,
            baseContext: $optionContext,
            errors: $errors,
        );

        $this->validateRepeaterCounts(
            nodes: $nodes,
            sanitized: $sanitized,
            context: $context,
            variables: $variables,
            onlyKeys: $onlyKeys,
            errors: $errors,
        );

        if ($calculatedPaths !== []) {
            $this->evaluateCalculatedFields($nodes, $sanitized, $variables, $context, $today);
        }

        $softResult = $this->resolveSoftValidator()->validate(
            softRules: $compiled['softRules'],
            softMessages: $compiled['softMessages'],
            attributes: $compiled['attributes'],
            data: $sanitized,
            defaultMode: $softValidationMode,
            fieldModes: $compiled['softModes'],
            onlyKeys: $onlyKeys,
            hardErrors: $errors,
        );

        if ($moderationService !== null && $moderationContext !== null) {
            /** @var array<string, list<PiiCategoryContract>> $inheritedPiiByPath */
            $inheritedPiiByPath = [];
            $this->collectInheritedPiiCategories($nodes, null, $moderationContext->inheritedPiiCategories, $inheritedPiiByPath);

            $collectedOutcomes = [];
            foreach ($compiled['fields'] as $path => $field) {
                if (! $this->matchesOnlyKeys($path, $onlyKeys)) {
                    continue;
                }

                if (isset($errors[$path]) && $errors[$path] !== []) {
                    continue;
                }

                $wildcardPath = preg_replace('/\.\d+(?=\.|\z)/', '.*', $path) ?? $path;
                $inheritedCategories = $inheritedPiiByPath[$path]
                    ?? $inheritedPiiByPath[$wildcardPath]
                    ?? $moderationContext->inheritedPiiCategories;

                $fieldContext = new ModerationContext(
                    formKey: $moderationContext->formKey,
                    tenantId: $moderationContext->tenantId,
                    locale: $moderationContext->locale,
                    isPrecognition: $moderationContext->isPrecognition,
                    allowRemote: $moderationContext->allowRemote,
                    fieldPath: $path,
                    defaults: $moderationContext->defaults,
                    inheritedPiiCategories: $inheritedCategories,
                );

                $fieldConfig = $moderationService->resolveFieldConfig($field, $fieldContext);
                if ($fieldConfig === null || $fieldConfig->disabled) {
                    continue;
                }

                if (! $isSubmit && ! $fieldConfig->live) {
                    continue;
                }

                $outcome = $moderationService->evaluate(
                    field: $field,
                    value: PathResolver::get($sanitized, $path),
                    context: $fieldContext,
                    config: $fieldConfig,
                );

                if (! $outcome->hasFlags() && ! $outcome->hasErrors) {
                    continue;
                }

                $collectedOutcomes[$path] = $outcome;

                if ($outcome->shouldBlock()) {
                    $errors[$path][] = $moderationService->formatMessage($outcome, ModerationAction::Block, $fieldConfig);

                    continue;
                }

                if ($outcome->shouldWarn()) {
                    $message = $moderationService->formatMessage($outcome, ModerationAction::Warn, $fieldConfig);
                    $softResult['warnings'][$path][] = $message;
                    $warnMode = $fieldConfig->warnMode;
                    $softResult['warningModes'][$path] = $warnMode->value;
                    if ($warnMode === SoftValidationMode::RequireAcknowledgement) {
                        $softResult['requiredWarnings'][] = SoftValidator::tokenFor($path, $message);
                    }
                } elseif ($outcome->shouldRedact()) {
                    $message = $moderationService->formatMessage($outcome, ModerationAction::Redact, $fieldConfig);
                    $softResult['warnings'][$path][] = $message;
                    $softResult['warningModes'][$path] = SoftValidationMode::Informational->value;
                }
            }

            $redactedPaths = [];
            if ($isSubmit && $collectedOutcomes !== []) {
                $redacted = $moderationService->applyRedactions($sanitized, $collectedOutcomes, $compiled['fields']);
                $sanitized = $redacted['values'];
                $redactedPaths = $redacted['redactedPaths'];
            }

            $moderationOutcomes = $collectedOutcomes;
            $moderationRedactedPaths = $redactedPaths;
        }

        $feedback = $this->collectFeedback(
            nodes: $nodes,
            fields: $compiled['fields'],
            containers: $compiled['containers'],
            sanitized: $sanitized,
            onlyKeys: $onlyKeys,
            errors: $errors,
            warnings: $softResult['warnings'],
            feedbackResolver: $feedbackResolver,
        );

        /** @var list<string> $droppedFields */
        $droppedFields = [];
        if (($context['timer_auto_submit'] ?? false) === true && $errors !== []) {
            foreach (array_keys($errors) as $errorPath) {
                $errorField = $compiled['fields'][$errorPath] ?? null;
                if ($errorField instanceof PaymentField) {
                    continue;
                }

                PathResolver::forget($sanitized, $errorPath);
                unset($errors[$errorPath]);
                $droppedFields[] = $errorPath;
            }
        }

        $resultPayload = [
            'data' => $sanitized,
            'errors' => $errors,
            'valid' => $errors === [],
            'warnings' => $softResult['warnings'],
            'requiredWarnings' => $softResult['requiredWarnings'],
            'warningModes' => $softResult['warningModes'],
            'positive' => $feedback['positive'],
            'info' => $feedback['info'],
            'actionableErrors' => $actionableErrors,
        ];

        if ($normalizedMap !== []) {
            $resultPayload['normalized'] = $normalizedMap;
        }

        if ($verifiedPayments !== []) {
            $resultPayload['verifiedPayments'] = $verifiedPayments;
        }

        if ($droppedFields !== []) {
            $resultPayload['droppedFields'] = $droppedFields;
        }

        return $resultPayload;
    }

    /**
     * @param  array<string, array<string, mixed>>  $failedRulesMap
     * @param  array<string, array<string, ActionableError|Closure>>  $actionableMessages
     * @param  array<string, string>  $compiledMessages
     * @param  array<string, mixed>  $sanitized
     * @param  array<string, list<string>>  $errors
     * @return array<string, list<array{message: string, action: array{label: string, url: string|null, method: string, event: string|null, external: bool}|null}>>
     */
    private function resolveActionableErrors(
        array $failedRulesMap,
        array $actionableMessages,
        array $compiledMessages,
        array $sanitized,
        array &$errors,
    ): array {
        if ($actionableMessages === [] || $errors === []) {
            return [];
        }

        /** @var array<string, list<array{message: string, action: array{label: string, url: string|null, method: string, event: string|null, external: bool}|null}>> $resolved */
        $resolved = [];

        foreach ($errors as $path => $fieldMessages) {
            $entries = $actionableMessages[$path] ?? null;
            if ($entries === null || $entries === []) {
                continue;
            }

            $failedRules = array_map('strval', array_keys($failedRulesMap[$path] ?? []));
            if ($failedRules === []) {
                continue;
            }

            $aligned = count($failedRules) === count($fieldMessages);

            foreach ($failedRules as $index => $failedRule) {
                $match = $this->findActionableMessage($entries, $failedRule);
                if ($match === null) {
                    continue;
                }

                $entry = $match['entry'];
                $matchedKey = $match['key'];
                $hasExplicitMessage = isset($compiledMessages["{$path}.{$matchedKey}"])
                    || isset($compiledMessages["{$path}.{$failedRule}"]);

                if ($entry instanceof Closure) {
                    $value = PathResolver::get($sanitized, $path);
                    $actionable = $entry($value, $sanitized);
                    if (! $actionable instanceof ActionableError) {
                        continue;
                    }

                    if ($aligned && ! $hasExplicitMessage) {
                        $errors[$path][$index] = $actionable->getMessage();
                    }

                    if (! $actionable->hasAction()) {
                        continue;
                    }

                    $payload = $actionable->toArray();
                    if ($aligned && $hasExplicitMessage) {
                        $payload['message'] = $errors[$path][$index];
                    }

                    $resolved[$path][] = $payload;

                    continue;
                }

                if (! $entry->hasAction()) {
                    continue;
                }

                $payload = $entry->toArray();
                if ($aligned) {
                    $payload['message'] = $errors[$path][$index];
                }

                $resolved[$path][] = $payload;
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, ActionableError|Closure>  $entries
     * @return array{key: string, entry: ActionableError|Closure}|null
     */
    private function findActionableMessage(array $entries, string $failedRule): ?array
    {
        $candidates = [
            $failedRule,
            strtolower($failedRule),
            Str::snake($failedRule),
        ];

        foreach ($candidates as $candidate) {
            if (array_key_exists($candidate, $entries)) {
                return [
                    'key' => $candidate,
                    'entry' => $entries[$candidate],
                ];
            }
        }

        return null;
    }

    /**
     * Collect field-level and form-level positive/info feedback with strict error/warning suppression.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, FieldContract>  $fields
     * @param  list<string>  $containers
     * @param  array<string, mixed>  $sanitized
     * @param  list<string>|null  $onlyKeys
     * @param  array<string, list<string>>  $errors
     * @param  array<string, list<string>>  $warnings
     * @param  (Closure(array<string, mixed>, list<string>|null, array<string, list<string>>): array{positive?: array<string, string>, info?: array<string, string>})|null  $feedbackResolver
     * @return array{positive: array<string, string>, info: array<string, string>}
     */
    private function collectFeedback(
        array $nodes,
        array $fields,
        array $containers,
        array $sanitized,
        ?array $onlyKeys,
        array $errors,
        array $warnings,
        ?Closure $feedbackResolver,
    ): array {
        /** @var array<string, string> $positive */
        $positive = [];
        /** @var array<string, string> $info */
        $info = [];

        foreach ($fields as $path => $field) {
            if (! $this->matchesOnlyKeys($path, $onlyKeys)) {
                continue;
            }

            if (isset($errors[$path]) && $errors[$path] !== []) {
                continue;
            }

            $value = PathResolver::get($sanitized, $path);
            $hasValue = $value !== null && $value !== '' && $value !== [];

            if (! (isset($warnings[$path]) && $warnings[$path] !== []) && method_exists($field, 'getPositiveMessage')) {
                $declaredPositive = $field->getPositiveMessage();
                $resolvedPositive = $declaredPositive instanceof Closure
                    ? $declaredPositive($value, $sanitized)
                    : ($hasValue ? $declaredPositive : null);

                if (is_string($resolvedPositive) && trim($resolvedPositive) !== '') {
                    $positive[$path] = $resolvedPositive;
                }
            }

            if (method_exists($field, 'getInfoMessage')) {
                $declaredInfo = $field->getInfoMessage();
                $resolvedInfo = $declaredInfo instanceof Closure
                    ? $declaredInfo($value, $sanitized)
                    : ($hasValue ? $declaredInfo : null);

                if (is_string($resolvedInfo) && trim($resolvedInfo) !== '') {
                    $info[$path] = $resolvedInfo;
                }
            }
        }

        if ($feedbackResolver !== null) {
            $hookFeedback = $feedbackResolver($sanitized, $onlyKeys, $errors);
            $hookPositive = is_array($hookFeedback['positive'] ?? null) ? $hookFeedback['positive'] : [];
            $hookInfo = is_array($hookFeedback['info'] ?? null) ? $hookFeedback['info'] : [];

            if ($hookPositive !== [] || $hookInfo !== []) {
                /** @var array<string, true> $allSchemaPaths */
                $allSchemaPaths = [];
                $this->collectAllSchemaPaths($nodes, null, $allSchemaPaths);

                /** @var array<string, true> $allowedPaths */
                $allowedPaths = [];
                foreach (array_keys($fields) as $fieldPath) {
                    $allowedPaths[$fieldPath] = true;
                }
                foreach ($containers as $containerPath) {
                    $allowedPaths[$containerPath] = true;
                }

                foreach ($hookPositive as $path => $message) {
                    if (
                        trim($message) === ''
                        || ! $this->matchesOnlyKeys($path, $onlyKeys)
                        || ! $this->isFeedbackPathAllowed($path, $allSchemaPaths, $allowedPaths)
                    ) {
                        continue;
                    }

                    $positive[$path] = $message;
                }

                foreach ($hookInfo as $path => $message) {
                    if (
                        trim($message) === ''
                        || ! $this->matchesOnlyKeys($path, $onlyKeys)
                        || ! $this->isFeedbackPathAllowed($path, $allSchemaPaths, $allowedPaths)
                    ) {
                        continue;
                    }

                    $info[$path] = $message;
                }
            }
        }

        foreach (array_keys($positive) as $path) {
            if (
                (isset($errors[$path]) && $errors[$path] !== [])
                || (isset($warnings[$path]) && $warnings[$path] !== [])
            ) {
                unset($positive[$path]);
            }
        }

        foreach (array_keys($info) as $path) {
            if (isset($errors[$path]) && $errors[$path] !== []) {
                unset($info[$path]);
            }
        }

        return [
            'positive' => $positive,
            'info' => $info,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, true>  $allPaths
     */
    private function collectAllSchemaPaths(array $nodes, ?string $currentPrefix, array &$allPaths): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $isRepeater = method_exists($node, 'getComponent')
                    && in_array($node->getComponent(), ['repeater', 'table_repeater'], true);
                $ownSegment = $isRepeater ? $node->getName() : $node->getPrefix();

                $containerPath = null;
                if ($ownSegment !== null && $ownSegment !== '') {
                    $containerPath = $this->joinPath($currentPrefix, $ownSegment);
                    $allPaths[$containerPath] = true;
                } elseif ($node->getName() !== '') {
                    $allPaths[$node->getName()] = true;
                }

                if ($isRepeater && $containerPath !== null) {
                    $repeaterNodes = $node instanceof Repeater
                        ? [...$node->getChildren(), ...$node->getPivotSchema()]
                        : $node->getChildren();
                    $this->collectAllSchemaPaths($repeaterNodes, "{$containerPath}.*", $allPaths);

                    continue;
                }

                $this->collectAllSchemaPaths($node->getChildren(), $containerPath ?? $currentPrefix, $allPaths);

                continue;
            }

            if ($node instanceof FieldContract) {
                $path = $currentPrefix !== null && $currentPrefix !== ''
                    ? "{$currentPrefix}.".$node->getName()
                    : ($node->getPath() !== '' ? $node->getPath() : $node->getName());
                if ($path !== '') {
                    $allPaths[$path] = true;
                }
            }
        }
    }

    /**
     * @param  array<string, true>  $allSchemaPaths
     * @param  array<string, true>  $allowedPaths
     */
    private function isFeedbackPathAllowed(string $path, array $allSchemaPaths, array $allowedPaths): bool
    {
        if ($path === '_form' || isset($allowedPaths[$path])) {
            return true;
        }

        $wildcard = preg_replace('/\.\d+(?=\.|\z)/', '.*', $path);
        $normalized = is_string($wildcard) ? $wildcard : $path;

        if ($normalized !== $path && isset($allowedPaths[$normalized])) {
            return true;
        }

        if (isset($allSchemaPaths[$path]) || ($normalized !== $path && isset($allSchemaPaths[$normalized]))) {
            return false;
        }

        $segments = explode('.', $path);
        for ($length = count($segments) - 1; $length >= 1; $length--) {
            $prefix = implode('.', array_slice($segments, 0, $length));
            $prefixWildcard = preg_replace('/\.\d+(?=\.|\z)/', '.*', $prefix);
            $normalizedPrefix = is_string($prefixWildcard) ? $prefixWildcard : $prefix;

            if (isset($allowedPaths[$prefix]) || ($normalizedPrefix !== $prefix && isset($allowedPaths[$normalizedPrefix]))) {
                return true;
            }

            if (isset($allSchemaPaths[$prefix]) || ($normalizedPrefix !== $prefix && isset($allSchemaPaths[$normalizedPrefix]))) {
                return false;
            }
        }

        return false;
    }

    /**
     * @param  array<string, FieldContract>  $fields
     * @param  array<string, mixed>  $sanitized
     * @param  list<string>|null  $onlyKeys
     * @param  array<string, list<string>>  $errors
     */
    private function validateOptionExtensions(
        array $fields,
        array &$sanitized,
        ?array $onlyKeys,
        array &$errors,
    ): void {
        foreach ($fields as $path => $field) {
            if (! $field instanceof AbstractOptionField) {
                continue;
            }

            if (! $this->matchesOnlyKeys($path, $onlyKeys)) {
                continue;
            }

            if (isset($errors[$path]) && $errors[$path] !== []) {
                continue;
            }

            $allowOther = $field->getAllowOther();
            $companionOtherSpec = $field->isCompanionOtherEnabled() ? $field->getOtherSpec() : null;
            $exclusiveOptions = $field->getExclusiveOptions();
            if ($allowOther === null && $companionOtherSpec === null && $exclusiveOptions === []) {
                continue;
            }

            $value = PathResolver::get($sanitized, $path);
            if ($companionOtherSpec !== null) {
                $this->validateCompanionOtherField(
                    field: $field,
                    path: $path,
                    value: $value,
                    spec: $companionOtherSpec,
                    sanitized: $sanitized,
                    onlyKeys: $onlyKeys,
                    errors: $errors,
                );
            }

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if ($allowOther === null && $exclusiveOptions === []) {
                continue;
            }

            $sentinel = $allowOther['sentinel'] ?? null;
            $isMulti = $field instanceof CheckboxGroup
                || $field instanceof MultiSelect
                || ($field instanceof Combobox && $field->isMultiple());
            $staticAllowedValues = ($field->getOptionProvider() === null && $field->getOptions() !== [])
                ? array_map(static fn (OptionItem $item): string|int => $item->value, $field->getOptions())
                : null;

            if (! $isMulti) {
                if ($allowOther === null || $sentinel === null) {
                    continue;
                }

                if ($this->isOtherSentinelEntry($value, $sentinel)) {
                    continue;
                }

                if (is_string($value) || is_int($value)) {
                    if (
                        $staticAllowedValues !== null
                        && $field->shouldValidateStaticOptions()
                        && ! $this->matchesAllowedOptionValue($value, $staticAllowedValues)
                    ) {
                        $errors[$path][] = $this->invalidOptionMessage();
                    }

                    continue;
                }

                $errors[$path][] = $this->invalidOptionMessage();

                continue;
            }

            if (! is_array($value)) {
                continue;
            }

            if (! array_is_list($value)) {
                $errors[$path][] = $this->invalidOptionMessage();

                continue;
            }

            $enforceStaticAllowlist = $allowOther !== null
                && $staticAllowedValues !== null
                && ! ($field instanceof Combobox && $field->allowsCustom());

            /** @var list<string> $selectedKeys */
            $selectedKeys = [];
            $invalidEntry = false;

            foreach ($value as $entry) {
                if ($sentinel !== null && $this->isOtherSentinelEntry($entry, $sentinel)) {
                    $selectedKeys[] = $sentinel;

                    continue;
                }

                if (is_string($entry) || is_int($entry)) {
                    if ($enforceStaticAllowlist && ! $this->matchesAllowedOptionValue($entry, $staticAllowedValues)) {
                        $invalidEntry = true;
                        break;
                    }

                    $selectedKeys[] = (string) $entry;

                    continue;
                }

                $invalidEntry = true;
                break;
            }

            if ($invalidEntry) {
                $errors[$path][] = $this->invalidOptionMessage();

                continue;
            }

            if ($exclusiveOptions !== []) {
                $uniqueKeys = array_values(array_unique($selectedKeys));
                if (count($uniqueKeys) > 1) {
                    foreach ($uniqueKeys as $selectedKey) {
                        if (in_array($selectedKey, $exclusiveOptions, true)) {
                            $errors[$path][] = 'The selected option cannot be combined with other options.';
                            break;
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, OptionProviderContract|class-string<OptionProviderContract>>  $remoteProviders
     * @param  array<string, FieldContract>  $fields
     * @param  array<string, mixed>  $sanitized
     * @param  list<string>|null  $onlyKeys
     * @param  array<string, list<string>>  $errors
     */
    private function validateRemoteOptions(
        array $remoteProviders,
        array $fields,
        array $sanitized,
        string $formId,
        ?array $onlyKeys,
        ?OptionContext $baseContext,
        array &$errors,
    ): void {
        if ($remoteProviders === []) {
            return;
        }

        $container = $this->resolveContainer();

        foreach ($remoteProviders as $path => $providerOrClass) {
            if (! $this->matchesOnlyKeys($path, $onlyKeys)) {
                continue;
            }

            if (isset($errors[$path]) && $errors[$path] !== []) {
                continue;
            }

            $field = $fields[$path] ?? null;
            $allowOtherSentinel = $field instanceof AbstractOptionField ? ($field->getAllowOther()['sentinel'] ?? null) : null;
            $rawValue = PathResolver::get($sanitized, $path);
            $values = $this->normalizeOptionValues($rawValue, $allowOtherSentinel);
            if ($values === []) {
                continue;
            }

            $provider = $providerOrClass instanceof OptionProviderContract
                ? $providerOrClass
                : $container->make($providerOrClass);

            if (! $provider instanceof OptionProviderContract) {
                throw new \InvalidArgumentException("Option provider for [{$path}] must implement OptionProviderContract.");
            }

            $providerContext = new OptionContext(
                formId: $baseContext !== null ? ($baseContext->formId ?? $formId) : $formId,
                fieldPath: $path,
                ownerKey: $baseContext?->ownerKey,
                subjectId: $baseContext?->subjectId,
                dependencies: $sanitized,
                tenantId: $baseContext?->tenantId,
                user: $baseContext?->user,
                meta: $baseContext !== null ? $baseContext->meta : [],
            );

            if (! $provider->validateValues($values, $providerContext)) {
                $errors[$path][] = $this->invalidOptionMessage();
            }
        }
    }

    /**
     * @return list<string|int>
     */
    private function normalizeOptionValues(mixed $rawValue, ?string $allowOtherSentinel = null): array
    {
        if ($rawValue === null || $rawValue === '') {
            return [];
        }

        if ($allowOtherSentinel !== null && $this->isOtherSentinelEntry($rawValue, $allowOtherSentinel)) {
            return [];
        }

        if (is_int($rawValue) || is_string($rawValue)) {
            return [$rawValue];
        }

        if (! is_array($rawValue)) {
            return [];
        }

        $normalized = [];
        foreach ($rawValue as $item) {
            if ($allowOtherSentinel !== null && $this->isOtherSentinelEntry($item, $allowOtherSentinel)) {
                continue;
            }

            if (is_int($item) || is_string($item)) {
                if ($item !== '') {
                    $normalized[] = $item;
                }
            }
        }

        return $normalized;
    }

    private function isOtherSentinelEntry(mixed $entry, string $sentinel): bool
    {
        if (is_string($entry) && $entry === $sentinel) {
            return true;
        }

        if (! is_array($entry) || array_is_list($entry)) {
            return false;
        }

        if (($entry['value'] ?? null) !== $sentinel) {
            return false;
        }

        foreach (array_keys($entry) as $key) {
            if ($key !== 'value' && $key !== 'other') {
                return false;
            }
        }

        return ! array_key_exists('other', $entry) || is_string($entry['other']);
    }

    /**
     * @param  list<string|int>  $allowed
     */
    private function matchesAllowedOptionValue(string|int $value, array $allowed): bool
    {
        foreach ($allowed as $candidate) {
            if ($candidate === $value) {
                return true;
            }

            if (
                is_int($candidate)
                && is_string($value)
                && preg_match('/^-?\d+\z/', $value) === 1
                && (string) (int) $value === $value
                && (int) $value === $candidate
            ) {
                return true;
            }

            if (is_string($candidate) && is_int($value) && $candidate === (string) $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $normalizedMap
     * @param  array<string, list<string>>  $normalizationErrors
     * @param  array<string, string>  $submittedUnits
     */
    private function normalizeWireValues(
        array $nodes,
        array &$state,
        ?string $currentPrefix = null,
        array $context = [],
        array &$normalizedMap = [],
        array &$normalizationErrors = [],
        array &$submittedUnits = [],
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $builderPath = $this->joinPath($currentPrefix, $node->getName());
                $rows = PathResolver::get($state, $builderPath);
                if (! is_array($rows)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $blocksByType = [];
                foreach ($node->getBlocks() as $block) {
                    $blocksByType[$block->getType()] = $block;
                }

                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $itemType = $row[$typeKey] ?? null;
                    if (! is_string($itemType) || ! isset($blocksByType[$itemType])) {
                        continue;
                    }

                    $this->normalizeWireValues(
                        $blocksByType[$itemType]->getSchema(),
                        $state,
                        "{$builderPath}.{$index}.{$dataKey}",
                        $context,
                        $normalizedMap,
                        $normalizationErrors,
                        $submittedUnits,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $repeaterPath = $this->joinPath($currentPrefix, $node->getName());
                $rows = PathResolver::get($state, $repeaterPath);
                if (! is_array($rows)) {
                    continue;
                }

                $repeaterNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $this->normalizeWireValues(
                        $repeaterNodes,
                        $state,
                        "{$repeaterPath}.{$index}",
                        $context,
                        $normalizedMap,
                        $normalizationErrors,
                        $submittedUnits,
                    );
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($currentPrefix, $groupPrefix)
                    : $currentPrefix;

                $this->normalizeWireValues(
                    $node->getChildren(),
                    $state,
                    $nextPrefix,
                    $context,
                    $normalizedMap,
                    $normalizationErrors,
                    $submittedUnits,
                );

                continue;
            }

            if ($node instanceof MatrixField && $node->getExpandableDetailSchema() !== []) {
                $matrixPath = $this->joinPath($currentPrefix, $node->getName());
                $rows = PathResolver::get($state, $matrixPath);
                if (is_array($rows)) {
                    $detailNodes = $node->getExpandableDetailSchema();
                    foreach ($rows as $index => $row) {
                        if (! is_array($row)) {
                            continue;
                        }

                        $this->normalizeWireValues(
                            $detailNodes,
                            $state,
                            "{$matrixPath}.{$index}",
                            $context,
                            $normalizedMap,
                            $normalizationErrors,
                            $submittedUnits,
                        );
                    }
                }
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $path = $currentPrefix !== null && $currentPrefix !== ''
                ? "{$currentPrefix}.".$node->getName()
                : ($node->getPath() !== '' ? $node->getPath() : $node->getName());

            if ($path === '' || ! PathResolver::exists($state, $path)) {
                continue;
            }

            $raw = PathResolver::get($state, $path);

            if ($node instanceof ContextualNormalizesWireValue) {
                $locale = isset($context['locale']) && is_string($context['locale'])
                    ? $context['locale']
                    : (app()->bound('translator') ? app()->getLocale() : null);

                $normContext = new NormalizationContext(
                    fieldPath: $path,
                    state: $state,
                    context: $context,
                    locale: $locale,
                );

                $normalized = $node->normalizeWireValueWithContext($raw, $normContext);
                if ($normalized instanceof WireNormalizationFailure) {
                    $normalizationErrors[$path][] = $this->translateNormalizationFailure($normalized);

                    continue;
                }

                $submittedUnit = $normContext->getMeta('unit');
                if (is_string($submittedUnit) && $submittedUnit !== '') {
                    $submittedUnits[$path] = $submittedUnit;
                }

                if ($node instanceof PhoneInput) {
                    $extField = $node->getExtensionField();
                    $phoneExtension = $normContext->getMeta('phone_extension');
                    if ($extField !== null && is_string($phoneExtension) && $phoneExtension !== '') {
                        $extensionPath = str_contains($extField, '.')
                            ? $extField
                            : $this->joinPath($currentPrefix, $extField);
                        $existingExtension = PathResolver::get($state, $extensionPath);
                        if ($existingExtension === null || (is_string($existingExtension) && trim($existingExtension) === '')) {
                            PathResolver::set($state, $extensionPath, $phoneExtension);
                            $normalizedMap[$extensionPath] = $phoneExtension;
                        }
                    }
                }

                if ($normalized !== $raw) {
                    PathResolver::set($state, $path, $normalized);
                    $normalizedMap[$path] = $normalized;
                }

                continue;
            }

            if (! $node instanceof NormalizesWireValue) {
                continue;
            }

            $normalized = $node->normalizeWireValue($raw);
            if ($normalized !== $raw) {
                PathResolver::set($state, $path, $normalized);
            }
        }
    }

    /**
     * Apply Wave 4E context-aware rules (UnitBounds submitted unit, MorphToSelect per-type canSee,
     * ImageUpload annotation layer validation, and PaymentSettled verification on submit).
     *
     * @param  array<string, list<mixed>>  $compiledRules
     * @param  array<string, FieldContract>  $fields
     * @param  array<string, mixed>  $sanitized
     * @param  array<string, mixed>  $context
     * @param  array<string, string>  $submittedUnits
     * @param  array<string, PaymentSettled>  $paymentRules
     */
    private function applyWave4ERules(
        array &$compiledRules,
        array $fields,
        array $sanitized,
        string $formId,
        array $context,
        array $submittedUnits,
        bool $isSubmit,
        array &$paymentRules,
        ?OptionContext $optionContext = null,
    ): void {
        $resolvedTenantForContext = $optionContext !== null && $optionContext->tenantId !== null
            ? $optionContext->tenantId
            : ($context['tenantId'] ?? $context['tenant_id'] ?? null);
        $normalizedContextTenant = is_int($resolvedTenantForContext) || is_string($resolvedTenantForContext)
            ? $resolvedTenantForContext
            : null;
        $ownerKey = $optionContext?->ownerKey
            ?? (isset($context['ownerKey']) && is_string($context['ownerKey']) ? $context['ownerKey'] : null);
        $subjectId = $optionContext?->subjectId
            ?? (isset($context['subjectId']) && (is_int($context['subjectId']) || is_string($context['subjectId'])) ? $context['subjectId'] : null);
        $locale = $optionContext?->locale
            ?? (isset($context['locale']) && is_string($context['locale']) ? $context['locale'] : null)
            ?? (isset($context['engine_locale']) && is_string($context['engine_locale']) ? $context['engine_locale'] : null)
            ?? (app()->bound('translator') ? app()->getLocale() : null);

        foreach ($fields as $path => $field) {
            if ($field instanceof MorphToSelect) {
                $morphContext = [
                    ...$context,
                    'tenantId' => $normalizedContextTenant,
                    'tenant_id' => $normalizedContextTenant,
                    'formId' => $optionContext?->formId ?? ($context['formId'] ?? $formId),
                    'ownerKey' => $ownerKey,
                    'subjectId' => $subjectId,
                    'locale' => $locale,
                    'user' => $context['user'] ?? $optionContext?->user,
                    'path' => $path,
                ];
                $contextRules = $field->getRulesForContext($sanitized, $morphContext);
                if (isset($compiledRules[$path]) && in_array('required', $compiledRules[$path], true) && ! in_array('required', $contextRules, true)) {
                    array_unshift($contextRules, 'required');
                }
                $compiledRules[$path] = $contextRules;
            }

            if (isset($submittedUnits[$path], $compiledRules[$path])) {
                foreach ($compiledRules[$path] as $idx => $rule) {
                    if ($rule instanceof UnitBounds) {
                        $compiledRules[$path][$idx] = $rule->withSubmittedUnit($submittedUnits[$path]);
                    }
                }
            }

            if ($field instanceof ImageUpload) {
                $annotationConfig = $field->getAnnotationConfig();
                if ($annotationConfig !== null) {
                    $value = PathResolver::get($sanitized, $path);
                    if ($field->isMultiple() && is_array($value) && array_is_list($value)) {
                        foreach ($value as $idx => $entry) {
                            if (is_array($entry) && array_key_exists('annotation', $entry) && $entry['annotation'] !== null) {
                                $compiledRules["{$path}.{$idx}.annotation"][] = $this->buildAnnotationRule(
                                    annotationConfig: $annotationConfig,
                                    entry: $entry,
                                    formId: $formId,
                                    path: $path,
                                    ownerKey: $ownerKey,
                                    tenantId: $normalizedContextTenant,
                                );
                            }
                        }
                    } elseif (is_array($value) && array_key_exists('annotation', $value) && $value['annotation'] !== null) {
                        $compiledRules["{$path}.annotation"][] = $this->buildAnnotationRule(
                            annotationConfig: $annotationConfig,
                            entry: $value,
                            formId: $formId,
                            path: $path,
                            ownerKey: $ownerKey,
                            tenantId: $normalizedContextTenant,
                        );
                    }
                }
            }

            if ($isSubmit && $field instanceof PaymentField && ($context['skip_payment_validation'] ?? false) !== true) {
                $paymentCtx = ($context['payment_context'] ?? null) instanceof PaymentContext
                    ? $context['payment_context']
                    : null;
                $payments = $this->container?->bound(PaymentManager::class)
                    ? $this->container->make(PaymentManager::class)
                    : null;
                $paymentService = $this->container?->bound(PaymentService::class)
                    ? $this->container->make(PaymentService::class)
                    : null;
                $idempotencyKey = isset($context['context_idempotency_key']) && is_string($context['context_idempotency_key'])
                    ? $context['context_idempotency_key']
                    : null;
                $tenantId = $context['tenantId'] ?? $context['tenant_id'] ?? $optionContext?->tenantId;
                $normalizedTenant = is_int($tenantId) || is_string($tenantId) ? $tenantId : null;
                $ownedDraftId = isset($context['owned_draft_id']) && is_string($context['owned_draft_id'])
                    ? $context['owned_draft_id']
                    : null;
                $engineVersion = isset($context['engine_version']) && is_int($context['engine_version'])
                    ? $context['engine_version']
                    : 1;

                $rule = new PaymentSettled(
                    field: $field,
                    formKey: $formId,
                    fieldPath: $path,
                    contextIdempotencyKey: $idempotencyKey,
                    tenantId: $normalizedTenant,
                    ownedDraftId: $ownedDraftId,
                    validatedData: $sanitized,
                    engineVersion: $engineVersion,
                    paymentContext: $paymentCtx,
                    payments: $payments instanceof PaymentManager ? $payments : null,
                    paymentService: $paymentService instanceof PaymentService ? $paymentService : null,
                );
                $compiledRules[$path][] = $rule;
                $paymentRules[$path] = $rule;
            }
        }
    }

    /**
     * @param  array{tools: list<string>, colors: list<string>, required: bool, redactOriginal: bool, maxShapes: int}  $annotationConfig
     * @param  array<array-key, mixed>  $entry
     */
    private function buildAnnotationRule(
        array $annotationConfig,
        array $entry,
        string $formId,
        string $path,
        ?string $ownerKey,
        int|string|null $tenantId,
    ): ValidAnnotationLayer {
        $expectedWidth = null;
        $expectedHeight = null;
        $expectedSha256 = null;

        $token = isset($entry['token']) && is_string($entry['token']) && $entry['token'] !== ''
            ? $entry['token']
            : null;
        $container = $this->container ?? $this->resolveContainer();

        if ($token !== null && $ownerKey !== null && $ownerKey !== '' && $container->bound(TempUploadStore::class)) {
            $tempUploads = $container->make(TempUploadStore::class);
            if ($tempUploads instanceof TempUploadStore) {
                $record = $tempUploads->findRecord($token, $ownerKey, $formId, $path, $tenantId);
                if (! $record instanceof TempUpload && preg_match('/\.\d+(?=\.|\z)/', $path) === 1) {
                    $trackingPath = preg_replace('/\.\d+(?=\.|\z)/', '', $path) ?? $path;
                    $record = $tempUploads->findRecord($token, $ownerKey, $formId, $trackingPath, $tenantId);
                }

                if ($record instanceof TempUpload) {
                    $meta = is_array($record->meta) ? $record->meta : [];
                    $expectedWidth = isset($meta['width']) && is_int($meta['width']) && $meta['width'] > 0 ? $meta['width'] : null;
                    $expectedHeight = isset($meta['height']) && is_int($meta['height']) && $meta['height'] > 0 ? $meta['height'] : null;
                    $expectedSha256 = is_string($record->checksum_sha256) && $record->checksum_sha256 !== ''
                        ? $record->checksum_sha256
                        : null;
                }
            }
        }

        return new ValidAnnotationLayer(
            tools: $annotationConfig['tools'],
            colors: $annotationConfig['colors'],
            maxShapes: $annotationConfig['maxShapes'],
            expectedWidth: $expectedWidth,
            expectedHeight: $expectedHeight,
            expectedSha256: $expectedSha256,
        );
    }

    /**
     * Validate E09 companion-path `allowOther` input while leaving Wave 4A inline mode untouched.
     *
     * @param  array{value: string|int, label: string, path: string, inputLabel: string, placeholder: string|null, maxLength: int, required: bool}  $spec
     * @param  array<string, mixed>  $sanitized
     * @param  list<string>|null  $onlyKeys
     * @param  array<string, list<string>>  $errors
     */
    private function validateCompanionOtherField(
        AbstractOptionField $field,
        string $path,
        mixed $value,
        array $spec,
        array &$sanitized,
        ?array $onlyKeys,
        array &$errors,
    ): void {
        $sentinel = (string) $spec['value'];
        $selected = false;
        if (is_array($value)) {
            foreach ($value as $entry) {
                if ((is_string($entry) || is_int($entry)) && (string) $entry === $sentinel) {
                    $selected = true;
                    break;
                }
            }
        } elseif (is_string($value) || is_int($value)) {
            $selected = (string) $value === $sentinel;
        }

        $lastDot = strrpos($path, '.');
        $parentPrefix = $lastDot !== false ? substr($path, 0, $lastDot) : '';
        $companionPath = $parentPrefix !== '' ? "{$parentPrefix}.{$spec['path']}" : $spec['path'];

        if (! $selected) {
            if (PathResolver::exists($sanitized, $companionPath)) {
                PathResolver::set($sanitized, $companionPath, null);
            }

            return;
        }

        if (! $this->matchesOnlyKeys($companionPath, $onlyKeys)) {
            return;
        }

        $companionValue = PathResolver::get($sanitized, $companionPath);
        $customMessages = $field->getOtherValidationMessages();

        if (! is_string($companionValue) || trim($companionValue) === '') {
            if ($spec['required']) {
                $errors[$companionPath][] = $customMessages['required'] ?? 'Please specify a value for "Other".';
            }

            return;
        }

        if (mb_strlen($companionValue, 'UTF-8') > $spec['maxLength']) {
            $errors[$companionPath][] = $customMessages['max'] ?? "The value may not exceed {$spec['maxLength']} characters.";
        }
    }

    private function translateNormalizationFailure(WireNormalizationFailure $failure): string
    {
        if (function_exists('trans')) {
            $candidates = [$failure->messageKey];
            if (
                str_starts_with($failure->messageKey, 'form-builder::')
                && ! str_starts_with($failure->messageKey, 'form-builder::form-builder.')
            ) {
                $candidates[] = 'form-builder::form-builder.'.substr($failure->messageKey, strlen('form-builder::'));
            }

            foreach ($candidates as $key) {
                $translated = trans($key, $failure->replace);
                if (is_string($translated) && $translated !== '' && $translated !== $key) {
                    return $translated;
                }
            }
        }

        return $failure->messageKey;
    }

    /**
     * Match exact keys as well as descendants (e.g. `items` retains `items.0.qty` errors).
     *
     * @param  list<string>|null  $onlyKeys
     */
    private function matchesOnlyKeys(string $errorKey, ?array $onlyKeys): bool
    {
        if ($onlyKeys === null) {
            return true;
        }

        foreach ($onlyKeys as $allowed) {
            $trimmed = trim($allowed);
            if ($trimmed === '') {
                continue;
            }

            if ($errorKey === $trimmed || str_starts_with($errorKey, "{$trimmed}.")) {
                return true;
            }
        }

        return false;
    }

    private function invalidOptionMessage(): string
    {
        $container = $this->resolveContainer();
        if ($container->bound('translator')) {
            $translator = $container->make('translator');
            $key = 'form-builder::form-builder.errors.invalid_option';
            if ($translator->has($key)) {
                $translated = $translator->get($key);
                if (is_string($translated)) {
                    return $translated;
                }
            }
        }

        return 'The selected option is invalid.';
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function hasFormulaFields(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                if ($this->hasFormulaFields([...$node->getChildren(), ...$node->getPivotSchema()])) {
                    return true;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                if ($this->hasFormulaFields($node->getChildren())) {
                    return true;
                }

                continue;
            }

            if ($node instanceof AbstractField && ! $node instanceof Calculated && $node->getFormula() !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deterministic multi-pass formula evaluation (bounded by MAX_CASCADE_PASSES):
     * 1) repeater row field formulas -> 2) top-level computedVariables in topological order
     * -> 3) non-repeater field formulas -> early exit when unchanged.
     *
     * Authoritatively overwrites client-supplied values for visible, authorized formula fields.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, string>  $computedVariables
     * @param  array<string, mixed>  $context
     * @return array{state: array<string, mixed>, variables: array<string, mixed>}
     */
    private function evaluateFormulas(
        array $nodes,
        array $state,
        array $computedVariables,
        array $context,
        ?string $today,
    ): array {
        $parser = $this->resolveFormulaParser();
        $evaluator = $this->resolveFormulaEvaluator($parser);
        $useV2 = $this->shouldUseEngineV2($context);
        $lookupTables = $useV2 ? $this->extractLookupTables($context) : null;

        $sortedVariables = $this->sortComputedVariables($computedVariables, $parser, $lookupTables, $useV2);
        /** @var \SplObjectStorage<AbstractField, FormulaAst> $fieldAsts */
        $fieldAsts = new \SplObjectStorage;
        $this->parseFieldFormulas($nodes, $parser, $fieldAsts, false, $lookupTables, $useV2);

        /** @var array<string, mixed> $variables */
        $variables = [];

        for ($pass = 0; $pass < FormulaAst::MAX_CASCADE_PASSES; $pass++) {
            $previousState = $state;
            $previousVariables = $variables;

            // Pass step 1: repeater row field formulas.
            $hiddenPaths = $useV2 ? $this->collectHiddenPaths($nodes, $state, $context, $variables) : [];
            $isHidden = $useV2
                ? static fn (string $concretePath): bool => isset($hiddenPaths[$concretePath])
                : null;
            $this->evaluateRepeaterFormulas(
                nodes: $nodes,
                state: $state,
                variables: $variables,
                context: $context,
                fieldAsts: $fieldAsts,
                evaluator: $evaluator,
                today: $today,
                currentPrefix: null,
                ancestorCannotSee: false,
                ancestorCannotEdit: false,
                ancestorHidden: false,
                useV2: $useV2,
                isHidden: $isHidden,
            );

            // Pass step 2: top-level computed variables in topological order.
            if ($sortedVariables !== []) {
                $hiddenPaths = $useV2 ? $this->collectHiddenPaths($nodes, $state, $context, $variables) : [];
                $isHidden = $useV2
                    ? static fn (string $concretePath): bool => isset($hiddenPaths[$concretePath])
                    : null;
                foreach ($sortedVariables as $entry) {
                    if ($useV2) {
                        $evalCtx = $this->buildEvaluationContext(
                            state: $state,
                            variables: $variables,
                            context: $context,
                            today: $today,
                            scope: null,
                            isHidden: $isHidden,
                            allowServerOnly: false,
                        );
                        $variables[$entry['name']] = $evaluator->evaluateV2($entry['ast'], $evalCtx);
                    } else {
                        $variables[$entry['name']] = $evaluator->evaluate(
                            formula: $entry['ast'],
                            state: $state,
                            frames: [],
                            variables: $variables,
                            today: $today,
                        );
                    }
                }
            }

            // Pass step 3: non-repeater field formulas.
            $hiddenPaths = $useV2 ? $this->collectHiddenPaths($nodes, $state, $context, $variables) : [];
            $isHidden = $useV2
                ? static fn (string $concretePath): bool => isset($hiddenPaths[$concretePath])
                : null;
            $this->evaluateRootFieldFormulas(
                nodes: $nodes,
                state: $state,
                variables: $variables,
                context: $context,
                fieldAsts: $fieldAsts,
                evaluator: $evaluator,
                today: $today,
                currentPrefix: null,
                ancestorCannotSee: false,
                ancestorCannotEdit: false,
                ancestorHidden: false,
                useV2: $useV2,
                isHidden: $isHidden,
            );

            if ($state === $previousState && $variables === $previousVariables) {
                break;
            }
        }

        return [
            'state' => $state,
            'variables' => $variables,
        ];
    }

    /**
     * @param  array<string, string>  $computedVariables
     * @param  array<string, LookupTable>|null  $lookupTables
     * @return list<array{name: string, ast: FormulaAst}>
     */
    private function sortComputedVariables(
        array $computedVariables,
        FormulaParser $parser,
        ?array $lookupTables = null,
        ?bool $useV2 = null,
    ): array {
        if ($computedVariables === []) {
            return [];
        }

        /** @var array<string, array{name: string, ast: FormulaAst, variables: list<string>}> $parsed */
        $parsed = [];
        foreach ($computedVariables as $name => $expression) {
            $ast = $this->parseFormulaExpression($parser, $expression, false, $lookupTables, false, $useV2);
            $parsed[$name] = [
                'name' => $name,
                'ast' => $ast,
                'variables' => $ast->getDependencies()['variables'],
            ];
        }

        /** @var array<string, 0|1|2> $visitState */
        $visitState = [];
        /** @var list<string> $stack */
        $stack = [];
        /** @var list<array{name: string, ast: FormulaAst}> $sorted */
        $sorted = [];

        foreach (array_keys($parsed) as $name) {
            $this->visitComputedVariable($name, $parsed, $visitState, $stack, $sorted);
        }

        return $sorted;
    }

    /**
     * @param  array<string, array{name: string, ast: FormulaAst, variables: list<string>}>  $parsed
     * @param  array<string, 0|1|2>  $visitState
     * @param  list<string>  $stack
     * @param  list<array{name: string, ast: FormulaAst}>  $sorted
     */
    private function visitComputedVariable(
        string $name,
        array $parsed,
        array &$visitState,
        array &$stack,
        array &$sorted,
    ): void {
        $status = $visitState[$name] ?? 0;
        if ($status === 2) {
            return;
        }

        if ($status === 1) {
            $cycleStart = array_search($name, $stack, true);
            $cycle = $cycleStart !== false
                ? [...array_slice($stack, $cycleStart), $name]
                : [$name, $name];

            throw FormulaException::circularVariable($name, $cycle);
        }

        $visitState[$name] = 1;
        $stack[] = $name;

        foreach ($parsed[$name]['variables'] as $dependency) {
            if ($dependency === $name) {
                throw FormulaException::circularVariable($name, [$name, $name]);
            }

            if (! array_key_exists($dependency, $parsed)) {
                continue;
            }

            $this->visitComputedVariable($dependency, $parsed, $visitState, $stack, $sorted);
        }

        array_pop($stack);
        $visitState[$name] = 2;
        $sorted[] = [
            'name' => $parsed[$name]['name'],
            'ast' => $parsed[$name]['ast'],
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  \SplObjectStorage<AbstractField, FormulaAst>  $fieldAsts
     * @param  array<string, LookupTable>|null  $lookupTables
     */
    private function parseFieldFormulas(
        array $nodes,
        FormulaParser $parser,
        \SplObjectStorage $fieldAsts,
        bool $inRowScope = false,
        ?array $lookupTables = null,
        ?bool $useV2 = null,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                $this->parseFieldFormulas([...$node->getChildren(), ...$node->getPivotSchema()], $parser, $fieldAsts, true, $lookupTables, $useV2);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $this->parseFieldFormulas($node->getChildren(), $parser, $fieldAsts, $inRowScope, $lookupTables, $useV2);

                continue;
            }

            if ($node instanceof AbstractField && ! $node instanceof Calculated && $node->getFormula() !== null) {
                $fieldAsts[$node] = $this->parseFormulaExpression($parser, $node->getFormula(), $inRowScope, $lookupTables, false, $useV2);
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $variables
     * @param  array<string, mixed>  $context
     * @param  \SplObjectStorage<AbstractField, FormulaAst>  $fieldAsts
     * @param  (Closure(string): bool)|null  $isHidden
     */
    private function evaluateRepeaterFormulas(
        array $nodes,
        array &$state,
        array $variables,
        array $context,
        \SplObjectStorage $fieldAsts,
        FormulaEvaluator $evaluator,
        ?string $today,
        ?string $currentPrefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $ancestorHidden,
        bool $useV2 = false,
        ?Closure $isHidden = null,
    ): void {
        $evalContext = $variables === []
            ? $context
            : [...$context, HiddenStateCleaner::CONTEXT_VARIABLES_KEY => $variables];

        foreach ($nodes as $node) {
            if (! $node instanceof ContainerContract) {
                continue;
            }

            $canSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($node, $context);
            $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $context);
            if (! $canSee || ! $canEdit) {
                continue;
            }

            $nodeHidden = $ancestorHidden || ! $node->isVisible($state, $evalContext);

            if ($node instanceof Repeater) {
                if ($nodeHidden) {
                    continue;
                }

                $repeaterPath = $this->joinPath($currentPrefix, $node->getName());
                if ($repeaterPath === '') {
                    continue;
                }

                $rows = PathResolver::get($state, $repeaterPath);
                if (! is_array($rows)) {
                    continue;
                }

                $repeaterNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                foreach ($rows as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $rowData */
                    $rowData = $row;
                    $rowScope = is_int($index)
                        ? ['rowPath' => "{$repeaterPath}.{$index}", 'index' => $index, 'parent' => null]
                        : null;
                    $this->evaluateRepeaterRowNodes(
                        nodes: $repeaterNodes,
                        state: $state,
                        row: $rowData,
                        frames: [$rowData],
                        variables: $variables,
                        context: $context,
                        fieldAsts: $fieldAsts,
                        evaluator: $evaluator,
                        today: $today,
                        rowAbsolutePrefix: "{$repeaterPath}.{$index}",
                        rowLocalPrefix: null,
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
                        ancestorHidden: false,
                        rowScope: $rowScope,
                        useV2: $useV2,
                        isHidden: $isHidden,
                    );
                }

                continue;
            }

            $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
            $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                ? $this->joinPath($currentPrefix, $groupPrefix)
                : $currentPrefix;

            $this->evaluateRepeaterFormulas(
                nodes: $node->getChildren(),
                state: $state,
                variables: $variables,
                context: $context,
                fieldAsts: $fieldAsts,
                evaluator: $evaluator,
                today: $today,
                currentPrefix: $nextPrefix,
                ancestorCannotSee: false,
                ancestorCannotEdit: false,
                ancestorHidden: $nodeHidden,
                useV2: $useV2,
                isHidden: $isHidden,
            );
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $row
     * @param  non-empty-list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     * @param  array<string, mixed>  $context
     * @param  \SplObjectStorage<AbstractField, FormulaAst>  $fieldAsts
     * @param  array{rowPath: string, index: int, parent: array<string, mixed>|null}|null  $rowScope
     * @param  (Closure(string): bool)|null  $isHidden
     */
    private function evaluateRepeaterRowNodes(
        array $nodes,
        array &$state,
        array &$row,
        array $frames,
        array $variables,
        array $context,
        \SplObjectStorage $fieldAsts,
        FormulaEvaluator $evaluator,
        ?string $today,
        string $rowAbsolutePrefix,
        ?string $rowLocalPrefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $ancestorHidden,
        ?array $rowScope = null,
        bool $useV2 = false,
        ?Closure $isHidden = null,
    ): void {
        $evalContext = [...$context, HiddenStateCleaner::CONTEXT_FRAMES_KEY => $frames];
        if ($variables !== []) {
            $evalContext[HiddenStateCleaner::CONTEXT_VARIABLES_KEY] = $variables;
        }
        if ($rowScope !== null && ($useV2 || EvaluationContext::hasEngineV2Context($context))) {
            $evalContext['engine_scope'] = $rowScope;
        }

        foreach ($nodes as $node) {
            $canSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($node, $context);
            $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $context);
            if (! $canSee || ! $canEdit) {
                continue;
            }

            if ($node instanceof Repeater) {
                $nodeHidden = $ancestorHidden || ! $node->isVisible($state, $evalContext);
                if ($nodeHidden) {
                    continue;
                }

                $nestedAbsolutePath = $this->joinPath($rowAbsolutePrefix, $node->getName());
                $nestedLocalPath = $this->joinPath($rowLocalPrefix, $node->getName());
                $nestedRows = PathResolver::get($state, $nestedAbsolutePath);
                if (! is_array($nestedRows)) {
                    continue;
                }

                $repeaterNodes = [...$node->getChildren(), ...$node->getPivotSchema()];
                foreach ($nestedRows as $nestedIndex => $nestedRow) {
                    if (! is_array($nestedRow)) {
                        continue;
                    }

                    /** @var array<string, mixed> $nestedRowData */
                    $nestedRowData = $nestedRow;
                    $childScope = is_int($nestedIndex)
                        ? ['rowPath' => "{$nestedAbsolutePath}.{$nestedIndex}", 'index' => $nestedIndex, 'parent' => $rowScope]
                        : null;
                    $this->evaluateRepeaterRowNodes(
                        nodes: $repeaterNodes,
                        state: $state,
                        row: $nestedRowData,
                        frames: [...$frames, $nestedRowData],
                        variables: $variables,
                        context: $context,
                        fieldAsts: $fieldAsts,
                        evaluator: $evaluator,
                        today: $today,
                        rowAbsolutePrefix: "{$nestedAbsolutePath}.{$nestedIndex}",
                        rowLocalPrefix: null,
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
                        ancestorHidden: false,
                        rowScope: $childScope,
                        useV2: $useV2,
                        isHidden: $isHidden,
                    );
                    $nestedLocalItemPath = "{$nestedLocalPath}.{$nestedIndex}";
                    PathResolver::set($row, $nestedLocalItemPath, $nestedRowData);
                    $frames[count($frames) - 1] = $row;
                    $evalContext[HiddenStateCleaner::CONTEXT_FRAMES_KEY] = $frames;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $nodeHidden = $ancestorHidden || ! $node->isVisible($state, $evalContext);
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextAbsolutePrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($rowAbsolutePrefix, $groupPrefix)
                    : $rowAbsolutePrefix;
                $nextLocalPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($rowLocalPrefix, $groupPrefix)
                    : $rowLocalPrefix;

                $this->evaluateRepeaterRowNodes(
                    nodes: $node->getChildren(),
                    state: $state,
                    row: $row,
                    frames: $frames,
                    variables: $variables,
                    context: $context,
                    fieldAsts: $fieldAsts,
                    evaluator: $evaluator,
                    today: $today,
                    rowAbsolutePrefix: $nextAbsolutePrefix,
                    rowLocalPrefix: $nextLocalPrefix,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
                    ancestorHidden: $nodeHidden,
                    rowScope: $rowScope,
                    useV2: $useV2,
                    isHidden: $isHidden,
                );

                continue;
            }

            if (! $node instanceof AbstractField) {
                continue;
            }

            $ast = $fieldAsts[$node] ?? null;
            if (! $ast instanceof FormulaAst) {
                continue;
            }

            if ($ancestorHidden || ! $node->isVisible($state, $evalContext)) {
                continue;
            }

            $fieldPath = $this->joinPath($rowAbsolutePrefix, $node->getName());
            $localPath = $this->joinPath($rowLocalPrefix, $node->getName());

            if ($useV2) {
                $formulaCtx = $this->buildEvaluationContext(
                    state: $state,
                    variables: $variables,
                    context: $context,
                    today: $today,
                    scope: $rowScope,
                    isHidden: $isHidden,
                    allowServerOnly: false,
                );
                $computed = $evaluator->evaluateV2($ast, $formulaCtx);
            } else {
                $computed = $evaluator->evaluate(
                    formula: $ast,
                    state: $state,
                    frames: $frames,
                    variables: $variables,
                    today: $today,
                );
            }

            PathResolver::set($state, $fieldPath, $computed);
            PathResolver::set($row, $localPath, $computed);
            $frames[count($frames) - 1] = $row;
            $evalContext[HiddenStateCleaner::CONTEXT_FRAMES_KEY] = $frames;
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $variables
     * @param  array<string, mixed>  $context
     * @param  \SplObjectStorage<AbstractField, FormulaAst>  $fieldAsts
     * @param  (Closure(string): bool)|null  $isHidden
     */
    private function evaluateRootFieldFormulas(
        array $nodes,
        array &$state,
        array $variables,
        array $context,
        \SplObjectStorage $fieldAsts,
        FormulaEvaluator $evaluator,
        ?string $today,
        ?string $currentPrefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $ancestorHidden,
        bool $useV2 = false,
        ?Closure $isHidden = null,
    ): void {
        $evalContext = $variables === []
            ? $context
            : [...$context, HiddenStateCleaner::CONTEXT_VARIABLES_KEY => $variables];

        foreach ($nodes as $node) {
            if ($node instanceof Repeater) {
                continue;
            }

            $canSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($node, $context);
            $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $context);
            if (! $canSee || ! $canEdit) {
                continue;
            }

            if ($node instanceof ContainerContract) {
                $nodeHidden = $ancestorHidden || ! $node->isVisible($state, $evalContext);
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($currentPrefix, $groupPrefix)
                    : $currentPrefix;

                $this->evaluateRootFieldFormulas(
                    nodes: $node->getChildren(),
                    state: $state,
                    variables: $variables,
                    context: $context,
                    fieldAsts: $fieldAsts,
                    evaluator: $evaluator,
                    today: $today,
                    currentPrefix: $nextPrefix,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
                    ancestorHidden: $nodeHidden,
                    useV2: $useV2,
                    isHidden: $isHidden,
                );

                continue;
            }

            if (! $node instanceof AbstractField) {
                continue;
            }

            $ast = $fieldAsts[$node] ?? null;
            if (! $ast instanceof FormulaAst) {
                continue;
            }

            if ($ancestorHidden || ! $node->isVisible($state, $evalContext)) {
                continue;
            }

            $path = $currentPrefix !== null && $currentPrefix !== ''
                ? "{$currentPrefix}.".$node->getName()
                : ($node->getPath() !== '' ? $node->getPath() : $node->getName());

            if ($path === '') {
                continue;
            }

            if ($useV2) {
                $formulaCtx = $this->buildEvaluationContext(
                    state: $state,
                    variables: $variables,
                    context: $context,
                    today: $today,
                    scope: null,
                    isHidden: $isHidden,
                    allowServerOnly: false,
                );
                $computed = $evaluator->evaluateV2($ast, $formulaCtx);
            } else {
                $computed = $evaluator->evaluate(
                    formula: $ast,
                    state: $state,
                    frames: [],
                    variables: $variables,
                    today: $today,
                );
            }

            PathResolver::set($state, $path, $computed);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeSeen(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeSeen')) {
            return $node->canBeSeen($context) !== false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeEdited(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeEdited')) {
            return $node->canBeEdited($context) !== false;
        }

        return true;
    }

    private function joinPath(?string $prefix, string $segment): string
    {
        if ($prefix === null || $prefix === '') {
            return $segment;
        }

        if ($segment === '') {
            return $prefix;
        }

        return "{$prefix}.{$segment}";
    }

    private function resolveEngineVersion(): int
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return Engine::VERSION;
        }

        $raw = $container->make('config')->get('form-builder.logic.engine_version', Engine::VERSION);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : Engine::VERSION);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function shouldUseEngineV2(array $context): bool
    {
        if (array_key_exists('engine_version', $context)) {
            $raw = $context['engine_version'];

            return (is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : 0)) >= 2;
        }

        return $this->resolveEngineVersion() >= 2;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, LookupTable>
     */
    private function extractLookupTables(array $context): array
    {
        /** @var array<string, LookupTable> $lookupTables */
        $lookupTables = [];
        if (is_array($context['engine_lookup_tables'] ?? null)) {
            foreach ($context['engine_lookup_tables'] as $name => $table) {
                if (is_string($name) && $table instanceof LookupTable) {
                    $lookupTables[$name] = $table;
                }
            }
        }

        return $lookupTables;
    }

    /**
     * @return list<string>
     */
    private function serverOnlyNamespaces(): array
    {
        return array_values(array_unique([
            ...Engine::SERVER_ONLY_NAMESPACES,
            ...FormulaEvaluator::registeredNamespaces(),
        ]));
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $variables
     * @param  array<string, mixed>  $context
     * @param  array{rowPath: string, index: int, parent: array<string, mixed>|null}|null  $scope
     * @param  (Closure(string): bool)|null  $isHidden
     */
    private function buildEvaluationContext(
        array $state,
        array $variables,
        array $context,
        ?string $today,
        ?array $scope = null,
        ?Closure $isHidden = null,
        bool $allowServerOnly = false,
    ): EvaluationContext {
        $container = $this->resolveContainer();

        /** @var array<string, mixed> $contextVars */
        $contextVars = is_array($context['engine_context_vars'] ?? null) ? $context['engine_context_vars'] : [];
        /** @var array<string, mixed> $userVars */
        $userVars = is_array($context['engine_user_vars'] ?? null)
            ? $context['engine_user_vars']
            : ['authenticated' => ($context['user'] ?? null) !== null];
        if (! array_key_exists('authenticated', $userVars)) {
            $userVars['authenticated'] = ($context['user'] ?? null) !== null;
        }

        $lookupTables = $this->extractLookupTables($context);
        /** @var array<string, bool> $serverFlags */
        $serverFlags = [];
        if (is_array($context['engine_server_flags'] ?? null)) {
            foreach ($context['engine_server_flags'] as $flagKey => $flagValue) {
                if (is_string($flagKey)) {
                    $serverFlags[$flagKey] = (bool) $flagValue;
                }
            }
        }

        $timezone = is_string($context['engine_timezone'] ?? null) && $context['engine_timezone'] !== ''
            ? $context['engine_timezone']
            : 'UTC';
        $locale = is_string($context['engine_locale'] ?? null) && $context['engine_locale'] !== ''
            ? $context['engine_locale']
            : ($container->bound('translator') ? (string) $container->make('translator')->getLocale() : 'en');
        if ($locale === '') {
            $locale = 'en';
        }

        $now = $today !== null && $today !== ''
            ? CarbonImmutable::parse($today, $timezone)->setTimezone('UTC')
            : CarbonImmutable::now('UTC');
        $functions = $container->bound(FunctionRegistry::class)
            ? $container->make(FunctionRegistry::class)
            : new FunctionRegistry;
        $localeData = $container->bound(LocaleData::class)
            ? $container->make(LocaleData::class)
            : LocaleData::default();

        return new EvaluationContext(
            state: $state,
            scope: $scope,
            computed: $variables,
            variables: [
                'context' => $contextVars,
                'user' => $userVars,
            ],
            lookupTables: $lookupTables,
            serverFlags: $serverFlags,
            isHidden: $isHidden,
            timezone: $timezone,
            locale: $locale,
            now: $now,
            localeData: $localeData,
            functions: $functions,
            allowServerOnly: $allowServerOnly,
        );
    }

    /**
     * Collect concrete paths hidden by `canSee(false)` or dynamic visibility conditions.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, true>  $hidden
     * @param  array{rowPath: string, index: int, parent: array<string, mixed>|null}|null  $rowScope
     * @return array<string, true>
     */
    private function collectHiddenPaths(
        array $nodes,
        array $state,
        array $context,
        array $variables,
        ?string $prefix = null,
        array $frames = [],
        bool $ancestorHidden = false,
        bool $ancestorCannotSee = false,
        array &$hidden = [],
        ?array $rowScope = null,
    ): array {
        $evalContext = $context;
        if ($frames !== []) {
            $evalContext[HiddenStateCleaner::CONTEXT_FRAMES_KEY] = $frames;
        }
        if ($variables !== []) {
            $evalContext[HiddenStateCleaner::CONTEXT_VARIABLES_KEY] = $variables;
        }
        if ($rowScope !== null && EvaluationContext::hasEngineV2Context($context)) {
            $evalContext['engine_scope'] = $rowScope;
        }

        foreach ($nodes as $node) {
            $canSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($node, $context);
            $nodeHidden = $ancestorHidden || ! $canSee || ! $node->isVisible($state, $evalContext);

            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                if ($nodeHidden) {
                    if ($containerPath !== '') {
                        $hidden[$containerPath] = true;
                    }

                    continue;
                }

                $rows = PathResolver::get($state, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $allowedBlocks = [];
                foreach ($node->getBlocks() as $block) {
                    if ($block->canBeSeen($context)) {
                        $allowedBlocks[$block->getType()] = $block;
                    }
                }

                foreach ($rows as $index => $row) {
                    if (! is_array($row) || ! is_int($index)) {
                        continue;
                    }

                    $blockType = $row[$typeKey] ?? null;
                    if (! is_string($blockType) || ! isset($allowedBlocks[$blockType])) {
                        $hidden["{$containerPath}.{$index}"] = true;

                        continue;
                    }

                    /** @var array<string, mixed> $blockRow */
                    $blockRow = is_array($row[$dataKey] ?? null) ? $row[$dataKey] : [];
                    $childPath = "{$containerPath}.{$index}.{$dataKey}";
                    $childScope = [
                        'rowPath' => $childPath,
                        'index' => $index,
                        'parent' => $rowScope,
                    ];
                    $this->collectHiddenPaths(
                        nodes: $allowedBlocks[$blockType]->getSchema(),
                        state: $state,
                        context: $context,
                        variables: $variables,
                        prefix: $childPath,
                        frames: [...$frames, $blockRow],
                        ancestorHidden: false,
                        ancestorCannotSee: false,
                        hidden: $hidden,
                        rowScope: $childScope,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $repeaterPath = $this->joinPath($prefix, $node->getName());
                if ($nodeHidden) {
                    if ($repeaterPath !== '') {
                        $hidden[$repeaterPath] = true;
                    }

                    continue;
                }

                $rows = PathResolver::get($state, $repeaterPath);
                if (! is_array($rows)) {
                    continue;
                }

                $children = [...$node->getChildren(), ...$node->getPivotSchema()];
                foreach ($rows as $index => $row) {
                    if (! is_array($row) || ! is_int($index)) {
                        continue;
                    }

                    /** @var array<string, mixed> $rowData */
                    $rowData = $row;
                    $childPath = "{$repeaterPath}.{$index}";
                    $childScope = [
                        'rowPath' => $childPath,
                        'index' => $index,
                        'parent' => $rowScope,
                    ];
                    $this->collectHiddenPaths(
                        nodes: $children,
                        state: $state,
                        context: $context,
                        variables: $variables,
                        prefix: $childPath,
                        frames: [...$frames, $rowData],
                        ancestorHidden: false,
                        ancestorCannotSee: false,
                        hidden: $hidden,
                        rowScope: $childScope,
                    );
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectHiddenPaths(
                    nodes: $node->getChildren(),
                    state: $state,
                    context: $context,
                    variables: $variables,
                    prefix: $nextPrefix,
                    frames: $frames,
                    ancestorHidden: $nodeHidden,
                    ancestorCannotSee: ! $canSee,
                    hidden: $hidden,
                    rowScope: $rowScope,
                );

                continue;
            }

            if ($node instanceof FieldContract && $nodeHidden) {
                $fieldPath = $this->joinPath($prefix, $node->getName());
                if ($fieldPath !== '') {
                    $hidden[$fieldPath] = true;
                }
            }
        }

        return $hidden;
    }

    /**
     * @param  array<string, LookupTable>|null  $lookupTables
     */
    private function parseFormulaExpression(
        FormulaParser $parser,
        string $expression,
        bool $inRowScope = false,
        ?array $lookupTables = null,
        bool $allowServerOnly = false,
        ?bool $useV2 = null,
    ): FormulaAst {
        if ($useV2 ?? ($this->resolveEngineVersion() >= 2)) {
            $container = $this->resolveContainer();
            $registry = $container->bound(FunctionRegistry::class)
                ? $container->make(FunctionRegistry::class)
                : null;

            return $parser->parseV2(
                expression: $expression,
                registry: $registry,
                allowServerOnly: $allowServerOnly,
                lookupTables: $lookupTables,
                inRowScope: $inRowScope,
                serverOnlyNamespaces: $this->serverOnlyNamespaces(),
            );
        }

        return $parser->parse($expression);
    }

    private function resolveFormulaParser(): FormulaParser
    {
        if ($this->formulaParser !== null) {
            return $this->formulaParser;
        }

        $container = $this->resolveContainer();
        if ($container->bound(FormulaParser::class)) {
            return $container->make(FormulaParser::class);
        }

        return new FormulaParser;
    }

    private function resolveFormulaEvaluator(FormulaParser $parser): FormulaEvaluator
    {
        if ($this->formulaEvaluator !== null) {
            return $this->formulaEvaluator;
        }

        $container = $this->resolveContainer();
        if ($container->bound(FormulaEvaluator::class)) {
            return $container->make(FormulaEvaluator::class);
        }

        return new FormulaEvaluator($parser);
    }

    private function resolveSoftValidator(): SoftValidator
    {
        if ($this->softValidator !== null) {
            return $this->softValidator;
        }

        return new SoftValidator(
            validatorFactory: $this->validatorFactory,
            container: $this->container,
        );
    }

    private function resolveValidatorFactory(): ValidatorFactory
    {
        if ($this->validatorFactory !== null) {
            return $this->validatorFactory;
        }

        return $this->resolveContainer()->make('validator');
    }

    /**
     * Collect container-inherited PII categories keyed by field dot-path (wildcarded for repeaters/blocks).
     *
     * @param  list<NodeContract>  $nodes
     * @param  list<PiiCategoryContract>  $inherited
     * @param  array<string, list<PiiCategoryContract>>  $map
     */
    private function collectInheritedPiiCategories(
        array $nodes,
        ?string $prefix,
        array $inherited,
        array &$map,
    ): void {
        foreach ($nodes as $node) {
            $nextInherited = $inherited;
            if ($node instanceof AbstractContainer) {
                if ($node->isNotPii()) {
                    $nextInherited = [];
                } elseif ($node->getPiiCategories() !== []) {
                    $nextInherited = $node->getPiiCategories();
                }
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                foreach ($node->getBlocks() as $block) {
                    $this->collectInheritedPiiCategories(
                        $block->getSchema(),
                        "{$containerPath}.*.{$node->getDataKey()}",
                        $nextInherited,
                        $map,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $this->collectInheritedPiiCategories(
                    [...$node->getChildren(), ...$node->getPivotSchema()],
                    "{$containerPath}.*",
                    $nextInherited,
                    $map,
                );

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectInheritedPiiCategories($node->getChildren(), $nextPrefix, $nextInherited, $map);

                continue;
            }

            if ($node instanceof FieldContract && $inherited !== []) {
                $map[$this->joinPath($prefix, $node->getName())] = $inherited;
            }
        }
    }

    /**
     * Strip any client-submitted values targeting Calculated fields so clients can never tamper with them.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @return list<string>
     */
    private function stripCalculatedFieldValues(array $nodes, array &$state, ?string $prefix = null): array
    {
        $paths = [];

        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($state, $containerPath);
                $dataKey = $node->getDataKey();
                if (is_array($rows)) {
                    $typeKey = $node->getTypeKey();
                    $blocksByType = [];
                    foreach ($node->getBlocks() as $block) {
                        $blocksByType[$block->getType()] = $block;
                    }

                    foreach ($rows as $index => $row) {
                        if (! is_array($row)) {
                            continue;
                        }

                        $blockType = $row[$typeKey] ?? null;
                        if (! is_string($blockType) || ! isset($blocksByType[$blockType])) {
                            continue;
                        }

                        foreach ($this->stripCalculatedFieldValues($blocksByType[$blockType]->getSchema(), $state, "{$containerPath}.{$index}.{$dataKey}") as $p) {
                            $paths[] = $p;
                        }
                    }
                } else {
                    foreach ($node->getBlocks() as $block) {
                        foreach ($this->collectCalculatedTemplatePaths($block->getSchema(), "{$containerPath}.*.{$dataKey}") as $p) {
                            $paths[] = $p;
                        }
                    }
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $repeaterPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($state, $repeaterPath);
                if (is_array($rows)) {
                    $children = [...$node->getChildren(), ...$node->getPivotSchema()];
                    foreach ($rows as $index => $row) {
                        if (is_array($row)) {
                            foreach ($this->stripCalculatedFieldValues($children, $state, "{$repeaterPath}.{$index}") as $p) {
                                $paths[] = $p;
                            }
                        }
                    }
                } else {
                    foreach ($this->collectCalculatedTemplatePaths([...$node->getChildren(), ...$node->getPivotSchema()], "{$repeaterPath}.*") as $p) {
                        $paths[] = $p;
                    }
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;
                foreach ($this->stripCalculatedFieldValues($node->getChildren(), $state, $nextPrefix) as $p) {
                    $paths[] = $p;
                }

                continue;
            }

            if ($node instanceof Calculated) {
                $fieldPath = $this->joinPath($prefix, $node->getName());
                if ($fieldPath !== '') {
                    PathResolver::forget($state, $fieldPath);
                    $paths[] = $fieldPath;
                }
            }
        }

        return $paths;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return list<string>
     */
    private function collectCalculatedTemplatePaths(array $nodes, ?string $prefix = null): array
    {
        $paths = [];

        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $dataKey = $node->getDataKey();
                foreach ($node->getBlocks() as $block) {
                    foreach ($this->collectCalculatedTemplatePaths($block->getSchema(), "{$containerPath}.*.{$dataKey}") as $p) {
                        $paths[] = $p;
                    }
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;
                foreach ($this->collectCalculatedTemplatePaths($node->getChildren(), $nextPrefix) as $p) {
                    $paths[] = $p;
                }

                continue;
            }

            if ($node instanceof Calculated) {
                $fieldPath = $this->joinPath($prefix, $node->getName());
                if ($fieldPath !== '') {
                    $paths[] = $fieldPath;
                }
            }
        }

        return $paths;
    }

    /**
     * Authoritatively evaluate Calculated fields using Engine v2 EvaluationContext.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $variables
     * @param  array<string, mixed>  $context
     */
    private function evaluateCalculatedFields(
        array $nodes,
        array &$state,
        array $variables,
        array $context,
        ?string $today,
    ): void {
        $parser = $this->resolveFormulaParser();
        $evaluator = $this->resolveFormulaEvaluator($parser);
        $container = $this->resolveContainer();

        $lookupTables = $this->extractLookupTables($context);
        $serverOnlyNamespaces = $this->serverOnlyNamespaces();
        $functions = $container->bound(FunctionRegistry::class)
            ? $container->make(FunctionRegistry::class)
            : new FunctionRegistry;
        $hiddenPaths = $this->collectHiddenPaths($nodes, $state, $context, $variables);
        $isHidden = static fn (string $concretePath): bool => isset($hiddenPaths[$concretePath]);

        /** @var array<string, array{ast: FormulaAst, rowScope: array{rowPath: string, index: int, parent: array<string, mixed>|null}|null, rawDeps: list<string>, field: Calculated}> $entries */
        $entries = [];

        $this->collectCalculatedEntries(
            nodes: $nodes,
            state: $state,
            context: $context,
            lookupTables: $lookupTables,
            serverOnlyNamespaces: $serverOnlyNamespaces,
            functions: $functions,
            parser: $parser,
            prefix: null,
            rowScope: null,
            ancestorCannotSee: false,
            entries: $entries,
        );

        if ($entries === []) {
            return;
        }

        $allPaths = array_keys($entries);
        /** @var array<string, list<string>> $graph */
        $graph = [];
        foreach ($entries as $path => $entry) {
            $resolverCtx = new EvaluationContext(state: $state, scope: $entry['rowScope']);
            $resolvedDeps = [];
            foreach ($entry['rawDeps'] as $rawDep) {
                $concrete = $resolverCtx->toConcretePath($rawDep);
                if ($concrete === null || $concrete === '') {
                    continue;
                }

                if (str_contains($concrete, '*')) {
                    $pattern = '/^'.str_replace('\*', '[^.]+', preg_quote($concrete, '/')).'\z/';
                    foreach ($allPaths as $candidate) {
                        if (preg_match($pattern, $candidate) === 1 && ! in_array($candidate, $resolvedDeps, true)) {
                            $resolvedDeps[] = $candidate;
                        }
                    }

                    continue;
                }

                if (! in_array($concrete, $resolvedDeps, true)) {
                    $resolvedDeps[] = $concrete;
                }
            }
            $graph[$path] = $resolvedDeps;
        }

        $order = (new DependencyGraphCompiler)->compile($graph);
        foreach ($order as $fieldPath) {
            if (! isset($entries[$fieldPath])) {
                continue;
            }

            $entry = $entries[$fieldPath];
            if (isset($hiddenPaths[$fieldPath]) && $entry['field']->getClearWhenHidden() !== ClearWhenHidden::Never) {
                continue;
            }

            $evalCtx = $this->buildEvaluationContext(
                state: $state,
                variables: $variables,
                context: $context,
                today: $today,
                scope: $entry['rowScope'],
                isHidden: $isHidden,
                allowServerOnly: true,
            );
            $value = $evaluator->evaluateV2($entry['ast'], $evalCtx);
            PathResolver::set($state, $fieldPath, $value);
        }
    }

    /**
     * Collect authorized (`canSee`) Calculated field ASTs for topological evaluation.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, LookupTable>  $lookupTables
     * @param  list<string>  $serverOnlyNamespaces
     * @param  array{rowPath: string, index: int, parent: array<string, mixed>|null}|null  $rowScope
     * @param  array<string, array{ast: FormulaAst, rowScope: array{rowPath: string, index: int, parent: array<string, mixed>|null}|null, rawDeps: list<string>, field: Calculated}>  $entries
     */
    private function collectCalculatedEntries(
        array $nodes,
        array $state,
        array $context,
        array $lookupTables,
        array $serverOnlyNamespaces,
        FunctionRegistry $functions,
        FormulaParser $parser,
        ?string $prefix,
        ?array $rowScope,
        bool $ancestorCannotSee,
        array &$entries,
    ): void {
        foreach ($nodes as $node) {
            $canSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($node, $context);
            if (! $canSee) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($state, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $allowedBlocks = [];
                foreach ($node->getBlocks() as $block) {
                    if ($block->canBeSeen($context)) {
                        $allowedBlocks[$block->getType()] = $block;
                    }
                }

                foreach ($rows as $index => $row) {
                    if (! is_array($row) || ! is_int($index)) {
                        continue;
                    }

                    $blockType = $row[$typeKey] ?? null;
                    if (! is_string($blockType) || ! isset($allowedBlocks[$blockType])) {
                        continue;
                    }

                    $childPath = "{$containerPath}.{$index}.{$dataKey}";
                    $childScope = [
                        'rowPath' => $childPath,
                        'index' => $index,
                        'parent' => $rowScope,
                    ];

                    $this->collectCalculatedEntries(
                        nodes: $allowedBlocks[$blockType]->getSchema(),
                        state: $state,
                        context: $context,
                        lookupTables: $lookupTables,
                        serverOnlyNamespaces: $serverOnlyNamespaces,
                        functions: $functions,
                        parser: $parser,
                        prefix: $childPath,
                        rowScope: $childScope,
                        ancestorCannotSee: false,
                        entries: $entries,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $repeaterPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($state, $repeaterPath);
                if (! is_array($rows)) {
                    continue;
                }

                $children = [...$node->getChildren(), ...$node->getPivotSchema()];
                foreach ($rows as $index => $row) {
                    if (! is_array($row) || ! is_int($index)) {
                        continue;
                    }

                    $childScope = [
                        'rowPath' => "{$repeaterPath}.{$index}",
                        'index' => $index,
                        'parent' => $rowScope,
                    ];

                    $this->collectCalculatedEntries(
                        nodes: $children,
                        state: $state,
                        context: $context,
                        lookupTables: $lookupTables,
                        serverOnlyNamespaces: $serverOnlyNamespaces,
                        functions: $functions,
                        parser: $parser,
                        prefix: "{$repeaterPath}.{$index}",
                        rowScope: $childScope,
                        ancestorCannotSee: false,
                        entries: $entries,
                    );
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? $this->joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectCalculatedEntries(
                    nodes: $node->getChildren(),
                    state: $state,
                    context: $context,
                    lookupTables: $lookupTables,
                    serverOnlyNamespaces: $serverOnlyNamespaces,
                    functions: $functions,
                    parser: $parser,
                    prefix: $nextPrefix,
                    rowScope: $rowScope,
                    ancestorCannotSee: false,
                    entries: $entries,
                );

                continue;
            }

            if (! $node instanceof Calculated) {
                continue;
            }

            $formula = $node->getFormula();
            if ($formula === null || trim($formula) === '') {
                continue;
            }

            $fieldPath = $this->joinPath($prefix, $node->getName());
            if ($fieldPath === '') {
                continue;
            }

            $ast = $parser->parseV2(
                expression: $formula,
                registry: $functions,
                allowServerOnly: true,
                lookupTables: $lookupTables,
                inRowScope: $rowScope !== null,
                serverOnlyNamespaces: $serverOnlyNamespaces,
            );

            $entries[$fieldPath] = [
                'ast' => $ast,
                'rowScope' => $rowScope,
                'rawDeps' => $ast->getDependencies()['fields'],
                'field' => $node,
            ];
        }
    }

    /**
     * Enforce E10 §7 Repeater::countFrom() target row count validation.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $sanitized
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables
     * @param  list<string>|null  $onlyKeys
     * @param  array<string, list<string>>  $errors
     * @param  array{rowPath: string, index: int, parent: array<string, mixed>|null}|null  $rowScope
     * @param  (Closure(string): bool)|null  $isHidden
     */
    private function validateRepeaterCounts(
        array $nodes,
        array $sanitized,
        array $context,
        array $variables,
        ?array $onlyKeys,
        array &$errors,
        ?string $prefix = null,
        ?array $rowScope = null,
        ?Closure $isHidden = null,
    ): void {
        if ($isHidden === null) {
            $hiddenPaths = $this->collectHiddenPaths($nodes, $sanitized, $context, $variables);
            $isHidden = static fn (string $concretePath): bool => isset($hiddenPaths[$concretePath]);
        }

        $evalContext = $variables === []
            ? $context
            : [...$context, HiddenStateCleaner::CONTEXT_VARIABLES_KEY => $variables];
        if ($rowScope !== null && EvaluationContext::hasEngineV2Context($context)) {
            $evalContext['engine_scope'] = $rowScope;
        }
        $validator = new RepeaterCountValidator;

        foreach ($nodes as $node) {
            if (! $node instanceof ContainerContract) {
                continue;
            }

            if (! $this->nodeCanBeSeen($node, $context) || ! $node->isVisible($sanitized, $evalContext)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = $this->joinPath($prefix, $node->getName());
                $rows = PathResolver::get($sanitized, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();
                $allowedBlocks = [];
                foreach ($node->getBlocks() as $block) {
                    if ($block->canBeSeen($context)) {
                        $allowedBlocks[$block->getType()] = $block;
                    }
                }

                foreach ($rows as $index => $row) {
                    if (! is_array($row) || ! is_int($index)) {
                        continue;
                    }

                    $blockType = $row[$typeKey] ?? null;
                    if (! is_string($blockType) || ! isset($allowedBlocks[$blockType])) {
                        continue;
                    }

                    $childPath = "{$containerPath}.{$index}.{$dataKey}";
                    $childScope = [
                        'rowPath' => $childPath,
                        'index' => $index,
                        'parent' => $rowScope,
                    ];

                    $this->validateRepeaterCounts(
                        nodes: $allowedBlocks[$blockType]->getSchema(),
                        sanitized: $sanitized,
                        context: $context,
                        variables: $variables,
                        onlyKeys: $onlyKeys,
                        errors: $errors,
                        prefix: $childPath,
                        rowScope: $childScope,
                        isHidden: $isHidden,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $repeaterPath = $this->joinPath($prefix, $node->getName());
                $countFrom = $node->getCountFrom();

                if ($countFrom !== null && $this->matchesOnlyKeys($repeaterPath, $onlyKeys)) {
                    $rows = PathResolver::get($sanitized, $repeaterPath);
                    $sourceEvalCtx = $this->buildEvaluationContext(
                        state: $sanitized,
                        variables: $variables,
                        context: $context,
                        today: null,
                        scope: $rowScope,
                        isHidden: $isHidden,
                        allowServerOnly: false,
                    );
                    $effectiveSource = $sourceEvalCtx->resolveEffectiveValue($countFrom['field']);
                    $mismatch = $validator->validate($rows, $effectiveSource, $node->getMinItems(), $node->getMaxItems());
                    if ($mismatch !== null) {
                        $message = trans($mismatch['messageKey'], [
                            'expected' => $mismatch['expected'],
                            'actual' => $mismatch['actual'],
                        ]);
                        $errors[$repeaterPath][] = is_string($message) && $message !== $mismatch['messageKey']
                            ? $message
                            : "This section must contain exactly {$mismatch['expected']} item(s); found {$mismatch['actual']}.";
                    }
                }

                $rows = PathResolver::get($sanitized, $repeaterPath);
                if (is_array($rows)) {
                    $children = [...$node->getChildren(), ...$node->getPivotSchema()];
                    foreach ($rows as $index => $row) {
                        if (is_array($row)) {
                            $childScope = is_int($index)
                                ? ['rowPath' => "{$repeaterPath}.{$index}", 'index' => $index, 'parent' => $rowScope]
                                : null;
                            $this->validateRepeaterCounts($children, $sanitized, $context, $variables, $onlyKeys, $errors, "{$repeaterPath}.{$index}", $childScope, $isHidden);
                        }
                    }
                }

                continue;
            }

            $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
            $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                ? $this->joinPath($prefix, $groupPrefix)
                : $prefix;
            $this->validateRepeaterCounts($node->getChildren(), $sanitized, $context, $variables, $onlyKeys, $errors, $nextPrefix, $rowScope, $isHidden);
        }
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
