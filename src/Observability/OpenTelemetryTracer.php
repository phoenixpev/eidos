<?php

declare(strict_types=1);

namespace Eidos\Forms\Observability;

use Eidos\Forms\Contracts\TracerContract;
use Eidos\Forms\Enums\SpanKind;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use ReflectionClass;
use Throwable;

/**
 * OpenTelemetry tracer adapter resolving optional open-telemetry/api classes per call.
 * Holds zero cached provider references so long-lived Octane workers never retain stale state.
 */
final class OpenTelemetryTracer implements TracerContract
{
    private const GLOBALS_CLASS = 'OpenTelemetry\\API\\Globals';

    private const SPAN_KIND_CLASS = 'OpenTelemetry\\API\\Trace\\SpanKind';

    private const STATUS_CODE_CLASS = 'OpenTelemetry\\API\\Trace\\StatusCode';

    private const INSTRUMENTATION_NAME = 'eidos/laravel-forms';

    private readonly Container $container;

    public function __construct(
        ?Container $container = null,
        private readonly string $instrumentationVersion = '0.3.0',
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function span(
        string $name,
        callable $callback,
        array $attributes = [],
        SpanKind $kind = SpanKind::Internal,
    ): mixed {
        $config = $this->resolveConfig();
        $sanitized = SpanAttributeSanitizer::sanitize($attributes, $config);
        $traceContext = $this->resolveTraceContext();

        if ($traceContext !== null) {
            $traceContext->enter($name, $kind, $sanitized);
        }

        $enabled = $config?->get('form-builder.observability.otel.enabled', false) === true;
        $otelSpan = $enabled ? $this->startOtelSpan($name, $kind, $sanitized) : null;
        $scope = null;

        if ($otelSpan !== null && method_exists($otelSpan, 'activate')) {
            $activated = $otelSpan->activate();
            $scope = is_object($activated) ? $activated : null;
        }

        try {
            return $callback();
        } catch (Throwable $exception) {
            if ($traceContext !== null) {
                $traceContext->markLastError();
            }

            $this->recordOtelException($otelSpan, $exception);

            throw $exception;
        } finally {
            if ($scope !== null && method_exists($scope, 'detach')) {
                $scope->detach();
            }

            if ($otelSpan !== null && method_exists($otelSpan, 'end')) {
                $otelSpan->end();
            }

            if ($traceContext !== null) {
                $traceContext->leave();
            }
        }
    }

    public static function isAvailable(): bool
    {
        $globalsClass = self::resolveReflectableClass(self::GLOBALS_CLASS);

        return $globalsClass !== null
            && method_exists($globalsClass, 'tracerProvider');
    }

    /**
     * @param  array<string, scalar>  $attributes
     */
    private function startOtelSpan(string $name, SpanKind $kind, array $attributes): ?object
    {
        $globalsClass = self::resolveReflectableClass(self::GLOBALS_CLASS);
        if ($globalsClass === null) {
            return null;
        }

        $globalsReflection = new ReflectionClass($globalsClass);
        if (! $globalsReflection->hasMethod('tracerProvider')) {
            return null;
        }

        $provider = $globalsReflection->getMethod('tracerProvider')->invoke(null);
        if (! is_object($provider) || ! method_exists($provider, 'getTracer')) {
            return null;
        }

        $tracer = $provider->getTracer(self::INSTRUMENTATION_NAME, $this->instrumentationVersion);
        if (! is_object($tracer) || ! method_exists($tracer, 'spanBuilder')) {
            return null;
        }

        $builder = $tracer->spanBuilder($name);
        if (! is_object($builder)) {
            return null;
        }

        $otelKind = $this->resolveOtelSpanKind($kind);
        if ($otelKind !== null && method_exists($builder, 'setSpanKind')) {
            $builder = $builder->setSpanKind($otelKind);
        }

        if (is_object($builder) && method_exists($builder, 'setAttribute')) {
            foreach ($attributes as $key => $value) {
                $builder->setAttribute($key, $value);
            }
        }

        if (! is_object($builder) || ! method_exists($builder, 'startSpan')) {
            return null;
        }

        $span = $builder->startSpan();

        return is_object($span) ? $span : null;
    }

    private function recordOtelException(?object $span, Throwable $exception): void
    {
        if ($span === null) {
            return;
        }

        if (method_exists($span, 'addEvent')) {
            // Emit sanitized exception metadata only — never record raw messages or stack traces containing field values.
            $span->addEvent('exception', [
                'exception.type' => $exception::class,
                'exception.code' => $exception->getCode(),
            ]);
        }

        $errorCode = $this->resolveErrorStatusCode();
        if ($errorCode !== null && method_exists($span, 'setStatus')) {
            // Pass exception class only — never raw message text that could embed submitted values.
            $span->setStatus($errorCode, $exception::class);
        }
    }

    private function resolveOtelSpanKind(SpanKind $kind): ?int
    {
        $spanKindClass = self::resolveReflectableClass(self::SPAN_KIND_CLASS);
        if ($spanKindClass === null) {
            return null;
        }

        $constantName = match ($kind) {
            SpanKind::Internal => 'KIND_INTERNAL',
            SpanKind::Server => 'KIND_SERVER',
            SpanKind::Client => 'KIND_CLIENT',
            SpanKind::Producer => 'KIND_PRODUCER',
            SpanKind::Consumer => 'KIND_CONSUMER',
        };

        $reflection = new ReflectionClass($spanKindClass);
        if (! $reflection->hasConstant($constantName)) {
            return null;
        }

        $value = $reflection->getConstant($constantName);

        return is_int($value) ? $value : null;
    }

    private function resolveErrorStatusCode(): ?int
    {
        $statusCodeClass = self::resolveReflectableClass(self::STATUS_CODE_CLASS);
        if ($statusCodeClass === null) {
            return null;
        }

        $reflection = new ReflectionClass($statusCodeClass);
        if (! $reflection->hasConstant('STATUS_ERROR')) {
            return null;
        }

        $value = $reflection->getConstant('STATUS_ERROR');

        return is_int($value) ? $value : null;
    }

    /**
     * @return class-string|null
     */
    private static function resolveReflectableClass(string $className): ?string
    {
        if (! class_exists($className) && ! interface_exists($className)) {
            return null;
        }

        return $className;
    }

    private function resolveConfig(): ?ConfigRepository
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        return $this->container->make('config');
    }

    private function resolveTraceContext(): ?TraceContext
    {
        if (! $this->container->bound(TraceContext::class)) {
            return null;
        }

        return $this->container->make(TraceContext::class);
    }
}
