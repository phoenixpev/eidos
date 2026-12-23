<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Model;

/**
 * Per-user default filter preset pointer (`preset_ref` is a ULID, `system:{name}`, or null for explicit none).
 *
 * @property int $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string $owner_type
 * @property string $owner_id
 * @property string|null $preset_ref
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormFilterPresetDefault extends Model
{
    public const string DEFAULT_TABLE = 'form_filter_preset_defaults';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'form_key',
        'owner_type',
        'owner_id',
        'preset_ref',
    ];

    protected static function booted(): void
    {
        self::saving(static function (self $model): void {
            $normalizedTenant = TenantContext::normalize($model->tenant_id);
            $model->tenant_id = $normalizedTenant;
            $model->scope_hash = ScopeHash::make(
                $normalizedTenant,
                $model->form_key,
                $model->owner_type,
                $model->owner_id,
            );
        });
    }

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.filter_presets.defaults_table', self::DEFAULT_TABLE);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_TABLE;
    }

    public function getTable(): string
    {
        return self::configuredTable();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
