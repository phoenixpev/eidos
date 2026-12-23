<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Audit ledger record for AI classification and document-extraction runs.
 *
 * Intentionally carries no foreign key on `submission_id` so E01 storage stays optional.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string|null $field_path
 * @property string $capability
 * @property string $driver
 * @property string|null $model
 * @property string $status
 * @property string|null $error_code
 * @property string $input_hash
 * @property int|null $input_chars
 * @property int|null $input_bytes
 * @property list<string>|null $proposed_paths
 * @property list<string>|null $applied_paths
 * @property float|null $confidence_avg
 * @property int $latency_ms
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property string|null $submission_id
 * @property array<string, mixed>|null $payload
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Model|null $actor
 */
final class FormAiRun extends Model
{
    use HasUlids;

    public const string DEFAULT_TABLE = 'form_ai_runs';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'form_key',
        'field_path',
        'capability',
        'driver',
        'model',
        'status',
        'error_code',
        'input_hash',
        'input_chars',
        'input_bytes',
        'proposed_paths',
        'applied_paths',
        'confidence_avg',
        'latency_ms',
        'actor_type',
        'actor_id',
        'submission_id',
        'payload',
    ];

    /** @var list<string> */
    protected $hidden = [
        'payload',
    ];

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.ai.log.table', self::DEFAULT_TABLE);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_TABLE;
    }

    public function getTable(): string
    {
        if (is_string($this->table) && $this->table !== '') {
            return $this->table;
        }

        return self::configuredTable();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function actor(): MorphTo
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
            'input_chars' => 'integer',
            'input_bytes' => 'integer',
            'proposed_paths' => 'array',
            'applied_paths' => 'array',
            'confidence_avg' => 'float',
            'latency_ms' => 'integer',
            'payload' => 'encrypted:array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
