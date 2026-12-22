<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Audit log row for a dispatched, sent, failed, or skipped form notification.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string|null $submission_id
 * @property string $form_key
 * @property string $rule_key
 * @property string $trigger
 * @property string $channel
 * @property string $recipient_hash
 * @property string $recipient_display
 * @property string $category
 * @property string $status
 * @property string|null $skip_reason
 * @property int $attempts
 * @property string|null $error
 * @property string $dedupe_key
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormNotificationLog extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_notification_logs';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    public const CATEGORY_TRANSACTIONAL = 'transactional';

    public const CATEGORY_REMINDER = 'reminder';

    public const SKIP_SUPPRESSED = 'suppressed';

    public const SKIP_CONDITION_CHANGED = 'condition_changed';

    public const SKIP_RATE_LIMITED = 'rate_limited';

    public const SKIP_NO_ADDRESS = 'no_address';

    public const SKIP_SUBMISSION_ERASED = 'submission_erased';

    public const SKIP_SUBMISSION_DELETED = 'submission_deleted';

    public const SKIP_DRAFT_DELETED = 'draft_deleted';

    public const SKIP_UNVERIFIED_EMAIL = 'unverified_email';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'submission_id',
        'form_key',
        'rule_key',
        'trigger',
        'channel',
        'recipient_hash',
        'recipient_display',
        'category',
        'status',
        'skip_reason',
        'attempts',
        'error',
        'dedupe_key',
        'sent_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'recipient_hash',
        'dedupe_key',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'attempts' => 0,
        'status' => self::STATUS_QUEUED,
        'category' => self::CATEGORY_TRANSACTIONAL,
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

        $configured = $container->make('config')->get('form-builder.notifications.log_table', self::DEFAULT_TABLE);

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
     * Serialize to the `NotificationLogEntry` frontend contract shape.
     *
     * @return array{
     *     id: string,
     *     ruleKey: string,
     *     ruleLabel: string,
     *     trigger: string,
     *     channel: string,
     *     recipient: string,
     *     category: 'transactional'|'reminder',
     *     status: 'queued'|'sent'|'failed'|'skipped',
     *     skipReason: string|null,
     *     attempts: int,
     *     sentAt: string|null,
     *     createdAt: string,
     *     canResend: bool,
     * }
     */
    public function toApiArray(?string $ruleLabel = null, bool $canResend = false): array
    {
        $category = $this->category === self::CATEGORY_REMINDER
            ? self::CATEGORY_REMINDER
            : self::CATEGORY_TRANSACTIONAL;

        $status = match ($this->status) {
            self::STATUS_SENT => self::STATUS_SENT,
            self::STATUS_FAILED => self::STATUS_FAILED,
            self::STATUS_SKIPPED => self::STATUS_SKIPPED,
            default => self::STATUS_QUEUED,
        };

        return [
            'id' => $this->id,
            'ruleKey' => $this->rule_key,
            'ruleLabel' => $ruleLabel !== null && $ruleLabel !== '' ? $ruleLabel : $this->rule_key,
            'trigger' => $this->trigger,
            'channel' => $this->channel,
            'recipient' => $this->recipient_display,
            'category' => $category,
            'status' => $status,
            'skipReason' => $this->skip_reason,
            'attempts' => $this->attempts,
            'sentAt' => $this->sent_at?->setTimezone('UTC')->toIso8601String(),
            'createdAt' => ($this->created_at ?? CarbonImmutable::now('UTC'))->setTimezone('UTC')->toIso8601String(),
            'canResend' => $canResend,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'sent_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
