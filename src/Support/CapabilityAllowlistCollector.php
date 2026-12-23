<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\LookupProviderContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\RichText;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use InvalidArgumentException;

/**
 * Single canonical traversal for schema capability allowlists and fail-closed
 * field editability without serialization side effects.
 */
final class CapabilityAllowlistCollector
{
    /**
     * Collect capability allowlists and the fail-closed field editability map
     * in a single tree pass, resolving lookup `mapsTo` pruning after the full
     * editability map is populated.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array{
     *     allowedProviders: array<string, class-string<OptionProviderContract>>,
     *     allowedUploads: list<string>,
     *     allowedLookups: array<string, array{provider: class-string<LookupProviderContract>, mapsTo: list<string>}>,
     *     allowedCreateForms: array<string, class-string<AbstractForm>>,
     *     fieldEditability: array<string, bool>,
     * }
     */
    public static function collect(array $nodes, array $authContext): array
    {
        /** @var array<string, bool> $fieldEditability */
        $fieldEditability = [];
        /** @var array<string, class-string<OptionProviderContract>> $allowedProviders */
        $allowedProviders = [];
        /** @var list<string> $allowedUploads */
        $allowedUploads = [];
        /** @var array<string, array{provider: class-string<LookupProviderContract>, mapsTo: list<string>}> $allowedLookups */
        $allowedLookups = [];
        /** @var array<string, class-string<AbstractForm>> $allowedCreateForms */
        $allowedCreateForms = [];
        /** @var list<array{trackingPath: string, node: AbstractField, repeaterFramePrefixes: list<string>}> $pendingLookups */
        $pendingLookups = [];

        self::walk(
            nodes: $nodes,
            authContext: $authContext,
            trackingPrefix: null,
            repeaterFramePrefixes: [],
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            fieldEditability: $fieldEditability,
            allowedProviders: $allowedProviders,
            allowedUploads: $allowedUploads,
            pendingLookups: $pendingLookups,
            allowedCreateForms: $allowedCreateForms,
        );

        foreach ($pendingLookups as $pending) {
            $capability = self::resolveLookupCapability(
                $pending['node'],
                $pending['repeaterFramePrefixes'],
                $fieldEditability,
            );
            if ($capability !== null) {
                $allowedLookups[$pending['trackingPath']] = $capability;
            }
        }

        return [
            'allowedProviders' => $allowedProviders,
            'allowedUploads' => $allowedUploads,
            'allowedLookups' => $allowedLookups,
            'allowedCreateForms' => $allowedCreateForms,
            'fieldEditability' => $fieldEditability,
        ];
    }

    /**
     * Resolve and optionally validate a RichText field's mentions provider class.
     *
     * @return class-string<OptionProviderContract>|null
     */
    public static function resolveMentionsProviderClass(RichText $node, bool $throwOnInvalid = false): ?string
    {
        $mentionsProvider = $node->getMentionsProvider();
        if ($mentionsProvider === null) {
            return null;
        }

        $mentionsProviderClass = $mentionsProvider instanceof OptionProviderContract
            ? $mentionsProvider::class
            : $mentionsProvider;

        if (! class_exists($mentionsProviderClass) || ! is_a($mentionsProviderClass, OptionProviderContract::class, true)) {
            if ($throwOnInvalid) {
                throw new InvalidArgumentException("Mention provider [{$mentionsProviderClass}] must implement ".OptionProviderContract::class.'.');
            }

            return null;
        }

        return $mentionsProviderClass;
    }

    /**
     * Prune a field's lookup `mapsTo` targets against the fail-closed editability map.
     *
     * @param  list<string>  $repeaterFramePrefixes
     * @param  array<string, bool>  $fieldEditability
     * @return array{provider: class-string<LookupProviderContract>, mapsTo: list<string>}|null
     */
    public static function resolveLookupCapability(
        AbstractField $node,
        array $repeaterFramePrefixes,
        array $fieldEditability,
    ): ?array {
        $lookup = $node->getLookup();
        if ($lookup === null) {
            return null;
        }

        $prunedMapsTo = [];
        foreach ($lookup['mapsTo'] as $target) {
            $resolvedTarget = PathResolver::resolveAbsolutePath($target, $repeaterFramePrefixes);
            if ($resolvedTarget === null) {
                continue;
            }

            $normalizedTarget = preg_replace('/\.\d+(?=\.)/', '', $resolvedTarget) ?? $resolvedTarget;
            $isEditable = array_key_exists($resolvedTarget, $fieldEditability)
                ? $fieldEditability[$resolvedTarget] === true
                : (array_key_exists($normalizedTarget, $fieldEditability) && $fieldEditability[$normalizedTarget] === true);

            if (! $isEditable) {
                continue;
            }

            $prunedMapsTo[] = $target;
        }

        if ($prunedMapsTo === []) {
            return null;
        }

        $provider = $lookup['provider'];
        $providerClass = $provider instanceof LookupProviderContract ? $provider::class : $provider;

        return [
            'provider' => $providerClass,
            'mapsTo' => $prunedMapsTo,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function nodeCanBeSeen(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeSeen')) {
            return $node->canBeSeen($context) !== false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function nodeCanBeEdited(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeEdited')) {
            return $node->canBeEdited($context) !== false;
        }

        return true;
    }

    public static function joinPath(?string $prefix, string $segment): string
    {
        if ($prefix === null || $prefix === '') {
            return $segment;
        }

        if ($segment === '') {
            return $prefix;
        }

        return "{$prefix}.{$segment}";
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  list<string>  $repeaterFramePrefixes
     * @param  array<string, bool>  $fieldEditability
     * @param  array<string, class-string<OptionProviderContract>>  $allowedProviders
     * @param  list<string>  $allowedUploads
     * @param  list<array{trackingPath: string, node: AbstractField, repeaterFramePrefixes: list<string>}>  $pendingLookups
     * @param  array<string, class-string<AbstractForm>>  $allowedCreateForms
     */
    private static function walk(
        array $nodes,
        array $authContext,
        ?string $trackingPrefix,
        array $repeaterFramePrefixes,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        array &$fieldEditability,
        array &$allowedProviders,
        array &$allowedUploads,
        array &$pendingLookups,
        array &$allowedCreateForms,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! self::nodeCanBeSeen($node, $authContext);

            if ($node instanceof ContainerContract) {
                $cannotEdit = $ancestorCannotEdit || ! self::nodeCanBeEdited($node, $authContext);

                if ($node instanceof BlockBuilder) {
                    $containerPath = self::joinPath($trackingPrefix, $node->getName());
                    $dataKey = $node->getDataKey();

                    foreach ($node->getBlocks() as $block) {
                        self::walk(
                            nodes: $block->getSchema(),
                            authContext: $authContext,
                            trackingPrefix: "{$containerPath}.{$block->getType()}.{$dataKey}",
                            repeaterFramePrefixes: [...$repeaterFramePrefixes, $containerPath],
                            ancestorCannotSee: $cannotSee || ! $block->canBeSeen($authContext),
                            ancestorCannotEdit: $cannotEdit,
                            fieldEditability: $fieldEditability,
                            allowedProviders: $allowedProviders,
                            allowedUploads: $allowedUploads,
                            pendingLookups: $pendingLookups,
                            allowedCreateForms: $allowedCreateForms,
                        );
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = self::joinPath($trackingPrefix, $node->getName());

                    self::walk(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        authContext: $authContext,
                        trackingPrefix: $containerPath,
                        repeaterFramePrefixes: [...$repeaterFramePrefixes, $containerPath],
                        ancestorCannotSee: $cannotSee,
                        ancestorCannotEdit: $cannotEdit,
                        fieldEditability: $fieldEditability,
                        allowedProviders: $allowedProviders,
                        allowedUploads: $allowedUploads,
                        pendingLookups: $pendingLookups,
                        allowedCreateForms: $allowedCreateForms,
                    );

                    continue;
                }

                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? self::joinPath($trackingPrefix, $groupPrefix)
                    : $trackingPrefix;

                self::walk(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    trackingPrefix: $nextPrefix,
                    repeaterFramePrefixes: $repeaterFramePrefixes,
                    ancestorCannotSee: $cannotSee,
                    ancestorCannotEdit: $cannotEdit,
                    fieldEditability: $fieldEditability,
                    allowedProviders: $allowedProviders,
                    allowedUploads: $allowedUploads,
                    pendingLookups: $pendingLookups,
                    allowedCreateForms: $allowedCreateForms,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $cannotEdit = $ancestorCannotEdit || ! self::nodeCanBeEdited($node, $authContext);
            $trackingPath = self::joinPath($trackingPrefix, $node->getName());
            $allowed = ! $cannotSee && ! $cannotEdit;

            if ($trackingPath !== '') {
                $fieldEditability[$trackingPath] = ($fieldEditability[$trackingPath] ?? true) && $allowed;
            }

            if (! $allowed) {
                continue;
            }

            if ($node instanceof AbstractOptionField) {
                $provider = $node->getOptionProvider();
                // Store only class-string providers in allowedProviders so configured instances
                // (EloquentOptionProvider::for(), EnumOptionProvider::for(), ScoutOptionProvider::for(),
                // custom TreeOptionProviderContract instances) resolve cleanly from the live form.
                if (is_string($provider) && class_exists($provider)) {
                    $allowedProviders[$trackingPath] = $provider;
                }
            }

            if ($node instanceof RichText) {
                $mentionsProviderClass = self::resolveMentionsProviderClass($node);
                if ($mentionsProviderClass !== null) {
                    $allowedProviders["{$trackingPath}.__mentions"] = $mentionsProviderClass;
                }
            }

            // FileUpload covers ImageUpload, CameraCapture, AudioRecorder, and VideoRecorder.
            if ($node instanceof FileUpload && ! in_array($trackingPath, $allowedUploads, true)) {
                $allowedUploads[] = $trackingPath;
            }

            if ($node instanceof AbstractField && $node->getLookup() !== null) {
                $pendingLookups[] = [
                    'trackingPath' => $trackingPath,
                    'node' => $node,
                    'repeaterFramePrefixes' => $repeaterFramePrefixes,
                ];
            }

            if ($node instanceof AbstractOptionField) {
                $createFormClass = self::resolveCreateOptionFormClass($node);
                if ($createFormClass !== null) {
                    $allowedCreateForms[$trackingPath] = $createFormClass;
                }
            }
        }
    }

    /**
     * @return class-string<AbstractForm>|null
     */
    private static function resolveCreateOptionFormClass(AbstractOptionField $node): ?string
    {
        $createOptionForm = $node->getCreateOptionForm();
        if ($createOptionForm === null) {
            return null;
        }

        $childFormClass = $createOptionForm['formClass'];
        if (class_exists($childFormClass) && is_subclass_of($childFormClass, AbstractForm::class)) {
            return $childFormClass;
        }

        return null;
    }
}
