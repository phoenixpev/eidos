<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Timers\Models\FormTimedSession;
use Eidos\Forms\Timers\TimerConfig;
use Eidos\Forms\Timers\TimerExpiry;
use Eidos\Forms\Timers\TimerService;
use Eidos\Forms\Timers\TimerStatus;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use WeakMap;

final class EnforceFormTimers
{
    public const TIMER_START_HEADER = 'X-Form-Timer-Start';

    public const TIMER_EXPIRED_HEADER = 'X-Form-Timer-Expired';

    public const TIMER_START_ATTRIBUTE = 'form_builder_timer_start_scope';

    public const TIMER_EXPIRED_ATTRIBUTE = 'form_builder_timer_expired_id';

    /** @var list<string> */
    private const MUTATION_ROUTES = [
        'form-builder.autosave.store',
        'form-builder.validate',
    ];

    /** @var WeakMap<object, array<string, true>>|null */
    private static ?WeakMap $knownTables = null;

    public function __construct(
        private readonly TimerService $timers,
    ) {}

    public static function flushTableExistsCache(): void
    {
        self::$knownTables = null;
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $startHeader = $request->header(self::TIMER_START_HEADER);
        if (is_string($startHeader) && trim($startHeader) !== '') {
            $request->attributes->set(self::TIMER_START_ATTRIBUTE, trim($startHeader));
        }

        $expiredHeader = $request->header(self::TIMER_EXPIRED_HEADER);
        if (is_string($expiredHeader) && trim($expiredHeader) !== '') {
            $request->attributes->set(self::TIMER_EXPIRED_ATTRIBUTE, trim($expiredHeader));
        }

        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if ($context instanceof ContextTokenPayload && $this->tableExists()) {
            $sessionRef = TimerService::sessionRefFromOwnerKey($context->ownerKey);
            $tenantId = TenantContext::normalize($context->tenantId);
            $timerConfig = $this->resolveTimerConfig($context->formId);
            $this->timers->expireOverdueTimers(
                graceSeconds: $timerConfig instanceof TimerConfig ? $timerConfig->graceSeconds() : null,
                formKey: $context->formId,
                sessionRef: $sessionRef,
                tenantId: $tenantId,
            );

            $route = $request->route();
            $routeName = $route instanceof Route ? $route->getName() : null;
            if (is_string($routeName) && in_array($routeName, self::MUTATION_ROUTES, true)) {
                $runKey = $context->attemptId ?? $context->idempotencyKey;
                $lockedQuery = FormTimedSession::query()
                    ->where('form_key', $context->formId)
                    ->where('session_ref', $sessionRef)
                    ->where('run_key', $runKey)
                    ->where('scope', 'form')
                    ->where('status', TimerStatus::Expired->value);

                if ($tenantId === null) {
                    $lockedQuery->whereNull('tenant_id');
                } else {
                    $lockedQuery->where('tenant_id', $tenantId);
                }

                $blocksMutations = ! ($timerConfig instanceof TimerConfig)
                    || $timerConfig->onExpire !== TimerExpiry::WarnOnly;

                if ($lockedQuery->exists() && $blocksMutations) {
                    $response = new JsonResponse([
                        'error' => FormErrorCode::TimerLocked->value,
                        'code' => FormErrorCode::TimerLocked->value,
                        'message' => 'This timed form is locked because the time limit has expired.',
                    ], 423);
                    $response->headers->set('X-Form-Server-Time', CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z'));

                    return $response;
                }
            }
        }

        $response = $next($request);

        if (! $response->headers->has('X-Form-Server-Time')) {
            $response->headers->set('X-Form-Server-Time', CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z'));
        }

        return $response;
    }

    private function resolveTimerConfig(string $formKey): ?TimerConfig
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound(FormBuilderRegistry::class)) {
            return null;
        }

        $registry = $container->make(FormBuilderRegistry::class);
        if (! $registry->hasForm($formKey)) {
            return null;
        }

        try {
            return $registry->resolve($formKey)->getConfig()->getTimerConfig();
        } catch (\Throwable) {
            return null;
        }
    }

    private function tableExists(): bool
    {
        try {
            $model = new FormTimedSession;
            $table = $model->getTable();
            $connection = $model->getConnection();
            $key = $connection->getDatabaseName().'|'.$table;

            if (self::$knownTables !== null && isset(self::$knownTables[$connection][$key])) {
                return true;
            }

            $exists = Schema::connection($connection->getName())->hasTable($table);
            if ($exists) {
                self::$knownTables ??= new WeakMap;
                $tables = self::$knownTables[$connection] ?? [];
                $tables[$key] = true;
                self::$knownTables[$connection] = $tables;
            }

            return $exists;
        } catch (\Throwable) {
            return false;
        }
    }
}
