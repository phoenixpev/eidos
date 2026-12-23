<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Model;

/**
 * Stored per-form translation entry (optional database translation store).
 *
 * @property int $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string $locale
 * @property string $key
 * @property string $value
 * @property string $source_hash
 * @property string $status
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormTranslation extends Model
{
    public const string DEFAULT_TABLE = 'form_translations';

    public const string STATUS_TRANSLATED = 'translated';

    public const string STATUS_NEEDS_REVIEW = 'needs_review';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'form_key',
        'locale',
        'key',
        'value',
        'source_hash',
        'status',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => self::STATUS_TRANSLATED,
    ];

    protected static function booted(): void
    {
        self::saving(static function (self $model): void {
            $normalizedTenant = TenantContext::normalize($model->tenant_id);
            $model->tenant_id = $normalizedTenant;
            $model->scope_hash = ScopeHash::make(
                $normalizedTenant,
                $model->form_key,
                $model->locale,
                $model->key,
            );
        });
    }

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.i18n.table', self::DEFAULT_TABLE);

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
