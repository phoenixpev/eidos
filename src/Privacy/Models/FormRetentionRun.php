<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Audit header for a scheduled, CLI, or admin-triggered retention run.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property bool $dry_run
 * @property string $status
 * @property string $triggered_by
 * @property string|null $triggered_by_type
 * @property string|null $triggered_by_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 * @property array<string, array{deleted: int, anonymised: int, fields_purged: int, skipped_hold: int, file_errors: int}> $totals
 * @property string|null $error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $triggeredBy
 * @property-read Collection<int, FormRetentionAction> $actions
 */
final class FormRetentionRun extends Model
{
    use HasUlids;

    protected $table = 'form_retention_runs';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'dry_run',
        'status',
        'triggered_by',
        'triggered_by_type',
        'triggered_by_id',
        'started_at',
        'finished_at',
        'totals',
        'error',
    ];

    public function getTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.privacy.retention.runs_table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_retention_runs';
    }

    /**
     * @return HasMany<FormRetentionAction, $this>
     */
    public function actions(): HasMany
    {
        return $this->hasMany(FormRetentionAction::class, 'run_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function triggeredBy(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForTenant(Builder $query, int|string|null $tenantId): Builder
    {
        $normalized = TenantContext::normalize($tenantId);
        $column = $this->qualifyColumn('tenant_id');

        return $normalized === null
            ? $query->whereNull($column)
            : $query->where($column, $normalized);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dry_run' => 'boolean',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'totals' => 'array',
        ];
    }
}
