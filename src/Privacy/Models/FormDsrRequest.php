<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Privacy\Dsr\DsrStatus;
use Eidos\Forms\Privacy\Dsr\DsrType;
use Eidos\Forms\Privacy\Dsr\VerificationMethod;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Persisted Data Subject Request lifecycle record (access/portability or erasure).
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property DsrType $type
 * @property DsrStatus $status
 * @property array<string, mixed>|null $subject_identifiers
 * @property list<array{type: string, hash: string}> $subject_hashes
 * @property string|null $subject_user_type
 * @property string|null $subject_user_id
 * @property VerificationMethod|null $verification_method
 * @property string|null $verification_note
 * @property string|null $verified_by_type
 * @property string|null $verified_by_id
 * @property CarbonImmutable|null $verified_at
 * @property string|null $requested_by_type
 * @property string|null $requested_by_id
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable $due_at
 * @property array<string, mixed>|null $dry_run_report
 * @property string|null $dry_run_hash
 * @property string|null $dry_run_by_type
 * @property string|null $dry_run_by_id
 * @property CarbonImmutable|null $dry_run_at
 * @property string|null $executed_by_type
 * @property string|null $executed_by_id
 * @property CarbonImmutable|null $executed_at
 * @property array<string, mixed>|null $result
 * @property string|null $export_path
 * @property CarbonImmutable|null $export_expires_at
 * @property CarbonImmutable|null $export_downloaded_at
 * @property CarbonImmutable|null $completed_at
 * @property string|null $rejection_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $subjectUser
 * @property-read Model|null $verifiedBy
 * @property-read Model|null $requestedBy
 * @property-read Model|null $dryRunBy
 * @property-read Model|null $executedBy
 */
final class FormDsrRequest extends Model
{
    use HasUlids;

    protected $table = 'form_dsr_requests';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'type',
        'status',
        'subject_identifiers',
        'subject_hashes',
        'subject_user_type',
        'subject_user_id',
        'verification_method',
        'verification_note',
        'verified_by_type',
        'verified_by_id',
        'verified_at',
        'requested_by_type',
        'requested_by_id',
        'received_at',
        'due_at',
        'dry_run_report',
        'dry_run_hash',
        'dry_run_by_type',
        'dry_run_by_id',
        'dry_run_at',
        'executed_by_type',
        'executed_by_id',
        'executed_at',
        'result',
        'export_path',
        'export_expires_at',
        'export_downloaded_at',
        'completed_at',
        'rejection_reason',
    ];

    /** @var list<string> */
    protected $hidden = [
        'subject_identifiers',
        'verification_note',
        'dry_run_report',
        'rejection_reason',
    ];

    public function getTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.privacy.dsr.table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_dsr_requests';
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subjectUser(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function verifiedBy(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function requestedBy(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function dryRunBy(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function executedBy(): MorphTo
    {
        return $this->morphTo();
    }

    public function isOverdue(?CarbonImmutable $at = null): bool
    {
        if (in_array($this->status, [DsrStatus::Completed, DsrStatus::Rejected, DsrStatus::Cancelled], true)) {
            return false;
        }

        $now = $at ?? CarbonImmutable::now();

        return $this->due_at->lessThan($now);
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
            'type' => DsrType::class,
            'status' => DsrStatus::class,
            'subject_identifiers' => 'encrypted:array',
            'subject_hashes' => 'array',
            'verification_method' => VerificationMethod::class,
            'verification_note' => 'encrypted',
            'verified_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'dry_run_report' => 'encrypted:array',
            'dry_run_at' => 'immutable_datetime',
            'executed_at' => 'immutable_datetime',
            'result' => 'array',
            'export_expires_at' => 'immutable_datetime',
            'export_downloaded_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'rejection_reason' => 'encrypted',
        ];
    }
}
