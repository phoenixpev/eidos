<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Tenant-scoped suppression record keyed by blind-indexed email hash and scope.
 *
 * `bounce`, `complaint`, and `manual` suppress both `transactional` and `reminder`
 * categories; `unsubscribe` suppresses `reminder` only.
 *
 * @property int $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $email_hash
 * @property string $scope
 * @property string $reason
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormNotificationSuppression extends Model
{
    public const DEFAULT_TABLE = 'form_notification_suppressions';

    public const SCOPE_ALL = 'all';

    public const REASON_UNSUBSCRIBE = 'unsubscribe';

    public const REASON_BOUNCE = 'bounce';

    public const REASON_COMPLAINT = 'complaint';

    public const REASON_MANUAL = 'manual';

    /** @var list<string> */
    public const ALL_REASONS = [
        self::REASON_UNSUBSCRIBE,
        self::REASON_BOUNCE,
        self::REASON_COMPLAINT,
        self::REASON_MANUAL,
    ];

    /** @var list<string> */
    public const HARD_REASONS = [
        self::REASON_BOUNCE,
        self::REASON_COMPLAINT,
        self::REASON_MANUAL,
    ];

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'email_hash',
        'scope',
        'reason',
    ];

    /** @var list<string> */
    protected $hidden = [
        'scope_hash',
        'email_hash',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'scope' => self::SCOPE_ALL,
        'reason' => self::REASON_UNSUBSCRIBE,
    ];

    protected static function booted(): void
    {
        self::saving(static function (self $model): void {
            $scopeHash = $model->getAttribute('scope_hash');
            if (! is_string($scopeHash) || $scopeHash === '' || $model->isDirty(['tenant_id', 'email_hash', 'scope'])) {
                $model->scope_hash = ScopeHash::make(
                    TenantContext::normalize($model->tenant_id),
                    'suppression',
                    $model->email_hash,
                    $model->scope,
                );
            }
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

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.notifications.suppressions_table', self::DEFAULT_TABLE);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_TABLE;
    }

    public function getTable(): string
    {
        if (is_string($this->table) && $this->table !== '') {
            return $this->table;
        }

        return self::configuredTable();
    }

    public function suppressesCategory(string $category): bool
    {
        if ($this->reason === self::REASON_UNSUBSCRIBE) {
            return $category === FormNotificationLog::CATEGORY_REMINDER;
        }

        return in_array($this->reason, self::HARD_REASONS, true);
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
