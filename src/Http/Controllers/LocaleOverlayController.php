<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Closure;
use Eidos\Forms\DataProviders\SelectedHydrator;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\I18n\TranslationOverlayBuilder;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class LocaleOverlayController
{
    public const string PERSISTER_BINDING = 'form-builder.locale-persister';

    public function __construct(
        private readonly Container $container,
        private readonly TranslationOverlayBuilder $builder,
    ) {}

    public function __invoke(Request $request, string $formKey, string $locale): Response
    {
        return $this->show($request, $formKey, $locale);
    }

    public function show(Request $request, string $formKey, string $locale): Response
    {
        $resolved = $this->resolveContextAndForm($request, $formKey);
        if ($resolved === null) {
            return $this->errorResponse(
                FormErrorCode::InvalidContextToken,
                'The form context token is invalid or has expired.',
                Response::HTTP_FORBIDDEN,
            );
        }

        [$context, $form] = $resolved;

        if (! $this->builder->isLocaleAvailable($form, $locale)) {
            return $this->errorResponse(
                FormErrorCode::LocaleNotAvailable,
                'The requested locale is not available for this form.',
                Response::HTTP_NOT_FOUND,
            );
        }

        $overlay = $this->builder->build($form, $locale, $context->tenantId, $request);

        $clientHash = $request->header('X-Form-Structure-Hash');
        if (! is_string($clientHash) || trim($clientHash) === '') {
            $queryHash = $request->query('structureHash');
            $clientHash = is_string($queryHash) ? trim($queryHash) : '';
        } else {
            $clientHash = trim($clientHash);
        }

        if ($clientHash !== '' && ! hash_equals($overlay['structureHash'], $clientHash)) {
            return new JsonResponse([
                'message' => 'The form structure differs for the requested locale; reload the schema.',
                'code' => FormErrorCode::StructureMismatch->value,
                'details' => [
                    'structureHash' => $overlay['structureHash'],
                ],
            ], Response::HTTP_CONFLICT, [
                'Cache-Control' => 'no-store',
                'Vary' => 'X-Form-Context-Token, X-Form-Structure-Hash',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $this->persistLocale($request, $overlay['locale']);

        $json = json_encode($overlay, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $etag = '"'.hash('sha256', $json).'"';
        $headers = [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'private, max-age=300',
            'ETag' => $etag,
            'Vary' => 'X-Form-Context-Token, X-Form-Structure-Hash',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $ifNoneMatch = $request->header('If-None-Match');
        if (SelectedHydrator::etagMatches(is_string($ifNoneMatch) ? $ifNoneMatch : null, $etag)) {
            return new Response('', Response::HTTP_NOT_MODIFIED, $headers);
        }

        return new Response($json, Response::HTTP_OK, $headers);
    }

    private function persistLocale(Request $request, string $locale): void
    {
        if (! $this->container->bound('config')) {
            return;
        }

        $persist = $this->container->make('config')->get('form-builder.i18n.persist', 'session');
        if ($persist === 'session' && $request->hasSession()) {
            $request->session()->put('form_builder.locale', $locale);

            return;
        }

        if ($persist === 'user_preference' && $request->user() !== null && $this->container->bound(self::PERSISTER_BINDING)) {
            $persister = $this->container->make(self::PERSISTER_BINDING);
            if ($persister instanceof Closure) {
                $persister($request->user(), $locale);
            }
        }
    }

    /**
     * @return array{0: ContextTokenPayload, 1: AbstractForm}|null
     */
    private function resolveContextAndForm(Request $request, string $formKey): ?array
    {
        $context = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $context instanceof ContextTokenPayload || ! hash_equals($context->formId, $formKey)) {
            return null;
        }

        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        if (! $form instanceof AbstractForm) {
            $resolved = $this->container->make($context->formClass);
            if (! $resolved instanceof AbstractForm) {
                return null;
            }

            $form = $resolved;
        }

        return [$context, $form];
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'message' => $message,
            'code' => $code->value,
        ], $status, [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
