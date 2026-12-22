<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Enums\UploadSessionStatus;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $protocol
 * @property string $form_key
 * @property string $field_path
 * @property string $owner_key_hash
 * @property string $context_idempotency_hash
 * @property UploadSessionStatus $status
 * @property string $disk
 * @property string $path
 * @property int $upload_length
 * @property int $upload_offset
 * @property int|null $part_size
 * @property int|null $part_count
 * @property string|null $s3_upload_id
 * @property string|null $checksum_algorithm
 * @property string|null $client_sha256
 * @property array<string, mixed>|null $metadata
 * @property string|null $temp_upload_id
 * @property string|null $error
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormUploadSession extends Model
{
    use HasUlids;

    public const string DEFAULT_TABLE = 'form_upload_sessions';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'protocol',
        'form_key',
        'field_path',
        'owner_key_hash',
        'context_idempotency_hash',
        'status',
        'disk',
        'path',
        'upload_length',
        'upload_offset',
        'part_size',
        'part_count',
        's3_upload_id',
        'checksum_algorithm',
        'client_sha256',
        'metadata',
        'temp_upload_id',
        'error',
        'expires_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'owner_key_hash',
        'context_idempotency_hash',
        's3_upload_id',
        'metadata',
        'path',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'active',
        'upload_offset' => 0,
    ];

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.resumable_uploads.table', self::DEFAULT_TABLE);

        return is_string($configured) && $configured !== '' ? $configured : self::DEFAULT_TABLE;
    }

    public function getTable(): string
    {
        if (is_string($this->table) && $this->table !== '') {
            return $this->table;
        }

        return self::configuredTable();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => UploadSessionStatus::class,
            'upload_length' => 'integer',
            'upload_offset' => 'integer',
            'part_size' => 'integer',
            'part_count' => 'integer',
            'metadata' => 'encrypted:array',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
