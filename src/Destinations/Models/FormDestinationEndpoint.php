<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Destinations\EndpointHealthStatus;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Configured destination endpoint instance with encrypted secrets and health state.
 *
 * @property string $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $key
 * @property string $driver
 * @property string $source
 * @property string|null $form_key
 * @property string|null $label
 * @property string|null $connection_id
 * @property array<string, mixed>|null $config
 * @property string|null $url
 * @property string|null $url_host
 * @property string|null $secret
 * @property string|null $previous_secret
 * @property CarbonImmutable|null $previous_secret_expires_at
 * @property bool $enabled
 * @property EndpointHealthStatus $health
 * @property int $consecutive_failures
 * @property CarbonImmutable|null $failing_since
 * @property CarbonImmutable|null $circuit_opened_at
 * @property CarbonImmutable|null $last_success_at
 * @property CarbonImmutable|null $last_failure_at
 * @property CarbonImmutable|null $disabled_at
 * @property string|null $disabled_reason
 * @property int $suppressed_dropped_count
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read FormDestinationConnection|null $connection
 */
final class FormDestinationEndpoint extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_destination_endpoints';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'key',
        'driver',
        'source',
        'form_key',
        'label',
        'connection_id',
        'config',
        'url',
        'url_host',
        'secret',
        'previous_secret',
        'previous_secret_expires_at',
        'enabled',
        'health',
        'consecutive_failures',
        'failing_since',
        'circuit_opened_at',
        'last_success_at',
        'last_failure_at',
        'disabled_at',
        'disabled_reason',
        'suppressed_dropped_count',
    ];

    /** @var list<string> */
    protected $hidden = [
        'url',
        'secret',
        'previous_secret',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'source' => 'config',
        'enabled' => true,
        'health' => 'healthy',
        'consecutive_failures' => 0,
        'suppressed_dropped_count' => 0,
    ];

    protected static function booted(): void
    {
        self::saving(static function (self $model): void {
            $scopeHash = $model->getAttribute('scope_hash');
            if (! is_string($scopeHash) || $scopeHash === '' || $model->isDirty(['tenant_id', 'key'])) {
                $model->scope_hash = ScopeHash::make(
                    TenantContext::normalize($model->tenant_id),
                    'endpoint',
                    $model->key,
                    null,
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

        $configured = $container->make('config')->get('form-builder.integrations.tables.endpoints', self::DEFAULT_TABLE);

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
     * @return BelongsTo<FormDestinationConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(FormDestinationConnection::class, 'connection_id');
    }

    /**
     * @return HasMany<FormWebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(FormWebhookDelivery::class, 'endpoint_id');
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

    public function hasSecretRotationPending(?CarbonImmutable $now = null): bool
    {
        if ($this->previous_secret === null || $this->previous_secret === '' || $this->previous_secret_expires_at === null) {
            return false;
        }

        return $this->previous_secret_expires_at->greaterThan($now ?? CarbonImmutable::now('UTC'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'config' => 'array',
            'url' => 'encrypted',
            'secret' => 'encrypted',
            'previous_secret' => 'encrypted',
            'previous_secret_expires_at' => 'immutable_datetime',
            'enabled' => 'boolean',
            'health' => EndpointHealthStatus::class,
            'consecutive_failures' => 'integer',
            'failing_since' => 'immutable_datetime',
            'circuit_opened_at' => 'immutable_datetime',
            'last_success_at' => 'immutable_datetime',
            'last_failure_at' => 'immutable_datetime',
            'disabled_at' => 'immutable_datetime',
            'suppressed_dropped_count' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
