<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Legal hold blocking retention and DSR erasure at submission, subject, form, or tenant scope.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $scope_type
 * @property string|null $scope_ref
 * @property list<array{type: string, hash: string}>|null $subject_hashes
 * @property string $reason
 * @property string|null $placed_by_type
 * @property string|null $placed_by_id
 * @property CarbonImmutable $placed_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $released_at
 * @property string|null $released_by_type
 * @property string|null $released_by_id
 * @property string|null $release_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $placedBy
 * @property-read Model|null $releasedBy
 */
final class FormLegalHold extends Model
{
    use HasUlids;

    protected $table = 'form_legal_holds';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'scope_type',
        'scope_ref',
        'subject_hashes',
        'reason',
        'placed_by_type',
        'placed_by_id',
        'placed_at',
        'expires_at',
        'released_at',
        'released_by_type',
        'released_by_id',
        'release_note',
    ];

    /** @var list<string> */
    protected $hidden = [
        'reason',
        'release_note',
        'subject_hashes',
    ];

    public function getTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.privacy.legal_holds.table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_legal_holds';
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function placedBy(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function releasedBy(): MorphTo
    {
        return $this->morphTo();
    }

    public function isActive(?CarbonImmutable $at = null): bool
    {
        $now = $at ?? CarbonImmutable::now();

        if ($this->released_at !== null) {
            return false;
        }

        if ($this->expires_at !== null && $this->expires_at->lessThanOrEqualTo($now)) {
            return false;
        }

        return true;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query, ?CarbonImmutable $at = null): Builder
    {
        $now = $at ?? CarbonImmutable::now();

        return $query
            ->whereNull($this->qualifyColumn('released_at'))
            ->where(function (Builder $sub) use ($now): void {
                $sub->whereNull($this->qualifyColumn('expires_at'))
                    ->orWhere($this->qualifyColumn('expires_at'), '>', $now);
            });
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
            'subject_hashes' => 'array',
            'reason' => 'encrypted',
            'placed_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
            'release_note' => 'encrypted',
        ];
    }
}
