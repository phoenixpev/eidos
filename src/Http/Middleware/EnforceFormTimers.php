<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Carbon\CarbonImmutable;
use Closure;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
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

    public function __construct(
        private readonly TimerService $timers,
    ) {}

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
            $this->timers->expireOverdueTimers(
                formKey: $context->formId,
                sessionRef: $sessionRef,
            );

            $route = $request->route();
            $routeName = $route instanceof Route ? $route->getName() : null;
            if (is_string($routeName) && in_array($routeName, self::MUTATION_ROUTES, true)) {
                $runKey = $context->attemptId ?? $context->idempotencyKey;
                $locked = FormTimedSession::query()
                    ->where('form_key', $context->formId)
                    ->where('session_ref', $sessionRef)
                    ->where('run_key', $runKey)
                    ->where('scope', 'form')
                    ->where('status', TimerStatus::Expired->value)
                    ->exists();

                if ($locked && $this->shouldBlockMutations($context->formId)) {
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

    private function shouldBlockMutations(string $formKey): bool
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound(FormBuilderRegistry::class)) {
            return true;
        }

        $registry = $container->make(FormBuilderRegistry::class);
        if (! $registry instanceof FormBuilderRegistry || ! $registry->hasForm($formKey)) {
            return true;
        }

        try {
            $form = $registry->resolve($formKey);
            if (method_exists($form, 'getTimerConfig')) {
                /** @var mixed $timerConfig */
                $timerConfig = $form->getTimerConfig();
                if ($timerConfig instanceof TimerConfig) {
                    return $timerConfig->onExpire !== TimerExpiry::WarnOnly;
                }
            }
        } catch (\Throwable) {
            return true;
        }

        return true;
    }

    private function tableExists(): bool
    {
        try {
            return Schema::hasTable(FormTimedSession::configuredTable());
        } catch (\Throwable) {
            return false;
        }
    }
}
