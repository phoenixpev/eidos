<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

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
use LogicException;

/**
 * Append-only audit record for submission workflow and system transitions.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $submission_id
 * @property string|null $workflow
 * @property string $transition
 * @property string|null $from_status
 * @property string|null $to_status
 * @property string|null $stage
 * @property int $round
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property string|null $actor_label
 * @property string|null $comment
 * @property array<string, mixed>|null $meta
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read FormSubmission $submission
 * @property-read Model|null $actor
 */
final class FormSubmissionTransition extends Model
{
    use HasUlids;

    protected $table = 'form_submission_transitions';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id',
        'submission_id',
        'workflow',
        'transition',
        'from_status',
        'to_status',
        'stage',
        'round',
        'actor_type',
        'actor_id',
        'actor_label',
        'comment',
        'meta',
    ];

    /** @var list<string> */
    protected $hidden = [
        'comment',
    ];

    protected static function booted(): void
    {
        self::updating(static function (): never {
            throw new LogicException('Submission transition records are append-only and cannot be updated.');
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

            if (self::isTenancyConfigured($container, $tenantContext)) {
                $builder->whereNull($column);
            }
        });
    }

    public function getTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.submissions.transitions_table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_submission_transitions';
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
    public function actor(): MorphTo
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
     * @return array{
     *     id: string,
     *     transition: string,
     *     label: string,
     *     fromStatus: string|null,
     *     toStatus: string|null,
     *     stage: string|null,
     *     round: int,
     *     actor: string|null,
     *     comment: string|null,
     *     createdAt: string,
     * }
     */
    public function toTimelineEntry(bool $includeComment = true, ?string $label = null): array
    {
        return [
            'id' => $this->id,
            'transition' => $this->transition,
            'label' => $label ?? ucwords(str_replace('_', ' ', $this->transition)),
            'fromStatus' => $this->from_status,
            'toStatus' => $this->to_status,
            'stage' => $this->stage,
            'round' => $this->round,
            'actor' => $this->actor_label,
            'comment' => $includeComment ? $this->comment : null,
            'createdAt' => $this->created_at?->utc()->toIso8601String() ?? '',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'round' => 'integer',
            'comment' => 'encrypted',
            'meta' => 'array',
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
