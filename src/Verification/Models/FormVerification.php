<?php

declare(strict_types=1);

namespace Eidos\Forms\Verification\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string|null $tenant_id
 * @property string $form_key
 * @property string $field_path
 * @property string $channel
 * @property string $target_hash
 * @property string $target_hint
 * @property string $code_hash
 * @property int $attempts
 * @property int $max_attempts
 * @property int $send_count
 * @property CarbonImmutable $last_sent_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $consumed_at
 * @property string|null $submission_id
 * @property string $context_fingerprint
 * @property string|null $session_hash
 * @property string|null $ip_hash
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormVerification extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_verifications';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'form_key',
        'field_path',
        'channel',
        'target_hash',
        'target_hint',
        'code_hash',
        'attempts',
        'max_attempts',
        'send_count',
        'last_sent_at',
        'expires_at',
        'verified_at',
        'consumed_at',
        'submission_id',
        'context_fingerprint',
        'session_hash',
        'ip_hash',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'target_hash',
        'code_hash',
        'context_fingerprint',
        'session_hash',
        'ip_hash',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'attempts' => 0,
        'send_count' => 1,
    ];

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.verification.table', self::DEFAULT_TABLE);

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
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'send_count' => 'integer',
            'last_sent_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
