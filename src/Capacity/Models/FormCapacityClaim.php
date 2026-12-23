<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity\Models;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property int $pool_id
 * @property string $option_value
 * @property string $claimant_type
 * @property string $claimant_ref
 * @property string|null $submission_id
 * @property string $status
 * @property bool|null $active
 * @property int $quantity
 * @property string|null $hold_token
 * @property CarbonImmutable|null $expires_at
 * @property int|null $waitlist_position
 * @property CarbonImmutable|null $released_at
 * @property string|null $release_reason
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read FormCapacityPool|null $pool
 */
final class FormCapacityClaim extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_capacity_claims';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'pool_id',
        'option_value',
        'claimant_type',
        'claimant_ref',
        'submission_id',
        'status',
        'active',
        'quantity',
        'hold_token',
        'expires_at',
        'waitlist_position',
        'released_at',
        'release_reason',
    ];

    /** @var list<string> */
    protected $hidden = [
        'hold_token',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'quantity' => 1,
    ];

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.capacity.claims_table', self::DEFAULT_TABLE);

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
            'pool_id' => 'integer',
            'active' => 'boolean',
            'quantity' => 'integer',
            'waitlist_position' => 'integer',
            'expires_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<FormCapacityPool, $this>
     */
    public function pool(): BelongsTo
    {
        return $this->belongsTo(FormCapacityPool::class, 'pool_id');
    }
}
