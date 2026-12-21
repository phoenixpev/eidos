<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Closure;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

final class FormTransactionManager
{
    /**
     * Stack of active transaction ledger frames supporting nested `run()` calls.
     *
     * @var list<array{connectionName: string|null, files: list<array{disk: string, path: string, form_id: string|null}>, cleanups: list<Closure>, rollbacks: list<Closure>}>
     */
    private array $frames = [];

    public function __construct(
        private readonly ?ConnectionResolverInterface $db = null,
    ) {}

    public function isActive(): bool
    {
        return $this->frames !== [];
    }

    public function run(Closure $callback, ?string $connectionName = null): mixed
    {
        $effectiveConnectionName = $connectionName;
        if ($effectiveConnectionName === null && $this->frames !== []) {
            $effectiveConnectionName = $this->frames[count($this->frames) - 1]['connectionName'];
        }

        $frameIndex = count($this->frames);
        $this->frames[] = [
            'connectionName' => $effectiveConnectionName,
            'files' => [],
            'cleanups' => [],
            'rollbacks' => [],
        ];

        $connection = $this->db !== null
            ? $this->db->connection($effectiveConnectionName)
            : DB::connection($effectiveConnectionName);

        $hadOuterTransaction = $this->hasActiveTransaction($connection);
        $frame = null;
        $rolledBack = false;

        try {
            $result = $connection->transaction(static fn (): mixed => $callback());
        } catch (\Throwable $exception) {
            $rolledBack = true;
            $frame = array_pop($this->frames);
            if ($frame !== null) {
                $this->rollbackTrackedFiles($frame['files']);
                $this->runRollbackCallbacks($frame['rollbacks']);
            }

            throw $exception;
        } finally {
            if (! $rolledBack && count($this->frames) > $frameIndex) {
                $frame = array_pop($this->frames);
            }

            if ($rolledBack && $frame !== null) {
                $frame['files'] = [];
                $frame['cleanups'] = [];
                $frame['rollbacks'] = [];
            }
        }

        if ($frame === null) {
            return $result;
        }

        if ($this->frames !== []) {
            $parentIndex = count($this->frames) - 1;
            $this->frames[$parentIndex]['files'] = [
                ...$this->frames[$parentIndex]['files'],
                ...$frame['files'],
            ];
            $this->frames[$parentIndex]['cleanups'] = [
                ...$this->frames[$parentIndex]['cleanups'],
                ...$frame['cleanups'],
            ];
            $this->frames[$parentIndex]['rollbacks'] = [
                ...$this->frames[$parentIndex]['rollbacks'],
                ...$frame['rollbacks'],
            ];

            return $result;
        }

        $frame['rollbacks'] = [];
        $cleanups = $frame['cleanups'];
        if ($cleanups !== []) {
            if (($hadOuterTransaction || $this->hasActiveTransaction($connection)) && $connection instanceof Connection) {
                $connection->afterCommit(function () use ($cleanups): void {
                    $this->runPostCommitCleanups($cleanups);
                });
            } else {
                $this->runPostCommitCleanups($cleanups);
            }
        }

        return $result;
    }

    public function trackFile(string $disk, string $path, ?string $formId = null): void
    {
        if ($this->frames === []) {
            return;
        }

        $frameIndex = count($this->frames) - 1;
        $this->frames[$frameIndex]['files'][] = [
            'disk' => $disk,
            'path' => str_replace('\\', '/', $path),
            'form_id' => $formId,
        ];
    }

    public function onRollback(Closure $callback): void
    {
        if ($this->frames === []) {
            return;
        }

        $frameIndex = count($this->frames) - 1;
        $this->frames[$frameIndex]['rollbacks'][] = $callback;
    }

    public function afterCommit(Closure $cleanup): void
    {
        if ($this->frames === []) {
            $this->runPostCommitCleanups([$cleanup]);

            return;
        }

        $frameIndex = count($this->frames) - 1;
        $this->frames[$frameIndex]['cleanups'][] = $cleanup;
    }

    /**
     * Query transaction depth freshly because callbacks may alter the connection state.
     *
     * @phpstan-impure
     */
    private function hasActiveTransaction(ConnectionInterface $connection): bool
    {
        return $connection->transactionLevel() > 0;
    }

    /**
     * @param  list<array{disk: string, path: string, form_id: string|null}>  $files
     */
    private function rollbackTrackedFiles(array $files): void
    {
        foreach (array_reverse($files) as $entry) {
            try {
                $storage = Storage::disk($entry['disk']);
                if (! $storage->delete($entry['path'])) {
                    $this->logWarning('Failed to delete promoted form upload during rollback.', [
                        'disk' => $entry['disk'],
                        'path' => $entry['path'],
                        'form_id' => $entry['form_id'],
                    ]);
                }
            } catch (\Throwable $cleanupException) {
                $this->logWarning('Failed to roll back promoted form upload.', [
                    'disk' => $entry['disk'],
                    'path' => $entry['path'],
                    'form_id' => $entry['form_id'],
                    'exception' => $cleanupException::class,
                    'code' => $cleanupException->getCode(),
                ]);
            }
        }
    }

    /**
     * @param  list<Closure>  $callbacks
     */
    private function runRollbackCallbacks(array $callbacks): void
    {
        foreach (array_reverse($callbacks) as $callback) {
            try {
                $callback();
            } catch (\Throwable $cleanupException) {
                $this->logWarning('Failed to run form transaction rollback callback.', [
                    'exception' => $cleanupException::class,
                    'code' => $cleanupException->getCode(),
                ]);
            }
        }
    }

    /**
     * @param  list<Closure>  $cleanups
     */
    private function runPostCommitCleanups(array $cleanups): void
    {
        foreach ($cleanups as $cleanup) {
            try {
                $cleanup();
            } catch (\Throwable $cleanupException) {
                $this->logWarning('Failed to run post-commit form upload cleanup.', [
                    'exception' => $cleanupException::class,
                    'code' => $cleanupException->getCode(),
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        try {
            if (IlluminateContainer::getInstance()->bound('log')) {
                Log::warning($message, $context);
            }
        } catch (\Throwable) {
            // Logging failure must never mask the primary exception or committed transaction.
        }
    }
}
