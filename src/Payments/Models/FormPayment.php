<?php

declare(strict_types=1);

namespace Eidos\Forms\Payments\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Enums\PaymentStatus;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string $form_class
 * @property string $field_path
 * @property string $gateway
 * @property string|null $gateway_intent_id
 * @property PaymentStatus $status
 * @property int $amount
 * @property string $currency
 * @property int $amount_refunded
 * @property string $context_hash
 * @property string|null $draft_id
 * @property string|null $submission_id
 * @property string|null $submission_reference
 * @property CarbonImmutable|null $consumed_at
 * @property string|null $return_to
 * @property string|null $last_error_code
 * @property string|null $last_event_id
 * @property CarbonImmutable|null $last_event_at
 * @property bool $livemode
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormPayment extends Model
{
    use HasUlids;

    public const string DEFAULT_TABLE = 'form_payments';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'id',
        'tenant_id',
        'form_key',
        'form_class',
        'field_path',
        'gateway',
        'gateway_intent_id',
        'status',
        'amount',
        'currency',
        'amount_refunded',
        'context_hash',
        'draft_id',
        'submission_id',
        'submission_reference',
        'consumed_at',
        'return_to',
        'last_error_code',
        'last_event_id',
        'last_event_at',
        'livemode',
        'metadata',
    ];

    /** @var list<string> */
    protected $hidden = [
        'context_hash',
        'return_to',
        'metadata',
    ];

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.payments.tables.payments', self::DEFAULT_TABLE);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_TABLE;
    }

    public function getTable(): string
    {
        return self::configuredTable();
    }

    /**
     * @return HasMany<FormPaymentEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(FormPaymentEvent::class, 'payment_id');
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
            'status' => PaymentStatus::class,
            'amount' => 'integer',
            'amount_refunded' => 'integer',
            'consumed_at' => 'immutable_datetime',
            'last_event_at' => 'immutable_datetime',
            'livemode' => 'boolean',
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
