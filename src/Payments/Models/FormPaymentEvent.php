<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $gateway
 * @property string $event_id
 * @property string $type
 * @property string|null $payment_id
 * @property array<string, mixed>|null $payload
 * @property CarbonImmutable|null $processed_at
 * @property string|null $error
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormPaymentEvent extends Model
{
    use HasUlids;

    public const string DEFAULT_TABLE = 'form_payment_events';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'tenant_id',
        'gateway',
        'event_id',
        'type',
        'payment_id',
        'payload',
        'processed_at',
        'error',
    ];

    /** @var list<string> */
    protected $hidden = [
        'payload',
        'error',
    ];

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.payments.tables.events', self::DEFAULT_TABLE);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_TABLE;
    }

    public function getTable(): string
    {
        return self::configuredTable();
    }

    /**
     * @return BelongsTo<FormPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(FormPayment::class, 'payment_id');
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
            'payload' => 'encrypted:array',
            'processed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
