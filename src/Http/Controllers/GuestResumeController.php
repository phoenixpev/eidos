<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\GuestResumeDriverException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Resume\GuestResumeConfig;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Routing\UrlGenerator;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class GuestResumeController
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
        private readonly GuestResumeService $resumes,
        private readonly ValidatorFactory $validatorFactory,
        private readonly Container $container,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    public function store(Request $request, string $formKey): JsonResponse
    {
        $startedAtNs = hrtime(true);

        $resolved = $this->resolveContextAndForm($request, $formKey);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;

        try {
            $this->resumes->assertFormSupported($form);
        } catch (GuestResumeDriverException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $resumeConfig = $this->resolveGuestResumeConfig($form->getConfig());
        if ($resumeConfig !== null && ! $resumeConfig->enabled) {
            return $this->errorResponse(
                FormErrorCode::GuestResumeUnavailable,
                'Guest save-and-resume is not enabled for this form.',
                Response::HTTP_CONFLICT,
            );
        }

        $boundResumeId = null;
        if ($request->hasSession()) {
            $bound = $this->resumes->resolveBoundResume($formKey, $request->session(), $context->tenantId);
            if ($bound !== null) {
                if ($bound['superseded']) {
                    return $this->errorResponse(
                        FormErrorCode::ResumeSessionSuperseded,
                        'This form session has been superseded by a newer resume link.',
                        Response::HTTP_CONFLICT,
                    );
                }

                if ($bound['resume']->isActive()) {
                    $boundResumeId = $bound['resume']->id;
                }
            }
        }

        $emailRules = $boundResumeId !== null
            ? ['nullable', 'string', 'max:320']
            : ['required', 'string', 'max:320'];

        $validator = $this->validatorFactory->make($request->all(), [
            'email' => $emailRules,
            'values' => ['nullable', 'array'],
            'returnUrl' => ['nullable', 'string', 'max:'.GuestResumeService::MAX_RETURN_URL_LENGTH],
            'lastActiveStep' => ['nullable', 'string', 'max:120'],
            'clientTimezone' => ['nullable', 'string', 'max:'.GuestResumeService::MAX_TIMEZONE_LENGTH],
            'timezone' => ['nullable', 'string', 'max:'.GuestResumeService::MAX_TIMEZONE_LENGTH],
            'reminderConsent' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $rawEmail = $request->input('email');
        $email = is_string($rawEmail) ? $rawEmail : '';
        if ($boundResumeId === null || trim($email) !== '') {
            if (! $this->isValidEmail($email)) {
                return $this->validationFailedResponse([
                    'email' => ['A valid email address is required.'],
                ]);
            }
        }

        $rawReturnUrl = $request->input('returnUrl');
        $returnUrl = is_string($rawReturnUrl) && $rawReturnUrl !== '' ? $rawReturnUrl : null;
        if ($returnUrl !== null && ! GuestResumeService::isValidReturnUrl($returnUrl)) {
            return $this->validationFailedResponse([
                'returnUrl' => ['The return URL must be a relative path starting with a single slash.'],
            ]);
        }

        $rawTimezone = $request->input('clientTimezone', $request->input('timezone'));
        $clientTimezone = null;
        if (is_string($rawTimezone) && trim($rawTimezone) !== '') {
            try {
                $clientTimezone = GuestResumeService::validateTimezone($rawTimezone);
            } catch (InvalidArgumentException $exception) {
                return $this->validationFailedResponse([
                    'clientTimezone' => [$exception->getMessage()],
                ]);
            }
        }

        $values = $this->extractStringKeyedArray($request->input('values'));
        $rawStep = $request->input('lastActiveStep');
        $lastActiveStep = is_string($rawStep) && trim($rawStep) !== '' ? trim($rawStep) : null;
        $reminderConsent = $request->boolean('reminderConsent');

        $draftTtlDays = max(1, $form->getConfig()->getDraftTtlDays());
        $configTtlDays = $this->readPositiveIntConfig('form-builder.guest_resume.ttl_days', 30);
        $ttlDays = $resumeConfig?->resolveTtlDays($draftTtlDays, $configTtlDays) ?? $configTtlDays;

        try {
            $issued = $this->resumes->issue(
                form: $form,
                email: $email,
                values: $values,
                returnUrl: $returnUrl,
                lastActiveStep: $lastActiveStep,
                clientTimezone: $clientTimezone,
                reminderConsent: $reminderConsent,
                configuredReturnUrl: $resumeConfig?->returnUrl,
                ttlDays: $ttlDays,
                boundResumeId: $boundResumeId,
                tenantId: $context->tenantId,
                request: $request,
            );
        } catch (GuestResumeDriverException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $this->resumes->padResponseTime($startedAtNs);

        // Strictly identical 202 shape across new, repeat, capped, and suppressed requests.
        return new JsonResponse([
            'message' => $issued['message'],
            'maskedEmail' => $issued['maskedEmail'],
            'expiresAt' => $issued['expiresAt'],
        ], Response::HTTP_ACCEPTED, self::SECURITY_HEADERS);
    }

    public function resend(Request $request, string $formKey): JsonResponse
    {
        $startedAtNs = hrtime(true);

        $resolved = $this->resolveContextAndForm($request, $formKey);
        if ($resolved === null) {
            return $this->invalidContextResponse();
        }

        [$context, $form] = $resolved;

        try {
            $this->resumes->assertFormSupported($form);
        } catch (GuestResumeDriverException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $resumeConfig = $this->resolveGuestResumeConfig($form->getConfig());
        if ($resumeConfig !== null && ! $resumeConfig->enabled) {
            return $this->errorResponse(
                FormErrorCode::GuestResumeUnavailable,
                'Guest save-and-resume is not enabled for this form.',
                Response::HTTP_CONFLICT,
            );
        }

        $validator = $this->validatorFactory->make($request->all(), [
            'email' => ['required', 'string', 'max:320'],
        ]);

        if ($validator->fails()) {
            return $this->validationFailedResponse($validator->errors()->toArray());
        }

        $rawEmail = $request->input('email');
        $email = is_string($rawEmail) ? $rawEmail : '';
        if (! $this->isValidEmail($email)) {
            return $this->validationFailedResponse([
                'email' => ['A valid email address is required.'],
            ]);
        }

        $normalizedEmail = GuestResumeService::normalizeEmail($email);

        try {
            $this->resumes->resend($form, $normalizedEmail, $context->tenantId, $request);
        } catch (GuestResumeDriverException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $draftTtlDays = max(1, $form->getConfig()->getDraftTtlDays());
        $configTtlDays = $this->readPositiveIntConfig('form-builder.guest_resume.ttl_days', 30);
        $effectiveTtlDays = min(
            $draftTtlDays,
            $resumeConfig?->resolveTtlDays($draftTtlDays, $configTtlDays) ?? $configTtlDays,
        );

        $this->resumes->padResponseTime($startedAtNs);

        // Strictly identical 202 shape regardless of match, cap, or suppression.
        return new JsonResponse([
            'message' => GuestResumeService::DEFAULT_RESEND_MESSAGE,
            'maskedEmail' => GuestResumeService::maskEmail($normalizedEmail),
            'expiresAt' => CarbonImmutable::now('UTC')->addDays($effectiveTtlDays)->format('Y-m-d\TH:i:s\Z'),
        ], Response::HTTP_ACCEPTED, self::SECURITY_HEADERS);
    }

    public function confirm(Request $request, string $formKey, string $token): Response
    {
        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        // Strictly side-effect-free lookup for email link scanners.
        $resume = $this->resumes->preview($formKey, $token, $tenantId);
        if ($resume === null) {
            return $this->invalidResumeResponse($request, $formKey);
        }

        $props = [
            'formKey' => $formKey,
            'maskedEmail' => GuestResumeService::maskEmail($resume->email),
            'expiresAt' => $resume->expires_at->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'),
            'consumeUrl' => $this->buildConsumeUrl($formKey, $token),
        ];

        $inertiaComponent = $this->readStringConfigOrNull('form-builder.guest_resume.confirm_inertia_component');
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
            $this->renderConfirmHtml($props['maskedEmail'], $props['expiresAt'], $props['consumeUrl'], $csrfToken),
            Response::HTTP_OK,
            [
                ...self::SECURITY_HEADERS,
                'Content-Type' => 'text/html; charset=UTF-8',
                'Content-Security-Policy' => self::HTML_CSP,
                'X-Robots-Tag' => 'noindex, nofollow',
            ],
        );
    }

    public function consume(Request $request, string $formKey, string $token): Response
    {
        try {
            $tenantId = ($this->tenantContext ?? new TenantContext($this->container))->resolveNormalized($request);
        } catch (InvalidTenantContextException $exception) {
            return new JsonResponse($exception->toArray(), $exception->statusCode, self::SECURITY_HEADERS);
        }

        $session = $request->hasSession() ? $request->session() : null;
        $resume = $this->resumes->consume($formKey, $token, $tenantId, $session);
        if ($resume === null) {
            return $this->invalidResumeResponse($request, $formKey);
        }

        $returnUrl = GuestResumeService::isValidReturnUrl($resume->return_url)
            ? $resume->return_url
            : '/';

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return new JsonResponse([
                'returnUrl' => $returnUrl,
                'formKey' => $resume->form_key,
                'maskedEmail' => GuestResumeService::maskEmail($resume->email),
                'expiresAt' => $resume->expires_at->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'),
                'bindingVersion' => $resume->binding_version,
            ], Response::HTTP_OK, self::SECURITY_HEADERS);
        }

        return new RedirectResponse($returnUrl, Response::HTTP_FOUND, self::SECURITY_HEADERS);
    }

    private function invalidResumeResponse(Request $request, string $formKey): Response
    {
        $message = 'This resume link is invalid, expired, or has already been used.';
        $inertiaComponent = $this->readStringConfigOrNull('form-builder.guest_resume.invalid_inertia_component');

        if (
            $inertiaComponent !== null
            && class_exists(Inertia::class)
            && ! ($request->wantsJson() && ! $request->header('X-Inertia'))
        ) {
            $response = Inertia::render($inertiaComponent, [
                'formKey' => $formKey,
                'code' => FormErrorCode::InvalidState->value,
                'message' => $message,
            ])->toResponse($request);
            $response->setStatusCode(Response::HTTP_GONE);
            foreach (self::SECURITY_HEADERS as $header => $value) {
                $response->headers->set($header, $value);
            }

            return $response;
        }

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return $this->errorResponse(
                FormErrorCode::InvalidState,
                $message,
                Response::HTTP_GONE,
            );
        }

        return new HttpResponse(
            $this->renderInvalidHtml($message),
            Response::HTTP_GONE,
            [
                ...self::SECURITY_HEADERS,
                'Content-Type' => 'text/html; charset=UTF-8',
                'Content-Security-Policy' => self::HTML_CSP,
                'X-Robots-Tag' => 'noindex, nofollow',
            ],
        );
    }

    private function renderConfirmHtml(
        string $maskedEmail,
        string $expiresAt,
        string $consumeUrl,
        string $csrfToken,
    ): string {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lang = $escape(str_replace('_', '-', app()->getLocale()));
        $email = $escape($maskedEmail);
        $expires = $escape($expiresAt);
        $readableExpires = $escape(CarbonImmutable::parse($expiresAt)->setTimezone('UTC')->format('M j, Y H:i \U\T\C'));
        $action = $escape($consumeUrl);
        $csrf = $escape($csrfToken);

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>Continue your saved form</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { font-family: system-ui, -apple-system, sans-serif; margin: 0; padding: 2rem; background: #f8fafc; color: #0f172a; }
        main { max-width: 28rem; margin: 3rem auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 0.75rem; padding: 2rem; box-sizing: border-box; overflow-wrap: anywhere; }
        h1 { font-size: 1.25rem; margin: 0 0 0.75rem; overflow-wrap: anywhere; }
        p { font-size: 0.9375rem; line-height: 1.5; color: #334155; margin: 0 0 1.25rem; overflow-wrap: anywhere; }
        button { background: #0f172a; color: #ffffff; border: 1px solid transparent; border-radius: 0.5rem; min-height: 2.75rem; padding: 0.625rem 1.25rem; font-size: 0.9375rem; font-weight: 600; cursor: pointer; }
        button:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
        .meta { font-size: 0.8125rem; color: #64748b; }
    </style>
</head>
<body>
    <main>
        <h1>Continue your saved form</h1>
        <p>Resume the draft associated with <strong>{$email}</strong>.</p>
        <form method="POST" action="{$action}">
            <input type="hidden" name="_token" value="{$csrf}">
            <button type="submit">Continue to form</button>
        </form>
        <p class="meta" style="margin-top: 1.25rem; margin-bottom: 0;">This link expires on <time datetime="{$expires}">{$readableExpires}</time> and can only be used once.</p>
    </main>
</body>
</html>
HTML;
    }

    private function renderInvalidHtml(string $message): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lang = $escape(str_replace('_', '-', app()->getLocale()));
        $escaped = $escape($message);

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>Resume link unavailable</title>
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
        <h1>Resume link unavailable</h1>
        <p>{$escaped}</p>
    </main>
</body>
</html>
HTML;
    }

    private function buildConsumeUrl(string $formKey, string $token): string
    {
        if ($this->container->bound('router') && $this->container->bound('url')) {
            $router = $this->container->make('router');
            if ($router->has('form-builder.resume.consume')) {
                /** @var UrlGenerator $url */
                $url = $this->container->make('url');

                return $url->route('form-builder.resume.consume', [
                    'formKey' => $formKey,
                    'token' => $token,
                ], absolute: false);
            }
        }

        $prefix = $this->readStringConfigOrNull('form-builder.route_prefix') ?? '_form-builder';

        return '/'.trim($prefix, '/').'/'.rawurlencode($formKey).'/resume/'.rawurlencode($token);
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

    private function resolveGuestResumeConfig(object $config): ?GuestResumeConfig
    {
        if (! method_exists($config, 'getGuestResumeConfig')) {
            return null;
        }

        $resolved = $config->getGuestResumeConfig();

        return $resolved instanceof GuestResumeConfig ? $resolved : null;
    }

    private function isValidEmail(string $email): bool
    {
        $normalized = GuestResumeService::normalizeEmail($email);

        return $normalized !== ''
            && preg_match('/[\r\n\0]/', $normalized) !== 1
            && filter_var($normalized, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractStringKeyedArray(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function invalidContextResponse(): JsonResponse
    {
        return $this->errorResponse(
            FormErrorCode::InvalidContextToken,
            'The form context token is invalid or has expired.',
            Response::HTTP_FORBIDDEN,
        );
    }

    /**
     * @param  array<int|string, array<int, string>>  $errors
     */
    private function validationFailedResponse(array $errors): JsonResponse
    {
        return new JsonResponse([
            'error' => FormErrorCode::ValidationFailed->value,
            'code' => FormErrorCode::ValidationFailed->value,
            'message' => 'The given data was invalid.',
            'details' => [
                'errors' => $errors,
            ],
        ], Response::HTTP_UNPROCESSABLE_ENTITY, self::SECURITY_HEADERS);
    }

    private function errorResponse(FormErrorCode $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'error' => $code->value,
            'code' => $code->value,
            'message' => $message,
        ], $status, self::SECURITY_HEADERS);
    }

    private function readStringConfigOrNull(string $key): ?string
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $value = $this->container->make('config')->get($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function readPositiveIntConfig(string $key, int $default): int
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        $value = $this->container->make('config')->get($key, $default);

        return is_int($value) && $value >= 1
            ? $value
            : (is_numeric($value) && (int) $value >= 1 ? (int) $value : $default);
    }
}
