<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Events\Ux\BlankFormPrinted;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\I18n\LangFilesTranslationStore;
use Eidos\Forms\Print\BlankPrintOptions;
use Eidos\Forms\Print\BlankPrintRenderer;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class BlankPrintController
{
    public function __construct(
        private readonly Container $container,
        private readonly BlankPrintRenderer $renderer,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function __invoke(Request $request, string $formKey): Response
    {
        return $this->show($request, $formKey);
    }

    public function show(Request $request, string $formKey): Response
    {
        if (! $request->hasValidSignature()) {
            return $this->errorResponse(
                FormErrorCode::InvalidSignature,
                'The blank print URL signature is invalid or has expired.',
                Response::HTTP_FORBIDDEN,
            );
        }

        if (! $this->isBlankPrintGloballyEnabled()) {
            return $this->errorResponse(
                FormErrorCode::FormNotFound,
                'Blank printable version is disabled.',
                Response::HTTP_NOT_FOUND,
            );
        }

        $form = $this->resolveForm($formKey);
        if (! $form instanceof AbstractForm || ! $this->isFormBlankPrintable($form->getConfig())) {
            return $this->errorResponse(
                FormErrorCode::FormNotFound,
                'Blank printable version is not available for this form.',
                Response::HTTP_NOT_FOUND,
            );
        }

        $guest = $request->query('guest') === '1';
        $isPublic = $this->isFormBlankPrintablePublic($form->getConfig());

        $activeTenant = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request, enforceStrict: false);
        $rawSignedTenant = $request->query('tenant');
        $signedTenant = is_string($rawSignedTenant) && trim($rawSignedTenant) !== '' ? trim($rawSignedTenant) : null;

        if ($signedTenant !== null && ($activeTenant === null || ! hash_equals($signedTenant, $activeTenant))) {
            if (! ($guest && $isPublic)) {
                return $this->errorResponse(
                    FormErrorCode::InvalidSignature,
                    'The blank print URL does not match the active tenant context.',
                    Response::HTTP_FORBIDDEN,
                );
            }
        }

        $formatRaw = $request->query('format', 'html');
        $format = is_string($formatRaw) ? strtolower(trim($formatRaw)) : 'html';
        if (! in_array($format, ['html', 'pdf'], true)) {
            return $this->errorResponse(
                FormErrorCode::InvalidPayload,
                'Invalid blank print format. Expected html or pdf.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $locale = null;
        $rawLocale = $request->query('locale');
        if (is_string($rawLocale) && trim($rawLocale) !== '') {
            try {
                $locale = LangFilesTranslationStore::assertValidLocale($rawLocale);
            } catch (InvalidArgumentException) {
                return $this->errorResponse(
                    FormErrorCode::InvalidPayload,
                    'Invalid locale identifier.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }
        }

        $render = function (Request $req) use ($form, $formKey, $format, $locale, $guest, $activeTenant, $signedTenant): Response {
            $options = BlankPrintOptions::fromConfig();
            if ($guest) {
                $options->asGuest();
            } else {
                $options->forUser($req->user());
            }

            if ($locale !== null) {
                $options->locale($locale);
            }

            $effectiveLocale = $locale ?? $this->defaultLocale();
            /** @var Authenticatable|null $user */
            $user = $guest ? null : $req->user();
            $actorType = $user instanceof Model ? $user->getMorphClass() : ($user instanceof Authenticatable ? $user::class : null);
            $rawActorId = $user instanceof Model ? $user->getKey() : ($user instanceof Authenticatable ? $user->getAuthIdentifier() : null);
            $actorId = is_int($rawActorId) || is_string($rawActorId) ? (string) $rawActorId : null;

            $headers = [
                'Cache-Control' => 'private, max-age=300',
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy' => 'no-referrer',
            ];

            if ($format === 'pdf') {
                $bytes = $this->renderer->toPdf($form, $options, $req);
                $safeFile = preg_replace('/[^A-Za-z0-9_-]+/', '-', $formKey) ?? 'form';
                $headers['Content-Type'] = 'application/pdf';
                $headers['Content-Disposition'] = 'inline; filename="'.trim($safeFile, '-').'-blank.pdf"';
                $response = new Response($bytes, Response::HTTP_OK, $headers);
            } else {
                $html = $this->renderer->toHtml($form, $options, $req);
                $headers['Content-Type'] = 'text/html; charset=UTF-8';
                $response = new Response($html, Response::HTTP_OK, $headers);
            }

            if ($this->container->bound('events')) {
                Event::dispatch(new BlankFormPrinted(
                    formKey: $formKey,
                    format: $format,
                    locale: $effectiveLocale,
                    guest: $guest,
                    tenantId: $signedTenant ?? $activeTenant,
                    actorType: $actorType,
                    actorId: $actorId,
                ));
            }

            return $response;
        };

        // Run per-form middleware unless the URL is explicitly guest AND the form opted in to public blank printing.
        if ($guest && $isPublic) {
            return $render($request);
        }

        $middleware = RunFormMiddleware::resolveAliases($form->getEffectiveMiddleware(), $this->container);
        if ($middleware === []) {
            return $render($request);
        }

        /** @var Response $response */
        $response = (new Pipeline($this->container))
            ->send($request)
            ->through($middleware)
            ->then($render);

        return $response;
    }

    private function resolveForm(string $formKey): ?AbstractForm
    {
        if (! $this->container->bound(FormBuilderRegistry::class)) {
            return null;
        }

        $registry = $this->container->make(FormBuilderRegistry::class);
        if (! $registry->hasForm($formKey)) {
            return null;
        }

        try {
            return $registry->resolve($formKey);
        } catch (Throwable) {
            return null;
        }
    }

    private function isBlankPrintGloballyEnabled(): bool
    {
        if (! $this->container->bound('config')) {
            return true;
        }

        return $this->container->make('config')->get('form-builder.print.blank.enabled', true) === true;
    }

    private function isFormBlankPrintable(object $config): bool
    {
        if (! method_exists($config, 'isBlankPrintable')) {
            return true;
        }

        return $config->isBlankPrintable() !== false;
    }

    private function isFormBlankPrintablePublic(object $config): bool
    {
        if (! method_exists($config, 'isBlankPrintablePublic')) {
            return false;
        }

        return $config->isBlankPrintablePublic() === true;
    }

    private function defaultLocale(): string
    {
        if ($this->container->bound('translator')) {
            $locale = $this->container->make('translator')->getLocale();
            if ($locale !== '') {
                return $locale;
            }
        }

        return 'en';
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'error' => $code->value,
            'code' => $code->value,
            'message' => $message,
        ], $status, [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
