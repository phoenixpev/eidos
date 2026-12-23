<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Canonical persisted record of a form submission.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $reference
 * @property string $form_key
 * @property string|null $form_class
 * @property int $form_version
 * @property string $schema_hash
 * @property string $status
 * @property string $processing_status
 * @property string|null $workflow
 * @property string|null $workflow_stage
 * @property int $workflow_round
 * @property array<string, mixed>|null $workflow_state
 * @property CarbonImmutable|null $stage_entered_at
 * @property CarbonImmutable|null $stage_due_at
 * @property CarbonImmutable|null $sla_breached_at
 * @property CarbonImmutable|null $closed_at
 * @property string|null $submitter_type
 * @property string|null $submitter_id
 * @property string|null $guest_email
 * @property string|null $guest_email_hash
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property array<string, mixed>|null $payload
 * @property array<string, mixed>|null $display_snapshot
 * @property array<string, mixed>|null $index_data
 * @property string|null $search_text
 * @property string|null $locale
 * @property string|null $idempotency_key
 * @property array<string, mixed>|null $meta
 * @property CarbonImmutable|null $release_at
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $processed_at
 * @property CarbonImmutable|null $editable_until
 * @property int $edit_token_version
 * @property int $edit_count
 * @property CarbonImmutable|null $last_edited_at
 * @property int $lock_version
 * @property bool $transient
 * @property CarbonImmutable|null $anonymised_at
 * @property CarbonImmutable|null $retention_due_at
 * @property list<string>|null $privacy_purged_fields
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Model|null $submitter
 * @property-read Model|null $subject
 * @property-read FormSchemaVersion|null $schemaVersion
 * @property-read Collection<int, FormSubmissionTransition> $transitions
 * @property-read Collection<int, FormSubmissionApproval> $approvals
 */
final class FormSubmission extends Model
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    use HasUlids;
    use SoftDeletes;

    protected $table = 'form_submissions';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'reference',
        'form_key',
        'form_class',
        'form_version',
        'schema_hash',
        'status',
        'processing_status',
        'workflow',
        'workflow_stage',
        'workflow_round',
        'workflow_state',
        'stage_entered_at',
        'stage_due_at',
        'sla_breached_at',
        'closed_at',
        'submitter_type',
        'submitter_id',
        'guest_email',
        'guest_email_hash',
        'subject_type',
        'subject_id',
        'payload',
        'display_snapshot',
        'index_data',
        'search_text',
        'locale',
        'idempotency_key',
        'meta',
        'release_at',
        'submitted_at',
        'processed_at',
        'editable_until',
        'edit_token_version',
        'edit_count',
        'last_edited_at',
        'lock_version',
        'transient',
        'anonymised_at',
        'retention_due_at',
        'privacy_purged_fields',
    ];

    /** @var list<string> */
    protected $hidden = [
        'payload',
        'display_snapshot',
        'guest_email',
        'guest_email_hash',
        'idempotency_key',
    ];

    protected static function booted(): void
    {
        self::addGlobalScope('non_transient', static function (Builder $builder): void {
            $builder->where($builder->getModel()->qualifyColumn('transient'), false);
        });

        self::addGlobalScope('tenant', static function (Builder $builder): void {
            $container = IlluminateContainer::getInstance();
            $tenantContext = $container->bound(TenantContext::class)
                ? $container->make(TenantContext::class)
                : new TenantContext($container);

            $tenantId = $tenantContext->resolveNormalized(enforceStrict: false);
            $column = $builder->getModel()->qualifyColumn('tenant_id');

            if ($tenantId !== null) {
                $builder->where($column, $tenantId);

                return;
            }

            if (self::isTenancyConfigured($container, $tenantContext)) {
                $builder->whereNull($column);
            }
        });
    }

    public function getTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.submissions.table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_submissions';
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function submitter(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<FormSchemaVersion, $this>
     */
    public function schemaVersion(): BelongsTo
    {
        return $this->belongsTo(FormSchemaVersion::class, 'schema_hash', 'schema_hash');
    }

    /**
     * @return HasMany<FormSubmissionTransition, $this>
     */
    public function transitions(): HasMany
    {
        return $this->hasMany(FormSubmissionTransition::class, 'submission_id');
    }

    /**
     * @return HasMany<FormSubmissionApproval, $this>
     */
    public function approvals(): HasMany
    {
        return $this->hasMany(FormSubmissionApproval::class, 'submission_id');
    }

    /**
     * Resolve the originating form instance from the service container.
     *
     * @throws RuntimeException
     */
    public function form(): AbstractForm
    {
        $formClass = $this->form_class;
        if (! is_string($formClass) || $formClass === '' || ! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            $label = is_string($formClass) && $formClass !== '' ? $formClass : '(null)';

            throw new RuntimeException("Form class [{$label}] is missing or does not extend ".AbstractForm::class.'.');
        }

        $instance = IlluminateContainer::getInstance()->make($formClass);
        if (! $instance instanceof AbstractForm) {
            throw new RuntimeException("Unable to resolve form class [{$formClass}].");
        }

        return $instance;
    }

    /**
     * Return decrypted submission values pruned by the form's `canSee` rules for `$viewer`.
     *
     * @return array<string, mixed>
     */
    public function values(?Authenticatable $viewer = null): array
    {
        $rawPayload = $this->getAttribute('payload');
        if (! is_array($rawPayload)) {
            return [];
        }

        /** @var array<string, mixed> $payload */
        $payload = $rawPayload;

        if ($this->form_class === null || $this->form_class === '') {
            $container = IlluminateContainer::getInstance();
            if (! $container->bound(FormBuilderRegistry::class)) {
                return [];
            }

            $registry = $container->make(FormBuilderRegistry::class);
            if ($this->form_key === '' || ! $registry->hasForm($this->form_key)) {
                return [];
            }

            $form = $registry->resolve($this->form_key);
        } elseif (! class_exists($this->form_class) || ! is_subclass_of($this->form_class, AbstractForm::class)) {
            // Fail closed when the form definition containing canSee policies is missing.
            return [];
        } else {
            $form = $this->form();
        }

        $authContext = [
            'user' => $viewer,
            'record' => null,
            'form' => $form,
            'request' => null,
        ];

        $this->pruneUnauthorizedValues(
            nodes: $form->resolvedSchema(),
            authContext: $authContext,
            values: $payload,
            prefix: null,
            ancestorCannotSee: false,
        );

        return $payload;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithTransient(Builder $query): Builder
    {
        return $query->withoutGlobalScope('non_transient');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithoutTenantScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope('tenant');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForTenant(Builder $query, int|string|null $tenantId): Builder
    {
        $normalized = TenantContext::normalize($tenantId);
        $column = $this->qualifyColumn('tenant_id');

        $query->withoutGlobalScope('tenant');

        return $normalized === null
            ? $query->whereNull($column)
            : $query->where($column, $normalized);
    }

    /**
     * @return Factory<self>
     */
    protected static function newFactory(): Factory
    {
        $factoryClass = 'Eidos\\Forms\\Database\\Factories\\FormSubmissionFactory';

        if (! class_exists($factoryClass)) {
            $path = dirname(__DIR__, 2).'/database/factories/FormSubmissionFactory.php';
            if (is_file($path)) {
                require_once $path;
            }
        }

        if (! is_subclass_of($factoryClass, Factory::class)) {
            throw new RuntimeException('Unable to load FormSubmissionFactory.');
        }

        /** @var Factory<self> $factory */
        $factory = $factoryClass::new();

        return $factory;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'form_version' => 'integer',
            'workflow_round' => 'integer',
            'workflow_state' => 'array',
            'stage_entered_at' => 'immutable_datetime',
            'stage_due_at' => 'immutable_datetime',
            'sla_breached_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'guest_email' => 'encrypted',
            'payload' => 'encrypted:array',
            'display_snapshot' => 'encrypted:array',
            'index_data' => 'array',
            'meta' => 'array',
            'release_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
            'editable_until' => 'immutable_datetime',
            'edit_token_version' => 'integer',
            'edit_count' => 'integer',
            'last_edited_at' => 'immutable_datetime',
            'lock_version' => 'integer',
            'transient' => 'boolean',
            'anonymised_at' => 'immutable_datetime',
            'retention_due_at' => 'immutable_datetime',
            'privacy_purged_fields' => 'array',
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>  $values
     */
    private function pruneUnauthorizedValues(
        array $nodes,
        array $authContext,
        array &$values,
        ?string $prefix,
        bool $ancestorCannotSee,
    ): void {
        foreach ($nodes as $node) {
            $cannotSee = $ancestorCannotSee || ! CapabilityAllowlistCollector::nodeCanBeSeen($node, $authContext);

            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($cannotSee) {
                    if (str_contains($containerPath, '*')) {
                        $values = PathResolver::forgetAtPaths($values, [$containerPath]);
                    } else {
                        PathResolver::forget($values, $containerPath);
                    }

                    continue;
                }

                $rows = PathResolver::get($values, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $typeKey = $node->getTypeKey();
                $dataKey = $node->getDataKey();

                foreach ($rows as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $rowType = $row[$typeKey] ?? null;
                    if (! is_string($rowType)) {
                        continue;
                    }

                    $block = $node->getBlock($rowType);
                    if ($block === null) {
                        continue;
                    }

                    if (! $block->canBeSeen($authContext)) {
                        unset($rows[$rowIndex]);

                        continue;
                    }

                    $rowData = $row[$dataKey] ?? null;
                    if (is_array($rowData)) {
                        /** @var array<string, mixed> $rowData */
                        $this->pruneUnauthorizedValues(
                            nodes: $block->getSchema(),
                            authContext: $authContext,
                            values: $rowData,
                            prefix: null,
                            ancestorCannotSee: false,
                        );
                        $row[$dataKey] = $rowData;
                        $rows[$rowIndex] = $row;
                    }
                }

                PathResolver::set($values, $containerPath, array_values($rows));

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($cannotSee) {
                    if (str_contains($containerPath, '*')) {
                        $values = PathResolver::forgetAtPaths($values, [$containerPath]);
                    } else {
                        PathResolver::forget($values, $containerPath);
                    }

                    continue;
                }

                $rows = PathResolver::get($values, $containerPath);
                if (! is_array($rows)) {
                    continue;
                }

                $repeaterChildren = [...$node->getChildren(), ...$node->getPivotSchema()];

                foreach ($rows as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    /** @var array<string, mixed> $row */
                    $this->pruneUnauthorizedValues(
                        nodes: $repeaterChildren,
                        authContext: $authContext,
                        values: $row,
                        prefix: null,
                        ancestorCannotSee: false,
                    );
                    $rows[$rowIndex] = $row;
                }

                PathResolver::set($values, $containerPath, $rows);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->pruneUnauthorizedValues(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    values: $values,
                    prefix: $nextPrefix,
                    ancestorCannotSee: $cannotSee,
                );

                continue;
            }

            if (! $node instanceof FieldContract || ! $cannotSee) {
                continue;
            }

            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            if (str_contains($path, '*')) {
                $values = PathResolver::forgetAtPaths($values, [$path]);
            } else {
                PathResolver::forget($values, $path);
            }
        }
    }

    private static function isTenancyConfigured(Container $container, TenantContext $tenantContext): bool
    {
        if ($tenantContext->isStrict()) {
            return true;
        }

        if ($container->bound(FormBuilderRegistry::class) && $container->make(FormBuilderRegistry::class)->getTenantResolverCallback() !== null) {
            return true;
        }

        if ($container->bound(TenantResolverContract::class)) {
            return ! ($container->make(TenantResolverContract::class) instanceof NullTenantResolver);
        }

        if ($container->bound('config')) {
            $resolverClass = $container->make('config')->get('form-builder.tenancy.resolver');
            if (is_string($resolverClass) && $resolverClass !== '' && $resolverClass !== NullTenantResolver::class) {
                return true;
            }
        }

        return false;
    }
}
