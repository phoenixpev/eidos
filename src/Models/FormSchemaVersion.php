<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\ImmutableSchemaVersionException;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Immutable archive record for compiled static form schemas.
 *
 * @property int $id
 * @property string $schema_hash
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string|null $form_class
 * @property int $form_version
 * @property string $package_version
 * @property int $format_version
 * @property string $locale
 * @property string $compiled_schema
 * @property int $size_bytes
 * @property CarbonImmutable|null $first_seen_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class FormSchemaVersion extends Model
{
    protected $table = 'form_schema_versions';

    /** @var list<string> */
    protected $fillable = [
        'schema_hash',
        'tenant_id',
        'form_key',
        'form_class',
        'form_version',
        'package_version',
        'format_version',
        'locale',
        'compiled_schema',
        'size_bytes',
        'first_seen_at',
    ];

    protected static function booted(): void
    {
        self::updating(static function (self $model): never {
            $rawHash = $model->getAttribute('schema_hash');
            $hash = is_string($rawHash) ? $rawHash : '';

            throw ImmutableSchemaVersionException::forHash($hash);
        });
    }

    public function getTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.schema_history.table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_schema_versions';
    }

    /**
     * @param  array<string, mixed>  $options
     *
     * @throws ImmutableSchemaVersionException
     */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            $rawHash = $this->getAttribute('schema_hash');
            $hash = is_string($rawHash) ? $rawHash : '';

            throw ImmutableSchemaVersionException::forHash($hash);
        }

        return parent::save($options);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'form_version' => 'integer',
            'format_version' => 'integer',
            'size_bytes' => 'integer',
            'first_seen_at' => 'immutable_datetime',
        ];
    }
}
