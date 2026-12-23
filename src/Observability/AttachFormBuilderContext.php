<?php

declare(strict_types=1);

namespace Eidos\Forms\Observability;

use Closure;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormBuilderContext;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Middleware attaching structured form builder observability metadata to both the
 * request-scoped FormBuilderContext and Laravel's Context facade.
 *
 * `tenant_id` is stored ONLY via Context::addHidden() so it never leaks into logs.
 */
final class AttachFormBuilderContext
{
    private readonly Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $transport = FormBuilderContext::TRANSPORT_INERTIA): Response
    {
        $safeTransport = match ($transport) {
            FormBuilderContext::TRANSPORT_HEADLESS,
            FormBuilderContext::TRANSPORT_EMBED => $transport,
            default => FormBuilderContext::TRANSPORT_INERTIA,
        };

        $form = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        $tokenPayload = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);

        $routeFormKey = $request->route('formKey');
        $formKey = $form instanceof AbstractForm
            ? $form->id()
            : ($tokenPayload instanceof ContextTokenPayload
                ? $tokenPayload->formId
                : (is_string($routeFormKey) ? $routeFormKey : ''));

        $formVersion = $form instanceof AbstractForm
            ? $form->version()
            : ($tokenPayload instanceof ContextTokenPayload ? $tokenPayload->version : null);

        $tenantId = $this->resolveTenantId($request, $tokenPayload instanceof ContextTokenPayload ? $tokenPayload : null);
        $user = $request->user();

        if ($this->container->bound(FormBuilderContext::class)) {
            $scoped = $this->container->make(FormBuilderContext::class);
            if ($scoped instanceof FormBuilderContext) {
                if ($form instanceof AbstractForm) {
                    $scoped->setForm($form);
                }
                if ($user instanceof Authenticatable) {
                    $scoped->setUser($user);
                }
                $scoped->setTenantId($tenantId);
                $scoped->setTransport($safeTransport);

                $headerLocale = $request->header('X-Form-Locale');
                if (is_string($headerLocale) && preg_match('/\A[A-Za-z]{2,8}(?:[_-][A-Za-z0-9]{1,8}){0,3}\z/', trim($headerLocale)) === 1) {
                    $scoped->setLocale(trim($headerLocale));
                }
            }
        }

        if ($this->logContextEnabled()) {
            if ($formKey !== '') {
                Context::add('form_builder.form_key', $formKey);
            }
            if ($formVersion !== null) {
                Context::add('form_builder.form_version', $formVersion);
            }
            Context::add('form_builder.transport', $safeTransport);

            if ($tenantId !== null) {
                Context::addHidden('form_builder.tenant_id', (string) $tenantId);
            }
        }

        return $next($request);
    }

    public static function recordSubmissionReference(string $reference): void
    {
        if ($reference === '') {
            return;
        }

        Context::add('form_builder.submission_reference', $reference);
    }

    private function resolveTenantId(Request $request, ?ContextTokenPayload $payload): int|string|null
    {
        if ($payload !== null && $payload->tenantId !== null) {
            return $payload->tenantId;
        }

        try {
            $resolver = $this->container->bound(TenantContext::class)
                ? $this->container->make(TenantContext::class)
                : new TenantContext($this->container);

            if ($resolver instanceof TenantContext) {
                return $resolver->resolve($request, enforceStrict: false);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function logContextEnabled(): bool
    {
        if (! $this->container->bound('config')) {
            return true;
        }

        $config = $this->container->make('config');

        return ! ($config instanceof ConfigRepository)
            || $config->get('form-builder.observability.log_context', true) === true;
    }
}
