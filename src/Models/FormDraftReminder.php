<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Scheduled/sent draft abandon reminder ledger row.
 *
 * Uniqueness on `(draft_id, sequence)` prevents duplicate sends across overlapping runs.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string $draft_id
 * @property string|null $guest_resume_id
 * @property string $recipient_hash
 * @property int $sequence
 * @property string $status
 * @property string|null $skip_reason
 * @property CarbonImmutable $due_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormDraftReminder extends Model
{
    use HasUlids;

    public const string DEFAULT_TABLE = 'form_draft_reminders';

    public const string STATUS_SENDING = 'sending';

    public const string STATUS_SENT = 'sent';

    public const string STATUS_SKIPPED = 'skipped';

    public const string STATUS_FAILED = 'failed';

    public const string SKIP_SUPPRESSED = 'suppressed';

    public const string SKIP_QUIET_HOURS_EXPIRED = 'quiet_hours_expired';

    public const string SKIP_FORM_CLOSED = 'form_closed';

    public const string SKIP_STOP_RULE = 'stop_rule';

    public const string SKIP_NO_CONSENT = 'no_consent';

    public const string SKIP_DRAFT_MISSING = 'draft_missing';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'form_key',
        'draft_id',
        'guest_resume_id',
        'recipient_hash',
        'sequence',
        'status',
        'skip_reason',
        'due_at',
        'sent_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'recipient_hash',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'sequence' => 0,
        'status' => self::STATUS_SENDING,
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

        $configured = $container->make('config')->get('form-builder.reminders.table', self::DEFAULT_TABLE);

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
            'sequence' => 'integer',
            'due_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
