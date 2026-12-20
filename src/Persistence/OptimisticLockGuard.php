<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Exceptions\OptimisticLockException;
use Illuminate\Database\Eloquent\Model;

final class OptimisticLockGuard
{
    private const FOR_UPDATE_DRIVERS = ['mysql', 'mariadb', 'pgsql', 'sqlsrv'];

    public static function computeHash(Model $model, string $column = 'updated_at'): string
    {
        $rawTimestamp = $model->getAttribute($column);
        $timestamp = self::normalizeTimestamp($rawTimestamp);

        $rawVersion = $model->getAttribute('version');
        $version = is_scalar($rawVersion) ? (string) $rawVersion : '';

        return hash('sha256', $timestamp.'|'.$version);
    }

    public function assertUnchanged(Model $model, ?string $expectedHash, string $column = 'updated_at'): void
    {
        if ($expectedHash === null || $expectedHash === '' || ! $model->exists) {
            return;
        }

        $query = $model->newQueryWithoutScopes()->whereKey($model->getKey());
        $driver = $model->getConnection()->getDriverName();

        if (in_array($driver, self::FOR_UPDATE_DRIVERS, true)) {
            $query->lockForUpdate();
        }

        $fresh = $query->first();
        if (! $fresh instanceof Model || (method_exists($fresh, 'trashed') && $fresh->trashed() === true)) {
            throw new OptimisticLockException(
                message: 'This record was deleted or is no longer available.',
                currentUpdatedAt: null,
                context: [
                    'model' => $model::class,
                    'key' => $model->getKey(),
                ],
            );
        }

        $actualHash = self::computeHash($fresh, $column);
        if (! hash_equals($expectedHash, $actualHash)) {
            $currentUpdatedAt = self::normalizeTimestamp($fresh->getAttribute($column));

            throw new OptimisticLockException(
                currentUpdatedAt: $currentUpdatedAt !== '' ? $currentUpdatedAt : null,
                context: [
                    'model' => $model::class,
                    'key' => $model->getKey(),
                ],
            );
        }
    }

    private static function normalizeTimestamp(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC')->format('Y-m-d\TH:i:s.uP');
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return '';
    }
}
