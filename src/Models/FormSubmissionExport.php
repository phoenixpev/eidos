<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Tracks queued and completed submission export artifacts.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string $requested_by_type
 * @property string $requested_by_id
 * @property string $format
 * @property array<string, mixed>|null $filters
 * @property list<array{key: string, label: string, path?: string|null, redacted?: bool, encrypted?: bool}>|null $columns
 * @property array<string, mixed>|null $options
 * @property string $status
 * @property int|null $row_count
 * @property int|null $byte_size
 * @property string|null $disk
 * @property string|null $path
 * @property string|null $error
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $requestedBy
 */
final class FormSubmissionExport extends Model
{
    use HasUlids;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_EXPIRED = 'expired';

    protected $table = 'form_submission_exports';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'form_key',
        'requested_by_type',
        'requested_by_id',
        'format',
        'filters',
        'columns',
        'options',
        'status',
        'row_count',
        'byte_size',
        'disk',
        'path',
        'error',
        'expires_at',
        'completed_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'path',
    ];

    protected static function booted(): void
    {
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
            $configured = $container->make('config')->get('form-builder.submissions.exports_table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_submission_exports';
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function requestedBy(): MorphTo
    {
        return $this->morphTo('requested_by');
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

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        if ($this->status === self::STATUS_EXPIRED) {
            return true;
        }

        if ($this->expires_at === null) {
            return false;
        }

        return $this->expires_at->lessThanOrEqualTo($now ?? CarbonImmutable::now('UTC'));
    }

    /**
     * @return array{
     *     id: string,
     *     status: string,
     *     format: string,
     *     rowCount: int|null,
     *     byteSize: int|null,
     *     downloadUrl: string|null,
     *     error: string|null,
     *     expiresAt: string|null,
     *     completedAt: string|null,
     * }
     */
    public function toStatusArray(?string $downloadUrl = null): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'format' => $this->format,
            'rowCount' => $this->row_count,
            'byteSize' => $this->byte_size,
            'downloadUrl' => $downloadUrl,
            'error' => $this->error,
            'expiresAt' => $this->expires_at?->toIso8601String(),
            'completedAt' => $this->completed_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'columns' => 'array',
            'options' => 'array',
            'row_count' => 'integer',
            'byte_size' => 'integer',
            'expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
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
