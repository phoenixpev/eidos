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

/**
 * Durable submission idempotency record with encrypted JSON replay payload.
 *
 * @property string $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string $idempotency_key
 * @property string|null $token_id
 * @property string $owner_key
 * @property string $fingerprint
 * @property string $status
 * @property int|null $response_status
 * @property array<string, mixed>|null $response_body
 * @property string|null $submission_id
 * @property string $source
 * @property string|null $client_item_id
 * @property CarbonImmutable|null $client_captured_at
 * @property CarbonImmutable|null $locked_until
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormIdempotencyRecord extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_idempotency_records';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'form_key',
        'idempotency_key',
        'token_id',
        'owner_key',
        'fingerprint',
        'status',
        'response_status',
        'response_body',
        'submission_id',
        'source',
        'client_item_id',
        'client_captured_at',
        'locked_until',
        'expires_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'response_body',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'source' => 'online',
    ];

    protected static function booted(): void
    {
        self::saving(static function (self $model): void {
            $scopeHash = $model->getAttribute('scope_hash');
            if (! is_string($scopeHash) || $scopeHash === '' || $model->isDirty(['tenant_id', 'form_key', 'idempotency_key'])) {
                $model->scope_hash = ScopeHash::make(
                    TenantContext::normalize($model->tenant_id),
                    $model->form_key,
                    $model->idempotency_key,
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

        $configured = $container->make('config')->get('form-builder.security.idempotency_table', self::DEFAULT_TABLE);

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
            'response_status' => 'integer',
            'response_body' => 'encrypted:array',
            'client_captured_at' => 'immutable_datetime',
            'locked_until' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
