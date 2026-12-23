<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormBuilderContext;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\MiddlewareNameResolver;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

final class RunFormMiddleware
{
    public const FORM_ATTRIBUTE = 'form_builder_form';

    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$options): Response
    {
        $allowMissingSubject = in_array('allow_missing_subject', $options, true);
        $optionalContext = in_array('optional_context', $options, true);

        $payload = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $payload instanceof ContextTokenPayload) {
            if ($optionalContext) {
                return self::runForRouteForm($request, $this->container, $next);
            }

            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'code' => InvalidContextTokenException::ERROR_CODE,
                'message' => 'The form context token is invalid or has expired.',
            ], InvalidContextTokenException::STATUS_CODE);
        }

        return self::runWithPayload(
            $request,
            $payload,
            $this->container,
            $next,
            allowMissingSubject: $allowMissingSubject,
        );
    }

    /**
     * Hydrate the form and bound record from a verified context token payload,
     * enforce guest link opt-in, and run the form's effective middleware pipeline.
     *
     * @param  Closure(Request): Response  $next
     * @param  array<string, string>  $responseHeaders
     * @param  (Closure(AbstractForm, Request, ContextTokenPayload): bool)|null  $allowsGuestLinks
     */
    public static function runWithPayload(
        Request $request,
        ContextTokenPayload $payload,
        Container $container,
        Closure $next,
        array $responseHeaders = [],
        ?Closure $allowsGuestLinks = null,
        bool $allowMissingSubject = false,
    ): Response {
        $form = $container->make($payload->formClass);
        if (! $form instanceof AbstractForm) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'code' => InvalidContextTokenException::ERROR_CODE,
                'message' => 'The form context token references an invalid form class.',
            ], InvalidContextTokenException::STATUS_CODE, $responseHeaders);
        }

        if (str_starts_with($payload->ownerKey, ContextSigner::GUEST_LINK_PREFIX)) {
            $guestAllowed = $allowsGuestLinks !== null
                ? $allowsGuestLinks($form, $request, $payload)
                : $form->getConfig()->allowsGuestLinks();

            if (! $guestAllowed) {
                return self::guestLinkDisabledResponse($responseHeaders);
            }
        }

        if ($payload->subjectType !== null && $payload->subjectId !== null) {
            if (! class_exists($payload->subjectType) || ! is_subclass_of($payload->subjectType, Model::class)) {
                if (! $allowMissingSubject) {
                    return self::recordNotFoundResponse($responseHeaders);
                }
            } else {
                /** @var class-string<Model> $subjectClass */
                $subjectClass = $payload->subjectType;
                $record = $subjectClass::query()->find($payload->subjectId);
                if ($record instanceof Model) {
                    $form->forRecord($record);
                } elseif (! $allowMissingSubject) {
                    return self::recordNotFoundResponse($responseHeaders);
                }
            }
        }

        $request->attributes->set(VerifyFormContextToken::CONTEXT_ATTRIBUTE, $payload);
        $request->attributes->set(self::FORM_ATTRIBUTE, $form);
        self::attachFormContext($container, $form);

        return self::throughFormMiddleware($request, $form, $container, $next);
    }

    /**
     * Resolve the form from the route `{formKey}` for pre-token routes (e.g. submission lookup)
     * and run its effective middleware pipeline without requiring a context token.
     *
     * @param  Closure(Request): Response  $next
     */
    private static function runForRouteForm(Request $request, Container $container, Closure $next): Response
    {
        $formKey = $request->route('formKey');
        if (! is_string($formKey) || $formKey === '' || ! $container->bound(FormBuilderRegistry::class)) {
            return $next($request);
        }

        $registry = $container->make(FormBuilderRegistry::class);
        if (! $registry->hasForm($formKey)) {
            return $next($request);
        }

        $form = $registry->resolve($formKey);
        $request->attributes->set(self::FORM_ATTRIBUTE, $form);
        self::attachFormContext($container, $form);

        return self::throughFormMiddleware($request, $form, $container, $next);
    }

    private static function attachFormContext(Container $container, AbstractForm $form): void
    {
        if ($container->bound(FormBuilderContext::class)) {
            $container->make(FormBuilderContext::class)->setForm($form);
        }

        $shouldAddLogContext = ! $container->bound('config')
            || $container->make('config')->get('form-builder.observability.log_context', true) === true;

        if ($shouldAddLogContext && class_exists(Context::class)) {
            Context::add('form_builder.form_version', $form->version());
        }
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    private static function throughFormMiddleware(Request $request, AbstractForm $form, Container $container, Closure $next): Response
    {
        $middleware = self::resolveAliases($form->getEffectiveMiddleware(), $container);
        if ($middleware === []) {
            return $next($request);
        }

        /** @var Response $response */
        $response = (new Pipeline($container))
            ->send($request)
            ->through($middleware)
            ->then($next);

        return $response;
    }

    /**
     * @param  list<string>  $middleware
     * @return list<string|Closure>
     */
    public static function resolveAliases(array $middleware, Container $container): array
    {
        if ($middleware === []) {
            return [];
        }

        $map = [];
        $groups = [];

        if ($container->bound('router')) {
            $router = $container->make('router');
            $map = $router->getMiddleware();
            $groups = $router->getMiddlewareGroups();
        }

        $resolved = [];
        foreach ($middleware as $entry) {
            $result = MiddlewareNameResolver::resolve($entry, $map, $groups);
            if (is_array($result)) {
                foreach ($result as $item) {
                    if (is_string($item) || $item instanceof Closure) {
                        $resolved[] = $item;
                    }
                }
            } else {
                $resolved[] = $result;
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, string>  $responseHeaders
     */
    private static function guestLinkDisabledResponse(array $responseHeaders = []): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.guest_link_disabled';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : 'Guest links are not enabled for this form.';

        return new JsonResponse([
            'error' => FormErrorCode::GuestLinksDisabled->value,
            'code' => FormErrorCode::GuestLinksDisabled->value,
            'message' => $message,
        ], 403, $responseHeaders);
    }

    /**
     * @param  array<string, string>  $responseHeaders
     */
    private static function recordNotFoundResponse(array $responseHeaders = []): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.record_not_found';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : 'The requested record could not be found.';

        return new JsonResponse([
            'error' => FormErrorCode::RecordNotFound->value,
            'code' => FormErrorCode::RecordNotFound->value,
            'message' => $message,
        ], 404, $responseHeaders);
    }
}
