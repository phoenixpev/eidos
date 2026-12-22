<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers\Models;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\ScopeHash;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $scope_hash
 * @property string|null $tenant_id
 * @property string $form_key
 * @property int $form_version
 * @property string $session_ref
 * @property string $run_key
 * @property string $scope
 * @property string|null $quiz_attempt_id
 * @property int $duration_seconds
 * @property float $multiplier
 * @property string $status
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $deadline_at
 * @property CarbonImmutable|null $paused_at
 * @property CarbonImmutable|null $expired_at
 * @property CarbonImmutable|null $submitted_at
 * @property int $paused_seconds
 * @property int $pause_count
 * @property int $extensions_used
 * @property array<string, mixed>|null $committed_values
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class FormTimedSession extends Model
{
    use HasUlids;

    public const DEFAULT_TABLE = 'form_timed_sessions';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'scope_hash',
        'tenant_id',
        'form_key',
        'form_version',
        'session_ref',
        'run_key',
        'scope',
        'quiz_attempt_id',
        'duration_seconds',
        'multiplier',
        'status',
        'started_at',
        'deadline_at',
        'paused_at',
        'expired_at',
        'submitted_at',
        'paused_seconds',
        'pause_count',
        'extensions_used',
        'committed_values',
    ];

    /** @var list<string> */
    protected $hidden = [
        'committed_values',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'form_version' => 1,
        'multiplier' => 1.00,
        'paused_seconds' => 0,
        'pause_count' => 0,
        'extensions_used' => 0,
    ];

    public static function configuredTable(): string
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::DEFAULT_TABLE;
        }

        $configured = $container->make('config')->get('form-builder.timers.table', self::DEFAULT_TABLE);

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_TABLE;
    }

    public function getTable(): string
    {
        return self::configuredTable();
    }

    public static function makeScopeHash(?string $tenantId, string $formKey, string $sessionRef, string $runKey, string $scope): string
    {
        return ScopeHash::make(
            $tenantId,
            $formKey,
            $sessionRef,
            json_encode([$runKey, $scope], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'form_version' => 'integer',
            'duration_seconds' => 'integer',
            'multiplier' => 'float',
            'paused_seconds' => 'integer',
            'pause_count' => 'integer',
            'extensions_used' => 'integer',
            'committed_values' => 'encrypted:array',
            'started_at' => 'immutable_datetime',
            'deadline_at' => 'immutable_datetime',
            'paused_at' => 'immutable_datetime',
            'expired_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        self::saving(static function (self $session): void {
            $rawHash = $session->getAttributes()['scope_hash'] ?? null;
            if (
                ! is_string($rawHash)
                || $rawHash === ''
                || $session->isDirty(['tenant_id', 'form_key', 'session_ref', 'run_key', 'scope'])
            ) {
                $session->scope_hash = self::makeScopeHash(
                    $session->tenant_id,
                    $session->form_key,
                    $session->session_ref,
                    $session->run_key,
                    $session->scope,
                );
            }
        });
    }
}
