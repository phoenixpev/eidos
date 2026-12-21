<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\MiddlewareNameResolver;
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
    public function handle(Request $request, Closure $next): Response
    {
        $payload = $request->attributes->get(VerifyFormContextToken::CONTEXT_ATTRIBUTE);
        if (! $payload instanceof ContextTokenPayload) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'message' => 'The form context token is invalid or has expired.',
            ], InvalidContextTokenException::STATUS_CODE);
        }

        $form = $this->container->make($payload->formClass);
        if (! $form instanceof AbstractForm) {
            return new JsonResponse([
                'error' => InvalidContextTokenException::ERROR_CODE,
                'message' => 'The form context token references an invalid form class.',
            ], InvalidContextTokenException::STATUS_CODE);
        }

        if (
            str_starts_with($payload->ownerKey, ContextSigner::GUEST_LINK_PREFIX)
            && ! $form->getConfig()->allowsGuestLinks()
        ) {
            return $this->guestLinkDisabledResponse();
        }

        if ($payload->subjectType !== null && $payload->subjectId !== null) {
            if (! class_exists($payload->subjectType) || ! is_subclass_of($payload->subjectType, Model::class)) {
                return $this->recordNotFoundResponse();
            }

            /** @var class-string<Model> $subjectClass */
            $subjectClass = $payload->subjectType;
            $record = $subjectClass::query()->find($payload->subjectId);
            if (! $record instanceof Model) {
                return $this->recordNotFoundResponse();
            }

            $form->forRecord($record);
        }

        $request->attributes->set(self::FORM_ATTRIBUTE, $form);

        $middleware = self::resolveAliases($form->getEffectiveMiddleware(), $this->container);
        if ($middleware === []) {
            return $next($request);
        }

        /** @var Response $response */
        $response = (new Pipeline($this->container))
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

    private function guestLinkDisabledResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.guest_link_disabled';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== $key
            ? $translated
            : 'Guest links are not enabled for this form.';

        return new JsonResponse([
            'error' => 'guest_link_disabled',
            'message' => $message,
        ], 403);
    }

    private function recordNotFoundResponse(): JsonResponse
    {
        $key = 'form-builder::form-builder.errors.record_not_found';
        $translated = trans($key);
        $message = is_string($translated) && $translated !== $key
            ? $translated
            : 'The requested record could not be found.';

        return new JsonResponse([
            'error' => 'record_not_found',
            'message' => $message,
        ], 404);
    }
}
