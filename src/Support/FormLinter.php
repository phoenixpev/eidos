<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Access\OnePerEmailConstraint;
use Eidos\Forms\Access\PasswordAccessGate;
use Eidos\Forms\Actions\AbstractAction;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\BotDetection\BotFailMode;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\LookupProviderContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Contracts\ProvidesLintChecks;
use Eidos\Forms\DataProviders\ScoutOptionProvider;
use Eidos\Forms\Destinations\Mapping\DestinationLinter;
use Eidos\Forms\Drivers\Sms\SmsManager;
use Eidos\Forms\Duplicates\DuplicateCheck;
use Eidos\Forms\Duplicates\Matcher;
use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\OversizePolicy;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;
use Eidos\Forms\Exceptions\InvalidInboxProjectionException;
use Eidos\Forms\Exceptions\NotificationConfigurationException;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\Calculated;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\LocationPicker;
use Eidos\Forms\Fields\MorphToSelect;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\OtpInput;
use Eidos\Forms\Fields\PaymentField;
use Eidos\Forms\Fields\TreeSelect;
use Eidos\Forms\Fields\VideoRecorder;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Formulas\FormulaAst;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Columns;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\QuestionPool;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Logic\LogicLinter;
use Eidos\Forms\Logic\ServerConditionDefinition;
use Eidos\Forms\Moderation\FieldModerationConfig;
use Eidos\Forms\Notifications\Attachment;
use Eidos\Forms\Notifications\NotificationRule;
use Eidos\Forms\Notifications\Recipient;
use Eidos\Forms\Privacy\PrivacyDefaultsResolver;
use Eidos\Forms\Privacy\Sensitivity;
use Eidos\Forms\Submissions\SubmissionIndexer;
use Eidos\Forms\Verification\FieldVerificationConfig;
use Eidos\Forms\Verification\SmsVerificationChannel;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionObject;
use stdClass;

final class FormLinter
{
    /** @var list<string> */
    private const ALLOWED_BREAKPOINTS = ['default', 'sm', 'md', 'lg', 'xl'];

    public function __construct(
        private readonly FormulaParser $formulaParser = new FormulaParser,
    ) {}

    /**
     * Run pure static checks against a form without DB queries, HTTP calls, or provider/auth closure execution.
     *
     * @return array{
     *     key: string,
     *     class: class-string<AbstractForm>,
     *     ok: bool,
     *     diagnostics: list<array{
     *         rule: string,
     *         severity: 'error'|'warning',
     *         path: string|null,
     *         message: string,
     *         meta: array<string, mixed>|stdClass,
     *     }>,
     * }
     */
    public function lint(AbstractForm $form, string $formKey, bool $strict = false): array
    {
        $config = $form->getConfig();
        $nodes = $form->resolvedSchema();
        $computedVariables = $config->getComputedVariables();

        /** @var list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}> $diagnostics */
        $diagnostics = [];

        /** @var array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}> $scopes */
        $scopes = [
            '' => [
                'parent' => null,
                'pathPrefix' => '',
                'dataPaths' => [],
                'prefixPaths' => [],
                'repeaterScopes' => [],
                'blockBuilderScopes' => [],
            ],
        ];

        /** @var list<array{scopeId: string, path: string, graphId: string, node: NodeContract, ancestorHasRestrictedCanSee: bool, inheritedPiiCategories: list<PiiCategoryContract>, inheritedNotPii: bool}> $collectedNodes */
        $collectedNodes = [];

        $rootGridColumns = ['default' => max(1, min(12, $config->getColumns()))];

        $this->collectNodes(
            nodes: $nodes,
            scopeId: '',
            groupPrefix: '',
            gridColumns: $rootGridColumns,
            scopes: $scopes,
            collectedNodes: $collectedNodes,
            diagnostics: $diagnostics,
            ancestorHasRestrictedCanSee: false,
            form: $form,
        );

        /** @var array<string, list<string>> $graph */
        $graph = [];

        // Validate computed variables (reserved namespaces, syntax, limits, path/variable refs, and dependency edges).
        foreach ($computedVariables as $varName => $expression) {
            $namespaceRoot = strtolower(explode('.', $varName, 2)[0]);
            if (in_array($namespaceRoot, FormConfig::RESERVED_VARIABLE_PREFIXES, true)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'reserved_variable_namespace',
                    severity: 'error',
                    path: '$'.$varName,
                    message: "Computed variable [\${$varName}] uses reserved namespace [\${$namespaceRoot}].",
                    meta: [
                        'variable' => $varName,
                        'namespace' => $namespaceRoot,
                    ],
                );

                continue;
            }

            $varGraphId = 'var:'.$varName;
            $this->ensureGraphNode($graph, $varGraphId);

            try {
                $ast = $this->parseFormulaExpression($expression);
            } catch (FormulaException $exception) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'invalid_formula',
                    severity: 'error',
                    path: '$'.$varName,
                    message: "Computed variable [\${$varName}] has an invalid formula: {$exception->getMessage()}",
                    meta: [
                        'errorCode' => $exception->errorCode,
                        'variable' => $varName,
                    ],
                );

                continue;
            }

            $deps = $ast->getDependencies();
            foreach ($deps['variables'] as $referencedVar) {
                if (! array_key_exists($referencedVar, $computedVariables)) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'invalid_formula',
                        severity: 'error',
                        path: '$'.$varName,
                        message: "Computed variable [\${$varName}] references unknown variable [\${$referencedVar}].",
                        meta: [
                            'variable' => $varName,
                            'referencedVariable' => $referencedVar,
                        ],
                    );

                    continue;
                }

                $this->addGraphEdge($graph, $varGraphId, 'var:'.$referencedVar);
            }

            foreach ($deps['fields'] as $referencedPath) {
                if (! $this->referenceExists($referencedPath, '', $scopes, $computedVariables)) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'invalid_formula',
                        severity: 'error',
                        path: '$'.$varName,
                        message: "Computed variable [\${$varName}] references unknown path [{$referencedPath}].",
                        meta: [
                            'variable' => $varName,
                            'referencedPath' => $referencedPath,
                        ],
                    );

                    continue;
                }

                $targetGraphId = $this->resolveGraphTarget($referencedPath, '', $scopes);
                if ($targetGraphId !== null) {
                    $this->addGraphEdge($graph, $varGraphId, $targetGraphId);
                }
            }
        }

        // Report circular computed variables explicitly under invalid_formula as well.
        foreach ($this->detectVariableCycles($graph, array_keys($computedVariables)) as $varCycle) {
            $firstVar = substr($varCycle[0], 4);
            $formatted = implode(' -> ', array_map(static fn (string $id): string => '$'.substr($id, 4), $varCycle));
            $diagnostics[] = $this->diagnostic(
                rule: 'invalid_formula',
                severity: 'error',
                path: '$'.$firstVar,
                message: "Circular computed variable dependency detected: {$formatted}.",
                meta: [
                    'errorCode' => 'circular_variable',
                    'cycle' => $varCycle,
                ],
            );
        }

        // Validate conditions, dependsOn, defaultFrom, lookup, and field formulas against collected scopes.
        foreach ($collectedNodes as $entry) {
            $node = $entry['node'];
            $scopeId = $entry['scopeId'];
            $path = $entry['path'];
            $graphId = $entry['graphId'];

            if ($node instanceof AbstractField) {
                $this->lintNodeConditions($node, $scopeId, $path, $graphId, true, $scopes, $computedVariables, $graph, $diagnostics);
                $this->lintFieldDependencies($node, $scopeId, $path, $graphId, $scopes, $computedVariables, $graph, $diagnostics);
                $this->lintFieldFormulas($node, $scopeId, $path, $graphId, $scopes, $computedVariables, $graph, $diagnostics);
                $this->lintInboxProjection($node, $path, $entry['ancestorHasRestrictedCanSee'], $diagnostics);
                if ($node instanceof FileUpload) {
                    $this->lintFileUploadScanning($node, $path, $diagnostics);
                }

                continue;
            }

            if ($node instanceof AbstractDisplayElement) {
                $this->lintNodeConditions($node, $scopeId, $path, $graphId, false, $scopes, $computedVariables, $graph, $diagnostics);

                continue;
            }

            if ($node instanceof AbstractContainer) {
                $this->lintContainerConditions($node, $scopeId, $path, $graphId, $scopes, $computedVariables, $graph, $diagnostics);
            }
        }

        // Validate form shortcuts and action conditions/shortcuts.
        $this->lintShortcuts($config->getShortcuts(), $form->actions()->getActions(), $diagnostics);
        foreach ($form->actions()->getActions() as $action) {
            $this->lintActionConditions($action, $scopes, $computedVariables, $diagnostics);
        }

        // Detect cycles across combined graph (conditions, dependsOn, defaultFrom, formula, computedVariables).
        foreach ($this->detectCycles($graph) as $cycle) {
            $displayCycle = array_map(
                static fn (string $id): string => str_starts_with($id, 'var:') ? '$'.substr($id, 4) : $id,
                $cycle,
            );
            $cycleText = implode(' -> ', $displayCycle);
            $diagnostics[] = $this->diagnostic(
                rule: 'circular_dependency',
                severity: 'error',
                path: $displayCycle[0],
                message: "Circular dependency detected: {$cycleText}.",
                meta: [
                    'cycle' => $displayCycle,
                ],
            );
        }

        if ($config->getMode() !== FormMode::View && trim($config->getEndpointUrl()) === '') {
            $diagnostics[] = $this->diagnostic(
                rule: 'empty_endpoint',
                severity: 'warning',
                path: null,
                message: "Form [{$formKey}] has an empty endpoint URL.",
                meta: [
                    'mode' => $config->getMode()->value,
                ],
            );
        }

        $this->lintFileScanningConfig($formKey, $config, $diagnostics);
        $this->lintBotDetectionConfig($formKey, $config, $diagnostics);
        $this->lintAccessConfig($formKey, $config, $collectedNodes, $diagnostics);
        $this->lintFieldSafetyAndPrivacy($formKey, $config, $collectedNodes, $diagnostics);
        $this->lintOutboundDestinations($form, $config, $diagnostics);
        $this->lintNotificationRules($form, $config, $nodes, $diagnostics);
        $this->lintEnterpriseLogic($config, $collectedNodes, $scopes, $diagnostics);
        $this->lintWave4E($config, $collectedNodes, $diagnostics);

        $errors = 0;
        $warnings = 0;
        foreach ($diagnostics as $diag) {
            if ($diag['severity'] === 'error') {
                $errors++;
            } else {
                $warnings++;
            }
        }

        $ok = $strict ? ($errors === 0 && $warnings === 0) : $errors === 0;

        return [
            'key' => $formKey,
            'class' => $form::class,
            'ok' => $ok,
            'diagnostics' => $diagnostics,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, int>  $gridColumns
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     * @param  list<array{scopeId: string, path: string, graphId: string, node: NodeContract, ancestorHasRestrictedCanSee: bool, inheritedPiiCategories: list<PiiCategoryContract>, inheritedNotPii: bool}>  $collectedNodes
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     * @param  list<PiiCategoryContract>  $inheritedPiiCategories
     */
    private function collectNodes(
        array $nodes,
        string $scopeId,
        string $groupPrefix,
        array $gridColumns,
        array &$scopes,
        array &$collectedNodes,
        array &$diagnostics,
        bool $ancestorHasRestrictedCanSee = false,
        array $inheritedPiiCategories = [],
        bool $inheritedNotPii = false,
        ?AbstractForm $form = null,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $nodeName = $node->getName();
                $displayPath = $this->joinPath($groupPrefix, $nodeName);
                $containerRestrictedCanSee = $ancestorHasRestrictedCanSee || SubmissionIndexer::hasRestrictedCanSee($node);
                $nextInheritedPii = $inheritedPiiCategories;
                $nextInheritedNotPii = $inheritedNotPii;
                if ($node instanceof AbstractContainer) {
                    if ($node->isNotPii()) {
                        $nextInheritedPii = [];
                        $nextInheritedNotPii = true;
                    } elseif ($node->getPiiCategories() !== []) {
                        $nextInheritedPii = $node->getPiiCategories();
                        $nextInheritedNotPii = false;
                    }
                }

                if ($nodeName !== '' && str_starts_with($nodeName, '_')) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'W_LEADING_UNDERSCORE_FIELD',
                        severity: 'warning',
                        path: $displayPath,
                        message: "Container [{$nodeName}] starts with a leading underscore, which is reserved for internal keys.",
                        meta: [
                            'nodeType' => 'container',
                            'name' => $nodeName,
                        ],
                    );
                }

                if ($node instanceof AbstractContainer) {
                    $this->lintColumnSpan(
                        node: $node,
                        path: $displayPath !== '' ? $displayPath : $node->getComponent(),
                        parentGridColumns: $gridColumns,
                        diagnostics: $diagnostics,
                    );

                    if ($displayPath !== '' || $node instanceof Step || $node->shouldShuffleChildren()) {
                        $effectivePath = $displayPath !== '' ? $displayPath : $node->getComponent();
                        $collectedNodes[] = [
                            'scopeId' => $scopeId,
                            'path' => $effectivePath,
                            'graphId' => $this->qualifyGraphId($scopeId, $effectivePath, $scopes),
                            'node' => $node,
                            'ancestorHasRestrictedCanSee' => $ancestorHasRestrictedCanSee,
                            'inheritedPiiCategories' => $inheritedPiiCategories,
                            'inheritedNotPii' => $inheritedNotPii,
                        ];
                    }
                }

                if ($node instanceof BlockBuilder) {
                    $builderPath = $this->joinPath($groupPrefix, $node->getName());
                    $this->registerDataPath($scopeId, $builderPath, $scopes, $diagnostics);

                    $blockScopeIds = [];
                    foreach ($node->getBlocks() as $block) {
                        $blockCondition = $block->getVisibleCondition();
                        if ($blockCondition !== null) {
                            $collectedNodes[] = [
                                'scopeId' => $scopeId,
                                'path' => "{$builderPath}:{$block->getType()}",
                                'graphId' => $this->qualifyGraphId($scopeId, "{$builderPath}:{$block->getType()}", $scopes),
                                'node' => $this->conditionProxyForBlock($node, $blockCondition),
                                'ancestorHasRestrictedCanSee' => $containerRestrictedCanSee,
                                'inheritedPiiCategories' => $nextInheritedPii,
                                'inheritedNotPii' => $nextInheritedNotPii,
                            ];
                        }

                        $blockRestrictedCanSee = $containerRestrictedCanSee || SubmissionIndexer::hasRestrictedCanSee($block);
                        $childScopeId = $scopeId === ''
                            ? "{$builderPath}:{$block->getType()}"
                            : "{$scopeId}.{$builderPath}:{$block->getType()}";

                        $childPrefix = $scopes[$scopeId]['pathPrefix'] === ''
                            ? "{$builderPath}.{$block->getType()}.{$node->getDataKey()}"
                            : "{$scopes[$scopeId]['pathPrefix']}.{$builderPath}.{$block->getType()}.{$node->getDataKey()}";

                        $scopes[$childScopeId] = [
                            'parent' => $scopeId,
                            'pathPrefix' => $childPrefix,
                            'dataPaths' => [],
                            'prefixPaths' => [],
                            'repeaterScopes' => [],
                            'blockBuilderScopes' => [],
                        ];
                        $blockScopeIds[] = $childScopeId;

                        $this->collectNodes(
                            nodes: $block->getSchema(),
                            scopeId: $childScopeId,
                            groupPrefix: '',
                            gridColumns: $gridColumns,
                            scopes: $scopes,
                            collectedNodes: $collectedNodes,
                            diagnostics: $diagnostics,
                            ancestorHasRestrictedCanSee: $blockRestrictedCanSee,
                            inheritedPiiCategories: $nextInheritedPii,
                            inheritedNotPii: $nextInheritedNotPii,
                            form: $form,
                        );
                    }

                    $scope = $scopes[$scopeId];
                    $scope['blockBuilderScopes'][$builderPath] = [
                        'typeKey' => $node->getTypeKey(),
                        'dataKey' => $node->getDataKey(),
                        'blockScopeIds' => $blockScopeIds,
                    ];
                    $scopes[$scopeId] = $scope;

                    continue;
                }

                if ($node instanceof Repeater) {
                    $repeaterPath = $this->joinPath($groupPrefix, $node->getName());
                    $this->registerDataPath($scopeId, $repeaterPath, $scopes, $diagnostics);

                    $childScopeId = $scopeId === '' ? $repeaterPath : "{$scopeId}.{$repeaterPath}";
                    $childPrefix = $scopes[$scopeId]['pathPrefix'] === ''
                        ? $repeaterPath
                        : "{$scopes[$scopeId]['pathPrefix']}.{$repeaterPath}";

                    $scopes[$childScopeId] = [
                        'parent' => $scopeId,
                        'pathPrefix' => $childPrefix,
                        'dataPaths' => [],
                        'prefixPaths' => [],
                        'repeaterScopes' => [],
                        'blockBuilderScopes' => [],
                    ];
                    $scope = $scopes[$scopeId];
                    $scope['repeaterScopes'][$repeaterPath] = $childScopeId;
                    $scopes[$scopeId] = $scope;

                    $this->collectNodes(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        scopeId: $childScopeId,
                        groupPrefix: '',
                        gridColumns: $gridColumns,
                        scopes: $scopes,
                        collectedNodes: $collectedNodes,
                        diagnostics: $diagnostics,
                        ancestorHasRestrictedCanSee: $containerRestrictedCanSee,
                        inheritedPiiCategories: $nextInheritedPii,
                        inheritedNotPii: $nextInheritedNotPii,
                        form: $form,
                    );

                    continue;
                }

                $nextPrefix = $groupPrefix;
                if ($node instanceof Group && $node->getPrefix() !== null && $node->getPrefix() !== '') {
                    $nextPrefix = $this->joinPath($groupPrefix, $node->getPrefix());
                    $scope = $scopes[$scopeId];
                    $scope['prefixPaths'][$nextPrefix] = true;
                    $scopes[$scopeId] = $scope;
                }

                $childGridColumns = $this->resolveChildGridColumns($node, $gridColumns);

                $this->collectNodes(
                    nodes: $node->getChildren(),
                    scopeId: $scopeId,
                    groupPrefix: $nextPrefix,
                    gridColumns: $childGridColumns,
                    scopes: $scopes,
                    collectedNodes: $collectedNodes,
                    diagnostics: $diagnostics,
                    ancestorHasRestrictedCanSee: $containerRestrictedCanSee,
                    inheritedPiiCategories: $nextInheritedPii,
                    inheritedNotPii: $nextInheritedNotPii,
                    form: $form,
                );

                continue;
            }

            if ($node instanceof AbstractDisplayElement) {
                $path = $this->joinPath($groupPrefix, $node->getName());
                $this->lintColumnSpan($node, $path, $gridColumns, $diagnostics);
                $this->lintDeprecation($node, $path, $diagnostics);

                $collectedNodes[] = [
                    'scopeId' => $scopeId,
                    'path' => $path,
                    'graphId' => $this->qualifyGraphId($scopeId, $path, $scopes),
                    'node' => $node,
                    'ancestorHasRestrictedCanSee' => $ancestorHasRestrictedCanSee,
                    'inheritedPiiCategories' => $inheritedPiiCategories,
                    'inheritedNotPii' => $inheritedNotPii,
                ];

                continue;
            }

            if ($node instanceof FieldContract) {
                $path = $this->joinPath($groupPrefix, $node->getName());
                if ($node->getName() !== '' && str_starts_with($node->getName(), '_')) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'W_LEADING_UNDERSCORE_FIELD',
                        severity: 'warning',
                        path: $path,
                        message: "Field [{$node->getName()}] starts with a leading underscore, which is reserved for internal keys.",
                        meta: [
                            'nodeType' => 'field',
                            'name' => $node->getName(),
                        ],
                    );
                }

                $this->registerDataPath($scopeId, $path, $scopes, $diagnostics);

                if ($node instanceof DateRangePicker && $node->getMappedKeys() !== null) {
                    $mapped = $node->getMappedKeys();
                    $startPath = $this->joinPath($groupPrefix, $mapped['start']);
                    $endPath = $this->joinPath($groupPrefix, $mapped['end']);

                    if ($startPath !== $path) {
                        $this->registerDataPath($scopeId, $startPath, $scopes, $diagnostics);
                    }
                    if ($endPath !== $path) {
                        $this->registerDataPath($scopeId, $endPath, $scopes, $diagnostics);
                    }
                }

                if ($node instanceof AbstractField) {
                    $this->lintColumnSpan($node, $path, $gridColumns, $diagnostics);
                    $this->lintDeprecation($node, $path, $diagnostics);
                    $this->lintProviders($node, $path, $diagnostics);
                }

                if ($node instanceof ProvidesLintChecks) {
                    $lintContext = [
                        'scopeId' => $scopeId,
                        'gridColumns' => $gridColumns,
                    ];
                    if ($form instanceof AbstractForm) {
                        $lintContext['form'] = $form;
                    }

                    foreach ($node->lintIssues($path, $lintContext) as $issue) {
                        $diagnostics[] = $this->diagnostic(
                            rule: $issue['rule'],
                            severity: $issue['severity'],
                            path: $issue['path'] ?? $path,
                            message: $issue['message'],
                            meta: is_array($issue['meta']) ? $issue['meta'] : [],
                        );
                    }
                }

                $collectedNodes[] = [
                    'scopeId' => $scopeId,
                    'path' => $path,
                    'graphId' => $this->qualifyGraphId($scopeId, $path, $scopes),
                    'node' => $node,
                    'ancestorHasRestrictedCanSee' => $ancestorHasRestrictedCanSee,
                    'inheritedPiiCategories' => $inheritedPiiCategories,
                    'inheritedNotPii' => $inheritedNotPii,
                ];
            }
        }
    }

    /**
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function registerDataPath(
        string $scopeId,
        string $path,
        array &$scopes,
        array &$diagnostics,
    ): void {
        if ($path === '') {
            return;
        }

        if (isset($scopes[$scopeId]['dataPaths'][$path])) {
            $diagnostics[] = $this->diagnostic(
                rule: 'duplicate_field_path',
                severity: 'error',
                path: $path,
                message: "Duplicate field path [{$path}] detected.",
                meta: [
                    'scope' => $scopeId === '' ? 'root' : $scopeId,
                ],
            );

            return;
        }

        $scope = $scopes[$scopeId];
        $scope['dataPaths'][$path] = true;
        $this->recordAncestorPrefixes($scope['prefixPaths'], $path);
        $scopes[$scopeId] = $scope;
    }

    /**
     * @param  array<string, true>  $prefixes
     */
    private function recordAncestorPrefixes(array &$prefixes, string $path): void
    {
        $parts = explode('.', $path);
        if (count($parts) <= 1) {
            return;
        }

        $running = '';
        $limit = count($parts) - 1;
        for ($i = 0; $i < $limit; $i++) {
            $running = $running === '' ? $parts[$i] : "{$running}.{$parts[$i]}";
            $prefixes[$running] = true;
        }
    }

    /**
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     * @param  array<string, string>  $computedVariables
     * @param  array<string, list<string>>  $graph
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintNodeConditions(
        AbstractField|AbstractDisplayElement $node,
        string $scopeId,
        string $path,
        string $graphId,
        bool $isField,
        array $scopes,
        array $computedVariables,
        array &$graph,
        array &$diagnostics,
    ): void {
        $conditionMap = [
            'visible' => $this->readProperty($node, 'visibleCondition'),
            'hidden' => $this->readProperty($node, 'hiddenCondition'),
            'disabled' => $this->readProperty($node, 'disabledCondition'),
            'readonly' => $this->readProperty($node, 'readonlyCondition'),
            'required' => $this->readProperty($node, 'requiredCondition'),
            'fetch' => $this->readProperty($node, 'fetchCondition'),
        ];

        foreach ($conditionMap as $conditionType => $condition) {
            if (! $condition instanceof Condition) {
                continue;
            }

            $this->validateCondition(
                condition: $condition,
                conditionType: $conditionType,
                scopeId: $scopeId,
                path: $path,
                graphId: $isField ? $graphId : null,
                scopes: $scopes,
                computedVariables: $computedVariables,
                graph: $graph,
                diagnostics: $diagnostics,
            );
        }

        $overrides = $this->readProperty($node, 'overrides');
        if (is_array($overrides)) {
            foreach ($overrides as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $when = $entry['when'] ?? null;
                if (! $when instanceof Condition) {
                    continue;
                }

                $this->validateCondition(
                    condition: $when,
                    conditionType: 'override',
                    scopeId: $scopeId,
                    path: $path,
                    graphId: $isField ? $graphId : null,
                    scopes: $scopes,
                    computedVariables: $computedVariables,
                    graph: $graph,
                    diagnostics: $diagnostics,
                );
            }
        }
    }

    /**
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     * @param  array<string, string>  $computedVariables
     * @param  array<string, list<string>>  $graph
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintContainerConditions(
        AbstractContainer $container,
        string $scopeId,
        string $path,
        string $graphId,
        array $scopes,
        array $computedVariables,
        array &$graph,
        array &$diagnostics,
    ): void {
        $conditionMap = [
            'visible' => $this->readProperty($container, 'visibleCondition'),
            'hidden' => $this->readProperty($container, 'hiddenCondition'),
            'disabled' => $this->readProperty($container, 'disabledCondition'),
            'readonly' => $this->readProperty($container, 'readonlyCondition'),
        ];

        $isDataBearing = $container instanceof Repeater || $container instanceof BlockBuilder;

        foreach ($conditionMap as $conditionType => $condition) {
            if (! $condition instanceof Condition) {
                continue;
            }

            $this->validateCondition(
                condition: $condition,
                conditionType: $conditionType,
                scopeId: $scopeId,
                path: $path,
                graphId: $isDataBearing ? $graphId : null,
                scopes: $scopes,
                computedVariables: $computedVariables,
                graph: $graph,
                diagnostics: $diagnostics,
            );
        }
    }

    /**
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     * @param  array<string, string>  $computedVariables
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintActionConditions(
        AbstractAction $action,
        array $scopes,
        array $computedVariables,
        array &$diagnostics,
    ): void {
        $dummyGraph = [];
        $conditionMap = [
            'visible' => $this->readProperty($action, 'visibleCondition'),
            'hidden' => $this->readProperty($action, 'hiddenCondition'),
            'disabled' => $this->readProperty($action, 'disabledCondition'),
        ];

        foreach ($conditionMap as $conditionType => $condition) {
            if (! $condition instanceof Condition) {
                continue;
            }

            $this->validateCondition(
                condition: $condition,
                conditionType: $conditionType,
                scopeId: '',
                path: 'action:'.$action->getName(),
                graphId: null,
                scopes: $scopes,
                computedVariables: $computedVariables,
                graph: $dummyGraph,
                diagnostics: $diagnostics,
            );
        }
    }

    /**
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     * @param  array<string, string>  $computedVariables
     * @param  array<string, list<string>>  $graph
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function validateCondition(
        Condition $condition,
        string $conditionType,
        string $scopeId,
        string $path,
        ?string $graphId,
        array $scopes,
        array $computedVariables,
        array &$graph,
        array &$diagnostics,
    ): void {
        foreach ($condition->getDependencies() as $ref) {
            if (! $this->referenceExists($ref, $scopeId, $scopes, $computedVariables)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'broken_condition_ref',
                    severity: 'error',
                    path: $path,
                    message: "Condition [{$conditionType}] on [{$path}] references unknown path [{$ref}].",
                    meta: [
                        'conditionType' => $conditionType,
                        'referencedPath' => $ref,
                    ],
                );

                continue;
            }

            if ($graphId !== null) {
                $targetGraphId = $this->resolveGraphTarget($ref, $scopeId, $scopes);
                if ($targetGraphId !== null) {
                    $this->addGraphEdge($graph, $graphId, $targetGraphId);
                }
            }
        }
    }

    /**
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     * @param  array<string, string>  $computedVariables
     * @param  array<string, list<string>>  $graph
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintFieldDependencies(
        AbstractField $field,
        string $scopeId,
        string $path,
        string $graphId,
        array $scopes,
        array $computedVariables,
        array &$graph,
        array &$diagnostics,
    ): void {
        if ($field instanceof AbstractOptionField) {
            foreach ($field->getDependsOn() as $dep) {
                if (! $this->referenceExists($dep, $scopeId, $scopes, $computedVariables)) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'broken_depends_on_ref',
                        severity: 'error',
                        path: $path,
                        message: "Field [{$path}] dependsOn references unknown path [{$dep}].",
                        meta: [
                            'source' => 'dependsOn',
                            'referencedPath' => $dep,
                        ],
                    );

                    continue;
                }

                $targetGraphId = $this->resolveGraphTarget($dep, $scopeId, $scopes);
                if ($targetGraphId !== null) {
                    $this->addGraphEdge($graph, $graphId, $targetGraphId);
                }
            }
        }

        $defaultFrom = $field->getDefaultFrom();
        if ($defaultFrom !== null && $defaultFrom['kind'] === 'field') {
            $source = $defaultFrom['source'];
            if (! $this->referenceExists($source, $scopeId, $scopes, $computedVariables)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'broken_depends_on_ref',
                    severity: 'error',
                    path: $path,
                    message: "Field [{$path}] defaultFrom references unknown path [{$source}].",
                    meta: [
                        'source' => 'defaultFrom',
                        'referencedPath' => $source,
                    ],
                );
            } else {
                $targetGraphId = $this->resolveGraphTarget($source, $scopeId, $scopes);
                if ($targetGraphId !== null) {
                    $this->addGraphEdge($graph, $graphId, $targetGraphId);
                }
            }
        }

        $lookup = $field->getLookup();
        if ($lookup !== null) {
            foreach ($lookup['dependsOn'] as $dep) {
                if (! $this->referenceExists($dep, $scopeId, $scopes, $computedVariables)) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'broken_depends_on_ref',
                        severity: 'error',
                        path: $path,
                        message: "Field [{$path}] lookup dependsOn references unknown path [{$dep}].",
                        meta: [
                            'source' => 'lookup.dependsOn',
                            'referencedPath' => $dep,
                        ],
                    );
                }
            }

            foreach ($lookup['mapsTo'] as $target) {
                if (! $this->referenceExists($target, $scopeId, $scopes, $computedVariables)) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'broken_depends_on_ref',
                        severity: 'error',
                        path: $path,
                        message: "Field [{$path}] lookup mapsTo references unknown path [{$target}].",
                        meta: [
                            'source' => 'lookup.mapsTo',
                            'referencedPath' => $target,
                        ],
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     * @param  array<string, string>  $computedVariables
     * @param  array<string, list<string>>  $graph
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintFieldFormulas(
        AbstractField $field,
        string $scopeId,
        string $path,
        string $graphId,
        array $scopes,
        array $computedVariables,
        array &$graph,
        array &$diagnostics,
    ): void {
        $formulas = [];
        if ($field->getFormula() !== null) {
            $formulas['formula'] = $field->getFormula();
        }

        $defaultFrom = $field->getDefaultFrom();
        if ($defaultFrom !== null && $defaultFrom['kind'] === 'formula') {
            $formulas['defaultFromFormula'] = $defaultFrom['expression'];
        }

        foreach ($formulas as $formulaKind => $expression) {
            try {
                $ast = $this->parseFormulaExpression(
                    $expression,
                    allowServerOnly: $formulaKind === 'formula' && $field instanceof Calculated && $field->isServerOnly(),
                    inRowScope: $scopeId !== '',
                );
            } catch (FormulaException $exception) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'invalid_formula',
                    severity: 'error',
                    path: $path,
                    message: "Field [{$path}] has an invalid {$formulaKind}: {$exception->getMessage()}",
                    meta: [
                        'errorCode' => $exception->errorCode,
                        'source' => $formulaKind,
                    ],
                );

                continue;
            }

            $deps = $ast->getDependencies();
            foreach ($deps['variables'] as $varName) {
                if (! array_key_exists($varName, $computedVariables)) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'invalid_formula',
                        severity: 'error',
                        path: $path,
                        message: "Field [{$path}] {$formulaKind} references unknown variable [\${$varName}].",
                        meta: [
                            'source' => $formulaKind,
                            'referencedVariable' => $varName,
                        ],
                    );

                    continue;
                }

                $this->addGraphEdge($graph, $graphId, 'var:'.$varName);
            }

            foreach ($deps['fields'] as $refPath) {
                if (! $this->referenceExists($refPath, $scopeId, $scopes, $computedVariables)) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'invalid_formula',
                        severity: 'error',
                        path: $path,
                        message: "Field [{$path}] {$formulaKind} references unknown path [{$refPath}].",
                        meta: [
                            'source' => $formulaKind,
                            'referencedPath' => $refPath,
                        ],
                    );

                    continue;
                }

                $targetGraphId = $this->resolveGraphTarget($refPath, $scopeId, $scopes);
                if ($targetGraphId !== null) {
                    $this->addGraphEdge($graph, $graphId, $targetGraphId);
                }
            }
        }
    }

    /**
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintProviders(AbstractField $field, string $path, array &$diagnostics): void
    {
        if ($field instanceof AbstractOptionField) {
            $provider = $field->getOptionProvider();
            if (is_string($provider) && ! $this->isValidProviderClass($provider, OptionProviderContract::class)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'missing_option_provider',
                    severity: 'error',
                    path: $path,
                    message: "Field [{$path}] references missing or invalid OptionProvider [{$provider}].",
                    meta: [
                        'provider' => $provider,
                        'kind' => 'option_provider',
                    ],
                );
            }

            $createOptionForm = $field->getCreateOptionForm();
            if ($createOptionForm !== null) {
                $formClass = $createOptionForm['formClass'];
                if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'missing_option_provider',
                        severity: 'error',
                        path: $path,
                        message: "Field [{$path}] createOptionForm references missing or invalid AbstractForm [{$formClass}].",
                        meta: [
                            'provider' => $formClass,
                            'kind' => 'create_option_form',
                        ],
                    );
                }
            }
        }

        $lookup = $field->getLookup();
        if ($lookup !== null) {
            $provider = $lookup['provider'];
            if (is_string($provider) && ! $this->isValidProviderClass($provider, LookupProviderContract::class)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'missing_option_provider',
                    severity: 'error',
                    path: $path,
                    message: "Field [{$path}] lookup references missing or invalid LookupProvider [{$provider}].",
                    meta: [
                        'provider' => $provider,
                        'kind' => 'lookup_provider',
                    ],
                );
            }
        }
    }

    /**
     * @param  class-string  $contract
     */
    private function isValidProviderClass(string $className, string $contract): bool
    {
        return class_exists($className) && is_a($className, $contract, true);
    }

    /**
     * @param  array<string, int>  $parentGridColumns
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintColumnSpan(
        AbstractField|AbstractDisplayElement|AbstractContainer $node,
        string $path,
        array $parentGridColumns,
        array &$diagnostics,
    ): void {
        $span = $node->getColumnSpan();
        $start = $node->getColumnStart();

        if ($span === null && $start === null) {
            return;
        }

        $spanMap = $span ?? [];
        $startMap = $start ?? [];

        foreach ($spanMap as $bp => $value) {
            if (! in_array($bp, self::ALLOWED_BREAKPOINTS, true)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'invalid_column_span',
                    severity: 'error',
                    path: $path,
                    message: "Node [{$path}] columnSpan uses unsupported breakpoint [{$bp}].",
                    meta: ['breakpoint' => $bp, 'value' => $value, 'property' => 'columnSpan'],
                );

                continue;
            }

            if ($value < 1 || $value > 12) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'invalid_column_span',
                    severity: 'error',
                    path: $path,
                    message: "Node [{$path}] columnSpan at [{$bp}] must be between 1 and 12 (got {$value}).",
                    meta: ['breakpoint' => $bp, 'value' => $value, 'property' => 'columnSpan'],
                );

                continue;
            }

            $gridCols = $this->effectiveGridColumns($parentGridColumns, $bp);
            if ($value > $gridCols) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'invalid_column_span',
                    severity: 'error',
                    path: $path,
                    message: "Node [{$path}] columnSpan ({$value}) at [{$bp}] exceeds grid columns ({$gridCols}).",
                    meta: ['breakpoint' => $bp, 'columnSpan' => $value, 'gridColumns' => $gridCols],
                );
            }
        }

        foreach ($startMap as $bp => $value) {
            if (! in_array($bp, self::ALLOWED_BREAKPOINTS, true)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'invalid_column_span',
                    severity: 'error',
                    path: $path,
                    message: "Node [{$path}] columnStart uses unsupported breakpoint [{$bp}].",
                    meta: ['breakpoint' => $bp, 'value' => $value, 'property' => 'columnStart'],
                );

                continue;
            }

            if ($value < 1 || $value > 12) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'invalid_column_span',
                    severity: 'error',
                    path: $path,
                    message: "Node [{$path}] columnStart at [{$bp}] must be between 1 and 12 (got {$value}).",
                    meta: ['breakpoint' => $bp, 'value' => $value, 'property' => 'columnStart'],
                );

                continue;
            }

            $gridCols = $this->effectiveGridColumns($parentGridColumns, $bp);
            $effectiveSpan = $spanMap[$bp] ?? $spanMap['default'] ?? 1;
            if ($value > $gridCols || ($effectiveSpan >= 1 && ($value + $effectiveSpan - 1) > $gridCols)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'invalid_column_span',
                    severity: 'error',
                    path: $path,
                    message: "Node [{$path}] columnStart ({$value}) + columnSpan ({$effectiveSpan}) - 1 at [{$bp}] exceeds grid columns ({$gridCols}).",
                    meta: [
                        'breakpoint' => $bp,
                        'columnStart' => $value,
                        'columnSpan' => $effectiveSpan,
                        'gridColumns' => $gridCols,
                    ],
                );
            }
        }
    }

    /**
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintDeprecation(AbstractField|AbstractDisplayElement $node, string $path, array &$diagnostics): void
    {
        $deprecation = $node->getDeprecated();
        if ($deprecation === null) {
            return;
        }

        $diagnostics[] = $this->diagnostic(
            rule: 'deprecated_field',
            severity: 'warning',
            path: $path,
            message: "Field [{$path}] is deprecated: {$deprecation}",
            meta: [
                'deprecation' => $deprecation,
            ],
        );
    }

    /**
     * @param  array{enabled: bool, submit: string|null, saveDraft: string|null, escape: 'auto'|'cancel'|false}  $formShortcuts
     * @param  list<AbstractAction>  $actions
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintShortcuts(array $formShortcuts, array $actions, array &$diagnostics): void
    {
        foreach (['submit', 'saveDraft'] as $slot) {
            $combo = $formShortcuts[$slot];
            if ($combo === null) {
                continue;
            }

            try {
                ShortcutValidator::assertValid($combo);
            } catch (InvalidArgumentException $exception) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'invalid_shortcut',
                    severity: 'error',
                    path: "shortcuts.{$slot}",
                    message: "Invalid form shortcut [{$slot}]: {$exception->getMessage()}",
                    meta: [
                        'shortcut' => $combo,
                        'slot' => $slot,
                    ],
                );
            }
        }

        /** @var array<string, list<string>> $seenActionShortcuts */
        $seenActionShortcuts = [];

        foreach ($actions as $action) {
            $combo = $action->getShortcut();
            if ($combo === null) {
                continue;
            }

            try {
                $normalized = ShortcutValidator::normalize($combo);
            } catch (InvalidArgumentException $exception) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'invalid_shortcut',
                    severity: 'error',
                    path: 'action:'.$action->getName(),
                    message: "Action [{$action->getName()}] has an invalid shortcut: {$exception->getMessage()}",
                    meta: [
                        'shortcut' => $combo,
                        'action' => $action->getName(),
                    ],
                );

                continue;
            }

            $seenActionShortcuts[$normalized][] = $action->getName();
        }

        foreach ($seenActionShortcuts as $combo => $actionNames) {
            if (count($actionNames) > 1) {
                $namesList = implode(', ', $actionNames);
                $diagnostics[] = $this->diagnostic(
                    rule: 'invalid_shortcut',
                    severity: 'error',
                    path: 'action:'.$actionNames[0],
                    message: "Duplicate shortcut [{$combo}] assigned to actions: {$namesList}.",
                    meta: [
                        'shortcut' => $combo,
                        'actions' => $actionNames,
                    ],
                );
            }
        }
    }

    /**
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     * @param  array<string, string>  $computedVariables
     */
    private function referenceExists(
        string $reference,
        string $scopeId,
        array $scopes,
        array $computedVariables,
    ): bool {
        if ($reference === '') {
            return false;
        }

        if (str_starts_with($reference, '$') && ! str_starts_with($reference, '$.')) {
            return array_key_exists(substr($reference, 1), $computedVariables);
        }

        if (str_starts_with($reference, '$.')) {
            return $this->pathExistsInScope($scopeId, substr($reference, 2), $scopes);
        }

        if (str_starts_with($reference, '../')) {
            $remainder = $reference;
            $targetScopeId = $scopeId;

            while (str_starts_with($remainder, '../')) {
                $parent = $scopes[$targetScopeId]['parent'] ?? null;
                if ($parent === null) {
                    return false;
                }
                $targetScopeId = $parent;
                $remainder = substr($remainder, 3);
            }

            return $remainder !== '' && $this->pathExistsInScope($targetScopeId, $remainder, $scopes);
        }

        return $this->pathExistsInScope('', $reference, $scopes);
    }

    /**
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     */
    private function pathExistsInScope(string $scopeId, string $path, array $scopes): bool
    {
        if (! isset($scopes[$scopeId]) || $path === '') {
            return false;
        }

        $scope = $scopes[$scopeId];
        if (isset($scope['dataPaths'][$path]) || isset($scope['prefixPaths'][$path])) {
            return true;
        }

        $segments = explode('.', $path);
        $prefix = '';
        $count = count($segments);

        for ($i = 0; $i < $count; $i++) {
            $prefix = $prefix === '' ? $segments[$i] : "{$prefix}.{$segments[$i]}";

            if (isset($scope['repeaterScopes'][$prefix]) && isset($segments[$i + 1])) {
                $nextSeg = $segments[$i + 1];
                if ($nextSeg === '*' || ctype_digit($nextSeg)) {
                    $remainder = implode('.', array_slice($segments, $i + 2));
                    if ($remainder === '') {
                        return true;
                    }

                    return $this->pathExistsInScope($scope['repeaterScopes'][$prefix], $remainder, $scopes);
                }
            }

            if (isset($scope['blockBuilderScopes'][$prefix]) && isset($segments[$i + 1])) {
                $nextSeg = $segments[$i + 1];
                if ($nextSeg === '*' || ctype_digit($nextSeg)) {
                    if (! isset($segments[$i + 2])) {
                        return true;
                    }

                    $entry = $scope['blockBuilderScopes'][$prefix];
                    $envelopeSeg = $segments[$i + 2];

                    if ($envelopeSeg === $entry['typeKey']) {
                        return ! isset($segments[$i + 3]);
                    }

                    if ($envelopeSeg === $entry['dataKey']) {
                        if (! isset($segments[$i + 3])) {
                            return true;
                        }

                        $innerRemainder = implode('.', array_slice($segments, $i + 3));
                        foreach ($entry['blockScopeIds'] as $blockScopeId) {
                            if ($this->pathExistsInScope($blockScopeId, $innerRemainder, $scopes)) {
                                return true;
                            }
                        }
                    }

                    return false;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     */
    private function resolveGraphTarget(string $reference, string $scopeId, array $scopes): ?string
    {
        if (str_starts_with($reference, '$') && ! str_starts_with($reference, '$.')) {
            return 'var:'.substr($reference, 1);
        }

        if (str_starts_with($reference, '$.')) {
            return $this->qualifyGraphId($scopeId, substr($reference, 2), $scopes);
        }

        if (str_starts_with($reference, '../')) {
            $remainder = $reference;
            $targetScopeId = $scopeId;

            while (str_starts_with($remainder, '../')) {
                $parent = $scopes[$targetScopeId]['parent'] ?? null;
                if ($parent === null) {
                    return null;
                }
                $targetScopeId = $parent;
                $remainder = substr($remainder, 3);
            }

            return $remainder !== '' ? $this->qualifyGraphId($targetScopeId, $remainder, $scopes) : null;
        }

        return $this->qualifyGraphId('', $reference, $scopes);
    }

    /**
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     */
    private function qualifyGraphId(string $scopeId, string $path, array $scopes): string
    {
        $prefix = $scopes[$scopeId]['pathPrefix'] ?? '';
        $normalizedPath = preg_replace('/\.(?:\*|\d+)(?=\.|\z)/', '', $path) ?? $path;

        return $prefix === '' ? $normalizedPath : "{$prefix}.{$normalizedPath}";
    }

    /**
     * @param  array<string, list<string>>  $graph
     */
    private function ensureGraphNode(array &$graph, string $node): void
    {
        if (! array_key_exists($node, $graph)) {
            $graph[$node] = [];
        }
    }

    /**
     * @param  array<string, list<string>>  $graph
     */
    private function addGraphEdge(array &$graph, string $from, string $to): void
    {
        $this->ensureGraphNode($graph, $from);
        $this->ensureGraphNode($graph, $to);

        if (! in_array($to, $graph[$from], true)) {
            $graph[$from][] = $to;
        }
    }

    /**
     * @param  array<string, list<string>>  $graph
     * @param  list<string>  $variableNames
     * @return list<list<string>>
     */
    private function detectVariableCycles(array $graph, array $variableNames): array
    {
        $varGraph = [];
        foreach ($variableNames as $name) {
            $id = 'var:'.$name;
            $varGraph[$id] = [];
            foreach ($graph[$id] ?? [] as $dep) {
                if (str_starts_with($dep, 'var:')) {
                    $varGraph[$id][] = $dep;
                }
            }
        }

        return $this->detectCycles($varGraph);
    }

    /**
     * Detect directed cycles using deterministic 3-color DFS and canonical rotation deduplication.
     *
     * @param  array<string, list<string>>  $graph
     * @return list<list<string>>
     */
    private function detectCycles(array $graph): array
    {
        $nodes = array_keys($graph);
        sort($nodes);

        /** @var array<string, 0|1|2> $color */
        $color = [];
        foreach ($nodes as $node) {
            $color[$node] = 0;
        }

        /** @var list<string> $stack */
        $stack = [];
        /** @var array<string, true> $seenSignatures */
        $seenSignatures = [];
        /** @var list<list<string>> $cycles */
        $cycles = [];

        foreach ($nodes as $node) {
            if ($color[$node] === 0) {
                $this->dfsCycles($node, $graph, $color, $stack, $seenSignatures, $cycles);
            }
        }

        return $cycles;
    }

    /**
     * @param  array<string, list<string>>  $graph
     * @param  array<string, 0|1|2>  $color
     * @param  list<string>  $stack
     * @param  array<string, true>  $seenSignatures
     * @param  list<list<string>>  $cycles
     */
    private function dfsCycles(
        string $current,
        array $graph,
        array &$color,
        array &$stack,
        array &$seenSignatures,
        array &$cycles,
    ): void {
        $color[$current] = 1;
        $stack[] = $current;

        $neighbors = $graph[$current] ?? [];
        sort($neighbors);

        foreach ($neighbors as $neighbor) {
            $state = $color[$neighbor] ?? 0;

            if ($state === 1) {
                $startIndex = array_search($neighbor, $stack, true);
                if (is_int($startIndex)) {
                    $loop = array_slice($stack, $startIndex);
                    $canonical = $this->canonicalCycle($loop);
                    $signature = implode('->', $canonical);

                    if (! isset($seenSignatures[$signature])) {
                        $seenSignatures[$signature] = true;
                        $canonical[] = $canonical[0];
                        $cycles[] = $canonical;
                    }
                }

                continue;
            }

            if ($state === 0 && array_key_exists($neighbor, $graph)) {
                $this->dfsCycles($neighbor, $graph, $color, $stack, $seenSignatures, $cycles);
            }
        }

        array_pop($stack);
        $color[$current] = 2;
    }

    /**
     * @param  list<string>  $loop
     * @return list<string>
     */
    private function canonicalCycle(array $loop): array
    {
        $count = count($loop);
        if ($count <= 1) {
            return $loop;
        }

        $minIndex = 0;
        for ($i = 1; $i < $count; $i++) {
            if (strcmp($loop[$i], $loop[$minIndex]) < 0) {
                $minIndex = $i;
            }
        }

        return [...array_slice($loop, $minIndex), ...array_slice($loop, 0, $minIndex)];
    }

    /**
     * @param  array<string, int>  $parentGridColumns
     * @return array<string, int>
     */
    private function resolveChildGridColumns(ContainerContract $container, array $parentGridColumns): array
    {
        if (! $container instanceof Grid && ! $container instanceof Columns && ! $container instanceof Group) {
            return $parentGridColumns;
        }

        $rawColumns = $this->readProperty($container, 'columns');
        if (! is_array($rawColumns) || $rawColumns === []) {
            return $parentGridColumns;
        }

        $resolved = [];
        foreach ($rawColumns as $bp => $value) {
            if (is_string($bp) && is_int($value) && $value >= 1 && $value <= 12) {
                $resolved[$bp] = $value;
            }
        }

        return $resolved !== [] ? $resolved : $parentGridColumns;
    }

    /**
     * @param  array<string, int>  $gridColumns
     */
    private function effectiveGridColumns(array $gridColumns, string $breakpoint): int
    {
        return $gridColumns[$breakpoint] ?? $gridColumns['default'] ?? 12;
    }

    private function conditionProxyForBlock(BlockBuilder $builder, Condition $condition): AbstractContainer
    {
        return (new class extends AbstractContainer
        {
            public function getComponent(): string
            {
                return 'block';
            }
        })->name($builder->getName())->visibleWhen($condition);
    }

    private function readProperty(object $object, string $property): mixed
    {
        $reflection = new ReflectionObject($object);

        while (true) {
            if ($reflection->hasProperty($property)) {
                return $reflection->getProperty($property)->getValue($object);
            }

            $parent = $reflection->getParentClass();
            if ($parent === false) {
                return null;
            }

            $reflection = new ReflectionClass($parent->getName());
        }
    }

    private function joinPath(string $prefix, string $name): string
    {
        if ($prefix === '') {
            return $name;
        }

        if ($name === '') {
            return $prefix;
        }

        return "{$prefix}.{$name}";
    }

    /**
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintInboxProjection(
        AbstractField $field,
        string $path,
        bool $ancestorHasRestrictedCanSee,
        array &$diagnostics,
    ): void {
        if (! $field->isFilterableInInbox() && ! $field->isSearchableInInbox() && ! $field->isInboxColumn()) {
            return;
        }

        try {
            SubmissionIndexer::assertProjectable(
                field: $field,
                requireLiteralTrueCanSee: $field->isSearchableInInbox(),
                ancestorHasRestrictedCanSee: $ancestorHasRestrictedCanSee,
            );
        } catch (InvalidInboxProjectionException $exception) {
            $diagnostics[] = $this->diagnostic(
                rule: 'inbox_projection_audit',
                severity: 'warning',
                path: $path,
                message: $exception->getMessage(),
                meta: [
                    'filterable' => $field->isFilterableInInbox(),
                    'searchable' => $field->isSearchableInInbox(),
                    'column' => $field->isInboxColumn(),
                ],
            );
        }
    }

    /**
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintFileUploadScanning(FileUpload $field, string $path, array &$diagnostics): void
    {
        if ($field->isScanningDisabled()) {
            $diagnostics[] = $this->diagnostic(
                rule: 'upload_scanning_disabled',
                severity: 'warning',
                path: $path,
                message: "Field [{$path}] disables malware scanning via withoutScanning().",
                meta: [
                    'field' => $path,
                ],
            );

            return;
        }

        $maxFileSizeKb = $field->getMaxFileSizeKb();
        if ($maxFileSizeKb === null) {
            $rawGlobalMax = $this->readLinterConfig('form-builder.uploads.max_size_kb', 10240);
            $maxFileSizeKb = is_int($rawGlobalMax) && $rawGlobalMax > 0
                ? $rawGlobalMax
                : (is_numeric($rawGlobalMax) && (int) $rawGlobalMax > 0 ? (int) $rawGlobalMax : null);
        }

        if ($maxFileSizeKb === null) {
            return;
        }

        $rawStreamMax = $this->readLinterConfig('form-builder.file_scanning.drivers.clamav.stream_max_length', 104_857_600);
        $streamMaxBytes = is_int($rawStreamMax) && $rawStreamMax > 0
            ? $rawStreamMax
            : (is_numeric($rawStreamMax) && (int) $rawStreamMax > 0 ? (int) $rawStreamMax : 104_857_600);

        $maxFileBytes = $maxFileSizeKb * 1024;
        if ($maxFileBytes > $streamMaxBytes) {
            $diagnostics[] = $this->diagnostic(
                rule: 'upload_exceeds_scanner_stream_limit',
                severity: 'warning',
                path: $path,
                message: "Field [{$path}] maxFileSize ({$maxFileBytes} bytes) exceeds scanner stream_max_length ({$streamMaxBytes} bytes).",
                meta: [
                    'maxFileSizeBytes' => $maxFileBytes,
                    'streamMaxLength' => $streamMaxBytes,
                ],
            );
        }
    }

    /**
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintFileScanningConfig(string $formKey, FormConfig $config, array &$diagnostics): void
    {
        $scanConfig = $config->getFileScanningConfig();
        $globalEnabled = $this->readLinterConfig('form-builder.file_scanning.enabled', false) === true;
        $effectiveEnabled = $scanConfig !== null && $scanConfig->enabled !== null
            ? $scanConfig->enabled
            : $globalEnabled;

        $globalOnError = $this->readLinterConfig('form-builder.file_scanning.on_error', 'reject');
        $effectiveOnError = $scanConfig !== null && $scanConfig->onError !== null
            ? $scanConfig->onError
            : (is_string($globalOnError) ? trim($globalOnError) : 'reject');

        $globalDriver = $this->readLinterConfig('form-builder.file_scanning.driver', 'clamav');
        $effectiveDriver = $scanConfig !== null && $scanConfig->driver !== null
            ? $scanConfig->driver
            : (is_string($globalDriver) && trim($globalDriver) !== '' ? trim($globalDriver) : 'clamav');

        $globalRequireClean = $this->readLinterConfig('form-builder.file_scanning.require_clean', true);
        $effectiveRequireClean = $scanConfig !== null && $scanConfig->requireClean !== null
            ? $scanConfig->requireClean
            : (bool) $globalRequireClean;

        $globalOnOversize = $this->readLinterConfig('form-builder.file_scanning.on_oversize', OversizePolicy::Reject->value);
        $effectiveOnOversize = match (true) {
            $scanConfig?->onOversize !== null => $scanConfig->onOversize->value,
            $globalOnOversize instanceof OversizePolicy => $globalOnOversize->value,
            is_string($globalOnOversize) => trim($globalOnOversize),
            default => OversizePolicy::Reject->value,
        };

        $env = $this->readLinterEnvironment();
        $isProduction = in_array(strtolower($env), ['production', 'prod'], true);

        if ($isProduction && $effectiveOnError === 'allow' && ($effectiveEnabled || $scanConfig?->onError === 'allow')) {
            $diagnostics[] = $this->diagnostic(
                rule: 'scan_fail_open_in_production',
                severity: 'warning',
                path: null,
                message: "Form [{$formKey}] uses fail-open file scanning (on_error = 'allow') in production.",
                meta: [
                    'environment' => $env,
                    'onError' => $effectiveOnError,
                ],
            );
        }

        if ($isProduction && $effectiveDriver === 'null' && ! $effectiveRequireClean && ($effectiveEnabled || $scanConfig?->driver === 'null' || $scanConfig?->requireClean === false)) {
            $diagnostics[] = $this->diagnostic(
                rule: 'scan_null_driver_in_production',
                severity: 'warning',
                path: null,
                message: "Form [{$formKey}] uses the null file scanner driver with require_clean = false in production.",
                meta: [
                    'environment' => $env,
                    'driver' => $effectiveDriver,
                    'requireClean' => false,
                ],
            );
        }

        if ($isProduction && $effectiveOnOversize === OversizePolicy::Allow->value && ($effectiveEnabled || $scanConfig?->onOversize === OversizePolicy::Allow)) {
            $diagnostics[] = $this->diagnostic(
                rule: 'scan_oversize_fail_open_in_production',
                severity: 'warning',
                path: null,
                message: "Form [{$formKey}] allows unscanned oversized uploads (on_oversize = 'allow') in production.",
                meta: [
                    'environment' => $env,
                    'onOversize' => $effectiveOnOversize,
                ],
            );
        }

        $rawQuarantineDisk = $this->readLinterConfig('form-builder.file_scanning.quarantine.disk', 'local');
        $quarantineDisk = is_string($rawQuarantineDisk) && trim($rawQuarantineDisk) !== '' ? trim($rawQuarantineDisk) : 'local';
        $diskConfig = $this->readLinterConfig("filesystems.disks.{$quarantineDisk}", []);
        $visibility = is_array($diskConfig) && is_string($diskConfig['visibility'] ?? null)
            ? strtolower(trim($diskConfig['visibility']))
            : null;
        $isPublicDisk = strtolower($quarantineDisk) === 'public' || $visibility === 'public';

        if (! $isPublicDisk && is_array($diskConfig) && is_string($diskConfig['root'] ?? null)) {
            $container = IlluminateContainer::getInstance();
            if (method_exists($container, 'publicPath')) {
                $publicPath = $container->publicPath();
                if (is_string($publicPath) && $publicPath !== '') {
                    $normalizedPublic = rtrim(str_replace('\\', '/', $publicPath), '/').'/';
                    $normalizedRoot = rtrim(str_replace('\\', '/', $diskConfig['root']), '/').'/';
                    if (str_starts_with(strtolower($normalizedRoot), strtolower($normalizedPublic))) {
                        $isPublicDisk = true;
                    }
                }
            }
        }

        if ($isPublicDisk) {
            $diagnostics[] = $this->diagnostic(
                rule: 'public_quarantine_disk',
                severity: 'warning',
                path: null,
                message: "Quarantine disk [{$quarantineDisk}] is publicly accessible; configure a private disk for quarantined uploads.",
                meta: [
                    'disk' => $quarantineDisk,
                    'visibility' => $visibility,
                ],
            );
        }
    }

    /**
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintBotDetectionConfig(string $formKey, FormConfig $config, array &$diagnostics): void
    {
        if ($config->isBotDetectionDisabled()) {
            $diagnostics[] = $this->diagnostic(
                rule: 'bot_detection_disabled',
                severity: 'warning',
                path: null,
                message: "Form [{$formKey}] explicitly disables bot detection via withoutBotDetection().",
            );

            return;
        }

        $stack = $config->getBotDetectionStack();
        if ($stack === null) {
            $globalEnabled = $this->readLinterConfig('form-builder.bot_detection.enabled', true) === true;
            $applyByDefault = $this->readLinterConfig('form-builder.bot_detection.apply_by_default', false) === true;
            if (! $globalEnabled || ! $applyByDefault) {
                return;
            }

            $stack = BotDetectionStack::make();
        }

        $configuredDetectors = $this->readLinterConfig('form-builder.bot_detection.detectors', []);
        $detectorMap = is_array($configuredDetectors) ? $configuredDetectors : [];

        $detectorNames = array_keys($stack->getDetectors());
        if ($detectorNames === []) {
            $defaultDetector = $this->readLinterConfig('form-builder.bot_detection.default', null);
            if (is_string($defaultDetector) && trim($defaultDetector) !== '') {
                $detectorNames[] = trim($defaultDetector);
            }
        }

        $globalStepUp = $this->readLinterConfig('form-builder.bot_detection.step_up', null);
        $stepUpDetector = $stack->getStepUpDetector()
            ?? (is_string($globalStepUp) && trim($globalStepUp) !== '' ? trim($globalStepUp) : null);

        foreach ($detectorNames as $detectorName) {
            if (! array_key_exists($detectorName, $detectorMap)) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'bot_unknown_detector',
                    severity: 'error',
                    path: null,
                    message: "Form [{$formKey}] references unconfigured bot detector [{$detectorName}].",
                    meta: ['detector' => $detectorName],
                );
            }
        }

        if ($stepUpDetector !== null && ! array_key_exists($stepUpDetector, $detectorMap)) {
            $diagnostics[] = $this->diagnostic(
                rule: 'bot_unknown_detector',
                severity: 'error',
                path: null,
                message: "Form [{$formKey}] references unconfigured step-up bot detector [{$stepUpDetector}].",
                meta: ['detector' => $stepUpDetector, 'role' => 'step_up'],
            );
        }

        $env = $this->readLinterEnvironment();
        $isProduction = in_array(strtolower($env), ['production', 'prod'], true);

        if ($isProduction) {
            $globalFailMode = $this->readLinterConfig('form-builder.bot_detection.fail_mode', BotFailMode::Closed->value);
            $stackFailMode = $stack->getFailMode();
            $effectiveFailMode = $stackFailMode !== null
                ? $stackFailMode->value
                : (is_string($globalFailMode) ? strtolower(trim($globalFailMode)) : BotFailMode::Closed->value);
            if ($effectiveFailMode === BotFailMode::Open->value) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'bot_fail_open_in_production',
                    severity: 'warning',
                    path: null,
                    message: "Form [{$formKey}] uses fail-open bot detection in production.",
                    meta: ['environment' => $env],
                );
            }

            $allDetectors = $stepUpDetector !== null
                ? array_values(array_unique([...$detectorNames, $stepUpDetector]))
                : $detectorNames;

            foreach ($allDetectors as $detectorName) {
                $entry = $detectorMap[$detectorName] ?? null;
                if (is_array($entry) && ($entry['driver'] ?? null) === 'null') {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'bot_null_driver_in_production',
                        severity: 'warning',
                        path: null,
                        message: "Form [{$formKey}] uses the null bot detector [{$detectorName}] in production.",
                        meta: ['detector' => $detectorName],
                    );
                }
            }
        }
    }

    /**
     * @param  list<array{scopeId: string, path: string, graphId: string, node: NodeContract, ancestorHasRestrictedCanSee: bool, inheritedPiiCategories: list<PiiCategoryContract>, inheritedNotPii: bool}>  $collectedNodes
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintAccessConfig(string $formKey, FormConfig $config, array $collectedNodes, array &$diagnostics): void
    {
        /** @var array<string, AbstractField> $rootFieldsByPath */
        $rootFieldsByPath = [];
        foreach ($collectedNodes as $entry) {
            if ($entry['scopeId'] === '' && $entry['node'] instanceof AbstractField) {
                $rootFieldsByPath[$entry['path']] = $entry['node'];
            }
        }

        foreach ($config->getAccessGates() as $gate) {
            if ($gate instanceof PasswordAccessGate && ! $gate->hasValidHashFormat()) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'password_gate_empty_hash',
                    severity: 'warning',
                    path: null,
                    message: "Form [{$formKey}] configures PasswordAccessGate without a password hash.",
                );
            }

            if ($gate instanceof OnePerEmailConstraint) {
                $targetPath = $gate->getField();
                $targetField = $rootFieldsByPath[$targetPath] ?? null;
                if ($targetField === null) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'one_per_email_missing_field',
                        severity: 'error',
                        path: $targetPath,
                        message: "Form [{$formKey}] configures OnePerEmailConstraint on unknown field [{$targetPath}].",
                        meta: ['field' => $targetPath],
                    );
                } elseif ($gate->requiresVerification()) {
                    $hasVerification = method_exists($targetField, 'getVerificationConfig')
                        && $targetField->getVerificationConfig() instanceof FieldVerificationConfig;
                    if (! $hasVerification) {
                        $diagnostics[] = $this->diagnostic(
                            rule: 'one_per_email_unverified_field',
                            severity: 'error',
                            path: $targetPath,
                            message: "Form [{$formKey}] configures OnePerEmailConstraint requiring verification on field [{$targetPath}] without verification enabled.",
                            meta: ['field' => $targetPath],
                        );
                    }
                }
            }
        }

        foreach ($config->getDuplicateChecks() as $index => $check) {
            $this->lintDuplicateCheck($check, "form:duplicateCheck[{$index}]", $diagnostics);
        }
    }

    /**
     * @param  list<array{scopeId: string, path: string, graphId: string, node: NodeContract, ancestorHasRestrictedCanSee: bool, inheritedPiiCategories: list<PiiCategoryContract>, inheritedNotPii: bool}>  $collectedNodes
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintFieldSafetyAndPrivacy(
        string $formKey,
        FormConfig $config,
        array $collectedNodes,
        array &$diagnostics,
    ): void {
        $container = IlluminateContainer::getInstance();
        $env = $this->readLinterEnvironment();
        $isProduction = in_array(strtolower($env), ['production', 'prod'], true);
        $globalSmsDriver = $this->readLinterConfig('form-builder.verification.sms.driver', 'log');
        $configRepo = $container->bound('config') ? $container->make('config') : null;
        $smsChannel = new SmsVerificationChannel(
            new SmsManager($container),
            $configRepo instanceof ConfigRepository ? $configRepo : null,
        );
        $privacyResolver = $container->bound(PrivacyDefaultsResolver::class)
            ? $container->make(PrivacyDefaultsResolver::class)
            : new PrivacyDefaultsResolver($container);
        $formPrivacyDefaults = $config->getPrivacyDefaults();
        $formModerationDefaults = $config->getModerationDefaults();
        $accessLogEnabled = $this->readLinterConfig('form-builder.privacy.access_log.enabled', true) === true;

        $hasSpecialCategoryPii = false;
        $hasRevealableField = false;
        $hasPrivacyConfig = $config->getPrivacyConfig() !== null;

        foreach ($collectedNodes as $entry) {
            $node = $entry['node'];
            $path = $entry['path'];
            if (! $node instanceof AbstractField) {
                continue;
            }

            $inheritedCategories = $entry['inheritedPiiCategories'];
            $inheritedNotPii = $entry['inheritedNotPii'];
            $resolvedPrivacy = $privacyResolver->resolve(
                field: $node,
                formDefaults: $formPrivacyDefaults,
                inheritedCategories: $inheritedCategories,
            );

            $verification = method_exists($node, 'getVerificationConfig') ? $node->getVerificationConfig() : null;
            if ($verification instanceof FieldVerificationConfig && $verification->channel === 'sms') {
                if ($isProduction && $globalSmsDriver === 'log') {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'sms_log_driver_in_production',
                        severity: 'warning',
                        path: $path,
                        message: "Field [{$path}] uses SMS verification while the SMS driver is set to [log] in production.",
                    );
                }

                $effectiveCountries = $smsChannel->effectiveAllowedCountries($verification->allowedCountries);
                if ($effectiveCountries === []) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'sms_empty_allowed_countries',
                        severity: 'warning',
                        path: $path,
                        message: "Field [{$path}] uses SMS verification with no allowed country codes configured.",
                    );
                }
            }

            $nodeModeration = method_exists($node, 'getModerationConfig') ? $node->getModerationConfig() : null;
            $effectiveModeration = FieldModerationConfig::fromDefaults(
                $formModerationDefaults,
                $nodeModeration instanceof FieldModerationConfig ? $nodeModeration : null,
            );
            if (
                $effectiveModeration instanceof FieldModerationConfig
                && ! $effectiveModeration->disabled
                && $effectiveModeration->allowRemote
                && ($resolvedPrivacy['encrypted'] || $resolvedPrivacy['sensitive'] || $resolvedPrivacy['sensitivity'] === Sensitivity::Special)
            ) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'moderation_remote_on_sensitive_field',
                    severity: 'warning',
                    path: $path,
                    message: "Field [{$path}] allows remote moderation despite being marked sensitive, encrypted, or special-category PII.",
                );
            }

            $duplicateCheck = method_exists($node, 'getDuplicateCheck') ? $node->getDuplicateCheck() : null;
            if ($duplicateCheck instanceof DuplicateCheck) {
                $this->lintDuplicateCheck($duplicateCheck, $path, $diagnostics);
            }

            if ($resolvedPrivacy['sensitivity'] === Sensitivity::Special) {
                $hasSpecialCategoryPii = true;
            }

            if ($resolvedPrivacy['revealable']) {
                $hasRevealableField = true;
            }

            $isTagged = $node->hasPii() || $node->isNotPii() || $inheritedCategories !== [] || $inheritedNotPii;
            if ($hasPrivacyConfig && ! $isTagged) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'privacy_untagged_field',
                    severity: 'warning',
                    path: $path,
                    message: "Field [{$path}] has neither pii() nor notPii() declared on a form with privacy() configured.",
                );
            }
        }

        if ($hasSpecialCategoryPii && $config->getPrivacyConfig()?->specialCategoryCondition === null) {
            $diagnostics[] = $this->diagnostic(
                rule: 'privacy_special_missing_condition',
                severity: 'warning',
                path: null,
                message: "Form [{$formKey}] collects special-category PII without a specialCategoryCondition in privacy().",
            );
        }

        if ($config->getSubmissionConfig()?->enabled === true && $config->getRetentionPolicies() === []) {
            $diagnostics[] = $this->diagnostic(
                rule: 'privacy_store_without_retention',
                severity: 'warning',
                path: null,
                message: "Form [{$formKey}] stores submissions without a retention() policy.",
            );
        }

        if ($hasRevealableField && ! $accessLogEnabled) {
            $diagnostics[] = $this->diagnostic(
                rule: 'privacy_reveal_without_access_log',
                severity: 'warning',
                path: null,
                message: "Form [{$formKey}] marks fields as revealable while privacy.access_log.enabled is false.",
            );
        }
    }

    /**
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintDuplicateCheck(DuplicateCheck $check, string $path, array &$diagnostics): void
    {
        $matcher = $check->getMatcher();
        if (
            $matcher instanceof Matcher
            && $matcher->getType() !== 'exact'
            && $check->getBlockingKeyCallback() === null
        ) {
            $diagnostics[] = $this->diagnostic(
                rule: 'duplicate_fuzzy_missing_blocking_key',
                severity: 'warning',
                path: $path,
                message: "Duplicate check on [{$path}] uses fuzzy matcher [{$matcher->getType()}] without a blockingKey().",
            );
        }
    }

    /**
     * Delegate E03 destination checks to DestinationLinter.
     *
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintOutboundDestinations(AbstractForm $form, FormConfig $config, array &$diagnostics): void
    {
        $outbound = $config->getOutboundDestinations();
        if ($outbound === []) {
            return;
        }

        $linter = new DestinationLinter(formulaParser: $this->formulaParser);
        foreach ($linter->lint($form, $outbound) as $issue) {
            $diagnostics[] = $issue;
        }
    }

    /**
     * Validate notification rule invariants (unique keys, compileCheck, cc/bcc fromField, upload attachment targets).
     *
     * @param  list<NodeContract>  $nodes
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintNotificationRules(AbstractForm $form, FormConfig $config, array $nodes, array &$diagnostics): void
    {
        $rules = $config->getNotificationRules();
        if ($rules === []) {
            return;
        }

        try {
            NotificationRule::assertUniqueRuleKeys($rules);
        } catch (NotificationConfigurationException $e) {
            $diagnostics[] = $this->diagnostic(
                rule: 'notification_duplicate_rule_key',
                severity: 'error',
                path: null,
                message: $e->getMessage(),
                meta: $e->context(),
            );
        }

        /** @var array<string, FieldContract>|null $fieldsByPath */
        $fieldsByPath = null;

        foreach ($rules as $rule) {
            $rulePath = 'notification:'.$rule->getKey();

            try {
                $rule->compileCheck($form);
            } catch (NotificationConfigurationException $e) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'notification_invalid_rule',
                    severity: 'error',
                    path: $rulePath,
                    message: $e->getMessage(),
                    meta: ['ruleKey' => $rule->getKey(), ...$e->context()],
                );
            }

            foreach (['cc' => $rule->getCc(), 'bcc' => $rule->getBcc()] as $header => $recipients) {
                foreach ($recipients as $recipient) {
                    if ($recipient->type === Recipient::TYPE_FROM_FIELD) {
                        $diagnostics[] = $this->diagnostic(
                            rule: 'notification_answer_recipient_in_header',
                            severity: 'error',
                            path: $rulePath,
                            message: "Notification rule [{$rule->getKey()}] must not use Recipient::fromField('{$recipient->fieldPath}') in {$header}().",
                            meta: [
                                'ruleKey' => $rule->getKey(),
                                'header' => $header,
                                'field' => $recipient->fieldPath,
                            ],
                        );
                    }
                }
            }

            foreach ($rule->getAttachments() as $attachment) {
                if ($attachment->type !== Attachment::TYPE_UPLOADS) {
                    continue;
                }

                $fieldsByPath ??= $this->collectTemplateFields($nodes);
                foreach ($attachment->paths as $uploadPath) {
                    $field = $fieldsByPath[$uploadPath] ?? null;
                    if (! $field instanceof FileUpload) {
                        $diagnostics[] = $this->diagnostic(
                            rule: 'notification_invalid_upload_attachment',
                            severity: 'error',
                            path: $rulePath,
                            message: $field === null
                                ? "Notification rule [{$rule->getKey()}] Attachment::uploads() references unknown field [{$uploadPath}]."
                                : "Notification rule [{$rule->getKey()}] Attachment::uploads() field [{$uploadPath}] must be a FileUpload field.",
                            meta: [
                                'ruleKey' => $rule->getKey(),
                                'field' => $uploadPath,
                            ],
                        );
                    }
                }
            }
        }
    }

    /**
     * Collect fields keyed by template path matching NotificationRule::compileCheck().
     *
     * @param  list<NodeContract>  $nodes
     * @return array<string, FieldContract>
     */
    private function collectTemplateFields(array $nodes, ?string $prefix = null): array
    {
        $fields = [];

        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $prefix !== null && $prefix !== '' ? $prefix.'.'.$node->getName() : $node->getName();
                foreach ($node->getBlocks() as $block) {
                    $fields = [...$fields, ...$this->collectTemplateFields($block->getSchema(), $containerPath.'.*.'.$node->getDataKey())];
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $prefix !== null && $prefix !== '' ? $prefix.'.'.$node->getName() : $node->getName();
                $fields = [...$fields, ...$this->collectTemplateFields([...$node->getChildren(), ...$node->getPivotSchema()], $containerPath.'.*')];

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? ($prefix !== null && $prefix !== '' ? $prefix.'.'.$groupPrefix : $groupPrefix)
                    : $prefix;
                $fields = [...$fields, ...$this->collectTemplateFields($node->getChildren(), $nextPrefix)];

                continue;
            }

            if ($node instanceof FieldContract) {
                $path = $prefix !== null && $prefix !== '' ? $prefix.'.'.$node->getName() : $node->getName();
                $fields[$path] = $node;
            }
        }

        return $fields;
    }

    /**
     * Delegate E10 logic checks (quantifiers, variables, server conditions, lookups, Calculated, native regex) to LogicLinter.
     *
     * @param  list<array{scopeId: string, path: string, graphId: string, node: NodeContract, ancestorHasRestrictedCanSee: bool, inheritedPiiCategories: list<PiiCategoryContract>, inheritedNotPii: bool}>  $collectedNodes
     * @param  array<string, array{parent: ?string, pathPrefix: string, dataPaths: array<string, true>, prefixPaths: array<string, true>, repeaterScopes: array<string, string>, blockBuilderScopes: array<string, array{typeKey: string, dataKey: string, blockScopeIds: list<string>}>}>  $scopes
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintEnterpriseLogic(
        FormConfig $config,
        array $collectedNodes,
        array $scopes,
        array &$diagnostics,
    ): void {
        /** @var array<string, array{minItems: int|null}> $repeaters */
        $repeaters = [];
        /** @var array<string, Condition> $requiredConditions */
        $requiredConditions = [];
        /** @var array<string, Condition> $visibleConditions */
        $visibleConditions = [];
        /** @var array<string, string> $formulas */
        $formulas = [];
        /** @var array<string, bool> $formulaServerOnly */
        $formulaServerOnly = [];
        /** @var array<string, ServerConditionDefinition> $serverConditions */
        $serverConditions = $config->getServerConditions();
        /** @var list<string> $redactedRegexFields */
        $redactedRegexFields = [];
        /** @var array<string, true> $knownReferences */
        $knownReferences = [];

        foreach ($scopes as $scope) {
            foreach (array_keys($scope['dataPaths']) as $dataPath) {
                $knownReferences[$dataPath] = true;
            }
        }

        $contextDefs = $config->getContextVariables();
        $contextKeys = [];
        foreach (array_keys($contextDefs) as $key) {
            $contextKeys[] = $key;
            $knownReferences['$context.'.$key] = true;
        }

        $userExposure = $config->getExposeUser();
        $userKeys = [];
        foreach ($userExposure as $key => $source) {
            $resolvedKey = is_string($key) ? $key : (is_string($source) ? $source : '');
            if ($resolvedKey !== '') {
                $userKeys[] = $resolvedKey;
                $knownReferences['$user.'.$resolvedKey] = true;
            }
        }

        foreach ($collectedNodes as $entry) {
            $node = $entry['node'];
            $path = $entry['path'];

            if ($node instanceof Repeater) {
                $repeaters[$path] = ['minItems' => $node->getMinItems()];
            }

            if ($node instanceof AbstractField || $node instanceof AbstractDisplayElement) {
                $visCond = $node->getVisibleCondition();
                if ($visCond instanceof Condition) {
                    $visibleConditions[$path] = $visCond;
                }

                foreach ($node->getServerConditions() as $def) {
                    $serverConditions[$def->key] = $def;
                }
            } elseif ($node instanceof AbstractContainer) {
                $visCond = $this->readProperty($node, 'visibleCondition');
                if ($visCond instanceof Condition) {
                    $visibleConditions[$path] = $visCond;
                }
            }

            if ($node instanceof AbstractField) {
                $reqCond = $node->getRequiredCondition();
                if ($reqCond instanceof Condition) {
                    $requiredConditions[$path] = $reqCond;
                }

                if ($node instanceof Calculated && $node->getFormula() !== null && $node->getFormula() !== '') {
                    $formulas[$path] = $node->getFormula();
                    $formulaServerOnly[$path] = $node->isServerOnly();
                }

                if ($node->isRedacted() && ! $node instanceof OtpInput) {
                    foreach ($node->getRules([]) as $rule) {
                        if (is_string($rule) && str_starts_with(strtolower($rule), 'regex:')) {
                            $redactedRegexFields[] = $path;
                            break;
                        }
                    }
                }
            }
        }

        $rawClientFunctions = $this->readLinterConfig('form-builder.logic.formulas.client_functions', []);
        $requiredClientFunctions = [];
        if (is_array($rawClientFunctions)) {
            foreach ($rawClientFunctions as $fnName) {
                if (is_string($fnName) && trim($fnName) !== '') {
                    $requiredClientFunctions[] = trim($fnName);
                }
            }
        }

        $hasEnterpriseLogic = $formulas !== []
            || $visibleConditions !== []
            || $requiredConditions !== []
            || $contextKeys !== []
            || $userKeys !== []
            || $serverConditions !== []
            || $config->getLookupTables() !== []
            || $redactedRegexFields !== []
            || $requiredClientFunctions !== []
            || $repeaters !== [];

        if (! $hasEnterpriseLogic) {
            return;
        }

        $container = IlluminateContainer::getInstance();
        $registry = $container->bound(FunctionRegistry::class)
            ? $container->make(FunctionRegistry::class)
            : new FunctionRegistry;

        $isGuestReachable = $config->allowsGuestLinks() || $config->getGuestResumeConfig()?->enabled === true;

        $hiddenUserAttributes = [];
        if ($userKeys !== []) {
            $userModel = $this->readLinterConfig('auth.providers.users.model');
            if (is_string($userModel) && class_exists($userModel) && is_subclass_of($userModel, Model::class)) {
                $instance = new $userModel;
                foreach ($instance->getHidden() as $hiddenAttr) {
                    if ($hiddenAttr !== '') {
                        $hiddenUserAttributes[] = $hiddenAttr;
                    }
                }
            }
        }

        $logicLinter = new LogicLinter(formulaParser: $this->formulaParser);
        foreach ($logicLinter->lint(
            repeaters: $repeaters,
            requiredConditions: $requiredConditions,
            visibleConditions: $visibleConditions,
            formulas: $formulas,
            formulaServerOnly: $formulaServerOnly,
            knownReferences: $knownReferences,
            contextKeys: $contextKeys,
            userKeys: $userKeys,
            hiddenUserAttributes: $hiddenUserAttributes,
            serverConditions: $serverConditions,
            isGuestReachable: $isGuestReachable,
            lookupTables: $config->getLookupTables(),
            redactedRegexFields: $redactedRegexFields,
            requiredClientFunctions: $requiredClientFunctions,
            registry: $registry,
        ) as $issue) {
            $diagnostics[] = $issue;
        }
    }

    private function resolveEngineVersion(): int
    {
        $raw = $this->readLinterConfig('form-builder.logic.engine_version', Engine::VERSION);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : Engine::VERSION);
    }

    private function parseFormulaExpression(string $expression, bool $allowServerOnly = false, bool $inRowScope = false): FormulaAst
    {
        if ($this->resolveEngineVersion() >= 2) {
            $container = IlluminateContainer::getInstance();
            $registry = $container->bound(FunctionRegistry::class)
                ? $container->make(FunctionRegistry::class)
                : new FunctionRegistry;

            return $this->formulaParser->parseV2(
                expression: $expression,
                registry: $registry,
                allowServerOnly: $allowServerOnly,
                inRowScope: $inRowScope,
            );
        }

        return $this->formulaParser->parse($expression);
    }

    private function readLinterConfig(string $key, mixed $default = null): mixed
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        return $container->make('config')->get($key, $default);
    }

    private function readLinterEnvironment(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('env')) {
            $env = $container->make('env');
            if (is_string($env)) {
                return $env;
            }
        }

        $configured = $this->readLinterConfig('app.env', '');

        return is_string($configured) ? $configured : '';
    }

    /**
     * @param  'error'|'warning'  $severity
     * @param  array<string, mixed>  $meta
     * @return array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}
     */
    private function diagnostic(
        string $rule,
        string $severity,
        ?string $path,
        string $message,
        array $meta = [],
    ): array {
        return [
            'rule' => $rule,
            'severity' => $severity,
            'path' => $path,
            'message' => $message,
            'meta' => $meta === [] ? new stdClass : $meta,
        ];
    }

    /**
     * Wave 4E E07/E08/E09 static lint checks.
     *
     * @param  list<array{scopeId: string, path: string, graphId: string, node: NodeContract, ancestorHasRestrictedCanSee: bool, inheritedPiiCategories: list<PiiCategoryContract>, inheritedNotPii: bool}>  $collectedNodes
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function lintWave4E(
        FormConfig $config,
        array $collectedNodes,
        array &$diagnostics,
    ): void {
        $hasStepJumps = false;
        foreach ($collectedNodes as $entry) {
            if ($entry['node'] instanceof Step && $entry['node']->getJumpRules() !== []) {
                $hasStepJumps = true;
                break;
            }
        }

        $isGuestReachable = $config->allowsGuestLinks() || $config->getGuestResumeConfig()?->enabled === true;
        $isProduction = in_array(strtolower($this->readLinterEnvironment()), ['production', 'prod'], true);
        $rawDefaultGeocoder = $this->readLinterConfig('form-builder.location.geocoder.default', 'null');
        $defaultGeocoder = is_string($rawDefaultGeocoder) && trim($rawDefaultGeocoder) !== ''
            ? trim($rawDefaultGeocoder)
            : 'null';
        $rawNominatimConfig = $this->readLinterConfig('form-builder.location.geocoder.drivers.nominatim', []);
        $nominatimConfig = is_array($rawNominatimConfig) ? $rawNominatimConfig : [];
        $nominatimBaseUrl = isset($nominatimConfig['base_url']) && is_string($nominatimConfig['base_url']) && trim($nominatimConfig['base_url']) !== ''
            ? trim($nominatimConfig['base_url'])
            : 'https://nominatim.openstreetmap.org';
        $nominatimHost = parse_url($nominatimBaseUrl, PHP_URL_HOST);
        $isPublicNominatim = is_string($nominatimHost) && strtolower($nominatimHost) === 'nominatim.openstreetmap.org';
        $hasNominatimUserAgent = isset($nominatimConfig['user_agent']) && is_string($nominatimConfig['user_agent']) && trim($nominatimConfig['user_agent']) !== '';
        $hasNominatimEmail = isset($nominatimConfig['email']) && is_string($nominatimConfig['email']) && trim($nominatimConfig['email']) !== '';

        foreach ($collectedNodes as $entry) {
            $node = $entry['node'];
            $path = $entry['path'];

            if ($node instanceof TreeSelect) {
                try {
                    $node->assertValidConfiguration();
                } catch (InvalidFieldConfigurationException $exception) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'invalid_tree_select',
                        severity: 'error',
                        path: $path,
                        message: $exception->getMessage(),
                    );
                }
            }

            if ($node instanceof AbstractOptionField) {
                $provider = $node->getOptionProvider();
                if ($provider instanceof ScoutOptionProvider && $provider->hasQueryWithoutEloquentScope()) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'scout_missing_eloquent_scope',
                        severity: 'error',
                        path: $path,
                        message: "Field [{$path}] uses ScoutOptionProvider::query() without eloquentScope(); selected/submitted validation will not apply the Scout filter.",
                    );
                }

                $otherSpec = $node->getOtherSpec();
                $allowOther = $node->getAllowOther();
                $isMulti = $node instanceof CheckboxGroup
                    || $node instanceof MultiSelect
                    || ($node instanceof Combobox && $node->isMultiple());

                if ($node->getExclusiveOptions() !== [] && ! $isMulti) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'E_EXCLUSIVE_SINGLE',
                        severity: 'error',
                        path: $path,
                        message: "Field [{$path}] configures exclusiveOptions() on a single-select field.",
                    );
                }

                if ($otherSpec !== null || $allowOther !== null) {
                    $sentinel = $otherSpec !== null ? (string) $otherSpec['value'] : $allowOther['sentinel'];
                    if ($sentinel !== '') {
                        foreach ($node->getOptions() as $option) {
                            if ((string) $option->value === $sentinel) {
                                $diagnostics[] = $this->diagnostic(
                                    rule: 'E_SENTINEL_COLLISION',
                                    severity: 'error',
                                    path: $path,
                                    message: "Field [{$path}] has an option value colliding with its allowOther sentinel [{$sentinel}].",
                                );
                                break;
                            }
                        }
                    }

                    if ($node instanceof Combobox && $node->allowsCustom()) {
                        $diagnostics[] = $this->diagnostic(
                            rule: 'E_OTHER_UNSUPPORTED',
                            severity: 'warning',
                            path: $path,
                            message: "Field [{$path}] combines allowOther() with free-text custom options.",
                        );
                    }
                }

                if ($node->shouldShuffleOptions()) {
                    if ($node->getOptionProvider() !== null) {
                        $diagnostics[] = $this->diagnostic(
                            rule: 'E_SHUFFLE_REMOTE',
                            severity: 'error',
                            path: $path,
                            message: "Field [{$path}] cannot enable shuffleOptions() on a remotely loaded option field.",
                        );
                    }

                    $knownValues = array_map(static fn ($opt): string => (string) $opt->value, $node->getOptions());
                    foreach ($node->getPinnedOptionValues() as $pinned) {
                        if ($knownValues !== [] && ! in_array((string) $pinned, $knownValues, true)) {
                            $diagnostics[] = $this->diagnostic(
                                rule: 'E_PIN_UNKNOWN',
                                severity: 'warning',
                                path: $path,
                                message: "Field [{$path}] pins unknown option value [{$pinned}].",
                            );
                        }
                    }
                }
            }

            if ($node instanceof QuestionPool) {
                $children = $node->getChildren();
                $availableCount = count($children);
                $draw = $node->getDraw();
                if (is_int($draw) && $draw > $availableCount) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'E_POOL_TOO_SMALL',
                        severity: 'error',
                        path: $path,
                        message: "QuestionPool [{$path}] draws {$draw} question(s) from only {$availableCount}.",
                    );
                } elseif (is_array($draw)) {
                    $totalRequested = array_sum($draw);
                    if ($totalRequested > $availableCount) {
                        $diagnostics[] = $this->diagnostic(
                            rule: 'E_POOL_TOO_SMALL',
                            severity: 'error',
                            path: $path,
                            message: "QuestionPool [{$path}] draws {$totalRequested} tagged question(s) from only {$availableCount}.",
                        );
                    }

                    /** @var array<int, true> $unionMatching */
                    $unionMatching = [];
                    foreach ($draw as $tag => $tagCount) {
                        $tagMatches = 0;
                        foreach ($children as $index => $child) {
                            if (in_array($tag, $this->extractQuizTags($child), true)) {
                                $tagMatches++;
                                $unionMatching[$index] = true;
                            }
                        }

                        if ($tagCount > $tagMatches) {
                            $diagnostics[] = $this->diagnostic(
                                rule: 'E_POOL_TOO_SMALL',
                                severity: 'error',
                                path: $path,
                                message: "QuestionPool [{$path}] draws {$tagCount} question(s) for tag [{$tag}] from only {$tagMatches} matching child(ren).",
                                meta: [
                                    'tag' => $tag,
                                    'requested' => $tagCount,
                                    'available' => $tagMatches,
                                ],
                            );
                        }
                    }

                    if ($totalRequested <= $availableCount && $totalRequested > count($unionMatching)) {
                        $unionCount = count($unionMatching);
                        $diagnostics[] = $this->diagnostic(
                            rule: 'E_POOL_TOO_SMALL',
                            severity: 'error',
                            path: $path,
                            message: "QuestionPool [{$path}] draws {$totalRequested} tagged question(s) across tags matching only {$unionCount} unique child(ren).",
                        );
                    }
                }
            }

            if ($node instanceof AbstractContainer && $node->shouldShuffleChildren() && $hasStepJumps) {
                $diagnostics[] = $this->diagnostic(
                    rule: 'E_SHUFFLE_LOGIC_JUMP',
                    severity: 'error',
                    path: $path,
                    message: "Container [{$path}] cannot shuffle children on a form with step jump rules.",
                );
            }

            if ($node instanceof MorphToSelect) {
                $morphMap = Relation::morphMap();
                foreach ($node->getTypes() as $type) {
                    $morphKey = $type->getMorphKey();
                    if ($morphMap === [] || ! array_key_exists($morphKey, $morphMap)) {
                        $diagnostics[] = $this->diagnostic(
                            rule: 'morph_map_missing',
                            severity: 'warning',
                            path: $path,
                            message: "MorphToSelect [{$path}] references morph key [{$morphKey}] not registered in Relation::morphMap().",
                        );
                    }
                }
            }

            if ($node instanceof VideoRecorder) {
                $accepted = $node->getAcceptedTypes();
                if ($accepted !== [] && ! in_array('video/*', $accepted, true) && ! in_array('video/mp4', $accepted, true) && ! in_array('video/quicktime', $accepted, true)) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'ios_video_accept_incompatible',
                        severity: 'warning',
                        path: $path,
                        message: "VideoRecorder [{$path}] accepted types omit video/mp4 and video/quicktime, which may break iOS Safari uploads.",
                    );
                }
            }

            if ($node instanceof LocationPicker && $isProduction && ($node->isSearchable() || $node->shouldReverseGeocode())) {
                $effectiveGeocoder = $node->getGeocoderDriver() ?? $defaultGeocoder;
                if ($effectiveGeocoder === 'nominatim' && $isPublicNominatim && ! $hasNominatimUserAgent && ! $hasNominatimEmail) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'location_nominatim_public_in_production',
                        severity: 'warning',
                        path: $path,
                        message: "LocationPicker [{$path}] uses public nominatim.openstreetmap.org in production without a custom user_agent or email configured.",
                    );
                }
            }

            if ($node instanceof PaymentField) {
                if (
                    $isGuestReachable
                    && $config->getBotDetectionStack() === null
                    && ! $this->hasDiagnostic($diagnostics, 'payment_bot_detection_recommended', $path)
                ) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'payment_guest_missing_bot_detection',
                        severity: 'warning',
                        path: $path,
                        message: "PaymentField [{$path}] on a guest-reachable form has no botDetection() stack configured.",
                    );
                }

                if (
                    $node->allowsRedirectMethods()
                    && ! $config->draftsEnabled()
                    && ! $config->autosaveEnabled()
                    && ! $this->hasDiagnostic($diagnostics, 'payment_redirects_require_drafts', $path)
                ) {
                    $diagnostics[] = $this->diagnostic(
                        rule: 'payment_redirects_require_drafts',
                        severity: 'error',
                        path: $path,
                        message: "PaymentField [{$path}] enables redirect payment methods without drafts or autosave.",
                    );
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function extractQuizTags(NodeContract $node): array
    {
        if (! method_exists($node, 'getQuizTags')) {
            return [];
        }

        /** @var mixed $tags */
        $tags = $node->getQuizTags();
        if (! is_array($tags)) {
            return [];
        }

        $result = [];
        foreach ($tags as $tag) {
            if (is_string($tag)) {
                $result[] = $tag;
            }
        }

        return $result;
    }

    /**
     * @param  list<array{rule: string, severity: 'error'|'warning', path: string|null, message: string, meta: array<string, mixed>|stdClass}>  $diagnostics
     */
    private function hasDiagnostic(array $diagnostics, string $rule, ?string $path): bool
    {
        foreach ($diagnostics as $diagnostic) {
            if ($diagnostic['rule'] === $rule && $diagnostic['path'] === $path) {
                return true;
            }
        }

        return false;
    }
}
