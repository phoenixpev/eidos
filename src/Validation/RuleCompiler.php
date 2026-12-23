<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation;

use Closure;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Conditions\StepBranchEvaluator;
use Eidos\Forms\Contracts\BlockContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Enums\SoftValidationMode;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Validation\Rule;

final class RuleCompiler
{
    public function __construct(
        private readonly MessageResolver $messageResolver = new MessageResolver,
        private readonly ConditionEvaluator $conditionEvaluator = new ConditionEvaluator,
        private readonly StepBranchEvaluator $stepBranchEvaluator = new StepBranchEvaluator,
    ) {}

    /**
     * Compile validation rules, messages, attributes, sanitizers, remote providers, soft rules, and actionable messages.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, string>  $formMessages
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables  Computed variable values keyed without leading `$`.
     * @param  array<string, string|list<mixed>>  $formSoftRules
     * @param  array<string, string>  $formSoftMessages
     * @param  array<string, ActionableError|Closure>  $formActionableMessages
     * @return array{
     *     rules: array<string, list<mixed>>,
     *     messages: array<string, string>,
     *     attributes: array<string, string>,
     *     sanitizers: array<string, list<string|callable>>,
     *     remoteProviders: array<string, OptionProviderContract|class-string<OptionProviderContract>>,
     *     fields: array<string, FieldContract>,
     *     containers: list<string>,
     *     softRules: array<string, list<mixed>>,
     *     softMessages: array<string, string>,
     *     softModes: array<string, SoftValidationMode>,
     *     actionableMessages: array<string, array<string, ActionableError|Closure>>,
     * }
     */
    public function compile(
        array $nodes,
        array $state,
        string $formId,
        array $formMessages = [],
        array $context = [],
        bool $bailByDefault = false,
        array $variables = [],
        array $formSoftRules = [],
        array $formSoftMessages = [],
        array $formActionableMessages = [],
        ?EvaluationContext $evaluationContext = null,
    ): array {
        $resolvedEvalCtx = $evaluationContext !== null
            ? ($variables !== [] ? $evaluationContext->withState($state)->withComputed($variables) : $evaluationContext->withState($state))
            : null;
        $baseContext = $resolvedEvalCtx !== null ? $resolvedEvalCtx->mergeIntoContext($context) : $context;
        $rules = [];
        $sanitizers = [];
        $remoteProviders = [];
        $fields = [];
        $containers = [];
        /** @var array<string, list<mixed>> $softRules */
        $softRules = [];
        /** @var array<string, SoftValidationMode> $softModes */
        $softModes = [];
        /** @var array<string, array<string, string>> $containerMessages */
        $containerMessages = [];
        /** @var array<string, array<string, string>> $containerSoftMessages */
        $containerSoftMessages = [];
        /** @var array<string, array<string, ActionableError|Closure>> $actionableMessages */
        $actionableMessages = [];
        $branchResult = $this->stepBranchEvaluator->evaluate($nodes, $state, $baseContext, $variables, $resolvedEvalCtx);
        /** @var array<string, true> $skippedSteps */
        $skippedSteps = [];
        foreach ($branchResult['skippedSteps'] as $stepName) {
            $skippedSteps[$stepName] = true;
        }

        $this->collectNodes(
            nodes: $nodes,
            state: $state,
            context: $baseContext,
            bailByDefault: $bailByDefault,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            ancestorHidden: false,
            inheritedSoftMode: null,
            frames: [],
            currentPrefix: null,
            rules: $rules,
            sanitizers: $sanitizers,
            remoteProviders: $remoteProviders,
            fields: $fields,
            containers: $containers,
            softRules: $softRules,
            softModes: $softModes,
            containerMessages: $containerMessages,
            containerSoftMessages: $containerSoftMessages,
            actionableMessages: $actionableMessages,
            variables: $variables,
            skippedSteps: $skippedSteps,
            evaluationContext: $resolvedEvalCtx,
            rowScope: $resolvedEvalCtx?->scope,
        );

        $containers = array_values(array_unique($containers));

        if ($formSoftRules !== [] || $formActionableMessages !== []) {
            /** @var array<string, true> $allSchemaPaths */
            $allSchemaPaths = [];
            $this->collectAllSchemaPaths($nodes, null, $allSchemaPaths);

            $allowedSchemaPaths = $this->buildAllowedSchemaPaths($fields, $containers);

            $this->mergeFormSoftRules($formSoftRules, $fields, $allSchemaPaths, $allowedSchemaPaths, $softRules);
            $this->mergeFormActionableMessages($formActionableMessages, $fields, $allSchemaPaths, $allowedSchemaPaths, $actionableMessages);
        }

        $messages = $this->messageResolver->resolveMessages($formId, $fields, $formMessages);
        foreach ($actionableMessages as $path => $entries) {
            foreach ($entries as $ruleKey => $entry) {
                if ($entry instanceof ActionableError && ! isset($messages["{$path}.{$ruleKey}"])) {
                    $messages["{$path}.{$ruleKey}"] = $entry->getMessage();
                }
            }
        }

        $softMessages = $this->resolveSoftMessages(
            formId: $formId,
            fields: $fields,
            containers: $containers,
            formMessages: $formMessages,
            formSoftMessages: $formSoftMessages,
            containerMessages: $containerMessages,
            containerSoftMessages: $containerSoftMessages,
        );

        return [
            'rules' => $rules,
            'messages' => $messages,
            'attributes' => $this->messageResolver->resolveAttributes($fields),
            'sanitizers' => $sanitizers,
            'remoteProviders' => $remoteProviders,
            'fields' => $fields,
            'containers' => $containers,
            'softRules' => $softRules,
            'softMessages' => $softMessages,
            'softModes' => $softModes,
            'actionableMessages' => $actionableMessages,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, list<mixed>>  $rules
     * @param  array<string, list<string|callable>>  $sanitizers
     * @param  array<string, OptionProviderContract|class-string<OptionProviderContract>>  $remoteProviders
     * @param  array<string, FieldContract>  $fields
     * @param  list<string>  $containers
     * @param  array<string, list<mixed>>  $softRules
     * @param  array<string, SoftValidationMode>  $softModes
     * @param  array<string, array<string, string>>  $containerMessages
     * @param  array<string, array<string, string>>  $containerSoftMessages
     * @param  array<string, array<string, ActionableError|Closure>>  $actionableMessages
     * @param  array<string, mixed>  $variables
     * @param  array<string, true>  $skippedSteps
     * @param  array{rowPath: string, index: int, parent: array<string, mixed>|null}|null  $rowScope
     */
    private function collectNodes(
        array $nodes,
        array $state,
        array $context,
        bool $bailByDefault,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $ancestorHidden,
        ?SoftValidationMode $inheritedSoftMode,
        array $frames,
        ?string $currentPrefix,
        array &$rules,
        array &$sanitizers,
        array &$remoteProviders,
        array &$fields,
        array &$containers,
        array &$softRules,
        array &$softModes,
        array &$containerMessages,
        array &$containerSoftMessages,
        array &$actionableMessages,
        array $variables = [],
        array $skippedSteps = [],
        ?EvaluationContext $evaluationContext = null,
        ?array $rowScope = null,
    ): void {
        $hasV2Context = $evaluationContext !== null || EvaluationContext::hasEngineV2Context($context);
        $evalContext = $context;
        if ($frames !== []) {
            $evalContext[HiddenStateCleaner::CONTEXT_FRAMES_KEY] = $frames;
        }
        if ($variables !== []) {
            $evalContext[HiddenStateCleaner::CONTEXT_VARIABLES_KEY] = $variables;
        }
        if ($hasV2Context && $rowScope !== null) {
            $evalContext['engine_scope'] = $rowScope;
        }

        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $this->collectContainer(
                    container: $node,
                    state: $state,
                    context: $context,
                    evalContext: $evalContext,
                    bailByDefault: $bailByDefault,
                    ancestorCannotSee: $ancestorCannotSee,
                    ancestorCannotEdit: $ancestorCannotEdit,
                    ancestorHidden: $ancestorHidden,
                    inheritedSoftMode: $inheritedSoftMode,
                    frames: $frames,
                    currentPrefix: $currentPrefix,
                    rules: $rules,
                    sanitizers: $sanitizers,
                    remoteProviders: $remoteProviders,
                    fields: $fields,
                    containers: $containers,
                    softRules: $softRules,
                    softModes: $softModes,
                    containerMessages: $containerMessages,
                    containerSoftMessages: $containerSoftMessages,
                    actionableMessages: $actionableMessages,
                    variables: $variables,
                    skippedSteps: $skippedSteps,
                    evaluationContext: $evaluationContext,
                    rowScope: $rowScope,
                );

                continue;
            }

            if ($node instanceof FieldContract) {
                $this->collectField(
                    field: $node,
                    state: $state,
                    context: $context,
                    evalContext: $evalContext,
                    bailByDefault: $bailByDefault,
                    ancestorCannotSee: $ancestorCannotSee,
                    ancestorCannotEdit: $ancestorCannotEdit,
                    ancestorHidden: $ancestorHidden,
                    inheritedSoftMode: $inheritedSoftMode,
                    currentPrefix: $currentPrefix,
                    rules: $rules,
                    sanitizers: $sanitizers,
                    remoteProviders: $remoteProviders,
                    fields: $fields,
                    softRules: $softRules,
                    softModes: $softModes,
                    actionableMessages: $actionableMessages,
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $evalContext
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, list<mixed>>  $rules
     * @param  array<string, list<string|callable>>  $sanitizers
     * @param  array<string, OptionProviderContract|class-string<OptionProviderContract>>  $remoteProviders
     * @param  array<string, FieldContract>  $fields
     * @param  list<string>  $containers
     * @param  array<string, list<mixed>>  $softRules
     * @param  array<string, SoftValidationMode>  $softModes
     * @param  array<string, array<string, string>>  $containerMessages
     * @param  array<string, array<string, string>>  $containerSoftMessages
     * @param  array<string, array<string, ActionableError|Closure>>  $actionableMessages
     * @param  array<string, mixed>  $variables
     * @param  array<string, true>  $skippedSteps
     * @param  array{rowPath: string, index: int, parent: array<string, mixed>|null}|null  $rowScope
     */
    private function collectContainer(
        ContainerContract $container,
        array $state,
        array $context,
        array $evalContext,
        bool $bailByDefault,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $ancestorHidden,
        ?SoftValidationMode $inheritedSoftMode,
        array $frames,
        ?string $currentPrefix,
        array &$rules,
        array &$sanitizers,
        array &$remoteProviders,
        array &$fields,
        array &$containers,
        array &$softRules,
        array &$softModes,
        array &$containerMessages,
        array &$containerSoftMessages,
        array &$actionableMessages,
        array $variables = [],
        array $skippedSteps = [],
        ?EvaluationContext $evaluationContext = null,
        ?array $rowScope = null,
    ): void {
        $canSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($container, $context);
        $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($container, $context);

        if (! $canSee || ! $canEdit) {
            return;
        }

        $isSkippedStep = $container instanceof Step && isset($skippedSteps[$container->getName()]);
        $isHidden = $ancestorHidden || $isSkippedStep || ! $container->isVisible($state, $evalContext);
        $isRepeater = $this->isRepeater($container);
        $isBlockBuilder = $container instanceof BlockBuilder;

        $ownSoftMode = method_exists($container, 'getSoftValidationMode')
            ? $container->getSoftValidationMode()
            : null;
        $effectiveSoftMode = $ownSoftMode instanceof SoftValidationMode
            ? $ownSoftMode
            : $inheritedSoftMode;

        $ownSegment = ($isRepeater || $isBlockBuilder)
            ? $container->getName()
            : $container->getPrefix();

        $containerPath = null;
        if ($ownSegment !== null && $ownSegment !== '') {
            $containerPath = $currentPrefix !== null && $currentPrefix !== ''
                ? "{$currentPrefix}.{$ownSegment}"
                : $ownSegment;
            if (! $isHidden) {
                $containers[] = $containerPath;
            }
        } elseif ($container->getName() !== '' && ! $isHidden) {
            $containers[] = $container->getName();
        }

        if ($containerPath !== null && ! $isHidden) {
            if (method_exists($container, 'getRules')) {
                $containerRules = $container->getRules($state);
                if (is_array($containerRules) && $containerRules !== []) {
                    $rules[$containerPath] = array_values($containerRules);
                }
            }

            if (method_exists($container, 'getSoftRules')) {
                $declaredSoftRules = $container->getSoftRules($state);
                if (is_array($declaredSoftRules) && $declaredSoftRules !== []) {
                    $softRules[$containerPath] = array_values($declaredSoftRules);
                }
            }

            if (method_exists($container, 'getValidationMessages')) {
                $declaredMessages = $container->getValidationMessages();
                if (is_array($declaredMessages) && $declaredMessages !== []) {
                    $normalized = [];
                    foreach ($declaredMessages as $key => $message) {
                        if (is_string($key) && is_string($message)) {
                            $normalized[$key] = $message;
                        }
                    }
                    if ($normalized !== []) {
                        $containerMessages[$containerPath] = $normalized;
                    }
                }
            }

            if (method_exists($container, 'getSoftValidationMessages')) {
                $declaredSoftMessages = $container->getSoftValidationMessages();
                if (is_array($declaredSoftMessages) && $declaredSoftMessages !== []) {
                    $normalized = [];
                    foreach ($declaredSoftMessages as $key => $message) {
                        if (is_string($key) && is_string($message)) {
                            $normalized[$key] = $message;
                        }
                    }
                    if ($normalized !== []) {
                        $containerSoftMessages[$containerPath] = $normalized;
                    }
                }
            }

            if ($effectiveSoftMode !== null) {
                $softModes[$containerPath] = $effectiveSoftMode;
            }
        }

        if ($container instanceof BlockBuilder && $containerPath !== null) {
            $typeKey = $container->getTypeKey();
            $dataKey = $container->getDataKey();

            /** @var array<string, BlockContract> $authorizedBlocks */
            $authorizedBlocks = [];
            /** @var list<string> $allowedVisibleTypes */
            $allowedVisibleTypes = [];
            /** @var array<string, int> $maxInstancesByType */
            $maxInstancesByType = [];
            /** @var array<string, string> $labelsByType */
            $labelsByType = [];

            $hasV2Context = $evaluationContext !== null || EvaluationContext::hasEngineV2Context($evalContext);
            $v2BlockContext = $hasV2Context
                ? ($evaluationContext ?? EvaluationContext::fromRuntimeContext(
                    state: $state,
                    context: $evalContext,
                    frames: $frames,
                    variables: $variables,
                ))
                : null;

            foreach ($container->getBlocks() as $block) {
                if (! $block->canBeSeen($context)) {
                    continue;
                }

                $blockType = $block->getType();
                $authorizedBlocks[$blockType] = $block;

                $visibleCondition = $block->getVisibleCondition();
                if (
                    $visibleCondition === null
                    || (
                        $v2BlockContext !== null
                            ? $this->conditionEvaluator->evaluateV2($visibleCondition, $v2BlockContext)
                            : $this->conditionEvaluator->evaluate($visibleCondition, $state, $frames, $variables)
                    )
                ) {
                    $allowedVisibleTypes[] = $blockType;
                }

                $maxInstances = $block->getMaxInstances();
                if ($maxInstances !== null) {
                    $maxInstancesByType[$blockType] = $maxInstances;
                    $labelsByType[$blockType] = $block->getLabel();
                }
            }

            if (! $isHidden) {
                $builderRules = $rules[$containerPath] ?? [];
                if (
                    ! in_array('required', $builderRules, true)
                    && ! in_array('nullable', $builderRules, true)
                    && ! in_array('sometimes', $builderRules, true)
                    && ! in_array('present', $builderRules, true)
                ) {
                    array_unshift($builderRules, 'nullable');
                }
                if (! in_array('array', $builderRules, true)) {
                    $builderRules[] = 'array';
                }

                if ($maxInstancesByType !== []) {
                    $translator = $this->resolveTranslator();
                    $builderRules[] = static function (string $attribute, mixed $value, Closure $fail) use ($typeKey, $maxInstancesByType, $labelsByType, $translator): void {
                        if (! is_array($value)) {
                            return;
                        }

                        /** @var array<string, int> $counts */
                        $counts = [];
                        /** @var array<string, true> $reported */
                        $reported = [];
                        foreach ($value as $item) {
                            if (! is_array($item)) {
                                continue;
                            }

                            $type = $item[$typeKey] ?? null;
                            if (! is_string($type) || ! isset($maxInstancesByType[$type])) {
                                continue;
                            }

                            $counts[$type] = ($counts[$type] ?? 0) + 1;
                            if ($counts[$type] > $maxInstancesByType[$type] && ! isset($reported[$type])) {
                                $reported[$type] = true;
                                $label = $labelsByType[$type] ?? $type;
                                $max = $maxInstancesByType[$type];
                                $message = self::formatTranslatedError(
                                    $translator,
                                    'form-builder::form-builder.errors.block_max_instances',
                                    ['block' => $label, 'max' => (string) $max],
                                    "The {$label} block may only be added {$max} time(s).",
                                );
                                $fail($message);
                            }
                        }
                    };
                }

                $rules[$containerPath] = $builderRules;
            }

            if ($isHidden && $this->containerClearPolicy($container) !== ClearWhenHidden::Never) {
                return;
            }

            $rows = PathResolver::get($state, $containerPath);
            if (! is_array($rows)) {
                return;
            }

            $translator = $this->resolveTranslator();
            foreach ($rows as $index => $row) {
                if (! is_array($row)) {
                    $rules["{$containerPath}.{$index}"] = ['array'];

                    continue;
                }

                $typeRule = $allowedVisibleTypes !== []
                    ? Rule::in($allowedVisibleTypes)
                    : static function (string $attribute, mixed $value, Closure $fail) use ($translator): void {
                        $fail(self::formatTranslatedError(
                            $translator,
                            'form-builder::form-builder.errors.block_invalid_type',
                            [],
                            'The selected block type is invalid or not allowed.',
                        ));
                    };

                $rules["{$containerPath}.{$index}.{$typeKey}"] = ['required', 'string', $typeRule];
                $rules["{$containerPath}.{$index}.{$dataKey}"] = ['present', 'array'];

                $itemType = $row[$typeKey] ?? null;
                if (
                    is_string($itemType)
                    && isset($authorizedBlocks[$itemType])
                    && in_array($itemType, $allowedVisibleTypes, true)
                ) {
                    $rawItemData = $row[$dataKey] ?? [];
                    /** @var array<string, mixed> $itemData */
                    $itemData = is_array($rawItemData) ? $rawItemData : [];

                    $intIndex = is_int($index) ? $index : (ctype_digit($index) ? (int) $index : 0);
                    $nextPath = "{$containerPath}.{$index}.{$dataKey}";
                    $nextRowScope = $hasV2Context
                        ? ['rowPath' => $nextPath, 'index' => $intIndex, 'parent' => $rowScope]
                        : null;
                    $nextEvalCtx = $evaluationContext?->withScope($nextPath, $intIndex);

                    $this->collectNodes(
                        nodes: $authorizedBlocks[$itemType]->getSchema(),
                        state: $state,
                        context: $context,
                        bailByDefault: $bailByDefault,
                        ancestorCannotSee: false,
                        ancestorCannotEdit: false,
                        ancestorHidden: $isHidden,
                        inheritedSoftMode: $effectiveSoftMode,
                        frames: [...$frames, $itemData],
                        currentPrefix: $nextPath,
                        rules: $rules,
                        sanitizers: $sanitizers,
                        remoteProviders: $remoteProviders,
                        fields: $fields,
                        containers: $containers,
                        softRules: $softRules,
                        softModes: $softModes,
                        containerMessages: $containerMessages,
                        containerSoftMessages: $containerSoftMessages,
                        actionableMessages: $actionableMessages,
                        variables: $variables,
                        skippedSteps: [],
                        evaluationContext: $nextEvalCtx,
                        rowScope: $nextRowScope,
                    );
                }
            }

            return;
        }

        if ($isRepeater && $containerPath !== null) {
            if ($isHidden && $this->containerClearPolicy($container) !== ClearWhenHidden::Never) {
                return;
            }

            $rows = PathResolver::get($state, $containerPath);
            if (! is_array($rows)) {
                return;
            }

            $repeaterNodes = $container instanceof Repeater
                ? [...$container->getChildren(), ...$container->getPivotSchema()]
                : $container->getChildren();

            $hasV2Context = $evaluationContext !== null || EvaluationContext::hasEngineV2Context($evalContext);
            foreach ($rows as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }

                $intIndex = is_int($index) ? $index : (ctype_digit($index) ? (int) $index : 0);
                $nextPath = "{$containerPath}.{$index}";
                $nextRowScope = $hasV2Context
                    ? ['rowPath' => $nextPath, 'index' => $intIndex, 'parent' => $rowScope]
                    : null;
                $nextEvalCtx = $evaluationContext?->withScope($nextPath, $intIndex);

                /** @var array<string, mixed> $row */
                $this->collectNodes(
                    nodes: $repeaterNodes,
                    state: $state,
                    context: $context,
                    bailByDefault: $bailByDefault,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
                    ancestorHidden: $isHidden,
                    inheritedSoftMode: $effectiveSoftMode,
                    frames: [...$frames, $row],
                    currentPrefix: $nextPath,
                    rules: $rules,
                    sanitizers: $sanitizers,
                    remoteProviders: $remoteProviders,
                    fields: $fields,
                    containers: $containers,
                    softRules: $softRules,
                    softModes: $softModes,
                    containerMessages: $containerMessages,
                    containerSoftMessages: $containerSoftMessages,
                    actionableMessages: $actionableMessages,
                    variables: $variables,
                    skippedSteps: [],
                    evaluationContext: $nextEvalCtx,
                    rowScope: $nextRowScope,
                );
            }

            return;
        }

        $this->collectNodes(
            nodes: $container->getChildren(),
            state: $state,
            context: $context,
            bailByDefault: $bailByDefault,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            ancestorHidden: $isHidden,
            inheritedSoftMode: $effectiveSoftMode,
            frames: $frames,
            currentPrefix: $containerPath ?? $currentPrefix,
            rules: $rules,
            sanitizers: $sanitizers,
            remoteProviders: $remoteProviders,
            fields: $fields,
            containers: $containers,
            softRules: $softRules,
            softModes: $softModes,
            containerMessages: $containerMessages,
            containerSoftMessages: $containerSoftMessages,
            actionableMessages: $actionableMessages,
            variables: $variables,
            skippedSteps: $skippedSteps,
            evaluationContext: $evaluationContext,
            rowScope: $rowScope,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $evalContext
     * @param  array<string, list<mixed>>  $rules
     * @param  array<string, list<string|callable>>  $sanitizers
     * @param  array<string, OptionProviderContract|class-string<OptionProviderContract>>  $remoteProviders
     * @param  array<string, FieldContract>  $fields
     * @param  array<string, list<mixed>>  $softRules
     * @param  array<string, SoftValidationMode>  $softModes
     * @param  array<string, array<string, ActionableError|Closure>>  $actionableMessages
     */
    private function collectField(
        FieldContract $field,
        array $state,
        array $context,
        array $evalContext,
        bool $bailByDefault,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $ancestorHidden,
        ?SoftValidationMode $inheritedSoftMode,
        ?string $currentPrefix,
        array &$rules,
        array &$sanitizers,
        array &$remoteProviders,
        array &$fields,
        array &$softRules,
        array &$softModes,
        array &$actionableMessages,
    ): void {
        if ($ancestorCannotSee || ! $this->nodeCanBeSeen($field, $context)) {
            return;
        }

        if ($ancestorCannotEdit || ! $this->nodeCanBeEdited($field, $context)) {
            return;
        }

        $path = $currentPrefix !== null && $currentPrefix !== ''
            ? "{$currentPrefix}.".$field->getName()
            : ($field->getPath() !== '' ? $field->getPath() : $field->getName());

        if ($path === '') {
            return;
        }

        $isHidden = $ancestorHidden || ! $field->isVisible($state, $evalContext);
        if ($isHidden && $field->getClearWhenHidden() !== ClearWhenHidden::Never) {
            return;
        }

        $fields[$path] = $field;

        $fieldSanitizers = $field->getSanitizers();
        if ($fieldSanitizers !== []) {
            $sanitizers[$path] = $fieldSanitizers;
        }

        $fieldRules = $field instanceof MatrixField
            ? $field->getRulesForContext($state, $context)
            : $field->getRules($state);
        if (method_exists($field, 'isRequired') && $field->isRequired($state, $evalContext) === true) {
            if (! in_array('required', $fieldRules, true)) {
                array_unshift($fieldRules, 'required');
            }
        }

        $fieldRules = $this->applyBailPolicy($field, $fieldRules, $bailByDefault);
        if ($fieldRules !== []) {
            $rules[$path] = $fieldRules;
        }

        if (method_exists($field, 'getSoftRules')) {
            $declaredSoftRules = $field->getSoftRules($state);
            if (is_array($declaredSoftRules) && $declaredSoftRules !== []) {
                $softRules[$path] = array_values($declaredSoftRules);
            }
        }

        $ownSoftMode = method_exists($field, 'getSoftValidationMode')
            ? $field->getSoftValidationMode()
            : null;
        $effectiveSoftMode = $ownSoftMode instanceof SoftValidationMode
            ? $ownSoftMode
            : $inheritedSoftMode;
        if ($effectiveSoftMode !== null) {
            $softModes[$path] = $effectiveSoftMode;
        }

        if (method_exists($field, 'getActionableMessages')) {
            $declaredActionable = $field->getActionableMessages();
            if (is_array($declaredActionable) && $declaredActionable !== []) {
                foreach ($declaredActionable as $ruleKey => $entry) {
                    if (! is_string($ruleKey) || (! $entry instanceof ActionableError && ! $entry instanceof Closure)) {
                        continue;
                    }

                    $normalizedKey = str_starts_with($ruleKey, "{$path}.")
                        ? substr($ruleKey, strlen($path) + 1)
                        : $ruleKey;

                    if ($normalizedKey !== '') {
                        $actionableMessages[$path][$normalizedKey] = $entry;
                    }
                }
            }
        }

        if (! $isHidden && method_exists($field, 'getOptionProvider')) {
            $provider = $field->getOptionProvider();
            if (
                $provider instanceof OptionProviderContract
                || (is_string($provider) && class_exists($provider) && is_a($provider, OptionProviderContract::class, true))
            ) {
                $remoteProviders[$path] = $provider;
            }
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, true>  $allPaths
     */
    private function collectAllSchemaPaths(array $nodes, ?string $currentPrefix, array &$allPaths): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $isRepeater = $this->isRepeater($node);
                $isBlockBuilder = $node instanceof BlockBuilder;
                $ownSegment = ($isRepeater || $isBlockBuilder) ? $node->getName() : $node->getPrefix();

                $containerPath = null;
                if ($ownSegment !== null && $ownSegment !== '') {
                    $containerPath = $currentPrefix !== null && $currentPrefix !== ''
                        ? "{$currentPrefix}.{$ownSegment}"
                        : $ownSegment;
                    $allPaths[$containerPath] = true;
                } elseif ($node->getName() !== '') {
                    $allPaths[$node->getName()] = true;
                }

                if ($node instanceof BlockBuilder && $containerPath !== null) {
                    $dataKey = $node->getDataKey();
                    foreach ($node->getBlocks() as $block) {
                        $this->collectAllSchemaPaths($block->getSchema(), "{$containerPath}.*.{$dataKey}", $allPaths);
                    }

                    continue;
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
     * @param  array<string, FieldContract>  $fields
     * @param  list<string>  $containers
     * @return array<string, true>
     */
    private function buildAllowedSchemaPaths(array $fields, array $containers): array
    {
        /** @var array<string, true> $allowed */
        $allowed = [];

        foreach (array_keys($fields) as $path) {
            $allowed[$path] = true;
        }

        foreach ($containers as $containerPath) {
            $allowed[$containerPath] = true;
        }

        return $allowed;
    }

    /**
     * @param  array<string, string|list<mixed>>  $formSoftRules
     * @param  array<string, FieldContract>  $fields
     * @param  array<string, true>  $allSchemaPaths
     * @param  array<string, true>  $allowedSchemaPaths
     * @param  array<string, list<mixed>>  $softRules
     */
    private function mergeFormSoftRules(
        array $formSoftRules,
        array $fields,
        array $allSchemaPaths,
        array $allowedSchemaPaths,
        array &$softRules,
    ): void {
        foreach ($formSoftRules as $rawKey => $rawRules) {
            $key = trim($rawKey);
            if ($key === '') {
                continue;
            }

            $normalizedRules = is_string($rawRules)
                ? array_values(array_filter(explode('|', $rawRules), static fn (string $rule): bool => $rule !== ''))
                : $rawRules;

            if ($normalizedRules === []) {
                continue;
            }

            if (str_contains($key, '*')) {
                $pattern = $this->wildcardToRegex($key);
                foreach (array_keys($fields) as $fieldPath) {
                    if (preg_match($pattern, $fieldPath) === 1) {
                        $softRules[$fieldPath] = [...($softRules[$fieldPath] ?? []), ...$normalizedRules];
                    }
                }

                continue;
            }

            if (! $this->isFormKeyAllowed($key, $allSchemaPaths, $allowedSchemaPaths)) {
                continue;
            }

            $softRules[$key] = [...($softRules[$key] ?? []), ...$normalizedRules];
        }
    }

    /**
     * @param  array<string, ActionableError|Closure>  $formActionableMessages
     * @param  array<string, FieldContract>  $fields
     * @param  array<string, true>  $allSchemaPaths
     * @param  array<string, true>  $allowedSchemaPaths
     * @param  array<string, array<string, ActionableError|Closure>>  $actionableMessages
     */
    private function mergeFormActionableMessages(
        array $formActionableMessages,
        array $fields,
        array $allSchemaPaths,
        array $allowedSchemaPaths,
        array &$actionableMessages,
    ): void {
        foreach ($formActionableMessages as $fullKey => $entry) {
            $dotPosition = strrpos($fullKey, '.');
            if ($dotPosition === false || $dotPosition === 0) {
                continue;
            }

            $path = substr($fullKey, 0, $dotPosition);
            $ruleKey = substr($fullKey, $dotPosition + 1);
            if ($path === '' || $ruleKey === '') {
                continue;
            }

            if (str_contains($path, '*')) {
                $pattern = $this->wildcardToRegex($path);
                foreach (array_keys($fields) as $fieldPath) {
                    if (preg_match($pattern, $fieldPath) === 1 && ! isset($actionableMessages[$fieldPath][$ruleKey])) {
                        $actionableMessages[$fieldPath][$ruleKey] = $entry;
                    }
                }

                continue;
            }

            if (! $this->isFormKeyAllowed($path, $allSchemaPaths, $allowedSchemaPaths)) {
                continue;
            }

            if (! isset($actionableMessages[$path][$ruleKey])) {
                $actionableMessages[$path][$ruleKey] = $entry;
            }
        }
    }

    /**
     * @param  array<string, true>  $allSchemaPaths
     * @param  array<string, true>  $allowedSchemaPaths
     */
    private function isFormKeyAllowed(string $path, array $allSchemaPaths, array $allowedSchemaPaths): bool
    {
        if ($path === '_form' || isset($allowedSchemaPaths[$path])) {
            return true;
        }

        $wildcard = preg_replace('/\.\d+(?=\.|\z)/', '.*', $path);
        $normalized = is_string($wildcard) ? $wildcard : $path;

        if ($normalized !== $path && isset($allowedSchemaPaths[$normalized])) {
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

            if (isset($allowedSchemaPaths[$prefix]) || ($normalizedPrefix !== $prefix && isset($allowedSchemaPaths[$normalizedPrefix]))) {
                return true;
            }

            if (isset($allSchemaPaths[$prefix]) || ($normalizedPrefix !== $prefix && isset($allSchemaPaths[$normalizedPrefix]))) {
                return false;
            }
        }

        return false;
    }

    private function wildcardToRegex(string $wildcard): string
    {
        $escaped = preg_quote($wildcard, '/');

        return '/^'.str_replace('\*', '[^.]+', $escaped).'\z/';
    }

    /**
     * Resolve soft validation messages in strict precedence (highest to lowest):
     * 1. Field/Container `getSoftValidationMessages()`
     * 2. Form `$formSoftMessages`
     * 3. Field/Container `getValidationMessages()` / Form `$formMessages`
     * 4. `lang/{locale}/forms.php` (`forms.{formId}.fields.{path}.soft_messages.{rule}`)
     * 5. Laravel `validation.php` fallback
     *
     * @param  array<string, FieldContract>  $fields
     * @param  list<string>  $containers
     * @param  array<string, string>  $formMessages
     * @param  array<string, string>  $formSoftMessages
     * @param  array<string, array<string, string>>  $containerMessages
     * @param  array<string, array<string, string>>  $containerSoftMessages
     * @return array<string, string>
     */
    private function resolveSoftMessages(
        string $formId,
        array $fields,
        array $containers,
        array $formMessages,
        array $formSoftMessages,
        array $containerMessages,
        array $containerSoftMessages,
    ): array {
        $softMessages = [];
        $translator = $this->resolveTranslator();

        // Level 4: lang/{locale}/forms.php (messages baseline, then soft_messages override).
        if ($translator !== null) {
            $paths = array_values(array_unique([...$containers, ...array_keys($fields)]));
            foreach ($paths as $path) {
                foreach ($this->translateMessagesBySection($translator, $formId, $path, 'messages') as $rule => $message) {
                    $softMessages["{$path}.{$rule}"] = $message;
                }
                foreach ($this->translateMessagesBySection($translator, $formId, $path, 'soft_messages') as $rule => $message) {
                    $softMessages["{$path}.{$rule}"] = $message;
                }
            }
        }

        // Level 3: Form $formMessages, then Container/Field getValidationMessages().
        foreach ($formMessages as $key => $message) {
            $softMessages[$key] = $message;
        }
        foreach ($containerMessages as $path => $entries) {
            foreach ($entries as $key => $message) {
                $fullKey = str_starts_with($key, "{$path}.") ? $key : "{$path}.{$key}";
                $softMessages[$fullKey] = $message;
            }
        }
        foreach ($fields as $path => $field) {
            foreach ($field->getValidationMessages() as $key => $message) {
                $fullKey = str_starts_with($key, "{$path}.") ? $key : "{$path}.{$key}";
                $softMessages[$fullKey] = $message;
            }
        }

        // Level 2: Form $formSoftMessages.
        foreach ($formSoftMessages as $key => $message) {
            $softMessages[$key] = $message;
        }

        // Level 1: Container/Field getSoftValidationMessages() (highest).
        foreach ($containerSoftMessages as $path => $entries) {
            foreach ($entries as $key => $message) {
                $fullKey = str_starts_with($key, "{$path}.") ? $key : "{$path}.{$key}";
                $softMessages[$fullKey] = $message;
            }
        }
        foreach ($fields as $path => $field) {
            if (! method_exists($field, 'getSoftValidationMessages')) {
                continue;
            }

            $declared = $field->getSoftValidationMessages();
            if (! is_array($declared)) {
                continue;
            }

            foreach ($declared as $key => $message) {
                if (! is_string($key) || ! is_string($message)) {
                    continue;
                }

                $fullKey = str_starts_with($key, "{$path}.") ? $key : "{$path}.{$key}";
                $softMessages[$fullKey] = $message;
            }
        }

        return $softMessages;
    }

    /**
     * @return array<string, string>
     */
    private function translateMessagesBySection(Translator $translator, string $formId, string $path, string $section): array
    {
        $langKey = "forms.{$formId}.fields.{$path}.{$section}";
        if (! $translator->has($langKey)) {
            return [];
        }

        $translated = $translator->get($langKey);
        if (! is_array($translated)) {
            return [];
        }

        $resolved = [];
        foreach ($translated as $rule => $message) {
            if (is_string($rule) && is_string($message)) {
                $resolved[$rule] = $message;
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function formatTranslatedError(
        ?Translator $translator,
        string $key,
        array $replace,
        string $fallback,
    ): string {
        if ($translator !== null && $translator->has($key)) {
            $translated = $translator->get($key, $replace);
            if (is_string($translated)) {
                return $translated;
            }
        }

        $formatted = $fallback;
        foreach ($replace as $name => $value) {
            $formatted = str_replace(":{$name}", $value, $formatted);
        }

        return $formatted;
    }

    private function resolveTranslator(): ?Translator
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('translator')) {
            return null;
        }

        return $container->make('translator');
    }

    /**
     * @param  list<mixed>  $rules
     * @return list<mixed>
     */
    private function applyBailPolicy(FieldContract $field, array $rules, bool $bailByDefault): array
    {
        $forceAll = method_exists($field, 'shouldForceAllRules') && $field->shouldForceAllRules() === true;
        if ($forceAll) {
            return array_values(array_filter(
                $rules,
                static fn (mixed $rule): bool => $rule !== 'bail',
            ));
        }

        $shouldBail = $bailByDefault || (method_exists($field, 'shouldBail') && $field->shouldBail() === true);
        if ($shouldBail && ! in_array('bail', $rules, true)) {
            array_unshift($rules, 'bail');
        }

        return $rules;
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

    private function isRepeater(ContainerContract $container): bool
    {
        if (method_exists($container, 'getComponent')) {
            $component = $container->getComponent();

            return $component === 'repeater' || $component === 'table_repeater';
        }

        return false;
    }

    private function containerClearPolicy(ContainerContract $container): ClearWhenHidden
    {
        if (method_exists($container, 'getClearWhenHidden')) {
            $policy = $container->getClearWhenHidden();
            if ($policy instanceof ClearWhenHidden) {
                return $policy;
            }
        }

        return ClearWhenHidden::OnSubmit;
    }
}
