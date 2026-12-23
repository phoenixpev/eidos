<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Destinations\AttemptOutcome;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit row for a single HTTP attempt against a destination delivery.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $delivery_id
 * @property int $attempt_number
 * @property CarbonImmutable $started_at
 * @property int $duration_ms
 * @property AttemptOutcome $outcome
 * @property int|null $http_status
 * @property string|null $error_code
 * @property string|null $error_message
 * @property int|null $retry_after_seconds
 * @property array<string, string>|null $response_headers
 * @property string|null $response_excerpt
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read FormWebhookDelivery|null $delivery
 */
final class FormWebhookDeliveryAttempt extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_webhook_delivery_attempts';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'delivery_id',
        'attempt_number',
        'started_at',
        'duration_ms',
        'outcome',
        'http_status',
        'error_code',
        'error_message',
        'retry_after_seconds',
        'response_headers',
        'response_excerpt',
    ];

    /** @var list<string> */
    protected $hidden = [
        'response_excerpt',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'duration_ms' => 0,
    ];

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.integrations.tables.attempts', self::DEFAULT_TABLE);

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
     * @return BelongsTo<FormWebhookDelivery, $this>
     */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(FormWebhookDelivery::class, 'delivery_id');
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
            'attempt_number' => 'integer',
            'started_at' => 'immutable_datetime',
            'duration_ms' => 'integer',
            'outcome' => AttemptOutcome::class,
            'http_status' => 'integer',
            'retry_after_seconds' => 'integer',
            'response_headers' => 'array',
            'response_excerpt' => 'encrypted',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
