<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only HKDF-HMAC-SHA256 hash-chained signing audit event.
 *
 * Updates are unconditionally rejected to preserve cryptographic chain integrity.
 *
 * @property int $id
 * @property string|null $tenant_id
 * @property string $envelope_id
 * @property string|null $signer_id
 * @property string $type
 * @property string|null $actor_label
 * @property string|null $ip
 * @property string|null $user_agent
 * @property array<string, mixed>|null $meta
 * @property string|null $prev_hash
 * @property string $hash
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read FormSigningEnvelope|null $envelope
 * @property-read FormSigningSigner|null $signer
 */
final class FormSigningEvent extends Model
{
    public const string DEFAULT_TABLE = 'form_signing_events';

    public const string TYPE_CREATED = 'created';

    public const string TYPE_SENT = 'sent';

    public const string TYPE_NOTIFIED = 'notified';

    public const string TYPE_VIEWED = 'viewed';

    public const string TYPE_CONSENTED = 'consented';

    public const string TYPE_SIGNED = 'signed';

    public const string TYPE_DECLINED = 'declined';

    public const string TYPE_REMINDED = 'reminded';

    public const string TYPE_REASSIGNED = 'reassigned';

    public const string TYPE_VOIDED = 'voided';

    public const string TYPE_EXPIRED = 'expired';

    public const string TYPE_COMPLETED = 'completed';

    public const string TYPE_CERTIFICATE_GENERATED = 'certificate_generated';

    /** @var list<string> */
    public const array ALL_TYPES = [
        self::TYPE_CREATED,
        self::TYPE_SENT,
        self::TYPE_NOTIFIED,
        self::TYPE_VIEWED,
        self::TYPE_CONSENTED,
        self::TYPE_SIGNED,
        self::TYPE_DECLINED,
        self::TYPE_REMINDED,
        self::TYPE_REASSIGNED,
        self::TYPE_VOIDED,
        self::TYPE_EXPIRED,
        self::TYPE_COMPLETED,
        self::TYPE_CERTIFICATE_GENERATED,
    ];

    public $incrementing = true;

    protected $keyType = 'int';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'envelope_id',
        'signer_id',
        'type',
        'actor_label',
        'ip',
        'user_agent',
        'meta',
        'prev_hash',
        'hash',
    ];

    /** @var list<string> */
    protected $hidden = [
        'ip',
    ];

    protected static function booted(): void
    {
        self::updating(static function (): never {
            throw new LogicException('Signing audit events are append-only and cannot be modified.');
        });

        self::addGlobalScope('tenant', static function (Builder $builder): void {
            $container = IlluminateContainer::getInstance();
            $tenantContext = $container->bound(TenantContext::class)
                ? $container->make(TenantContext::class)
                : new TenantContext($container);

            $tenantId = $tenantContext->resolveNormalized(enforceStrict: false);
            $column = $builder->getModel()->qualifyColumn('tenant_id');

            if ($tenantId !== null) {
                $builder->where($column, $tenantId);

                return;
            }

            if ($tenantContext->isStrict()) {
                $builder->whereNull($column);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $options
     *
     * @throws LogicException
     */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new LogicException('Signing audit events are append-only and cannot be modified.');
        }

        return parent::save($options);
    }

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.signing.tables.events', self::DEFAULT_TABLE);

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
     * @return BelongsTo<FormSigningEnvelope, $this>
     */
    public function envelope(): BelongsTo
    {
        return $this->belongsTo(FormSigningEnvelope::class, 'envelope_id');
    }

    /**
     * @return BelongsTo<FormSigningSigner, $this>
     */
    public function signer(): BelongsTo
    {
        return $this->belongsTo(FormSigningSigner::class, 'signer_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithoutTenantScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope('tenant');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForTenant(Builder $query, int|string|null $tenantId): Builder
    {
        $normalized = TenantContext::normalize($tenantId);
        $column = $this->qualifyColumn('tenant_id');

        $query->withoutGlobalScope('tenant');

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
            'ip' => 'encrypted',
            'meta' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
