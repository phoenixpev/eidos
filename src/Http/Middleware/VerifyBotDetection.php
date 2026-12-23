<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Exceptions\BotClearanceRequiredException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

final class VerifyBotDetection
{
    public const RESULT_ATTRIBUTE = 'form_builder_bot_result';

    public const STACK_ATTRIBUTE = 'form_builder_bot_stack';

    /**
     * MUST only be set by server-side token/signature/owner verification code, never from request headers.
     */
    public const OFFLINE_REPLAY_ATTRIBUTE = 'form_builder_bot_offline_replay';

    public function __construct(
        private readonly BotDetectionGuard $guard,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $endpoint = 'submit'): Response
    {
        if ($endpoint === 'submit' && $request->isPrecognitive()) {
            return $next($request);
        }

        if (! $this->guard->isGloballyEnabled()) {
            return $next($request);
        }

        $contextPayload = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);

        if ($contextPayload instanceof ContextTokenPayload) {
            $formClass = $contextPayload->formClass;
            $formId = $contextPayload->formId;
            $tenantId = $contextPayload->tenantId;
            $contextFingerprint = hash('sha256', $contextPayload->idempotencyKey);
            $contextTtl = max(1, $contextPayload->expiresAt - Carbon::now()->getTimestamp());
        } elseif ($endpoint === 'submission_lookup' && $form instanceof AbstractForm) {
            $formClass = $form::class;
            $routeFormKey = $request->route('formKey');
            $formId = is_string($routeFormKey) && $routeFormKey !== '' ? $routeFormKey : $form->id();
            $tenantId = (new TenantContext)->resolveNormalized($request, enforceStrict: false);
            $contextFingerprint = hash('sha256', 'submission_lookup:'.$formId.':'.($tenantId ?? 'global'));
            $contextTtl = 300;
        } else {
            return $next($request);
        }

        $stack = $request->attributes->get(self::STACK_ATTRIBUTE);
        if (! $stack instanceof BotDetectionStack) {
            $stack = $this->guard->resolveStackForForm($formClass, $formId, $endpoint);
        }

        if ($stack === null) {
            BotDetectionGuard::stripReservedInput($request);

            return $next($request);
        }

        $offlineReplay = $request->attributes->get(self::OFFLINE_REPLAY_ATTRIBUTE) === true;

        try {
            $result = $this->guard->verify(
                request: $request,
                stack: $stack,
                formKey: $formId,
                formClass: $formClass,
                endpoint: $endpoint,
                contextFingerprint: $contextFingerprint,
                tenantId: $tenantId,
                user: $request->user(),
                offlineReplay: $offlineReplay,
                contextTtlSeconds: $contextTtl,
            );
        } catch (BotClearanceRequiredException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode);
        }

        $request->attributes->set(self::RESULT_ATTRIBUTE, $result);

        if ($result->allowed()) {
            return $next($request);
        }

        $resolved = $this->guard->manager()->stack($stack, $endpoint);
        $code = BotDetectionGuard::errorCodeFor($result);
        $retryAfter = $code === FormErrorCode::BotUnavailable
            ? $this->guard->manager()->circuitBreaker()->cooldownSeconds()
            : null;
        $details = BotDetectionGuard::errorDetailsFor($result, $resolved, $retryAfter);
        $reason = is_string($details['reason'] ?? null) ? $details['reason'] : null;
        $message = BotDetectionGuard::localizedMessageFor($code, $reason);

        $status = $code === FormErrorCode::BotUnavailable
            ? Response::HTTP_SERVICE_UNAVAILABLE
            : Response::HTTP_UNPROCESSABLE_ENTITY;

        $headers = $retryAfter !== null ? ['Retry-After' => (string) $retryAfter] : [];

        return new JsonResponse([
            'error' => $code->value,
            'code' => $code->value,
            'message' => $message,
            'details' => $details,
        ], $status, $headers);
    }
}
