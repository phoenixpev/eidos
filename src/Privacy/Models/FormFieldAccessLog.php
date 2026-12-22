<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Models;

use Eidos\Forms\Privacy\PrivacyMaintenance;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Append-only audit log of sensitive field reveals and unmasked exports/downloads.
 *
 * Updates and deletions are strictly blocked outside `PrivacyMaintenance::run()`.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string|null $submission_id
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string|null $field_path
 * @property list<string> $pii_categories
 * @property string $action
 * @property int $record_count
 * @property string|null $viewer_type
 * @property string|null $viewer_id
 * @property string|null $reason
 * @property string|null $ip_hash
 * @property string|null $user_agent
 * @property string|null $request_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $viewer
 */
final class FormFieldAccessLog extends Model
{
    use HasUlids;

    protected $table = 'form_field_access_logs';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'form_key',
        'submission_id',
        'subject_type',
        'subject_id',
        'field_path',
        'pii_categories',
        'action',
        'record_count',
        'viewer_type',
        'viewer_id',
        'reason',
        'ip_hash',
        'user_agent',
        'request_id',
    ];

    /** @var list<string> */
    protected $hidden = [
        'reason',
        'ip_hash',
    ];

    protected static function booted(): void
    {
        self::creating(static function (self $model): void {
            $now = Carbon::now();
            if ($model->created_at === null) {
                $model->created_at = $now;
            }
            $model->updated_at = $model->created_at;
        });

        self::updating(static function (): void {
            PrivacyMaintenance::assertAllowed('update');
        });

        self::deleting(static function (): void {
            PrivacyMaintenance::assertAllowed('delete');
        });
    }

    public function getTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.privacy.access_log.table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_field_access_logs';
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            PrivacyMaintenance::assertAllowed('update');
        }

        return parent::save($options);
    }

    public function delete(): ?bool
    {
        PrivacyMaintenance::assertAllowed('delete');

        return parent::delete();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function viewer(): MorphTo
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pii_categories' => 'array',
            'record_count' => 'integer',
            'reason' => 'encrypted',
        ];
    }
}
