<?php

declare(strict_types=1);

namespace Eidos\Forms\Schema\History;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\SchemaArchiveContract;
use Eidos\Forms\Events\Submissions\HistoricalSchemaMissing;
use Eidos\Forms\Events\Submissions\SubmissionDecryptionFailed;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\Log;
use Throwable;

final class HistoricalSchemaResolver
{
    public const FALLBACK_COMPONENT = 'value-display';

    public function __construct(
        private readonly ?SchemaArchiveContract $archive = null,
        private readonly ?Container $container = null,
    ) {}

    /**
     * Resolve a View-mode historical schema representation for `$submission` scoped to `$viewer`.
     *
     * @return array{
     *     nodes: list<array<string, mixed>>,
     *     values: array<string, mixed>,
     *     meta: array{
     *         schemaHash: string,
     *         isHistoricalSchema: bool,
     *         formVersion: int,
     *         currentFormVersion: int|null,
     *         removedFields: list<string>,
     *         fallbackReason: 'missing_archive'|'unsupported_format'|null,
     *     },
     *     conditionAsts: array<string, array<string, mixed>>,
     *     formulaAsts: array<string, array<string, mixed>>,
     *     decryptionFailed: bool,
     *     formDefinitionMissing: bool,
     * }
     */
    public function forSubmission(
        FormSubmission $submission,
        ?Authenticatable $viewer = null,
        ?AbstractForm $currentForm = null,
    ): array {
        $formMissing = false;
        $resolvedForm = $currentForm;

        if ($resolvedForm === null && $submission->form_class !== null && $submission->form_class !== '') {
            if (class_exists($submission->form_class) && is_subclass_of($submission->form_class, AbstractForm::class)) {
                try {
                    $resolvedForm = $submission->form();
                } catch (Throwable) {
                    $formMissing = true;
                }
            } else {
                $formMissing = true;
            }
        }

        $currentFormVersion = $resolvedForm?->version();
        $decryptionFailed = false;
        $values = [];
        $displaySnapshot = [];

        try {
            $rawPayload = $submission->getAttribute('payload');
            if (is_array($rawPayload)) {
                /** @var array<string, mixed> $rawPayload */
                $values = $rawPayload;
            }
        } catch (DecryptException $exception) {
            $decryptionFailed = true;
            $this->logDecryptionFailure($submission, $exception);
        }

        try {
            $rawSnapshot = $submission->getAttribute('display_snapshot');
            if (is_array($rawSnapshot)) {
                $displaySnapshot = $rawSnapshot;
            }
        } catch (DecryptException $exception) {
            $decryptionFailed = true;
            $this->logDecryptionFailure($submission, $exception);
        }

        $archive = $this->resolveArchive();
        $archived = $archive->find($submission->schema_hash);

        if ($archived === null) {
            $this->handleMissingArchive($submission, 'missing_archive');

            return [
                'nodes' => [],
                'values' => $resolvedForm !== null && ! $decryptionFailed ? $submission->values($viewer) : [],
                'meta' => [
                    'schemaHash' => $submission->schema_hash,
                    'isHistoricalSchema' => false,
                    'formVersion' => $submission->form_version,
                    'currentFormVersion' => $currentFormVersion,
                    'removedFields' => [],
                    'fallbackReason' => 'missing_archive',
                ],
                'conditionAsts' => [],
                'formulaAsts' => [],
                'decryptionFailed' => $decryptionFailed,
                'formDefinitionMissing' => $formMissing,
            ];
        }

        if ($archived->formatVersion > SchemaArchive::FORMAT_VERSION) {
            $this->handleMissingArchive($submission, 'unsupported_format');

            return [
                'nodes' => [],
                'values' => $resolvedForm !== null && ! $decryptionFailed ? $submission->values($viewer) : [],
                'meta' => [
                    'schemaHash' => $submission->schema_hash,
                    'isHistoricalSchema' => false,
                    'formVersion' => $archived->formVersion,
                    'currentFormVersion' => $currentFormVersion,
                    'removedFields' => [],
                    'fallbackReason' => 'unsupported_format',
                ],
                'conditionAsts' => [],
                'formulaAsts' => [],
                'decryptionFailed' => $decryptionFailed,
                'formDefinitionMissing' => $formMissing,
            ];
        }

        $currentNodesByPath = $resolvedForm !== null
            ? $this->indexCurrentFields($resolvedForm->resolvedSchema(), null)
            : [];
        $authContext = [
            'user' => $viewer,
            'record' => null,
            'form' => $resolvedForm,
            'request' => null,
        ];

        $removedPolicy = $this->readRemovedFieldPolicy();
        $canViewRestricted = $this->canViewRestrictedHistory($submission, $viewer);
        /** @var list<string> $removedFields */
        $removedFields = [];
        /** @var array<string, mixed> $prunedValues */
        $prunedValues = $values;

        $archivedNodes = isset($archived->compiledSchema['nodes']) && is_array($archived->compiledSchema['nodes'])
            ? $archived->compiledSchema['nodes']
            : [];
        $conditionAsts = isset($archived->compiledSchema['conditionAsts']) && is_array($archived->compiledSchema['conditionAsts'])
            ? $this->extractNestedArrayMap($archived->compiledSchema['conditionAsts'])
            : [];
        $formulaAsts = isset($archived->compiledSchema['formulaAsts']) && is_array($archived->compiledSchema['formulaAsts'])
            ? $this->extractNestedArrayMap($archived->compiledSchema['formulaAsts'])
            : [];

        $resolvedNodes = $this->resolveNodes(
            nodes: array_values($archivedNodes),
            currentNodesByPath: $currentNodesByPath,
            authContext: $authContext,
            viewer: $viewer,
            removedPolicy: $removedPolicy,
            canViewRestricted: $canViewRestricted,
            displaySnapshot: $displaySnapshot,
            removedFields: $removedFields,
            prunedValues: $prunedValues,
            hasCurrentForm: $resolvedForm !== null,
        );

        return [
            'nodes' => $resolvedNodes,
            'values' => $decryptionFailed ? [] : $prunedValues,
            'meta' => [
                'schemaHash' => $submission->schema_hash,
                'isHistoricalSchema' => true,
                'formVersion' => $archived->formVersion,
                'currentFormVersion' => $currentFormVersion,
                'removedFields' => $removedFields,
                'fallbackReason' => null,
            ],
            'conditionAsts' => $conditionAsts,
            'formulaAsts' => $formulaAsts,
            'decryptionFailed' => $decryptionFailed,
            'formDefinitionMissing' => $formMissing,
        ];
    }

    /**
     * @param  list<mixed>  $nodes
     * @param  array<string, NodeContract>  $currentNodesByPath
     * @param  array<string, mixed>  $authContext
     * @param  array<array-key, mixed>  $displaySnapshot
     * @param  list<string>  $removedFields
     * @param  array<string, mixed>  $prunedValues
     * @return list<array<string, mixed>>
     */
    private function resolveNodes(
        array $nodes,
        array $currentNodesByPath,
        array $authContext,
        ?Authenticatable $viewer,
        string $removedPolicy,
        bool $canViewRestricted,
        array $displaySnapshot,
        array &$removedFields,
        array &$prunedValues,
        bool $hasCurrentForm,
    ): array {
        $resolved = [];

        foreach ($nodes as $rawNode) {
            if (! is_array($rawNode)) {
                continue;
            }

            /** @var array<string, mixed> $node */
            $node = $rawNode;
            $path = isset($node['path']) && is_string($node['path']) ? $node['path'] : '';
            $nodeType = isset($node['nodeType']) && is_string($node['nodeType']) ? $node['nodeType'] : 'field';
            $isSurviving = $hasCurrentForm && $path !== '' && array_key_exists($path, $currentNodesByPath);

            if ($nodeType === 'container') {
                $children = isset($node['children']) && is_array($node['children']) ? $node['children'] : [];
                $node['children'] = $this->resolveNodes(
                    nodes: array_values($children),
                    currentNodesByPath: $currentNodesByPath,
                    authContext: $authContext,
                    viewer: $viewer,
                    removedPolicy: $removedPolicy,
                    canViewRestricted: $canViewRestricted,
                    displaySnapshot: $displaySnapshot,
                    removedFields: $removedFields,
                    prunedValues: $prunedValues,
                    hasCurrentForm: $hasCurrentForm,
                );
                $resolved[] = $node;

                continue;
            }

            if ($nodeType === 'field') {
                if ($isSurviving) {
                    $currentNode = $currentNodesByPath[$path];
                    if (! CapabilityAllowlistCollector::nodeCanBeSeen($currentNode, $authContext)) {
                        PathResolver::forget($prunedValues, $path);

                        continue;
                    }
                } else {
                    if ($removedPolicy === 'hide') {
                        PathResolver::forget($prunedValues, $path);

                        continue;
                    }

                    $marker = $node['canSee'] ?? false;
                    if (! $this->isArchivedMarkerVisible($marker, $viewer, $canViewRestricted)) {
                        PathResolver::forget($prunedValues, $path);

                        continue;
                    }

                    if ($hasCurrentForm && $path !== '') {
                        $node['removed'] = true;
                        $node['state'] = 'removed';
                        if (! in_array($path, $removedFields, true)) {
                            $removedFields[] = $path;
                        }
                    }
                }

                $node = $this->translatePresentation($node);

                if ($path !== '' && isset($displaySnapshot[$path]) && is_array($displaySnapshot[$path])) {
                    $node['displayLabels'] = $displaySnapshot[$path];
                }

                $component = isset($node['component']) && is_string($node['component']) ? $node['component'] : '';
                if ($component !== '' && ! $this->isRegisteredComponent($component)) {
                    $node['fallbackComponent'] = self::FALLBACK_COMPONENT;
                }
            }

            $resolved[] = $node;
        }

        return $resolved;
    }

    private function isArchivedMarkerVisible(mixed $marker, ?Authenticatable $viewer, bool $canViewRestricted): bool
    {
        if ($marker === true) {
            return true;
        }

        if ($marker === false || ! is_array($marker)) {
            return false;
        }

        if (isset($marker['ability']) && is_string($marker['ability']) && $marker['ability'] !== '') {
            $gate = $this->resolveGate();

            return $gate !== null && $viewer !== null && $gate->forUser($viewer)->allows($marker['ability']);
        }

        if (($marker['closure'] ?? false) === true) {
            return $canViewRestricted;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function translatePresentation(array $node): array
    {
        $translator = $this->resolveTranslator();
        if ($translator === null) {
            return $node;
        }

        foreach (['label', 'placeholder', 'hint', 'tooltip'] as $key) {
            $langKey = $node["{$key}Key"] ?? null;
            if (! is_string($langKey) || $langKey === '') {
                continue;
            }

            if ($translator->has($langKey)) {
                $translated = $translator->get($langKey);
                if (is_string($translated) && $translated !== '' && $translated !== $langKey) {
                    $node[$key] = $translated;
                }
            }
        }

        return $node;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return array<string, NodeContract>
     */
    private function indexCurrentFields(array $nodes, ?string $prefix): array
    {
        $indexed = [];

        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $indexed[$containerPath] = $node;
                foreach ($node->getBlocks() as $block) {
                    $blockPrefix = "{$containerPath}.{$block->getType()}.{$node->getDataKey()}";
                    $indexed = [...$indexed, ...$this->indexCurrentFields($block->getSchema(), $blockPrefix)];
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $indexed[$containerPath] = $node;
                $indexed = [...$indexed, ...$this->indexCurrentFields([...$node->getChildren(), ...$node->getPivotSchema()], $containerPath)];

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;
                $indexed = [...$indexed, ...$this->indexCurrentFields($node->getChildren(), $nextPrefix)];

                continue;
            }

            if ($node instanceof FieldContract) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($path !== '') {
                    $indexed[$path] = $node;
                }
            }
        }

        return $indexed;
    }

    private function canViewRestrictedHistory(FormSubmission $submission, ?Authenticatable $viewer): bool
    {
        if ($viewer === null) {
            return false;
        }

        $gate = $this->resolveGate();
        if ($gate === null) {
            return false;
        }

        $userGate = $gate->forUser($viewer);

        return $userGate->allows('viewRestrictedHistory', $submission)
            || $userGate->allows('viewRestrictedHistory')
            || $userGate->allows('form-builder.submissions.viewRestrictedHistory', $submission)
            || $userGate->allows('form-builder.submissions.viewRestrictedHistory');
    }

    private function isRegisteredComponent(string $component): bool
    {
        $container = $this->resolveContainer();
        $key = FormBuilderRegistry::class;
        if (! $container->bound($key)) {
            return true;
        }

        $registry = $container->make($key);
        $fields = $registry->getFields();

        return array_key_exists($component, $fields);
    }

    /**
     * @param  'missing_archive'|'unsupported_format'  $reason
     */
    private function handleMissingArchive(FormSubmission $submission, string $reason): void
    {
        $container = $this->resolveContainer();

        if ($container->bound(Dispatcher::class)) {
            $container->make(Dispatcher::class)->dispatch(new HistoricalSchemaMissing(
                submissionId: $submission->id,
                formKey: $submission->form_key,
                schemaHash: $submission->schema_hash,
                reason: $reason,
            ));
        }

        try {
            if ($container->bound('log')) {
                Log::warning('Historical schema unavailable; falling back to current form schema.', [
                    'submission_id' => $submission->id,
                    'form_key' => $submission->form_key,
                    'schema_hash' => $submission->schema_hash,
                    'reason' => $reason,
                ]);
            }
        } catch (Throwable) {
            // Logging failures must not break View-mode fallback.
        }
    }

    private function logDecryptionFailure(FormSubmission $submission, DecryptException $exception): void
    {
        $container = $this->resolveContainer();

        if ($container->bound(Dispatcher::class)) {
            $container->make(Dispatcher::class)->dispatch(new SubmissionDecryptionFailed(
                submissionId: $submission->id,
                formKey: $submission->form_key,
                tenantId: $submission->tenant_id,
                exceptionClass: $exception::class,
            ));
        }

        try {
            if ($container->bound('log')) {
                Log::warning('Submission payload decryption failed during historical rendering.', [
                    'submission_id' => $submission->id,
                    'form_key' => $submission->form_key,
                    'exception' => $exception::class,
                ]);
            }
        } catch (Throwable) {
            // Logging failures must not break rendering fallback.
        }
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, array<string, mixed>>
     */
    private function extractNestedArrayMap(array $raw): array
    {
        $map = [];
        foreach ($raw as $key => $value) {
            if (is_string($key) && is_array($value)) {
                /** @var array<string, mixed> $value */
                $map[$key] = $value;
            }
        }

        return $map;
    }

    private function readRemovedFieldPolicy(): string
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return 'show';
        }

        $raw = $container->make('config')->get('form-builder.schema_history.removed_field_policy', 'show');

        return $raw === 'hide' ? 'hide' : 'show';
    }

    private function resolveArchive(): SchemaArchiveContract
    {
        if ($this->archive !== null) {
            return $this->archive;
        }

        $container = $this->resolveContainer();

        return $container->bound(SchemaArchiveContract::class)
            ? $container->make(SchemaArchiveContract::class)
            : new SchemaArchive($container);
    }

    private function resolveGate(): ?GateContract
    {
        $container = $this->resolveContainer();

        return $container->bound(GateContract::class) ? $container->make(GateContract::class) : null;
    }

    private function resolveTranslator(): ?Translator
    {
        $container = $this->resolveContainer();

        return $container->bound('translator') ? $container->make('translator') : null;
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
