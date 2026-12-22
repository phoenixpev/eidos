<?php

declare(strict_types=1);

namespace Eidos\Forms\Resume\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Guest save-and-resume magic link record.
 *
 * The raw token verifier is never stored; only its SHA-256 hash is persisted.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string $draft_id
 * @property string $email
 * @property string $email_hash
 * @property string $return_url
 * @property string|null $selector
 * @property string|null $verifier_hash
 * @property CarbonImmutable|null $token_issued_at
 * @property int $binding_version
 * @property CarbonImmutable|null $reminder_consent_at
 * @property string|null $client_timezone
 * @property int $sends_count
 * @property CarbonImmutable|null $last_sent_at
 * @property CarbonImmutable|null $last_resumed_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormGuestResume extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_guest_resumes';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'form_key',
        'draft_id',
        'email',
        'email_hash',
        'return_url',
        'selector',
        'verifier_hash',
        'token_issued_at',
        'binding_version',
        'reminder_consent_at',
        'client_timezone',
        'sends_count',
        'last_sent_at',
        'last_resumed_at',
        'expires_at',
        'revoked_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'email',
        'email_hash',
        'selector',
        'verifier_hash',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'binding_version' => 0,
        'sends_count' => 0,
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

        $configured = $container->make('config')->get('form-builder.guest_resume.table', self::DEFAULT_TABLE);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_TABLE;
    }

    public function getTable(): string
    {
        if (is_string($this->table) && $this->table !== '') {
            return $this->table;
        }

        return self::configuredTable();
    }

    public function draftOwnerKey(): string
    {
        return GuestResumeService::ownerKey($this->id);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        $reference = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');

        return $this->expires_at->setTimezone('UTC')->lessThanOrEqualTo($reference);
    }

    public function isActive(?CarbonImmutable $now = null): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired($now);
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
            'email' => 'encrypted',
            'token_issued_at' => 'immutable_datetime',
            'binding_version' => 'integer',
            'reminder_consent_at' => 'immutable_datetime',
            'sends_count' => 'integer',
            'last_sent_at' => 'immutable_datetime',
            'last_resumed_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
