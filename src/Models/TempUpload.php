<?php

declare(strict_types=1);

namespace Eidos\Forms\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Enums\TempUploadStatus;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $token_hash
 * @property string $form_key
 * @property string $field_path
 * @property string $owner_key_hash
 * @property TempUploadStatus $status
 * @property string $transport
 * @property string|null $upload_session_id
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string|null $client_mime
 * @property string|null $detected_mime
 * @property string|null $extension
 * @property int $size
 * @property string|null $checksum_sha256
 * @property string $variant
 * @property string|null $derived_from_id
 * @property string|null $scan_driver
 * @property string|null $scan_status
 * @property list<string>|null $scan_signatures
 * @property string|null $scan_engine_version
 * @property int $scan_attempts
 * @property CarbonImmutable|null $scanned_at
 * @property string|null $quarantine_disk
 * @property string|null $quarantine_path
 * @property CarbonImmutable|null $promoted_at
 * @property array<string, mixed>|null $meta
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class TempUpload extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_temp_uploads';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'token_hash',
        'form_key',
        'field_path',
        'owner_key_hash',
        'status',
        'transport',
        'upload_session_id',
        'disk',
        'path',
        'original_name',
        'client_mime',
        'detected_mime',
        'extension',
        'size',
        'checksum_sha256',
        'variant',
        'derived_from_id',
        'scan_driver',
        'scan_status',
        'scan_signatures',
        'scan_engine_version',
        'scan_attempts',
        'scanned_at',
        'quarantine_disk',
        'quarantine_path',
        'promoted_at',
        'meta',
        'expires_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'token_hash',
        'owner_key_hash',
        'original_name',
        'path',
        'quarantine_disk',
        'quarantine_path',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'transport' => 'multipart_form',
        'variant' => 'original',
        'scan_attempts' => 0,
    ];

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.uploads.ledger_table', self::DEFAULT_TABLE);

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
            'status' => TempUploadStatus::class,
            'original_name' => 'encrypted',
            'size' => 'integer',
            'scan_signatures' => 'array',
            'scan_attempts' => 'integer',
            'scanned_at' => 'immutable_datetime',
            'promoted_at' => 'immutable_datetime',
            'meta' => 'array',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
