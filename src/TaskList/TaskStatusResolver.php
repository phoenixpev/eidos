<?php

declare(strict_types=1);

namespace Eidos\Forms\TaskList;

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\TaskStatusResolverContract;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Exceptions\InvalidSchemaDefinitionException;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Layouts\Task;
use Eidos\Forms\Layouts\TaskGroup;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\PathResolver;
use ReflectionMethod;

final class TaskStatusResolver implements TaskStatusResolverContract
{
    /**
     * Recompute authoritative task-list statuses from form values and untrusted client claims.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, array{
     *     status?: string,
     *     markedComplete?: bool,
     *     validatedHash?: string|null,
     *     completedAt?: string|null,
     * }>  $claimed
     * @return array<string, array{
     *     status: string,
     *     markedComplete: bool,
     *     validatedHash: string|null,
     *     completedAt: string|null,
     * }>
     */
    public function resolve(AbstractForm $form, array $values, array $claimed): array
    {
        $config = $form->getConfig();
        $completion = $this->resolveCompletionMode($config);
        $context = [
            'form' => $form,
            'record' => $form->getRecord(),
        ];

        $collected = $this->collectTasks($form->schema(), $context);
        $tasks = $collected['tasks'];
        $orderedNames = self::topologicalOrder($tasks);

        /** @var array<string, array{status: string, markedComplete: bool, validatedHash: string|null, completedAt: string|null}> $resolved */
        $resolved = [];

        foreach ($orderedNames as $taskName) {
            $task = $tasks[$taskName];
            $claim = $claimed[$taskName] ?? [];
            $markedComplete = ($claim['markedComplete'] ?? false) === true;
            $validatedHash = isset($claim['validatedHash']) && $claim['validatedHash'] !== ''
                ? $claim['validatedHash']
                : null;
            $completedAt = isset($claim['completedAt']) && $claim['completedAt'] !== ''
                ? $claim['completedAt']
                : null;

            if (! $task->isVisible($values, $context)) {
                $resolved[$taskName] = [
                    'status' => TaskStatus::NotApplicable->value,
                    'markedComplete' => $markedComplete,
                    'validatedHash' => $validatedHash,
                    'completedAt' => $completedAt,
                ];

                continue;
            }

            $dependenciesSatisfied = true;
            foreach ($task->getDependsOnTasks() as $depName) {
                $depState = $resolved[$depName]['status'] ?? null;
                if ($depState === TaskStatus::NotApplicable->value) {
                    continue;
                }

                if ($depState !== TaskStatus::Completed->value) {
                    $dependenciesSatisfied = false;

                    break;
                }
            }

            if (! $dependenciesSatisfied || ! $task->isAvailable($values, $context)) {
                // Keep markedComplete so returning dependents snap back once prerequisites finish and hash still matches.
                $resolved[$taskName] = [
                    'status' => TaskStatus::CannotStartYet->value,
                    'markedComplete' => $markedComplete,
                    'validatedHash' => $validatedHash,
                    'completedAt' => $completedAt,
                ];

                continue;
            }

            $fields = $this->collectVisibleFields($task->getChildren(), $values, $context, null);
            $currentHash = self::hashTaskValues($fields, $values);
            $hasMissingRequired = $this->hasEmptyRequiredField($fields, $values, $context);
            $hasChangedFromDefault = $this->hasValueDifferentFromDefault($fields, $values);

            if ($completion === TaskCompletion::Explicit) {
                $isCompleted = $markedComplete
                    && $validatedHash !== null
                    && hash_equals($currentHash, $validatedHash)
                    && ! $hasMissingRequired;
            } else {
                $isCompleted = ! $hasMissingRequired;
            }

            if ($isCompleted) {
                $resolved[$taskName] = [
                    'status' => TaskStatus::Completed->value,
                    'markedComplete' => $completion === TaskCompletion::Explicit ? $markedComplete : true,
                    'validatedHash' => $currentHash,
                    'completedAt' => $completedAt,
                ];

                continue;
            }

            $claimedInProgress = ($claim['status'] ?? null) === TaskStatus::InProgress->value;
            $wasInvalidated = $markedComplete || ($validatedHash !== null && ! hash_equals($currentHash, $validatedHash));

            $status = ($hasChangedFromDefault || $claimedInProgress || $wasInvalidated)
                ? TaskStatus::InProgress
                : TaskStatus::NotStarted;

            $resolved[$taskName] = [
                'status' => $status->value,
                'markedComplete' => $markedComplete,
                'validatedHash' => $validatedHash,
                'completedAt' => $completedAt,
            ];
        }

        return $resolved;
    }

    /**
     * Validate that Task/TaskGroup nodes are only used in TaskList mode and contain no dependency cycles.
     *
     * @param  list<NodeContract>  $nodes
     *
     * @throws InvalidSchemaDefinitionException
     */
    public static function validateSchema(array $nodes, FormMode $mode): void
    {
        /** @var array<string, Task> $tasks */
        $tasks = [];
        self::scanForTasks($nodes, $mode, $tasks);

        if ($tasks === []) {
            return;
        }

        if ($mode !== FormMode::TaskList) {
            throw new InvalidSchemaDefinitionException('Task and TaskGroup containers may only be used with FormMode::TaskList.');
        }

        foreach ($tasks as $name => $task) {
            foreach ($task->getDependsOnTasks() as $dep) {
                if (! isset($tasks[$dep])) {
                    throw new InvalidSchemaDefinitionException("Task [{$name}] depends on unknown task [{$dep}].");
                }
            }
        }

        self::topologicalOrder($tasks);
    }

    /**
     * Return required visible task names that are not completed under the active completion mode.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, array{
     *     status?: string,
     *     markedComplete?: bool,
     *     validatedHash?: string|null,
     *     completedAt?: string|null,
     * }>  $claimed
     * @return list<string>
     */
    public function incompleteRequired(AbstractForm $form, array $values, array $claimed): array
    {
        $config = $form->getConfig();
        if ($this->resolveCompletionMode($config) === TaskCompletion::Auto) {
            return [];
        }

        $statuses = $this->resolve($form, $values, $claimed);
        $collected = $this->collectTasks($form->schema(), [
            'form' => $form,
            'record' => $form->getRecord(),
        ]);

        $incomplete = [];
        foreach ($collected['tasks'] as $name => $task) {
            if ($task->isOptional()) {
                continue;
            }

            $status = $statuses[$name]['status'] ?? TaskStatus::NotStarted->value;
            if ($status === TaskStatus::NotApplicable->value) {
                continue;
            }

            if ($status !== TaskStatus::Completed->value) {
                $incomplete[] = $name;
            }
        }

        return $incomplete;
    }

    /**
     * Drop unknown task names and coerce untrusted client/draft taskStates by shape.
     *
     * @param  list<string>  $knownTaskNames
     * @return array<string, array{
     *     status: string,
     *     markedComplete: bool,
     *     validatedHash: string|null,
     *     completedAt: string|null,
     * }>
     */
    public static function sanitizeClaimedStates(mixed $raw, array $knownTaskNames): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $known = array_fill_keys($knownTaskNames, true);
        $sanitized = [];

        foreach ($raw as $taskName => $entry) {
            if (! is_string($taskName) || ! isset($known[$taskName]) || ! is_array($entry)) {
                continue;
            }

            $rawStatus = $entry['status'] ?? null;
            $status = is_string($rawStatus) && TaskStatus::tryFrom($rawStatus) !== null
                ? $rawStatus
                : TaskStatus::NotStarted->value;
            $markedComplete = ($entry['markedComplete'] ?? false) === true;
            $validatedHash = isset($entry['validatedHash']) && is_string($entry['validatedHash']) && preg_match('/\A[a-f0-9]{64}\z/', $entry['validatedHash']) === 1
                ? $entry['validatedHash']
                : null;
            $completedAt = isset($entry['completedAt']) && is_string($entry['completedAt']) && strlen($entry['completedAt']) <= 64
                ? $entry['completedAt']
                : null;

            $sanitized[$taskName] = [
                'status' => $status,
                'markedComplete' => $markedComplete,
                'validatedHash' => $validatedHash,
                'completedAt' => $completedAt,
            ];
        }

        return $sanitized;
    }

    /**
     * Compute a deterministic SHA-256 hash over a task's visible field values.
     *
     * @param  array<string, FieldContract>  $visibleFields
     * @param  array<string, mixed>  $values
     */
    public static function hashTaskValues(array $visibleFields, array $values): string
    {
        $slice = [];
        $paths = array_keys($visibleFields);
        sort($paths, SORT_STRING);

        foreach ($paths as $path) {
            $slice[$path] = PathResolver::get($values, $path);
        }

        return hash('sha256', json_encode(
            $slice,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * Build the `taskList` schema payload root object.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, array{
     *     status?: string,
     *     markedComplete?: bool,
     *     validatedHash?: string|null,
     *     completedAt?: string|null,
     * }>  $claimed
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function buildSchemaPayload(AbstractForm $form, array $values, array $claimed = [], array $context = []): array
    {
        $config = $form->getConfig();
        $authContext = [
            'form' => $form,
            'record' => $form->getRecord(),
            ...$context,
        ];
        $collected = $this->collectTasks($form->schema(), $authContext);
        $knownNames = array_keys($collected['tasks']);
        $sanitizedClaimed = self::sanitizeClaimedStates($claimed, $knownNames);
        $initialStates = $this->resolve($form, $values, $sanitizedClaimed);

        $tasksPayload = [];
        foreach ($collected['tasks'] as $name => $task) {
            $availability = null;
            $condition = $task->getAvailableCondition();
            if ($condition instanceof Condition) {
                $availability = $condition->toArray();
            }

            $visibleWhen = $this->serializeTaskVisibleCondition($task);

            $allFields = $this->collectVisibleFields($task->getChildren(), $values, $authContext, null, includeHidden: true);
            $tasksPayload[$name] = [
                'label' => $task->getLabel() ?? $name,
                'hint' => $task->getHint(),
                'optional' => $task->isOptional(),
                'dependsOn' => $task->getDependsOnTasks(),
                'availability' => $availability,
                'visibleWhen' => $visibleWhen,
                'pages' => array_map(
                    static fn (Step $step): string => $step->getName(),
                    $task->getPages(),
                ),
                'fieldPaths' => array_keys($allFields),
            ];
        }

        return [
            'completion' => $this->resolveCompletionMode($config)->value,
            'hiddenTasks' => $this->resolveHiddenTasks($config),
            'checkAnswersPerTask' => $this->readBoolSetting($config, 'shouldCheckAnswersPerTask', 'form-builder.task_list.check_answers_per_task', false),
            'groups' => $collected['groups'],
            'tasks' => $tasksPayload,
            'initialStates' => $initialStates,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $context
     * @return array{
     *     groups: list<array{name: string, label: string, tasks: list<string>}>,
     *     tasks: array<string, Task>,
     * }
     */
    private function collectTasks(array $nodes, array $context): array
    {
        $groups = [];
        $tasks = [];
        $ungrouped = [];

        foreach ($nodes as $node) {
            if (! CapabilityAllowlistCollector::nodeCanBeSeen($node, $context)) {
                continue;
            }

            if ($node instanceof TaskGroup) {
                $groupTaskNames = [];
                foreach ($node->getTasks() as $task) {
                    if (! CapabilityAllowlistCollector::nodeCanBeSeen($task, $context)) {
                        continue;
                    }

                    $tasks[$task->getName()] = $task;
                    $groupTaskNames[] = $task->getName();
                }

                if ($groupTaskNames !== []) {
                    $groups[] = [
                        'name' => $node->getName(),
                        'label' => $node->getLabel() ?? $node->getName(),
                        'tasks' => $groupTaskNames,
                    ];
                }

                continue;
            }

            if ($node instanceof Task) {
                $tasks[$node->getName()] = $node;
                $ungrouped[] = $node->getName();
            }
        }

        if ($ungrouped !== []) {
            $groups[] = [
                'name' => '_default',
                'label' => '',
                'tasks' => $ungrouped,
            ];
        }

        return [
            'groups' => $groups,
            'tasks' => $tasks,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, Task>  $tasks
     */
    private static function scanForTasks(array $nodes, FormMode $mode, array &$tasks): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof TaskGroup) {
                if ($mode !== FormMode::TaskList) {
                    throw new InvalidSchemaDefinitionException('TaskGroup may only be used with FormMode::TaskList.');
                }

                foreach ($node->getTasks() as $task) {
                    $name = $task->getName();
                    if (isset($tasks[$name])) {
                        throw new InvalidSchemaDefinitionException("Duplicate task name [{$name}].");
                    }
                    $tasks[$name] = $task;
                }

                continue;
            }

            if ($node instanceof Task) {
                if ($mode !== FormMode::TaskList) {
                    throw new InvalidSchemaDefinitionException('Task may only be used with FormMode::TaskList.');
                }

                $name = $node->getName();
                if (isset($tasks[$name])) {
                    throw new InvalidSchemaDefinitionException("Duplicate task name [{$name}].");
                }
                $tasks[$name] = $node;

                continue;
            }

            if ($node instanceof ContainerContract) {
                self::scanForTasks($node->getChildren(), $mode, $tasks);
            }
        }
    }

    /**
     * @param  array<string, Task>  $tasks
     * @return list<string>
     */
    private static function topologicalOrder(array $tasks): array
    {
        /** @var array<string, 'visiting'|'visited'> $marks */
        $marks = [];
        /** @var list<string> $order */
        $order = [];

        $visit = static function (string $name) use (&$visit, &$marks, &$order, $tasks): void {
            $state = $marks[$name] ?? null;
            if ($state === 'visited') {
                return;
            }

            if ($state === 'visiting') {
                throw new InvalidSchemaDefinitionException("Circular task dependency detected involving [{$name}].");
            }

            $marks[$name] = 'visiting';
            $task = $tasks[$name] ?? null;
            if ($task instanceof Task) {
                foreach ($task->getDependsOnTasks() as $dep) {
                    if (isset($tasks[$dep])) {
                        $visit($dep);
                    }
                }
            }

            $marks[$name] = 'visited';
            $order[] = $name;
        };

        foreach (array_keys($tasks) as $taskName) {
            $visit($taskName);
        }

        return $order;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $context
     * @return array<string, FieldContract>
     */
    private function collectVisibleFields(
        array $nodes,
        array $values,
        array $context,
        ?string $prefix,
        bool $includeHidden = false,
    ): array {
        $fields = [];

        foreach ($nodes as $node) {
            if (! CapabilityAllowlistCollector::nodeCanBeSeen($node, $context)) {
                continue;
            }

            if (! $includeHidden && ! $node->isVisible($values, $context)) {
                continue;
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                foreach ($node->getBlocks() as $block) {
                    if (! $block->canBeSeen($context)) {
                        continue;
                    }

                    $fields += $this->collectVisibleFields(
                        $block->getSchema(),
                        $values,
                        $context,
                        "{$containerPath}.{$block->getType()}.{$node->getDataKey()}",
                        $includeHidden,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $fields += $this->collectVisibleFields($node->getChildren(), $values, $context, $containerPath, $includeHidden);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $fields += $this->collectVisibleFields($node->getChildren(), $values, $context, $nextPrefix, $includeHidden);

                continue;
            }

            if ($node instanceof FieldContract) {
                $path = $prefix !== null && $prefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $node->getName())
                    : ($node->getPath() !== '' ? $node->getPath() : $node->getName());
                if ($path !== '') {
                    $fields[$path] = $node;
                }
            }
        }

        return $fields;
    }

    /**
     * @param  array<string, FieldContract>  $fields
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $context
     */
    private function hasEmptyRequiredField(array $fields, array $values, array $context): bool
    {
        foreach ($fields as $path => $field) {
            if (! $this->isFieldRequired($field, $values, $context)) {
                continue;
            }

            $value = PathResolver::get($values, $path);
            if ($this->isEmptyValue($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, FieldContract>  $fields
     * @param  array<string, mixed>  $values
     */
    private function hasValueDifferentFromDefault(array $fields, array $values): bool
    {
        foreach ($fields as $path => $field) {
            if (! PathResolver::exists($values, $path)) {
                continue;
            }

            $current = PathResolver::get($values, $path);
            $default = $field instanceof AbstractField && $field->hasDefault()
                ? $field->getDefault()
                : null;

            if ($current === $default) {
                continue;
            }

            if ($this->isEmptyValue($current) && $this->isEmptyValue($default)) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $context
     */
    private function isFieldRequired(FieldContract $field, array $values, array $context): bool
    {
        if ($field instanceof AbstractField) {
            return $field->isRequired($values, $context);
        }

        foreach ($field->getRules($values) as $rule) {
            if (is_string($rule) && strtolower(trim($rule)) === 'required') {
                return true;
            }
        }

        return false;
    }

    private function isEmptyValue(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            return trim($value) === '';
        }

        if (is_array($value)) {
            return $value === [];
        }

        return false;
    }

    private function resolveCompletionMode(object $config): TaskCompletion
    {
        $raw = null;
        if (method_exists($config, 'getTaskListCompletion')) {
            $raw = $config->getTaskListCompletion();
        }

        if ($raw instanceof TaskCompletion) {
            return $raw;
        }

        if (is_string($raw)) {
            $parsed = TaskCompletion::tryFrom(strtolower(trim($raw)));
            if ($parsed !== null) {
                return $parsed;
            }
        }

        $configured = function_exists('config') ? config('form-builder.task_list.completion', 'explicit') : 'explicit';
        if (is_string($configured)) {
            return TaskCompletion::tryFrom(strtolower(trim($configured))) ?? TaskCompletion::Explicit;
        }

        return TaskCompletion::Explicit;
    }

    private function resolveHiddenTasks(object $config): string
    {
        $raw = $this->readStringSetting($config, 'getTaskListHiddenTasks', 'form-builder.task_list.hidden_tasks', 'omit');
        $normalized = strtolower(trim($raw));

        return in_array($normalized, ['omit', 'not_applicable'], true) ? $normalized : 'omit';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializeTaskVisibleCondition(Task $task): ?array
    {
        $method = new ReflectionMethod($task, 'serializeVisibleCondition');
        $serialized = $method->invoke($task);

        /** @var array<string, mixed>|null $serialized */
        return is_array($serialized) ? $serialized : null;
    }

    private function readStringSetting(object $config, string $method, string $configKey, string $default): string
    {
        if (method_exists($config, $method)) {
            $value = $config->{$method}();
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        $configured = function_exists('config') ? config($configKey, $default) : $default;

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : $default;
    }

    private function readBoolSetting(object $config, string $method, string $configKey, bool $default): bool
    {
        if (method_exists($config, $method)) {
            $value = $config->{$method}();
            if (is_bool($value)) {
                return $value;
            }
        }

        $configured = function_exists('config') ? config($configKey, $default) : $default;

        return is_bool($configured) ? $configured : $default;
    }
}
