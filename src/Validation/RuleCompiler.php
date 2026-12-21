<?php

declare(strict_types=1);

namespace Eidos\Forms\Validation;

use Eidos\Forms\Conditions\HiddenStateCleaner;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\PathResolver;

final class RuleCompiler
{
    public function __construct(
        private readonly MessageResolver $messageResolver = new MessageResolver,
    ) {}

    /**
     * Compile validation rules, messages, attributes, sanitizers, and remote providers.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, string>  $formMessages
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables  Computed variable values keyed without leading `$`.
     * @return array{
     *     rules: array<string, list<mixed>>,
     *     messages: array<string, string>,
     *     attributes: array<string, string>,
     *     sanitizers: array<string, list<string|callable>>,
     *     remoteProviders: array<string, OptionProviderContract|class-string<OptionProviderContract>>,
     *     fields: array<string, FieldContract>,
     *     containers: list<string>,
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
    ): array {
        $rules = [];
        $sanitizers = [];
        $remoteProviders = [];
        $fields = [];
        $containers = [];

        $this->collectNodes(
            nodes: $nodes,
            state: $state,
            context: $context,
            bailByDefault: $bailByDefault,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            ancestorHidden: false,
            frames: [],
            currentPrefix: null,
            rules: $rules,
            sanitizers: $sanitizers,
            remoteProviders: $remoteProviders,
            fields: $fields,
            containers: $containers,
            variables: $variables,
        );

        return [
            'rules' => $rules,
            'messages' => $this->messageResolver->resolveMessages($formId, $fields, $formMessages),
            'attributes' => $this->messageResolver->resolveAttributes($fields),
            'sanitizers' => $sanitizers,
            'remoteProviders' => $remoteProviders,
            'fields' => $fields,
            'containers' => array_values(array_unique($containers)),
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
     * @param  array<string, mixed>  $variables
     */
    private function collectNodes(
        array $nodes,
        array $state,
        array $context,
        bool $bailByDefault,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $ancestorHidden,
        array $frames,
        ?string $currentPrefix,
        array &$rules,
        array &$sanitizers,
        array &$remoteProviders,
        array &$fields,
        array &$containers,
        array $variables = [],
    ): void {
        $evalContext = $context;
        if ($frames !== []) {
            $evalContext[HiddenStateCleaner::CONTEXT_FRAMES_KEY] = $frames;
        }
        if ($variables !== []) {
            $evalContext[HiddenStateCleaner::CONTEXT_VARIABLES_KEY] = $variables;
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
                    frames: $frames,
                    currentPrefix: $currentPrefix,
                    rules: $rules,
                    sanitizers: $sanitizers,
                    remoteProviders: $remoteProviders,
                    fields: $fields,
                    containers: $containers,
                    variables: $variables,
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
                    currentPrefix: $currentPrefix,
                    rules: $rules,
                    sanitizers: $sanitizers,
                    remoteProviders: $remoteProviders,
                    fields: $fields,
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
     * @param  array<string, mixed>  $variables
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
        array $frames,
        ?string $currentPrefix,
        array &$rules,
        array &$sanitizers,
        array &$remoteProviders,
        array &$fields,
        array &$containers,
        array $variables = [],
    ): void {
        $canSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($container, $context);
        $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($container, $context);

        if (! $canSee || ! $canEdit) {
            return;
        }

        $isHidden = $ancestorHidden || ! $container->isVisible($state, $evalContext);
        $isRepeater = $this->isRepeater($container);

        $ownSegment = $isRepeater
            ? $container->getName()
            : $container->getPrefix();

        $containerPath = null;
        if ($ownSegment !== null && $ownSegment !== '') {
            $containerPath = $currentPrefix !== null && $currentPrefix !== ''
                ? "{$currentPrefix}.{$ownSegment}"
                : $ownSegment;
            $containers[] = $containerPath;
        } elseif ($container->getName() !== '') {
            $containers[] = $container->getName();
        }

        if ($containerPath !== null && ! $isHidden && method_exists($container, 'getRules')) {
            $containerRules = $container->getRules($state);
            if (is_array($containerRules) && $containerRules !== []) {
                $rules[$containerPath] = array_values($containerRules);
            }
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

            foreach ($rows as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }

                /** @var array<string, mixed> $row */
                $this->collectNodes(
                    nodes: $repeaterNodes,
                    state: $state,
                    context: $context,
                    bailByDefault: $bailByDefault,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
                    ancestorHidden: $isHidden,
                    frames: [...$frames, $row],
                    currentPrefix: "{$containerPath}.{$index}",
                    rules: $rules,
                    sanitizers: $sanitizers,
                    remoteProviders: $remoteProviders,
                    fields: $fields,
                    containers: $containers,
                    variables: $variables,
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
            frames: $frames,
            currentPrefix: $containerPath ?? $currentPrefix,
            rules: $rules,
            sanitizers: $sanitizers,
            remoteProviders: $remoteProviders,
            fields: $fields,
            containers: $containers,
            variables: $variables,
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
        ?string $currentPrefix,
        array &$rules,
        array &$sanitizers,
        array &$remoteProviders,
        array &$fields,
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

        $fieldRules = $field->getRules($state);
        if (method_exists($field, 'isRequired') && $field->isRequired($state, $evalContext) === true) {
            if (! in_array('required', $fieldRules, true)) {
                array_unshift($fieldRules, 'required');
            }
        }

        $fieldRules = $this->applyBailPolicy($field, $fieldRules, $bailByDefault);
        if ($fieldRules !== []) {
            $rules[$path] = $fieldRules;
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
