<?php

declare(strict_types=1);

namespace Eidos\Forms\Conflicts;

use Eidos\Forms\Contracts\ConflictResolverContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Persistence\OptimisticLockGuard;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final class ConflictResolver implements ConflictResolverContract
{
    /** @var list<string> */
    private const array TEXT_EDITABLE_COMPONENTS = [
        'text',
        'text_input',
        'textarea',
        'email',
        'url',
        'tel',
        'phone',
        'number',
        'currency',
        'markdown_editor',
        'rich_text',
        'code_editor',
    ];

    public function __construct(
        private readonly ?SchemaSerializer $serializer = null,
        private readonly ?Container $container = null,
    ) {}

    /**
     * Compute a three-way field-level diff between client edits (`$mine`), base values, and `$fresh`.
     *
     * @param  array<string, mixed>  $mine
     * @param  array<string, mixed>  $base
     * @return array{
     *     fields: list<array{
     *         path: string,
     *         label: string,
     *         mine: mixed,
     *         theirs: mixed,
     *         base: mixed,
     *         status: string,
     *     }>,
     *     hasConflicts: bool,
     *     autoMerged?: array<string, mixed>,
     * }
     */
    public function diff(AbstractForm $form, Model $fresh, array $mine, array $base): array
    {
        $detailed = $this->diffDetailed($form, $fresh, $mine, $base);

        $fields = [];
        $autoMerged = [];
        $hasConflicts = false;

        foreach ($detailed as $entry) {
            $fields[] = [
                'path' => $entry['path'],
                'label' => $entry['label'],
                'mine' => $entry['mine'],
                'theirs' => $entry['theirs'],
                'base' => $entry['base'],
                'status' => $entry['status'],
            ];

            if ($entry['status'] === 'conflict') {
                $hasConflicts = true;
            } elseif ($entry['suggested'] === 'theirs') {
                $autoMerged[$entry['path']] = $entry['theirs'];
            } elseif ($entry['suggested'] === 'mine') {
                $autoMerged[$entry['path']] = $entry['mine'];
            }
        }

        return [
            'fields' => $fields,
            'hasConflicts' => $hasConflicts,
            'autoMerged' => $autoMerged,
        ];
    }

    /**
     * Compute detailed three-way diff metadata including `masked`, `editable`, and `suggested`.
     * Masked (`redacted`/`encrypted`/`sensitive`) field values are NEVER returned in the payload.
     *
     * @param  array<string, mixed>  $mine
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $authContext
     * @return list<array{
     *     path: string,
     *     label: string,
     *     status: 'conflict'|'same_change'|'theirs_only'|'mine_only',
     *     base: mixed,
     *     mine: mixed,
     *     theirs: mixed,
     *     masked: bool,
     *     editable: bool,
     *     suggested: 'mine'|'theirs'|null,
     * }>
     */
    public function diffDetailed(
        AbstractForm $form,
        Model $fresh,
        array $mine,
        array $base,
        array $authContext = [],
    ): array {
        $nodes = $form->schema();
        $serializer = $this->resolveSerializer();
        $effectiveAuth = ['form' => $form, 'record' => $fresh, ...$authContext];
        $theirsState = $serializer->hydrateRecordStateFromNodes($nodes, $fresh, $effectiveAuth);

        $fieldMeta = [];
        $this->collectFieldMeta($nodes, $effectiveAuth, false, false, null, $fieldMeta);

        $results = [];

        foreach ($fieldMeta as $path => $meta) {
            if (! $meta['visible']) {
                continue;
            }

            $baseVal = PathResolver::get($base, $path);
            $mineVal = PathResolver::get($mine, $path);
            $theirsVal = PathResolver::get($theirsState, $path);

            $mineChanged = ! $this->valuesEqual($baseVal, $mineVal);
            $theirsChanged = ! $this->valuesEqual($baseVal, $theirsVal);

            if (! $mineChanged && ! $theirsChanged) {
                continue;
            }

            $sameChange = $mineChanged && $theirsChanged && $this->valuesEqual($mineVal, $theirsVal);

            /** @var 'conflict'|'same_change'|'theirs_only'|'mine_only' $status */
            $status = match (true) {
                $sameChange => 'same_change',
                $mineChanged && ! $theirsChanged => 'mine_only',
                ! $mineChanged && $theirsChanged => 'theirs_only',
                default => 'conflict',
            };

            /** @var 'mine'|'theirs'|null $suggested */
            $suggested = match (true) {
                ! $meta['canEdit'] => 'theirs',
                $status === 'mine_only' => 'mine',
                $status === 'theirs_only', $status === 'same_change' => 'theirs',
                default => null,
            };

            $masked = $meta['masked'];

            $results[] = [
                'path' => $path,
                'label' => $meta['label'],
                'status' => $status,
                'base' => $masked ? null : $this->summarizeIfRepeater($baseVal, $meta['isRepeater']),
                'mine' => $masked ? null : $this->summarizeIfRepeater($mineVal, $meta['isRepeater']),
                'theirs' => $masked ? null : $this->summarizeIfRepeater($theirsVal, $meta['isRepeater']),
                'masked' => $masked,
                'editable' => $meta['editable'] && ! $masked,
                'suggested' => $suggested,
            ];
        }

        return $results;
    }

    /**
     * Apply the resolution map (`'mine'` | `'theirs'`) over `$mine` before validation.
     *
     * Fields with `canEdit(false)` are always forced to `theirs` regardless of `$resolution`.
     * Unknown paths outside the visible schema are rejected with `InvalidArgumentException`.
     *
     * @param  array<string, mixed>  $mine
     * @param  array<string, 'mine'|'theirs'>  $resolution
     * @param  array<string, mixed>  $authContext
     * @return array<string, mixed>
     */
    public function apply(
        AbstractForm $form,
        Model $fresh,
        array $mine,
        array $resolution,
        array $authContext = [],
    ): array {
        $nodes = $form->schema();
        $serializer = $this->resolveSerializer();
        $effectiveAuth = ['form' => $form, 'record' => $fresh, ...$authContext];
        $theirsState = $serializer->hydrateRecordStateFromNodes($nodes, $fresh, $effectiveAuth);

        $fieldMeta = [];
        $this->collectFieldMeta($nodes, $effectiveAuth, false, false, null, $fieldMeta);

        foreach (array_keys($resolution) as $path) {
            if (! isset($fieldMeta[$path]) || ! $fieldMeta[$path]['visible']) {
                throw new InvalidArgumentException("Resolution map contains unknown or unauthorized path [{$path}].");
            }
        }

        $merged = $mine;

        foreach ($fieldMeta as $path => $meta) {
            if (! $meta['visible']) {
                continue;
            }

            // Force non-editable fields to server-authoritative theirs state regardless of client resolution map.
            if (! $meta['canEdit']) {
                $this->assignOrForget($merged, $theirsState, $path);

                continue;
            }

            if (! array_key_exists($path, $resolution)) {
                continue;
            }

            $choice = $resolution[$path];
            if ($choice === 'theirs') {
                $this->assignOrForget($merged, $theirsState, $path);
            } elseif ($choice !== 'mine') {
                throw new InvalidArgumentException("Invalid conflict resolution choice [{$choice}] for path [{$path}].");
            }
        }

        return $merged;
    }

    /**
     * Resolve base snapshot from `form_revisions` when available and permitted, falling back to client base.
     *
     * @param  array<string, mixed>  $clientBase
     * @return array{base: array<string, mixed>, source: 'revision'|'client'}
     */
    public function resolveBase(
        AbstractForm $form,
        Model $fresh,
        ?string $expectedLockHash,
        array $clientBase,
        BaseSource $strategy = BaseSource::RevisionThenClient,
    ): array {
        if ($strategy === BaseSource::Client) {
            return ['base' => $clientBase, 'source' => 'client'];
        }

        $revisionSnapshot = $this->findRevisionSnapshot($form->id(), $fresh, $expectedLockHash);
        if ($revisionSnapshot !== null) {
            return ['base' => $revisionSnapshot, 'source' => 'revision'];
        }

        if ($strategy === BaseSource::Revision) {
            return ['base' => [], 'source' => 'revision'];
        }

        return ['base' => $clientBase, 'source' => 'client'];
    }

    /**
     * Issue a conflict resolution token bound to the fresh record lock hash while preserving
     * original `authHash`, `ownerKey`, and `idempotencyKey` (`purpose: 'form'` only).
     */
    public function issueResolutionToken(
        ContextTokenPayload $original,
        Model $fresh,
        Request $request,
        int $ttlMinutes = 15,
    ): string {
        if ($original->purpose === 'preview') {
            throw new InvalidContextTokenException(
                'Preview tokens are read-only and cannot access this endpoint.',
                errorCode: FormErrorCode::PreviewTokenReadOnly->value,
                statusCode: 403,
            );
        }

        if ($original->purpose !== 'form') {
            throw new InvalidContextTokenException('Only form tokens may mint a conflict resolution token.');
        }

        if ($original->authHash !== null && $original->authHash !== '') {
            $currentAuthHash = ContextSigner::computeAuthHash($request);
            if (! hash_equals($original->authHash, $currentAuthHash)) {
                throw new InvalidContextTokenException('The form context token does not match the current user.');
            }
        }

        $now = Carbon::now()->getTimestamp();
        $ttl = max(1, min(60, $ttlMinutes));
        $freshLockHash = OptimisticLockGuard::computeHash($fresh);

        return ContextSigner::issue(new ContextTokenPayload(
            v: 1,
            purpose: 'form',
            formClass: $original->formClass,
            formId: $original->formId,
            version: $original->version,
            subjectType: $original->subjectType,
            subjectId: $original->subjectId,
            tenantId: $original->tenantId,
            ownerKey: $original->ownerKey,
            idempotencyKey: $original->idempotencyKey,
            optimisticLockHash: $freshLockHash,
            allowedProviders: $original->allowedProviders,
            allowedUploads: $original->allowedUploads,
            issuedAt: $now,
            expiresAt: $now + ($ttl * 60),
            meta: $original->meta,
            allowedLookups: $original->allowedLookups,
            allowedCreateForms: $original->allowedCreateForms,
            tokenId: $original->tokenId,
            schemaHash: $original->schemaHash,
            tz: $original->tz,
            submissionId: $original->submissionId,
            editGrant: $original->editGrant,
            offlineUntil: $original->offlineUntil,
            offlineMulti: $original->offlineMulti,
            authHash: $original->authHash,
            invitationId: $original->invitationId,
            locked: $original->locked,
            seed: $original->seed,
            attemptId: $original->attemptId,
            vars: $original->vars,
            varsHash: $original->varsHash,
            envelopeId: $original->envelopeId,
            signerId: $original->signerId,
            contentHash: $original->contentHash,
            experiments: $original->experiments,
        ));
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, array{label: string, visible: bool, canEdit: bool, masked: bool, editable: bool, isRepeater: bool}>  $meta
     */
    private function collectFieldMeta(
        array $nodes,
        array $authContext,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        ?string $prefix,
        array &$meta,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);

            if ($node instanceof BlockBuilder) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);
                $meta[$path] = [
                    'label' => $node->getLabel() ?? $node->getName(),
                    'visible' => ! $cannotSee,
                    'canEdit' => ! $cannotSee && ! $cannotEdit,
                    'masked' => false,
                    'editable' => false,
                    'isRepeater' => true,
                ];

                continue;
            }

            if ($node instanceof Repeater) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);
                $masked = $this->hasMaskedChild($node->getChildren());
                $meta[$path] = [
                    'label' => $node->getLabel() ?? $node->getName(),
                    'visible' => ! $cannotSee,
                    'canEdit' => ! $cannotSee && ! $cannotEdit,
                    'masked' => $masked,
                    'editable' => false,
                    'isRepeater' => true,
                ];

                continue;
            }

            if ($node instanceof ContainerContract) {
                $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectFieldMeta($node->getChildren(), $authContext, $cannotSee, $cannotEdit, $nextPrefix, $meta);

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $path = $prefix !== null && $prefix !== ''
                ? CapabilityAllowlistCollector::joinPath($prefix, $node->getName())
                : ($node->getPath() !== '' ? $node->getPath() : $node->getName());
            if ($path === '') {
                continue;
            }

            $cannotEdit = $ancestorCannotEdit || ! CapabilityAllowlistCollector::nodeCanBeEdited($node, $authContext);
            $masked = $node->isRedacted() || $node->isEncrypted() || $node->isSensitive();
            $component = $node->getComponent();
            $label = $node instanceof AbstractField ? $node->getLabel() : $node->getName();

            $meta[$path] = [
                'label' => $label,
                'visible' => ! $cannotSee,
                'canEdit' => ! $cannotSee && ! $cannotEdit,
                'masked' => $masked,
                'editable' => ! $cannotEdit && in_array($component, self::TEXT_EDITABLE_COMPONENTS, true),
                'isRepeater' => false,
            ];
        }
    }

    /**
     * @param  list<NodeContract>  $children
     */
    private function hasMaskedChild(array $children): bool
    {
        foreach ($children as $child) {
            if ($child instanceof FieldContract && ($child->isRedacted() || $child->isEncrypted() || $child->isSensitive())) {
                return true;
            }

            if ($child instanceof ContainerContract && $this->hasMaskedChild($child->getChildren())) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $source
     */
    private function assignOrForget(array &$target, array $source, string $path): void
    {
        if (PathResolver::exists($source, $path)) {
            PathResolver::set($target, $path, PathResolver::get($source, $path));
        } else {
            PathResolver::forget($target, $path);
        }
    }

    private function summarizeIfRepeater(mixed $value, bool $isRepeater): mixed
    {
        if (! $isRepeater || ! is_array($value)) {
            return $value;
        }

        return [
            'rowCount' => count($value),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findRevisionSnapshot(string $formKey, Model $fresh, ?string $expectedLockHash): ?array
    {
        if ($expectedLockHash === null || $expectedLockHash === '') {
            return null;
        }

        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return null;
        }

        if ($container->make('config')->get('form-builder.revisions.enabled', false) !== true) {
            return null;
        }

        $table = $container->make('config')->get('form-builder.revisions.table', 'form_revisions');
        $tableName = is_string($table) && trim($table) !== '' ? trim($table) : 'form_revisions';

        if (! Schema::hasTable($tableName)) {
            return null;
        }

        $rawKey = $fresh->getKey();
        $subjectId = is_int($rawKey) || is_string($rawKey) ? (string) $rawKey : '';
        if ($subjectId === '') {
            return null;
        }

        $rows = DB::table($tableName)
            ->where('form_key', $formKey)
            ->where('subject_type', $fresh->getMorphClass())
            ->where('subject_id', $subjectId)
            ->orderByDesc('id')
            ->limit(25)
            ->get(['snapshot', 'meta']);

        foreach ($rows as $row) {
            $metaRaw = property_exists($row, 'meta') ? $row->meta : null;
            $meta = is_string($metaRaw) ? json_decode($metaRaw, true) : (is_array($metaRaw) ? $metaRaw : null);
            if (! is_array($meta)) {
                continue;
            }

            $lockHash = $meta['optimistic_lock_hash'] ?? ($meta['lock_hash'] ?? null);
            if (! is_string($lockHash) || ! hash_equals($expectedLockHash, $lockHash)) {
                continue;
            }

            $snapRaw = property_exists($row, 'snapshot') ? $row->snapshot : null;
            $snap = is_string($snapRaw) ? json_decode($snapRaw, true) : (is_array($snapRaw) ? $snapRaw : null);
            if (is_array($snap)) {
                /** @var array<string, mixed> $snap */
                return $snap;
            }
        }

        return null;
    }

    private function valuesEqual(mixed $a, mixed $b): bool
    {
        if (is_array($a) && is_array($b)) {
            if (array_is_list($a) !== array_is_list($b) || count($a) !== count($b)) {
                return false;
            }

            if (array_is_list($a)) {
                foreach ($a as $index => $item) {
                    if (! $this->valuesEqual($item, $b[$index])) {
                        return false;
                    }
                }

                return true;
            }

            foreach ($a as $key => $item) {
                if (! array_key_exists($key, $b) || ! $this->valuesEqual($item, $b[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    private function resolveSerializer(): SchemaSerializer
    {
        if ($this->serializer !== null) {
            return $this->serializer;
        }

        $container = $this->resolveContainer();
        if ($container->bound(SchemaSerializer::class)) {
            return $container->make(SchemaSerializer::class);
        }

        return new SchemaSerializer($container);
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
