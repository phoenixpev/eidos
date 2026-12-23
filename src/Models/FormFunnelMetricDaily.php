<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Daily aggregated funnel metrics keyed uniquely on `scope_hash`.
 * The step `__form__` stores whole-form rows (`entered` = views, `completed` = starts, `dropped` = submissions).
 *
 * @property int $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $form_key
 * @property int $form_version
 * @property string $experiment_key
 * @property string $variant
 * @property CarbonImmutable $date
 * @property string $step
 * @property int $position
 * @property int $entered
 * @property int $completed
 * @property int $dropped
 * @property list<int>|null $duration_histogram
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class FormFunnelMetricDaily extends Model
{
    public const FORM_STEP = '__form__';

    protected $table = 'form_funnel_metrics_daily';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'form_key',
        'form_version',
        'experiment_key',
        'variant',
        'date',
        'step',
        'position',
        'entered',
        'completed',
        'dropped',
        'duration_histogram',
    ];

    protected static function booted(): void
    {
        self::saving(static function (self $model): void {
            $tenantId = TenantContext::normalize($model->tenant_id);
            $model->tenant_id = $tenantId;
            $model->experiment_key = $model->experiment_key !== '' ? $model->experiment_key : '';
            $model->variant = $model->variant !== '' ? $model->variant : '';

            $rawDate = $model->getAttributes()['date'] ?? $model->date;
            $dateString = $rawDate instanceof \DateTimeInterface
                ? CarbonImmutable::instance($rawDate)->format('Y-m-d')
                : substr((string) $rawDate, 0, 10);

            $model->scope_hash = self::computeScopeHash(
                tenantId: $tenantId,
                formKey: $model->form_key,
                formVersion: (int) $model->form_version,
                experimentKey: $model->experiment_key,
                variant: $model->variant,
                step: $model->step,
                date: $dateString,
            );
        });
    }

    public static function computeScopeHash(
        ?string $tenantId,
        string $formKey,
        int $formVersion,
        string $experimentKey,
        string $variant,
        string $step,
        string $date,
    ): string {
        return ScopeHash::make(
            $tenantId,
            $formKey,
            json_encode([$formVersion, $experimentKey, $variant, $step], JSON_THROW_ON_ERROR),
            $date,
        );
    }

    public function getTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.analytics.funnel_metrics_table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_funnel_metrics_daily';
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
            'form_version' => 'integer',
            'date' => 'immutable_date',
            'position' => 'integer',
            'entered' => 'integer',
            'completed' => 'integer',
            'dropped' => 'integer',
            'duration_histogram' => 'array',
        ];
    }
}
