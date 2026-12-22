<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Access\FormAccessContext;
use Eidos\Forms\Access\PasswordAccessGate;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\BotDetection\BotDetectionResult;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Exceptions\BotClearanceRequiredException;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use ReflectionObject;
use Symfony\Component\HttpFoundation\Response;

final class AccessUnlockController
{
    public function __construct(
        private readonly Container $container,
        private readonly ValidatorFactory $validatorFactory,
        private readonly SchemaSerializer $serializer,
        private readonly ?BotDetectionGuard $botGuard = null,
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

        $gate = $this->resolvePasswordGate($form);
        if ($gate === null) {
            return new JsonResponse([
                'error' => FormErrorCode::AccessLocked->value,
                'code' => FormErrorCode::AccessLocked->value,
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.access.locked',
                    'Password access is not configured for this form.',
                ),
                'details' => [
                    'reason' => 'gate_not_configured',
                ],
            ], Response::HTTP_FORBIDDEN, $this->responseHeaders($request));
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'password' => ['required', 'string', 'max:1024'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The given data was invalid.',
                'details' => [
                    'errors' => $validator->errors()->toArray(),
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, $this->responseHeaders($request));
        }

        $rawPassword = $request->input('password');
        $password = is_string($rawPassword) ? $rawPassword : '';
        $user = $request->user();

        $accessContext = new FormAccessContext(
            formKey: $context->formId,
            tenantId: $context->tenantId,
            request: $request,
            user: $user instanceof Authenticatable ? $user : null,
            contextPayload: $context,
            form: $form,
        );

        $botTokenVerified = false;
        $middlewareBotResult = $request->attributes->get(VerifyBotDetection::RESULT_ATTRIBUTE);
        if (
            $middlewareBotResult instanceof BotDetectionResult
            && $middlewareBotResult->allowed()
            && ! $middlewareBotResult->skipped
            && ! $middlewareBotResult->observed
        ) {
            $botTokenVerified = true;
        }

        // Skip remote bot verification if the IP is already locked out so attemptUnlock() immediately returns 429.
        $currentState = $gate->resolve($accessContext);
        if ($currentState->reason !== 'locked_out' && $gate->requiresBotToken($accessContext) && ! $botTokenVerified) {
            $escalation = $this->escalateToBotVerification($request, $form, $context);
            if ($escalation instanceof JsonResponse) {
                return $escalation;
            }

            $botTokenVerified = $escalation;
        }

        try {
            $gate->attemptUnlock($accessContext, $password, $botTokenVerified);
        } catch (FormBuilderException $exception) {
            $extra = [];
            if ($exception->statusCode === Response::HTTP_TOO_MANY_REQUESTS) {
                $retryAfter = $exception->details['retryAfter'] ?? null;
                if (is_numeric($retryAfter) && (int) $retryAfter > 0) {
                    $extra['Retry-After'] = (string) (int) $retryAfter;
                }
            }

            return new JsonResponse(
                $exception->toArray(),
                $exception->statusCode,
                $this->responseHeaders($request, $extra),
            );
        }

        $payload = [
            'granted' => true,
            'reload' => $gate->getUnlockResponse() !== 'schema',
        ];

        if ($request->hasSession()) {
            $payload['csrfToken'] = $request->session()->token();
        } else {
            $headlessGrant = $gate->issueHeadlessGrant($accessContext);
            if ($headlessGrant !== null) {
                $payload['accessGrant'] = $headlessGrant;
            }
        }

        if ($gate->getUnlockResponse() === 'schema') {
            $payload['schema'] = $this->serializer->serialize($form, $request);
        }

        return new JsonResponse(
            $payload,
            Response::HTTP_OK,
            $this->responseHeaders($request),
        );
    }

    /**
     * Run E04 token verification when form-wide unlock attempts exceed threshold.
     */
    private function escalateToBotVerification(
        Request $request,
        AbstractForm $form,
        ContextTokenPayload $context,
    ): bool|JsonResponse {
        $guard = $this->botGuard;
        if ($guard === null && $this->container->bound(BotDetectionGuard::class)) {
            $guard = $this->container->make(BotDetectionGuard::class);
        }

        if ($guard === null || ! $guard->isGloballyEnabled()) {
            return false;
        }

        $stack = $this->resolveBotStack($request, $form, $context, $guard);
        if ($stack === null) {
            return false;
        }

        $contextFingerprint = hash('sha256', $context->idempotencyKey);
        $contextTtl = max(1, $context->expiresAt - Carbon::now()->getTimestamp());
        $offlineReplay = $request->attributes->get(VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE) === true;
        $user = $request->user();

        try {
            $result = $guard->verify(
                request: $request,
                stack: $stack,
                formKey: $context->formId,
                formClass: $context->formClass,
                endpoint: 'access_unlock',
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

        if ($result->allowed()) {
            return ! $result->skipped && ! $result->observed;
        }

        $resolved = $guard->manager()->stack($stack, 'access_unlock');
        $code = BotDetectionGuard::errorCodeFor($result);
        $retryAfter = $code === FormErrorCode::BotUnavailable
            ? $guard->manager()->circuitBreaker()->cooldownSeconds()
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

    private function resolvePasswordGate(AbstractForm $form): ?PasswordAccessGate
    {
        $config = $form->getConfig();
        $reflection = new ReflectionObject($config);
        if (! $reflection->hasMethod('getAccessGates')) {
            return null;
        }

        $gates = $reflection->getMethod('getAccessGates')->invoke($config);
        if (! is_array($gates)) {
            return null;
        }

        foreach ($gates as $gate) {
            if ($gate instanceof PasswordAccessGate) {
                return $gate;
            }
        }

        return null;
    }

    private function resolveBotStack(
        Request $request,
        AbstractForm $form,
        ContextTokenPayload $context,
        BotDetectionGuard $guard,
    ): ?BotDetectionStack {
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

        return $guard->resolveStackForForm($context->formClass, $context->formId, 'access_unlock');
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
