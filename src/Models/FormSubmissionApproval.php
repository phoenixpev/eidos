<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Per-stage approval decision recorded against a submission workflow round.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $submission_id
 * @property string $stage
 * @property int $round
 * @property string $approver_type
 * @property string $approver_id
 * @property string $decision
 * @property string|null $comment
 * @property CarbonImmutable $decided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read FormSubmission $submission
 * @property-read Model|null $approver
 */
final class FormSubmissionApproval extends Model
{
    use HasUlids;

    protected $table = 'form_submission_approvals';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'submission_id',
        'stage',
        'round',
        'approver_type',
        'approver_id',
        'decision',
        'comment',
        'decided_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'comment',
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

            if (self::isTenancyConfigured($container, $tenantContext)) {
                $builder->whereNull($column);
            }
        });
    }

    public function getTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.submissions.approvals_table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_submission_approvals';
    }

    /**
     * @return BelongsTo<FormSubmission, $this>
     */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(FormSubmission::class, 'submission_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function approver(): MorphTo
    {
        return $this->morphTo();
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
            'round' => 'integer',
            'comment' => 'encrypted',
            'decided_at' => 'immutable_datetime',
        ];
    }

    private static function isTenancyConfigured(Container $container, TenantContext $tenantContext): bool
    {
        if ($tenantContext->isStrict()) {
            return true;
        }

        if ($container->bound(FormBuilderRegistry::class) && $container->make(FormBuilderRegistry::class)->getTenantResolverCallback() !== null) {
            return true;
        }

        if ($container->bound(TenantResolverContract::class)) {
            return ! ($container->make(TenantResolverContract::class) instanceof NullTenantResolver);
        }

        if ($container->bound('config')) {
            $resolverClass = $container->make('config')->get('form-builder.tenancy.resolver');
            if (is_string($resolverClass) && $resolverClass !== '' && $resolverClass !== NullTenantResolver::class) {
                return true;
            }
        }

        return false;
    }
}
