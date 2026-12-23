<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Notifications\Models\FormNotificationSuppression;
use Eidos\Forms\Notifications\SuppressionList;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class NotificationUnsubscribeController
{
    /** @var array<string, string> */
    private const array SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    private const string HTML_CSP = "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'";

    public function __construct(
        private readonly SuppressionList $suppressions,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
    ) {}

    public function show(Request $request): Response
    {
        $verified = $this->verifySignedParams($request);
        if ($verified instanceof JsonResponse) {
            return $verified;
        }

        // Build the signed action path canonically from the named store route.
        $queryParams = [];
        foreach ($request->query() as $key => $value) {
            if (is_string($key) && (is_string($value) || is_int($value))) {
                $queryParams[$key] = $value;
            }
        }
        $actionUrl = URL::route('form-builder.notifications.unsubscribe.store', $queryParams, absolute: false);
        $props = [
            'scope' => $verified['scope'],
            'actionUrl' => $actionUrl,
        ];

        $inertiaComponent = $this->readStringConfigOrNull('form-builder.notifications.unsubscribe_inertia_component');
        if (
            $inertiaComponent !== null
            && class_exists(Inertia::class)
            && ! ($request->wantsJson() && ! $request->header('X-Inertia'))
        ) {
            $response = Inertia::render($inertiaComponent, $props)->toResponse($request);
            foreach (self::SECURITY_HEADERS as $header => $value) {
                $response->headers->set($header, $value);
            }

            return $response;
        }

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return new JsonResponse($props, Response::HTTP_OK, self::SECURITY_HEADERS);
        }

        $csrfToken = $request->hasSession() ? $request->session()->token() : '';

        return new HttpResponse(
            $this->renderConfirmHtml($verified['scope'], $actionUrl, $csrfToken),
            Response::HTTP_OK,
            [
                ...self::SECURITY_HEADERS,
                'Content-Type' => 'text/html; charset=UTF-8',
                'Content-Security-Policy' => self::HTML_CSP,
                'X-Robots-Tag' => 'noindex, nofollow',
            ],
        );
    }

    public function store(Request $request): Response
    {
        $verified = $this->verifySignedParams($request);
        if ($verified instanceof JsonResponse) {
            return $verified;
        }

        $suppression = $this->suppressions->suppressHash(
            emailHash: $verified['emailHash'],
            reason: FormNotificationSuppression::REASON_UNSUBSCRIBE,
            scope: $verified['scope'],
            tenantId: $verified['tenantId'],
        );

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return new JsonResponse([
                'unsubscribed' => true,
                'scope' => $suppression->scope,
            ], Response::HTTP_OK, self::SECURITY_HEADERS);
        }

        return new HttpResponse(
            $this->renderConfirmationHtml($suppression->scope),
            Response::HTTP_OK,
            [
                ...self::SECURITY_HEADERS,
                'Content-Type' => 'text/html; charset=UTF-8',
                'Content-Security-Policy' => self::HTML_CSP,
                'X-Robots-Tag' => 'noindex, nofollow',
            ],
        );
    }

    /**
     * RFC 8058 CSRF-exempt one-click unsubscribe handler.
     */
    public function oneClick(Request $request): Response
    {
        $verified = $this->verifySignedParams($request);
        if ($verified instanceof JsonResponse) {
            return $verified;
        }

        if (! $this->hasValidOneClickBody($request)) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'RFC 8058 one-click unsubscribe requires List-Unsubscribe=One-Click in the request body.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        $suppression = $this->suppressions->suppressHash(
            emailHash: $verified['emailHash'],
            reason: FormNotificationSuppression::REASON_UNSUBSCRIBE,
            scope: $verified['scope'],
            tenantId: $verified['tenantId'],
        );

        if ($request->wantsJson()) {
            return new JsonResponse([
                'unsubscribed' => true,
                'scope' => $suppression->scope,
            ], Response::HTTP_OK, self::SECURITY_HEADERS);
        }

        return new HttpResponse(
            'Unsubscribed',
            Response::HTTP_OK,
            [
                ...self::SECURITY_HEADERS,
                'Content-Type' => 'text/plain; charset=UTF-8',
            ],
        );
    }

    /**
     * @return array{emailHash: string, scope: string, tenantId: string|null}|JsonResponse
     */
    private function verifySignedParams(Request $request): array|JsonResponse
    {
        if (! $request->hasValidSignature()) {
            return new JsonResponse([
                'error' => FormErrorCode::Forbidden->value,
                'code' => FormErrorCode::Forbidden->value,
                'message' => 'This unsubscribe link is invalid or has expired.',
            ], Response::HTTP_FORBIDDEN, self::SECURITY_HEADERS);
        }

        $validator = $this->validatorFactory->make($request->query(), [
            'email_hash' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'scope' => ['nullable', 'string', 'max:'.SuppressionList::MAX_SCOPE_LENGTH],
            'tenant_id' => ['nullable', 'string', 'max:64'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => 'The unsubscribe link parameters are invalid.',
                'details' => [
                    'errors' => $validator->errors()->toArray(),
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        $rawEmailHash = $request->query('email_hash');
        $emailHash = is_string($rawEmailHash) ? strtolower(trim($rawEmailHash)) : '';

        $rawScope = $request->query('scope');
        try {
            $scope = SuppressionList::normalizeScope(
                is_string($rawScope) && trim($rawScope) !== ''
                    ? $rawScope
                    : FormNotificationSuppression::SCOPE_ALL,
            );
        } catch (InvalidArgumentException $exception) {
            return new JsonResponse([
                'error' => FormErrorCode::ValidationFailed->value,
                'code' => FormErrorCode::ValidationFailed->value,
                'message' => $exception->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
        }

        $rawTenant = $request->query('tenant_id');
        try {
            $tenantId = is_string($rawTenant) && trim($rawTenant) !== ''
                ? TenantContext::normalize($rawTenant)
                : null;
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        return [
            'emailHash' => $emailHash,
            'scope' => $scope,
            'tenantId' => $tenantId,
        ];
    }

    private function hasValidOneClickBody(Request $request): bool
    {
        // RFC 8058 requires the directive in the POST body, never in the query string.
        $postValue = $request->request->get('List-Unsubscribe');
        if (is_string($postValue) && hash_equals('One-Click', trim($postValue))) {
            return true;
        }

        $rawContent = trim($request->getContent());
        if ($rawContent === '') {
            return false;
        }

        if (hash_equals('List-Unsubscribe=One-Click', $rawContent)) {
            return true;
        }

        $parsed = [];
        parse_str($rawContent, $parsed);
        $parsedValue = $parsed['List-Unsubscribe'] ?? null;

        return is_string($parsedValue) && hash_equals('One-Click', trim($parsedValue));
    }

    private function renderConfirmHtml(string $scope, string $actionUrl, string $csrfToken): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lang = $escape(str_replace('_', '-', app()->getLocale()));
        $description = $scope === FormNotificationSuppression::SCOPE_ALL
            ? 'Stop receiving reminder emails from all forms.'
            : 'Stop receiving reminder emails for '.$escape(substr($scope, 5)).'.';
        $action = $escape($actionUrl);
        $csrf = $escape($csrfToken);

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>Unsubscribe from reminders</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { font-family: system-ui, -apple-system, sans-serif; margin: 0; padding: 2rem; background: #f8fafc; color: #0f172a; }
        main { max-width: 28rem; margin: 3rem auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 0.75rem; padding: 2rem; box-sizing: border-box; overflow-wrap: anywhere; }
        h1 { font-size: 1.25rem; margin: 0 0 0.75rem; overflow-wrap: anywhere; }
        p { font-size: 0.9375rem; line-height: 1.5; color: #334155; margin: 0 0 1.25rem; overflow-wrap: anywhere; }
        button { background: #0f172a; color: #ffffff; border: 1px solid transparent; border-radius: 0.5rem; min-height: 2.75rem; padding: 0.625rem 1.25rem; font-size: 0.9375rem; font-weight: 600; cursor: pointer; }
        button:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
    </style>
</head>
<body>
    <main>
        <h1>Unsubscribe from reminder emails</h1>
        <p>{$description}</p>
        <form method="POST" action="{$action}">
            <input type="hidden" name="_token" value="{$csrf}">
            <button type="submit">Confirm unsubscribe</button>
        </form>
    </main>
</body>
</html>
HTML;
    }

    private function renderConfirmationHtml(string $scope): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lang = $escape(str_replace('_', '-', app()->getLocale()));
        $detail = $scope === FormNotificationSuppression::SCOPE_ALL
            ? 'You have been unsubscribed from reminder emails across all forms.'
            : 'You have been unsubscribed from reminder emails for '.$escape(substr($scope, 5)).'.';

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>Unsubscribed</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { font-family: system-ui, -apple-system, sans-serif; margin: 0; padding: 2rem; background: #f8fafc; color: #0f172a; }
        main { max-width: 28rem; margin: 3rem auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 0.75rem; padding: 2rem; box-sizing: border-box; overflow-wrap: anywhere; }
        h1 { font-size: 1.25rem; margin: 0 0 0.75rem; overflow-wrap: anywhere; }
        p { font-size: 0.9375rem; line-height: 1.5; color: #334155; margin: 0; overflow-wrap: anywhere; }
    </style>
</head>
<body>
    <main>
        <h1>You are unsubscribed</h1>
        <p>{$detail}</p>
    </main>
</body>
</html>
HTML;
    }

    private function readStringConfigOrNull(string $key): ?string
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $value = $this->container->make('config')->get($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
