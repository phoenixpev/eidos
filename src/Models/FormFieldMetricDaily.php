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
 * Daily aggregated field telemetry metrics keyed uniquely on `scope_hash`.
 *
 * @property int $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $form_key
 * @property int $form_version
 * @property string $field_path
 * @property string $experiment_key
 * @property string $variant
 * @property CarbonImmutable $date
 * @property int $sessions
 * @property int $focus_count
 * @property int $changes
 * @property int $errors_shown
 * @property int $corrections
 * @property int $abandoned_here
 * @property int $blank_on_submit
 * @property int $submitted_sessions
 * @property int $dwell_ms_total
 * @property list<int>|null $dwell_histogram
 * @property array<string, int>|null $error_rules
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class FormFieldMetricDaily extends Model
{
    protected $table = 'form_field_metrics_daily';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'form_key',
        'form_version',
        'field_path',
        'experiment_key',
        'variant',
        'date',
        'sessions',
        'focus_count',
        'changes',
        'errors_shown',
        'corrections',
        'abandoned_here',
        'blank_on_submit',
        'submitted_sessions',
        'dwell_ms_total',
        'dwell_histogram',
        'error_rules',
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
                fieldPath: $model->field_path,
                experimentKey: $model->experiment_key,
                variant: $model->variant,
                date: $dateString,
            );
        });
    }

    public static function computeScopeHash(
        ?string $tenantId,
        string $formKey,
        int $formVersion,
        string $fieldPath,
        string $experimentKey,
        string $variant,
        string $date,
    ): string {
        return ScopeHash::make(
            $tenantId,
            $formKey,
            json_encode([$formVersion, $fieldPath, $experimentKey, $variant], JSON_THROW_ON_ERROR),
            $date,
        );
    }

    public function getTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.analytics.field_metrics_table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_field_metrics_daily';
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
            'sessions' => 'integer',
            'focus_count' => 'integer',
            'changes' => 'integer',
            'errors_shown' => 'integer',
            'corrections' => 'integer',
            'abandoned_here' => 'integer',
            'blank_on_submit' => 'integer',
            'submitted_sessions' => 'integer',
            'dwell_ms_total' => 'integer',
            'dwell_histogram' => 'array',
            'error_rules' => 'array',
        ];
    }
}
