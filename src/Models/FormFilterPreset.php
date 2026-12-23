<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Saved filter preset for `FormMode::Filter`.
 *
 * `schema_hash` is a staleness hint only and intentionally excluded from `SchemaArchive::registerReferenceTable()`.
 *
 * @property string $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string $owner_type
 * @property string $owner_id
 * @property string $name
 * @property string $slug
 * @property string $visibility
 * @property array<string, mixed> $values
 * @property string|null $schema_hash
 * @property int $position
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormFilterPreset extends Model
{
    use HasUlids;

    public const string DEFAULT_TABLE = 'form_filter_presets';

    public const string VISIBILITY_PRIVATE = 'private';

    public const string VISIBILITY_SHARED = 'shared';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'form_key',
        'owner_type',
        'owner_id',
        'name',
        'slug',
        'visibility',
        'values',
        'schema_hash',
        'position',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'visibility' => self::VISIBILITY_PRIVATE,
        'position' => 0,
    ];

    protected static function booted(): void
    {
        self::saving(static function (self $model): void {
            $normalizedTenant = TenantContext::normalize($model->tenant_id);
            $model->tenant_id = $normalizedTenant;
            $model->scope_hash = ScopeHash::make(
                $normalizedTenant,
                $model->form_key,
                json_encode([$model->owner_type, $model->owner_id], JSON_THROW_ON_ERROR),
                $model->slug,
            );
        });
    }

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.filter_presets.table', self::DEFAULT_TABLE);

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
            'values' => 'array',
            'position' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
