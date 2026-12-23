<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Models;

use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Per-chunk audit record of retention actions containing primary keys only (zero PII).
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $run_id
 * @property string $resource
 * @property string|null $form_key
 * @property string $action
 * @property string $policy_source
 * @property string $policy_key
 * @property list<string>|null $field_paths
 * @property int $record_count
 * @property list<string> $record_ids
 * @property int $files_deleted
 * @property int $file_errors
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read FormRetentionRun $run
 */
final class FormRetentionAction extends Model
{
    use HasUlids;

    protected $table = 'form_retention_actions';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'run_id',
        'resource',
        'form_key',
        'action',
        'policy_source',
        'policy_key',
        'field_paths',
        'record_count',
        'record_ids',
        'files_deleted',
        'file_errors',
    ];

    public function getTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.privacy.retention.actions_table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_retention_actions';
    }

    /**
     * @return BelongsTo<FormRetentionRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(FormRetentionRun::class, 'run_id');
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
            'field_paths' => 'array',
            'record_count' => 'integer',
            'record_ids' => 'array',
            'files_deleted' => 'integer',
            'file_errors' => 'integer',
        ];
    }
}
