<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Reusable provider credentials referenced by one or more destination endpoints.
 *
 * @property string $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $key
 * @property string $driver
 * @property string $source
 * @property string|null $label
 * @property string $auth_type
 * @property array<string, mixed>|null $credentials
 * @property string|null $access_token
 * @property string|null $refresh_token
 * @property CarbonImmutable|null $token_expires_at
 * @property list<string>|null $scopes
 * @property array<string, mixed>|null $meta
 * @property string $status
 * @property string|null $last_error_code
 * @property string|null $connected_by_type
 * @property string|null $connected_by_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Model|null $connectedBy
 */
final class FormDestinationConnection extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_destination_connections';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'key',
        'driver',
        'source',
        'label',
        'auth_type',
        'credentials',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'scopes',
        'meta',
        'status',
        'last_error_code',
        'connected_by_type',
        'connected_by_id',
    ];

    /** @var list<string> */
    protected $hidden = [
        'credentials',
        'access_token',
        'refresh_token',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'source' => 'database',
        'status' => 'active',
    ];

    protected static function booted(): void
    {
        self::saving(static function (self $model): void {
            $scopeHash = $model->getAttribute('scope_hash');
            if (! is_string($scopeHash) || $scopeHash === '' || $model->isDirty(['tenant_id', 'key'])) {
                $model->scope_hash = ScopeHash::make(
                    TenantContext::normalize($model->tenant_id),
                    'connection',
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

        $configured = $container->make('config')->get('form-builder.integrations.tables.connections', self::DEFAULT_TABLE);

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
     * @return HasMany<FormDestinationEndpoint, $this>
     */
    public function endpoints(): HasMany
    {
        return $this->hasMany(FormDestinationEndpoint::class, 'connection_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function connectedBy(): MorphTo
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

    public function isTokenExpired(int $leewaySeconds = 60): bool
    {
        if ($this->access_token === null || $this->access_token === '') {
            return true;
        }

        if ($this->token_expires_at === null) {
            return false;
        }

        return $this->token_expires_at->lessThanOrEqualTo(CarbonImmutable::now('UTC')->addSeconds(max(0, $leewaySeconds)));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'immutable_datetime',
            'scopes' => 'array',
            'meta' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
