<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Exceptions\BotClearanceRequiredException;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use ReflectionObject;
use Symfony\Component\HttpFoundation\Response;

final class BotVerificationController
{
    public function __construct(
        private readonly BotDetectionGuard $guard,
        private readonly Container $container,
    ) {}

    public function __invoke(Request $request, string $formKey): JsonResponse
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload || ! hash_equals($context->formId, $formKey)) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'code' => InvalidContextTokenException::ERROR_CODE,
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.invalid_context_token',
                    'The form context token is invalid or has expired.',
                ),
            ], InvalidContextTokenException::STATUS_CODE, $this->responseHeaders($request));
        }

        $form = $this->resolveForm($request, $context);
        if (! $form instanceof AbstractForm) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'code' => InvalidContextTokenException::ERROR_CODE,
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.errors.invalid_context_token',
                    'The form context token references an invalid form class.',
                ),
            ], InvalidContextTokenException::STATUS_CODE, $this->responseHeaders($request));
        }

        $stack = $this->resolveStack($request, $form, $context);
        if ($stack === null) {
            return new JsonResponse([
                'error' => FormErrorCode::BotCheckFailed->value,
                'code' => FormErrorCode::BotCheckFailed->value,
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.bot_detection.blocked',
                    'Bot verification is not configured for this form.',
                ),
                'details' => [
                    'decision' => 'block',
                    'reason' => 'not_configured',
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, $this->responseHeaders($request));
        }

        $contextFingerprint = hash('sha256', $context->idempotencyKey);
        $contextTtl = max(1, $context->expiresAt - Carbon::now()->getTimestamp());
        $offlineReplay = $request->attributes->get(VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE) === true;
        $user = $request->user();

        try {
            $result = $this->guard->verify(
                request: $request,
                stack: $stack,
                formKey: $context->formId,
                formClass: $context->formClass,
                endpoint: 'verify',
                contextFingerprint: $contextFingerprint,
                tenantId: $context->tenantId,
                user: $user instanceof Authenticatable ? $user : null,
                offlineReplay: $offlineReplay,
                contextTtlSeconds: $contextTtl,
            );
        } catch (BotClearanceRequiredException $exception) {
            return new JsonResponse(
                $exception->toArray(),
                $exception->statusCode,
                $this->responseHeaders($request),
            );
        } catch (FormBuilderException $exception) {
            return new JsonResponse(
                $exception->toArray(),
                $exception->statusCode,
                $this->responseHeaders($request),
            );
        }

        $resolved = $this->guard->manager()->stack($stack, 'verify');

        if ($result->allowed()) {
            $clearance = $this->guard->issueClearance(
                result: $result,
                stack: $resolved,
                formKey: $context->formId,
                tenantId: $context->tenantId,
                contextFingerprint: $contextFingerprint,
            );

            return new JsonResponse(
                $clearance,
                Response::HTTP_OK,
                $this->responseHeaders($request),
            );
        }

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

        $extra = $retryAfter !== null ? ['Retry-After' => (string) $retryAfter] : [];

        return new JsonResponse([
            'error' => $code->value,
            'code' => $code->value,
            'message' => $message,
            'details' => $details,
        ], $status, $this->responseHeaders($request, $extra));
    }

    private function resolveForm(Request $request, ContextTokenPayload $context): ?AbstractForm
    {
        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if ($form instanceof AbstractForm) {
            return $form;
        }

        $resolved = $this->container->make($context->formClass);

        return $resolved instanceof AbstractForm ? $resolved : null;
    }

    private function resolveStack(Request $request, AbstractForm $form, ContextTokenPayload $context): ?BotDetectionStack
    {
        $attrStack = $request->attributes->get(VerifyBotDetection::STACK_ATTRIBUTE);
        if ($attrStack instanceof BotDetectionStack) {
            return $attrStack;
        }

        $config = $form->getConfig();
        $reflection = new ReflectionObject($config);

        if ($reflection->hasMethod('isBotDetectionDisabled')) {
            if ($reflection->getMethod('isBotDetectionDisabled')->invoke($config) === true) {
                return null;
            }
        }

        if ($reflection->hasMethod('getBotDetectionStack')) {
            $configured = $reflection->getMethod('getBotDetectionStack')->invoke($config);
            if ($configured instanceof BotDetectionStack) {
                return $configured;
            }
        }

        return $this->guard->resolveStackForForm($context->formClass, $context->formId, 'verify');
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private function responseHeaders(Request $request, array $extra = []): array
    {
        $headers = [
            'Cache-Control' => 'no-store',
            ...$extra,
        ];

        if ($request->hasSession()) {
            $rawLifetime = $this->container->bound('config')
                ? $this->container->make('config')->get('session.lifetime', 120)
                : 120;
            $minutes = is_int($rawLifetime) && $rawLifetime > 0
                ? $rawLifetime
                : (is_numeric($rawLifetime) && (int) $rawLifetime > 0 ? (int) $rawLifetime : 120);

            $headers['X-Form-Session-Expires'] = CarbonImmutable::now('UTC')
                ->addMinutes($minutes)
                ->toIso8601ZuluString();
        }

        return $headers;
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : $fallback;
    }
}
