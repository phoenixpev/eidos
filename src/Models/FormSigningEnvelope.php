<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Multi-signer signing envelope tied to a form submission.
 *
 * `envelope_key` is 128 chars to accommodate `{key}:closed:{id}` rewrites on void/decline/expiry
 * so replacement envelopes can reuse the logical key while keeping the closed audit row.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $submission_id
 * @property string $envelope_key
 * @property string $status
 * @property int $current_order
 * @property string $content_hash
 * @property string|null $frozen_document_id
 * @property string|null $final_document_id
 * @property string|null $certificate_document_id
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $voided_at
 * @property CarbonImmutable|null $declined_at
 * @property string|null $void_reason
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read FormSubmission|null $submission
 * @property-read Collection<int, FormSigningSigner> $signers
 * @property-read Collection<int, FormSigningEvent> $events
 * @property-read FormGeneratedDocument|null $frozenDocument
 * @property-read FormGeneratedDocument|null $finalDocument
 * @property-read FormGeneratedDocument|null $certificateDocument
 */
final class FormSigningEnvelope extends Model
{
    use HasUlids;

    public const string DEFAULT_TABLE = 'form_signing_envelopes';

    public const string STATUS_PENDING = 'pending';

    public const string STATUS_IN_PROGRESS = 'in_progress';

    public const string STATUS_COMPLETED = 'completed';

    public const string STATUS_DECLINED = 'declined';

    public const string STATUS_VOIDED = 'voided';

    public const string STATUS_EXPIRED = 'expired';

    public const string CLOSED_MARKER = ':closed:';

    public const int MAX_ENVELOPE_KEY_LENGTH = 128;

    /** @var list<string> */
    public const array ACTIVE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_IN_PROGRESS,
    ];

    /** @var list<string> */
    public const array TERMINAL_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_DECLINED,
        self::STATUS_VOIDED,
        self::STATUS_EXPIRED,
    ];

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'submission_id',
        'envelope_key',
        'status',
        'current_order',
        'content_hash',
        'frozen_document_id',
        'final_document_id',
        'certificate_document_id',
        'expires_at',
        'completed_at',
        'voided_at',
        'declined_at',
        'void_reason',
    ];

    /** @var list<string> */
    protected $hidden = [
        'void_reason',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'current_order' => 1,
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

        $configured = $container->make('config')->get('form-builder.signing.tables.envelopes', self::DEFAULT_TABLE);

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
     * Build a collision-free closed envelope key guaranteed to fit within 128 characters.
     */
    public static function buildClosedKey(string $key, string $envelopeId): string
    {
        $base = self::stripClosedSuffix($key);
        if (str_contains($key, self::CLOSED_MARKER) && strlen($key) <= self::MAX_ENVELOPE_KEY_LENGTH) {
            return $key;
        }

        $suffix = self::CLOSED_MARKER.$envelopeId;
        $maxBaseLength = max(0, self::MAX_ENVELOPE_KEY_LENGTH - strlen($suffix));
        if (strlen($base) > $maxBaseLength) {
            $base = substr($base, 0, $maxBaseLength);
        }

        return substr($base.$suffix, 0, self::MAX_ENVELOPE_KEY_LENGTH);
    }

    public static function stripClosedSuffix(string $key): string
    {
        $markerPos = strpos($key, self::CLOSED_MARKER);

        return $markerPos !== false ? substr($key, 0, $markerPos) : $key;
    }

    public function baseEnvelopeKey(): string
    {
        return self::stripClosedSuffix($this->envelope_key);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }

    public function isExpired(?CarbonImmutable $now = null): bool
    {
        $reference = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');

        return $this->expires_at->setTimezone('UTC')->lessThanOrEqualTo($reference);
    }

    /**
     * @return BelongsTo<FormSubmission, $this>
     */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(FormSubmission::class, 'submission_id');
    }

    /**
     * @return HasMany<FormSigningSigner, $this>
     */
    public function signers(): HasMany
    {
        return $this->hasMany(FormSigningSigner::class, 'envelope_id')->orderBy('order')->orderBy('id');
    }

    /**
     * @return HasMany<FormSigningEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(FormSigningEvent::class, 'envelope_id')->orderBy('id');
    }

    /**
     * @return BelongsTo<FormGeneratedDocument, $this>
     */
    public function frozenDocument(): BelongsTo
    {
        return $this->belongsTo(FormGeneratedDocument::class, 'frozen_document_id');
    }

    /**
     * @return BelongsTo<FormGeneratedDocument, $this>
     */
    public function finalDocument(): BelongsTo
    {
        return $this->belongsTo(FormGeneratedDocument::class, 'final_document_id');
    }

    /**
     * @return BelongsTo<FormGeneratedDocument, $this>
     */
    public function certificateDocument(): BelongsTo
    {
        return $this->belongsTo(FormGeneratedDocument::class, 'certificate_document_id');
    }

    /**
     * Serialize to the `EnvelopeSummary` frontend contract shape without leaking PII or tokens.
     *
     * @param  array<string, string>  $roleLabels
     * @return array{
     *     id: string,
     *     key: string,
     *     label: string,
     *     status: string,
     *     currentOrder: int,
     *     expiresAt: string,
     *     signers: list<array{id: string, role: string, label: string, order: int, status: string, signedAt: string|null, recipient: string}>,
     *     certificateUrl: string|null,
     *     finalDocumentUrl: string|null,
     *     can: array{void: bool, resend: bool, reassign: bool},
     * }
     */
    public function toSummaryArray(
        ?string $label = null,
        array $roleLabels = [],
        ?string $certificateUrl = null,
        ?string $finalDocumentUrl = null,
        bool $allowReassignOnDeclined = false,
    ): array {
        $baseKey = $this->baseEnvelopeKey();
        $signers = [];
        $hasResendableSigner = false;
        $hasReassignableSigner = false;

        foreach ($this->signers as $signer) {
            if ($this->isActive() && in_array($signer->status, [FormSigningSigner::STATUS_NOTIFIED, FormSigningSigner::STATUS_VIEWED], true)) {
                $hasResendableSigner = true;
                $hasReassignableSigner = true;
            } elseif ($this->isActive() && $signer->status === FormSigningSigner::STATUS_WAITING) {
                $hasReassignableSigner = true;
            } elseif ($allowReassignOnDeclined && $this->status === self::STATUS_DECLINED && $signer->status === FormSigningSigner::STATUS_DECLINED) {
                $hasReassignableSigner = true;
            }

            $signers[] = [
                'id' => $signer->id,
                'role' => $signer->role,
                'label' => $roleLabels[$signer->role] ?? $signer->role,
                'order' => $signer->order,
                'status' => $signer->status,
                'signedAt' => $signer->signed_at?->setTimezone('UTC')->toIso8601String(),
                'recipient' => $signer->maskedRecipient(),
            ];
        }

        return [
            'id' => $this->id,
            'key' => $baseKey,
            'label' => $label !== null && trim($label) !== '' ? trim($label) : $baseKey,
            'status' => $this->status,
            'currentOrder' => $this->current_order,
            'expiresAt' => $this->expires_at->setTimezone('UTC')->toIso8601String(),
            'signers' => $signers,
            'certificateUrl' => $certificateUrl,
            'finalDocumentUrl' => $finalDocumentUrl,
            'can' => [
                'void' => $this->isActive() || ($allowReassignOnDeclined && $this->status === self::STATUS_DECLINED),
                'resend' => $hasResendableSigner,
                'reassign' => $hasReassignableSigner,
            ],
        ];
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
            'current_order' => 'integer',
            'expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'declined_at' => 'immutable_datetime',
            'void_reason' => 'encrypted',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
