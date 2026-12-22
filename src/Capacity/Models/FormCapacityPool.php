<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\ScopeHash;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $pool_key
 * @property string $option_value
 * @property int|null $capacity
 * @property int $confirmed_count
 * @property int $held_count
 * @property int $waitlist_count
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormCapacityPool extends Model
{
    public const DEFAULT_TABLE = 'form_capacity_pools';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'pool_key',
        'option_value',
        'capacity',
        'confirmed_count',
        'held_count',
        'waitlist_count',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'confirmed_count' => 0,
        'held_count' => 0,
        'waitlist_count' => 0,
    ];

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.capacity.pools_table', self::DEFAULT_TABLE);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_TABLE;
    }

    public function getTable(): string
    {
        return self::configuredTable();
    }

    public function getConnectionName(): ?string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.capacity.connection');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return parent::getConnectionName();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'confirmed_count' => 'integer',
            'held_count' => 'integer',
            'waitlist_count' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        self::saving(static function (self $pool): void {
            $rawHash = $pool->getAttributes()['scope_hash'] ?? null;
            if (! is_string($rawHash) || $rawHash === '' || $pool->isDirty(['tenant_id', 'pool_key', 'option_value'])) {
                $pool->scope_hash = ScopeHash::make(
                    $pool->tenant_id,
                    'capacity_pool',
                    $pool->pool_key,
                    $pool->option_value,
                );
            }
        });
    }

    /**
     * @return HasMany<FormCapacityClaim, $this>
     */
    public function claims(): HasMany
    {
        return $this->hasMany(FormCapacityClaim::class, 'pool_id');
    }
}
