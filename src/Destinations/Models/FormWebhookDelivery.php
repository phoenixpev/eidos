<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Destinations\DeliveryStatus;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Persisted outbound destination delivery row (covers all E03 outbound drivers).
 *
 * @property string $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $endpoint_id
 * @property string $endpoint_key
 * @property string $driver
 * @property string $form_key
 * @property int|null $form_version
 * @property string|null $submission_id
 * @property string|null $submission_reference
 * @property string $event
 * @property string $idempotency_key
 * @property string|null $replay_of_id
 * @property int $replay_seq
 * @property DeliveryStatus $status
 * @property int $attempt_count
 * @property int $max_attempts
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $last_attempt_at
 * @property CarbonImmutable|null $completed_at
 * @property int|null $last_http_status
 * @property int|null $last_latency_ms
 * @property string|null $last_error_code
 * @property string|null $last_error_message
 * @property string|null $external_id
 * @property bool $outcome_uncertain
 * @property string $request_method
 * @property string $request_target
 * @property array<string, mixed>|null $request_headers
 * @property string|null $request_body
 * @property string $request_body_sha256
 * @property int $payload_bytes
 * @property string $triggered_by
 * @property string|null $triggered_by_type
 * @property string|null $triggered_by_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read FormDestinationEndpoint|null $endpoint
 * @property-read FormWebhookDelivery|null $replayOf
 * @property-read Model|null $triggeredBy
 */
final class FormWebhookDelivery extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_webhook_deliveries';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'endpoint_id',
        'endpoint_key',
        'driver',
        'form_key',
        'form_version',
        'submission_id',
        'submission_reference',
        'event',
        'idempotency_key',
        'replay_of_id',
        'replay_seq',
        'status',
        'attempt_count',
        'max_attempts',
        'next_attempt_at',
        'last_attempt_at',
        'completed_at',
        'last_http_status',
        'last_latency_ms',
        'last_error_code',
        'last_error_message',
        'external_id',
        'outcome_uncertain',
        'request_method',
        'request_target',
        'request_headers',
        'request_body',
        'request_body_sha256',
        'payload_bytes',
        'triggered_by',
        'triggered_by_type',
        'triggered_by_id',
    ];

    /** @var list<string> */
    protected $hidden = [
        'request_body',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'replay_seq' => 0,
        'status' => 'pending',
        'attempt_count' => 0,
        'max_attempts' => 8,
        'outcome_uncertain' => false,
        'request_method' => 'POST',
        'payload_bytes' => 0,
        'triggered_by' => 'system',
    ];

    protected static function booted(): void
    {
        self::saving(static function (self $model): void {
            $scopeHash = $model->getAttribute('scope_hash');
            if (! is_string($scopeHash) || $scopeHash === '' || $model->isDirty(['tenant_id', 'endpoint_id', 'idempotency_key', 'replay_seq'])) {
                $model->scope_hash = ScopeHash::make(
                    TenantContext::normalize($model->tenant_id),
                    $model->endpoint_id,
                    $model->idempotency_key,
                    (string) $model->replay_seq,
                );
            }
        });
    }

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.integrations.tables.deliveries', self::DEFAULT_TABLE);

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
     * @return BelongsTo<FormDestinationEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(FormDestinationEndpoint::class, 'endpoint_id');
    }

    /**
     * @return HasMany<FormWebhookDeliveryAttempt, $this>
     */
    public function attempts(): HasMany
    {
        return $this->hasMany(FormWebhookDeliveryAttempt::class, 'delivery_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function replayOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replay_of_id');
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
            'form_version' => 'integer',
            'replay_seq' => 'integer',
            'status' => DeliveryStatus::class,
            'attempt_count' => 'integer',
            'max_attempts' => 'integer',
            'next_attempt_at' => 'immutable_datetime',
            'last_attempt_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'last_http_status' => 'integer',
            'last_latency_ms' => 'integer',
            'outcome_uncertain' => 'boolean',
            'request_headers' => 'array',
            'request_body' => 'encrypted',
            'payload_bytes' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
