<?php

declare(strict_types=1);

namespace Eidos\Forms\Access\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Access\Notifications\FormInvitationNotification;
use Eidos\Forms\Events\FormInvitationSent;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use RuntimeException;

/**
 * @property string $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string $email
 * @property string $email_hash
 * @property string|null $name
 * @property array<string, mixed>|null $attributes
 * @property string $token_hash
 * @property string $status
 * @property int $max_submissions
 * @property int $submissions_count
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $opened_at
 * @property CarbonImmutable|null $last_submitted_at
 * @property string|null $last_submission_id
 * @property CarbonImmutable|null $last_sent_at
 * @property int $send_count
 * @property string|null $invited_by_type
 * @property string|null $invited_by_id
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Model|null $invitedBy
 */
final class FormInvitation extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_invitations';

    public const STATUS_PENDING = 'pending';

    public const STATUS_OPENED = 'opened';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_REVOKED = 'revoked';

    public const STATUS_ANONYMISED = 'anonymised';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'form_key',
        'email',
        'email_hash',
        'name',
        'attributes',
        'token_hash',
        'status',
        'max_submissions',
        'submissions_count',
        'expires_at',
        'opened_at',
        'last_submitted_at',
        'last_submission_id',
        'last_sent_at',
        'send_count',
        'invited_by_type',
        'invited_by_id',
        'revoked_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'email',
        'email_hash',
        'name',
        'attributes',
        'token_hash',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'max_submissions' => 1,
        'submissions_count' => 0,
        'send_count' => 0,
    ];

    private ?string $plainToken = null;

    private ?string $landingRoute = null;

    /**
     * @var array<string, mixed>
     */
    private array $landingRouteParams = [];

    protected static function booted(): void
    {
        self::saving(static function (self $model): void {
            $scopeHash = $model->getAttribute('scope_hash');
            if (! is_string($scopeHash) || $scopeHash === '' || $model->isDirty(['tenant_id', 'form_key', 'email_hash'])) {
                $model->scope_hash = ScopeHash::make(
                    TenantContext::normalize($model->tenant_id),
                    $model->form_key,
                    'invite',
                    $model->email_hash,
                );
            }
        });
    }

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.access.invitations.table', self::DEFAULT_TABLE);

        return is_string($configured) && $configured !== '' ? $configured : self::DEFAULT_TABLE;
    }

    public function getTable(): string
    {
        if (is_string($this->table) && $this->table !== '') {
            return $this->table;
        }

        return self::configuredTable();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function invitedBy(): MorphTo
    {
        return $this->morphTo();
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
     * Attach the ephemeral in-memory plaintext token and route context (never persisted).
     *
     * @param  array<string, mixed>  $routeParams
     */
    public function setPlainTokenContext(string $plainToken, ?string $landingRoute = null, array $routeParams = []): self
    {
        $this->plainToken = $plainToken;
        $this->landingRoute = $landingRoute;
        $this->landingRouteParams = $routeParams;

        return $this;
    }

    public function plainToken(): ?string
    {
        return $this->plainToken;
    }

    public function url(): ?string
    {
        if ($this->plainToken === null || $this->landingRoute === null || $this->landingRoute === '') {
            return null;
        }

        $expiresAt = $this->expires_at ?? CarbonImmutable::now('UTC')->addDays($this->configuredExpireDays());

        return URL::temporarySignedRoute(
            $this->landingRoute,
            $expiresAt,
            [...$this->landingRouteParams, 'invite' => $this->plainToken],
        );
    }

    public function send(?string $notificationClass = null, ?string $queue = null): void
    {
        $url = $this->url();
        if ($url === null) {
            throw new RuntimeException('Cannot send invitation without an in-memory token and landing route. Call resend() to rotate the token.');
        }

        $container = IlluminateContainer::getInstance();
        $resolvedClass = $notificationClass;
        $resolvedQueue = $queue;

        if ($container->bound('config')) {
            $config = $container->make('config');
            if ($resolvedClass === null) {
                $configured = $config->get('form-builder.access.invitations.notification', FormInvitationNotification::class);
                $resolvedClass = is_string($configured) && $configured !== '' ? $configured : FormInvitationNotification::class;
            }
            if ($resolvedQueue === null) {
                $configuredQueue = $config->get('form-builder.access.invitations.queue');
                $resolvedQueue = is_string($configuredQueue) && $configuredQueue !== '' ? $configuredQueue : null;
            }
        }

        $resolvedClass ??= FormInvitationNotification::class;
        if (! class_exists($resolvedClass) || ! is_a($resolvedClass, BaseNotification::class, true)) {
            throw new RuntimeException("Configured invitation notification [{$resolvedClass}] must extend ".BaseNotification::class.'.');
        }

        if ($resolvedClass === FormInvitationNotification::class) {
            $notification = new FormInvitationNotification(
                formKey: $this->form_key,
                invitationUrl: $url,
                inviteeName: $this->name,
                expiresAt: $this->expires_at,
                queue: $resolvedQueue,
            );
        } else {
            $made = $container->make($resolvedClass, [
                'formKey' => $this->form_key,
                'invitationUrl' => $url,
                'inviteeName' => $this->name,
                'expiresAt' => $this->expires_at,
                'queue' => $resolvedQueue,
            ]);

            if (! $made instanceof BaseNotification) {
                throw new RuntimeException("Configured invitation notification [{$resolvedClass}] must extend ".BaseNotification::class.'.');
            }

            $notification = $made;
        }

        Notification::route('mail', $this->email)->notify($notification);

        $this->send_count++;
        $this->last_sent_at = CarbonImmutable::now('UTC');
        $this->save();

        Event::dispatch(new FormInvitationSent(
            invitationId: $this->id,
            formKey: $this->form_key,
            tenantId: $this->tenant_id,
            sendCount: $this->send_count,
        ));
    }

    public function isRevoked(): bool
    {
        return $this->status === self::STATUS_REVOKED
            || $this->status === self::STATUS_ANONYMISED
            || $this->revoked_at !== null;
    }

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        if ($this->expires_at === null) {
            return false;
        }

        return $this->expires_at->lessThanOrEqualTo($now ?? CarbonImmutable::now('UTC'));
    }

    public function isExhausted(): bool
    {
        return $this->submissions_count >= $this->max_submissions;
    }

    public function unavailableReason(?CarbonImmutable $now = null): ?string
    {
        if ($this->isRevoked()) {
            return 'invitation_revoked';
        }

        if ($this->isExpired($now)) {
            return 'invitation_expired';
        }

        if ($this->isExhausted()) {
            return 'invitation_used';
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email' => 'encrypted',
            'name' => 'encrypted',
            'attributes' => 'encrypted:array',
            'max_submissions' => 'integer',
            'submissions_count' => 'integer',
            'expires_at' => 'immutable_datetime',
            'opened_at' => 'immutable_datetime',
            'last_submitted_at' => 'immutable_datetime',
            'last_sent_at' => 'immutable_datetime',
            'send_count' => 'integer',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    private function configuredExpireDays(): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return 14;
        }

        $days = $container->make('config')->get('form-builder.access.invitations.expires_after_days', 14);

        return is_int($days) && $days >= 1 ? $days : 14;
    }
}
