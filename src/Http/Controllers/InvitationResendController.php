<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Access\InvitationAccessGate;
use Eidos\Forms\Access\InvitationManager;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use ReflectionObject;
use Symfony\Component\HttpFoundation\Response;

final class InvitationResendController
{
    public function __construct(
        private readonly InvitationManager $invitations,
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

        $gate = $this->resolveInvitationGate($form);
        if ($gate === null || ! $gate->allowsSelfServiceResend()) {
            return new JsonResponse([
                'error' => FormErrorCode::Forbidden->value,
                'code' => FormErrorCode::Forbidden->value,
                'message' => $this->translatedMessage(
                    'form-builder::form-builder.access.invitation_resend_disabled',
                    'Self-service invitation resend is not enabled for this form.',
                ),
            ], Response::HTTP_FORBIDDEN, $this->responseHeaders($request));
        }

        $rawEmail = $request->input('email');
        if (is_string($rawEmail) && trim($rawEmail) !== '') {
            $this->invitations->selfServiceResend(
                email: $rawEmail,
                formKey: $context->formId,
                tenantId: $context->tenantId,
                landingRoute: $gate->getLandingRoute(),
                routeParams: $gate->getLandingRouteParams(),
            );
        }

        // Always return the exact same 202 response body regardless of whether the email exists.
        return $this->acceptedResponse($request);
    }

    private function acceptedResponse(Request $request): JsonResponse
    {
        return new JsonResponse([
            'accepted' => true,
            'message' => $this->translatedMessage(
                'form-builder::form-builder.access.invitation_resent',
                "If that address is on the invitation list, we've sent a new link.",
            ),
        ], Response::HTTP_ACCEPTED, $this->responseHeaders($request));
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

    private function resolveInvitationGate(AbstractForm $form): ?InvitationAccessGate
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
            if ($gate instanceof InvitationAccessGate) {
                return $gate;
            }
        }

        return null;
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
