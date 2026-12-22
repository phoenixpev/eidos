<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Models;

use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Blind-indexed lookup row linking a normalised subject identifier HMAC to a package record.
 *
 * @property string $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $identifier_type
 * @property string $identifier_hash
 * @property string $resource
 * @property string $record_id
 * @property string|null $field_path
 * @property string $role
 * @property int $key_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class FormSubjectIndex extends Model
{
    use HasUlids;

    protected $table = 'form_subject_index';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'identifier_type',
        'identifier_hash',
        'resource',
        'record_id',
        'field_path',
        'role',
        'key_version',
    ];

    protected static function booted(): void
    {
        self::saving(static function (self $model): void {
            $model->scope_hash = self::computeScopeHash(
                tenantId: $model->tenant_id,
                resource: $model->resource,
                recordId: $model->record_id,
                fieldPath: $model->field_path,
                identifierType: $model->identifier_type,
                identifierHash: $model->identifier_hash,
            );
        });
    }

    public static function computeScopeHash(
        ?string $tenantId,
        string $resource,
        string $recordId,
        ?string $fieldPath,
        string $identifierType,
        string $identifierHash,
    ): string {
        return hash('sha256', json_encode([
            $tenantId ?? '',
            $resource,
            $recordId,
            $fieldPath ?? '',
            $identifierType,
            $identifierHash,
        ], JSON_THROW_ON_ERROR));
    }

    public function getTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('form-builder.privacy.blind_index.table');
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return is_string($this->table) && $this->table !== '' ? $this->table : 'form_subject_index';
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
            'key_version' => 'integer',
        ];
    }
}
