<?php

declare(strict_types=1);

namespace Eidos\Forms\Mcp;

use Closure;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\FeatureFlagGate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\MiddlewareNameResolver;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * @phpstan-type EffectiveSchema array{
 *     rawNodes: list<NodeContract>,
 *     nodes: list<NodeContract>,
 *     config: FormConfig,
 *     version: int,
 *     driverFingerprint: string,
 *     prunedPaths: list<string>,
 *     featureGate: FeatureFlagGate|null,
 *     featureScope: mixed,
 * }
 */
final class McpToolRegistry
{
    public function __construct(
        private readonly FormBuilderRegistry $registry,
        private readonly SchemaSerializer $serializer,
        private readonly ?Container $container = null,
    ) {}

    /**
     * List registered forms that explicitly opt in via `exposeToMcp(true)`.
     *
     * Broken forms are skipped and logged with warning severity so listing stays resilient.
     *
     * @param  array<string, mixed>  $authContext
     * @return list<array{
     *     formKey: string,
     *     form: AbstractForm,
     *     config: FormConfig,
     *     version: int,
     *     effective: EffectiveSchema|null,
     * }>
     */
    public function exposedForms(?Request $request = null, array $authContext = []): array
    {
        $resolvedRequest = $request ?? (($authContext['request'] ?? null) instanceof Request ? $authContext['request'] : null);
        $all = $this->registry->all();
        ksort($all);

        $exposed = [];
        foreach (array_keys($all) as $formKey) {
            try {
                // Clone per form so middleware-set request attributes cannot bleed across forms.
                $formRequest = $resolvedRequest !== null ? clone $resolvedRequest : null;
                $entry = $this->resolveExposedForm($formKey, $formRequest, $authContext);
                if ($entry !== null) {
                    $exposed[] = $entry;
                }
            } catch (Throwable $exception) {
                $this->logSkippedForm($formKey, $exception);
            }
        }

        return $exposed;
    }

    /**
     * Resolve a single registered form only when it explicitly opts in via `exposeToMcp(true)`
     * and passes `$form->getEffectiveMiddleware()` (when an HTTP request is supplied).
     *
     * Unexpected infrastructure/DB exceptions bubble to `McpFormServer` (JSON-RPC -32603).
     *
     * @param  array<string, mixed>  $authContext
     * @return array{
     *     formKey: string,
     *     form: AbstractForm,
     *     config: FormConfig,
     *     version: int,
     *     effective: EffectiveSchema|null,
     * }|null
     */
    public function resolveExposedForm(string $formKey, ?Request $request = null, array $authContext = []): ?array
    {
        if (! $this->registry->hasForm($formKey)) {
            return null;
        }

        $form = $this->registry->resolve($formKey);
        $config = $form->getConfig();
        $version = $form->version();

        if (! $config->isExposedToMcp()) {
            return null;
        }

        $effective = null;
        if ($request !== null) {
            // Execute form middleware before effective schema resolution, DB lookups, or option providers.
            if (! $this->passesFormMiddleware($form, $request)) {
                return null;
            }

            try {
                $effective = $this->serializer->resolveEffectiveSchema($form, $request, [
                    'user' => $request->user(),
                    'record' => $form->getRecord(),
                    'form' => $form,
                    'request' => $request,
                    ...$authContext,
                ]);
            } catch (InvalidTenantContextException) {
                return null;
            }

            $config = $effective['config'];
            $version = $effective['version'];

            if (! $config->isExposedToMcp()) {
                return null;
            }
        }

        return [
            'formKey' => $formKey,
            'form' => $form,
            'config' => $config,
            'version' => $version,
            'effective' => $effective,
        ];
    }

    public function resolveFormTitle(AbstractForm $form, string $formKey): string
    {
        $reflection = new ReflectionClass($form);
        if (! $reflection->isAnonymous()) {
            return $reflection->getShortName();
        }

        $normalized = str_replace(['-', '_', '.'], ' ', $formKey);
        $studly = Str::studly($normalized);

        return $studly !== '' ? $studly : 'Form';
    }

    private function passesFormMiddleware(AbstractForm $form, Request $request): bool
    {
        $container = $this->container ?? IlluminateContainer::getInstance();
        $middleware = $this->resolveMiddlewareAliases($form->getEffectiveMiddleware(), $container);
        if ($middleware === []) {
            return true;
        }

        $passed = false;
        $hadPrevious = $request->attributes->has(RunFormMiddleware::FORM_ATTRIBUTE);
        $previous = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);
        $request->attributes->set(RunFormMiddleware::FORM_ATTRIBUTE, $form);

        try {
            /** @var Response $response */
            $response = (new Pipeline($container))
                ->send($request)
                ->through($middleware)
                ->then(static function () use (&$passed): Response {
                    $passed = true;

                    return new HttpResponse('', 204);
                });

            return $passed && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
        } catch (AuthenticationException|AuthorizationException|HttpResponseException|InvalidTenantContextException) {
            return false;
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() >= 500) {
                throw $exception;
            }

            return false;
        } finally {
            if (! $passed) {
                if ($hadPrevious) {
                    $request->attributes->set(RunFormMiddleware::FORM_ATTRIBUTE, $previous);
                } else {
                    $request->attributes->remove(RunFormMiddleware::FORM_ATTRIBUTE);
                }
            }
        }
    }

    /**
     * @param  list<string>  $middleware
     * @return list<string|Closure>
     */
    private function resolveMiddlewareAliases(array $middleware, Container $container): array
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

    private function logSkippedForm(string $formKey, Throwable $exception): void
    {
        try {
            $container = $this->container ?? IlluminateContainer::getInstance();
            if ($container->bound('log')) {
                Log::warning('Skipped MCP-exposed form due to inspection error.', [
                    'form_key' => $formKey,
                    'exception' => $exception::class,
                ]);
            }
        } catch (Throwable) {
            // Logging failures must never break forms_list responses.
        }
    }
}
