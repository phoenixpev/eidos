<?php

declare(strict_types=1);

namespace Eidos\Forms\Logic;

use Closure;
use Eidos\Forms\Contracts\ServerConditionContract;
use Eidos\Forms\Events\ServerConditionEvaluated;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * Evaluates server conditions with declared-deps isolation, caching, soft timeout logging,
 * opt-in event dispatch (zero values), and instance-local test fakes (Octane-safe).
 */
final class ServerConditionEvaluator
{
    /** @var array<string, bool> */
    private array $fakes = [];

    /** @var list<array{key: string, scope: ?string, values: array<string, mixed>, result: bool}> */
    private array $recorded = [];

    public function __construct(
        private readonly ?CacheRepository $cache = null,
        private readonly ?Container $container = null,
        private readonly ?Dispatcher $events = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly int $defaultCacheTtl = 60,
        private readonly int $timeoutMs = 3000,
        private readonly bool $dispatchEvents = false,
    ) {}

    public function fake(string $key, bool $result, ?string $scope = null): self
    {
        $fakeKey = $scope !== null && $scope !== '' ? "{$key}@{$scope}" : $key;
        $this->fakes[$fakeKey] = $result;

        return $this;
    }

    /**
     * @return list<array{key: string, scope: ?string, values: array<string, mixed>, result: bool}>
     */
    public function recordedEvaluations(): array
    {
        return $this->recorded;
    }

    public function clearFakes(): void
    {
        $this->fakes = [];
        $this->recorded = [];
    }

    /**
     * @param  array<string, mixed>  $declaredValues  ONLY normalized values for `$definition->dependsOn`.
     * @param  array<string, mixed>|null  $scopeRow
     * @param  array{context: array<string, mixed>, user: array<string, mixed>}  $variables
     */
    public function evaluate(
        string $formKey,
        ServerConditionDefinition $definition,
        array $declaredValues,
        ?string $scope = null,
        ?array $scopeRow = null,
        ?Authenticatable $user = null,
        string|int|null $tenantId = null,
        ?Model $subject = null,
        array $variables = ['context' => [], 'user' => []],
        ?string $guestKey = null,
        bool $bypassCache = false,
    ): bool {
        $startNs = hrtime(true);
        $restricted = $this->filterDeclaredValues($definition, $declaredValues);
        $flagKey = $scope !== null && $scope !== '' ? "{$definition->key}@{$scope}" : $definition->key;

        if (array_key_exists($flagKey, $this->fakes) || array_key_exists($definition->key, $this->fakes)) {
            $result = $this->fakes[$flagKey] ?? $this->fakes[$definition->key];
            $this->recorded[] = [
                'key' => $definition->key,
                'scope' => $scope,
                'values' => $restricted,
                'result' => $result,
            ];
            $this->maybeDispatch($formKey, $definition->key, $scope, $result, false, $startNs);

            return $result;
        }

        $ttl = $bypassCache ? 0 : ($definition->cacheFor ?? $this->defaultCacheTtl);
        $cacheKey = $this->buildCacheKey(
            tenantId: $tenantId,
            formKey: $formKey,
            key: $definition->key,
            scope: $scope,
            user: $user,
            guestKey: $guestKey,
            declaredValues: $restricted,
        );

        if ($ttl > 0 && $this->cache !== null) {
            $cached = $this->cache->get($cacheKey);
            if (is_bool($cached)) {
                $this->recorded[] = [
                    'key' => $definition->key,
                    'scope' => $scope,
                    'values' => $restricted,
                    'result' => $cached,
                ];
                $this->maybeDispatch($formKey, $definition->key, $scope, $cached, true, $startNs);

                return $cached;
            }
        }

        $context = new ServerConditionContext(
            values: $restricted,
            scopeRow: $scopeRow,
            user: $user,
            tenantId: $tenantId,
            subject: $subject,
            variables: $variables,
        );

        $result = false;
        try {
            $handler = $this->resolveHandler($definition->handler);
            $result = (bool) $handler($context);
        } catch (\Throwable $e) {
            $container = $this->container ?? IlluminateContainer::getInstance();
            try {
                if ($container->bound(ExceptionHandler::class)) {
                    $exceptionHandler = $container->make(ExceptionHandler::class);
                    if ($exceptionHandler instanceof ExceptionHandler) {
                        $exceptionHandler->report($e);
                    }
                }
            } catch (\Throwable) {
                // Reporting failures must not suppress the fail-closed false result.
            }

            $logContext = [
                'form_key' => $formKey,
                'condition_key' => $definition->key,
                'scope' => $scope,
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ];
            if ($this->logger !== null) {
                $this->logger->warning('Server condition evaluation failed.', $logContext);
            } elseif ($container->bound('log')) {
                $log = $container->make('log');
                if ($log instanceof LoggerInterface) {
                    $log->warning('Server condition evaluation failed.', $logContext);
                }
            }
            $result = false;
        }

        $elapsedMs = (hrtime(true) - $startNs) / 1_000_000.0;
        if ($this->timeoutMs > 0 && $elapsedMs > $this->timeoutMs) {
            $this->logger?->warning('Server condition evaluation exceeded soft timeout.', [
                'form_key' => $formKey,
                'condition_key' => $definition->key,
                'scope' => $scope,
                'duration_ms' => round($elapsedMs, 2),
                'timeout_ms' => $this->timeoutMs,
            ]);
            $result = false;
        } elseif ($ttl > 0 && $this->cache !== null) {
            $this->cache->put($cacheKey, $result, $ttl);
        }

        $this->recorded[] = [
            'key' => $definition->key,
            'scope' => $scope,
            'values' => $restricted,
            'result' => $result,
        ];
        $this->maybeDispatch($formKey, $definition->key, $scope, $result, false, $startNs);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $declaredValues
     */
    public function buildCacheKey(
        string|int|null $tenantId,
        string $formKey,
        string $key,
        ?string $scope,
        ?Authenticatable $user,
        ?string $guestKey,
        array $declaredValues,
    ): string {
        $tenantPart = $tenantId !== null && $tenantId !== '' ? (string) $tenantId : 'global';
        $scopePart = $scope !== null && $scope !== '' ? $scope : 'root';
        $actorId = $user?->getAuthIdentifier();
        $actorPart = $user !== null
            ? 'u:'.(is_scalar($actorId) ? (string) $actorId : 'unknown')
            : 'g:'.($guestKey !== null && $guestKey !== '' ? $guestKey : 'anon');

        $canonical = self::canonicalize($declaredValues);
        $depsHash = hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');

        return "fb:sc:{$tenantPart}:{$formKey}:{$key}:{$scopePart}:{$actorPart}:{$depsHash}";
    }

    /**
     * @param  array<string, mixed>  $rawValues
     * @return array<string, mixed>
     */
    private function filterDeclaredValues(ServerConditionDefinition $definition, array $rawValues): array
    {
        $filtered = [];
        foreach ($definition->dependsOn as $dep) {
            $filtered[$dep] = array_key_exists($dep, $rawValues) ? $rawValues[$dep] : null;
        }

        return $filtered;
    }

    /**
     * @param  Closure(ServerConditionContext): bool|class-string<ServerConditionContract>|ServerConditionContract  $handler
     * @return Closure(ServerConditionContext): bool
     */
    private function resolveHandler(Closure|string|ServerConditionContract $handler): Closure
    {
        if ($handler instanceof Closure) {
            return $handler;
        }

        if ($handler instanceof ServerConditionContract) {
            return static fn (ServerConditionContext $ctx): bool => $handler->evaluate($ctx);
        }

        $instance = $this->container !== null
            ? $this->container->make($handler)
            : new $handler;

        if (! $instance instanceof ServerConditionContract) {
            throw new \InvalidArgumentException("Server condition handler [{$handler}] must implement ServerConditionContract.");
        }

        return static fn (ServerConditionContext $ctx): bool => $instance->evaluate($ctx);
    }

    private function maybeDispatch(
        string $formKey,
        string $key,
        ?string $scope,
        bool $result,
        bool $cacheHit,
        int $startNs,
    ): void {
        if (! $this->dispatchEvents || $this->events === null) {
            return;
        }

        $durationMs = (hrtime(true) - $startNs) / 1_000_000.0;
        $this->events->dispatch(new ServerConditionEvaluated(
            formKey: $formKey,
            key: $key,
            scope: $scope,
            result: $result,
            cacheHit: $cacheHit,
            durationMs: round($durationMs, 3),
        ));
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::canonicalize(...), $value);
        }

        ksort($value);
        foreach ($value as $k => $v) {
            $value[$k] = self::canonicalize($v);
        }

        return $value;
    }
}
