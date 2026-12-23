<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Throwable;

/**
 * Individual signer slot within a `FormSigningEnvelope`.
 *
 * Raw signing link verifiers are never stored; only SHA-256 `verifier_hash` and
 * 22-char base64url `selector` are persisted. Sensitive identity and response columns
 * are encrypted at rest.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $envelope_id
 * @property string $role
 * @property int $order
 * @property string $name
 * @property string $email
 * @property string $email_hash
 * @property string|null $user_type
 * @property string|null $user_id
 * @property string $status
 * @property string|null $selector
 * @property string|null $verifier_hash
 * @property CarbonImmutable|null $token_expires_at
 * @property array<string, mixed>|null $field_values
 * @property string|null $consent_text
 * @property CarbonImmutable|null $notified_at
 * @property CarbonImmutable|null $viewed_at
 * @property CarbonImmutable|null $signed_at
 * @property CarbonImmutable|null $declined_at
 * @property string|null $decline_reason
 * @property string|null $ip
 * @property string|null $user_agent
 * @property int $reminder_count
 * @property CarbonImmutable|null $last_reminded_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read FormSigningEnvelope|null $envelope
 * @property-read Collection<int, FormSigningEvent> $events
 */
final class FormSigningSigner extends Model
{
    use HasUlids;

    public const string DEFAULT_TABLE = 'form_signing_signers';

    public const string STATUS_WAITING = 'waiting';

    public const string STATUS_NOTIFIED = 'notified';

    public const string STATUS_VIEWED = 'viewed';

    public const string STATUS_SIGNED = 'signed';

    public const string STATUS_DECLINED = 'declined';

    public const string STATUS_SKIPPED = 'skipped';

    public const string STATUS_EXPIRED = 'expired';

    /** @var list<string> */
    public const array ACTIONABLE_STATUSES = [
        self::STATUS_NOTIFIED,
        self::STATUS_VIEWED,
    ];

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'envelope_id',
        'role',
        'order',
        'name',
        'email',
        'email_hash',
        'user_type',
        'user_id',
        'status',
        'selector',
        'verifier_hash',
        'token_expires_at',
        'field_values',
        'consent_text',
        'notified_at',
        'viewed_at',
        'signed_at',
        'declined_at',
        'decline_reason',
        'ip',
        'user_agent',
        'reminder_count',
        'last_reminded_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'name',
        'email',
        'email_hash',
        'selector',
        'verifier_hash',
        'field_values',
        'decline_reason',
        'ip',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'order' => 1,
        'status' => self::STATUS_WAITING,
        'reminder_count' => 0,
    ];

    protected static function booted(): void
    {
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

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.signing.tables.signers', self::DEFAULT_TABLE);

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
     * @return HasMany<FormSigningEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(FormSigningEvent::class, 'signer_id')->orderBy('id');
    }

    public function isActionable(): bool
    {
        return in_array($this->status, self::ACTIONABLE_STATUSES, true);
    }

    public function isTokenExpired(?CarbonImmutable $now = null): bool
    {
        if ($this->token_expires_at === null) {
            return false;
        }

        $reference = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');

        return $this->token_expires_at->setTimezone('UTC')->lessThanOrEqualTo($reference);
    }

    public function maskedRecipient(): string
    {
        try {
            $rawEmail = $this->getAttribute('email');
            if (! is_string($rawEmail) || trim($rawEmail) === '' || $rawEmail === Redactor::MASK) {
                return Redactor::MASK;
            }

            return GuestResumeService::maskEmail($rawEmail);
        } catch (Throwable) {
            return Redactor::MASK;
        }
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
            'order' => 'integer',
            'name' => 'encrypted',
            'email' => 'encrypted',
            'token_expires_at' => 'immutable_datetime',
            'field_values' => 'encrypted:array',
            'notified_at' => 'immutable_datetime',
            'viewed_at' => 'immutable_datetime',
            'signed_at' => 'immutable_datetime',
            'declined_at' => 'immutable_datetime',
            'decline_reason' => 'encrypted',
            'ip' => 'encrypted',
            'reminder_count' => 'integer',
            'last_reminded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
