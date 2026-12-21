<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class GuestFormController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control' => 'no-store',
    ];

    public function __construct(
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function show(Request $request, string $formKey, string $token): Response
    {
        if (! $request->hasValidSignature()) {
            return $this->errorResponse(
                'guest_link_invalid',
                'form-builder::form-builder.errors.guest_link_invalid',
                'This guest link is invalid or has expired.',
                403,
            );
        }

        $tenantContext = $this->tenantContext ?? new TenantContext($this->container);

        try {
            $expectedTenantId = $tenantContext->resolve($request);
        } catch (InvalidTenantContextException) {
            return $this->errorResponse(
                InvalidTenantContextException::ERROR_CODE,
                'form-builder::form-builder.errors.invalid_tenant_context',
                'A valid tenant context is required for this form.',
                InvalidTenantContextException::STATUS_CODE,
            );
        }

        try {
            $payload = ContextSigner::verifyGuestToken(
                token: $token,
                request: $request,
                expectedFormKey: $formKey,
                expectedTenantId: $expectedTenantId,
            );
        } catch (InvalidContextTokenException) {
            return $this->errorResponse(
                'guest_link_invalid',
                'form-builder::form-builder.errors.guest_link_invalid',
                'This guest link is invalid or has expired.',
                403,
            );
        }

        $form = $this->container->make($payload->formClass);
        if (! $form instanceof AbstractForm) {
            return $this->errorResponse(
                'guest_link_invalid',
                'form-builder::form-builder.errors.guest_link_invalid',
                'This guest link is invalid or has expired.',
                403,
            );
        }

        $guestContext = is_array($payload->meta['guestContext'] ?? null)
            ? $payload->meta['guestContext']
            : [];

        $authContext = [
            'user' => $request->user(),
            'record' => $form->getRecord(),
            'form' => $form,
            'request' => $request,
            'guestContext' => $guestContext,
        ];

        $serializer = $this->container->make(SchemaSerializer::class);
        $effective = $serializer->resolveEffectiveSchema(
            form: $form,
            request: $request,
            context: $authContext,
            tenantId: $payload->tenantId,
            resolveTenant: false,
        );

        if (! $effective['config']->allowsGuestLinks()) {
            return $this->errorResponse(
                'guest_link_disabled',
                'form-builder::form-builder.errors.guest_link_disabled',
                'Guest links are not enabled for this form.',
                403,
            );
        }

        $linkId = ContextSigner::extractGuestLinkId($payload->ownerKey);
        if ($linkId === null) {
            return $this->errorResponse(
                'guest_link_invalid',
                'form-builder::form-builder.errors.guest_link_invalid',
                'This guest link is invalid or has expired.',
                403,
            );
        }

        $singleUse = ($payload->meta['singleUse'] ?? false) === true;
        if ($singleUse && ContextSigner::isGuestLinkConsumed($formKey, $linkId, $payload->tenantId)) {
            return $this->errorResponse(
                'guest_link_consumed',
                'form-builder::form-builder.errors.guest_link_consumed',
                'This guest link has already been used.',
                410,
            );
        }

        if ($request->hasSession()) {
            $binding = ContextSigner::guestSessionBinding($request, $payload->ownerKey);
            $request->session()->put(ContextSigner::GUEST_SESSION_KEY_PREFIX.$linkId, $binding);
        }

        $request->attributes->set(ContextSigner::GUEST_LINK_ATTRIBUTE, [
            'ownerKey' => $payload->ownerKey,
            'linkId' => $linkId,
            'singleUse' => $singleUse,
            'expiresAt' => $payload->expiresAt,
            'guestContext' => $guestContext,
        ]);

        $props = $serializer->serialize(
            form: $form,
            request: $request,
            preResolvedEffective: $effective,
        );

        $inertiaComponent = $this->guestInertiaComponent();
        if (
            $inertiaComponent !== null
            && class_exists(Inertia::class)
            && ! ($request->expectsJson() && ! $request->header('X-Inertia'))
        ) {
            $response = Inertia::render($inertiaComponent, [
                'form' => $props,
            ])->toResponse($request);

            foreach (self::SECURITY_HEADERS as $header => $value) {
                $response->headers->set($header, $value);
            }

            return $response;
        }

        return new JsonResponse($props, 200, self::SECURITY_HEADERS);
    }

    private function guestInertiaComponent(): ?string
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $component = $this->container->make('config')->get('form-builder.guest.inertia_component');

        return is_string($component) && trim($component) !== '' ? trim($component) : null;
    }

    private function errorResponse(string $code, string $translationKey, string $fallback, int $status): JsonResponse
    {
        $translated = trans($translationKey);
        $message = is_string($translated) && $translated !== $translationKey ? $translated : $fallback;

        return new JsonResponse([
            'error' => $code,
            'message' => $message,
        ], $status, self::SECURITY_HEADERS);
    }
}
