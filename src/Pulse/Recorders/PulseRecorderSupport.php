<?php

declare(strict_types=1);

namespace Eidos\Forms\Pulse\Recorders;

use Eidos\Forms\Observability\SpanAttributeSanitizer;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Lottery;
use Throwable;

/**
 * Shared guard, sampling, ignore-regex, key-normalization, and optional Pulse dispatch helper.
 * Keeps `laravel/pulse` completely optional with zero static references.
 */
final class PulseRecorderSupport
{
    private const PULSE_FACADE_CLASS = 'Laravel\\Pulse\\Facades\\Pulse';

    private const MAX_KEY_LENGTH = 191;

    private const MAX_SEGMENT_LENGTH = 80;

    public static function isPulseAvailable(): bool
    {
        $class = self::PULSE_FACADE_CLASS;

        return class_exists($class) && method_exists($class, 'record');
    }

    /**
     * @param  class-string  $recorderClass
     * @return array<string, mixed>
     */
    public static function configFor(string $recorderClass): array
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return [];
        }

        $config = $container->make('config');
        if (! $config instanceof ConfigRepository) {
            return [];
        }

        $raw = $config->get('pulse.recorders.'.$recorderClass, []);
        if (! is_array($raw)) {
            return [];
        }

        /** @var array<string, mixed> $out */
        $out = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function shouldRecord(array $config, string $formKey): bool
    {
        if (! self::isPulseAvailable()) {
            return false;
        }

        if (array_key_exists('enabled', $config) && $config['enabled'] === false) {
            return false;
        }

        if (self::isIgnored($config, $formKey)) {
            return false;
        }

        $sampleRate = $config['sample_rate'] ?? 1;
        $rate = is_int($sampleRate) || is_float($sampleRate)
            ? (float) $sampleRate
            : (is_numeric($sampleRate) ? (float) $sampleRate : 1.0);

        if ($rate <= 0.0) {
            return false;
        }

        if ($rate < 1.0) {
            return Lottery::odds($rate)->choose();
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function isIgnored(array $config, string $formKey): bool
    {
        $patterns = $config['ignore'] ?? [];
        if (! is_array($patterns) || $patterns === []) {
            return false;
        }

        foreach ($patterns as $pattern) {
            if (! is_string($pattern) || $pattern === '') {
                continue;
            }

            try {
                $matched = @preg_match($pattern, $formKey);
                if ($matched === 1) {
                    return true;
                }
            } catch (Throwable) {
                // Skip invalid host regex patterns rather than crashing event dispatch.
            }
        }

        return false;
    }

    /**
     * Build a bounded, repeater-normalized Pulse key with control characters stripped.
     *
     * @param  list<string>  $segments
     */
    public static function buildKey(array $segments): string
    {
        $cleaned = [];
        foreach ($segments as $segment) {
            $normalized = SpanAttributeSanitizer::normalizeFieldPath($segment);
            $safe = str_replace('|', '_', $normalized);
            if ($safe === '') {
                $safe = 'unknown';
            }
            $cleaned[] = mb_strlen($safe, 'UTF-8') > self::MAX_SEGMENT_LENGTH
                ? mb_substr($safe, 0, self::MAX_SEGMENT_LENGTH, 'UTF-8')
                : $safe;
        }

        $joined = implode('|', $cleaned);

        return mb_strlen($joined, 'UTF-8') > self::MAX_KEY_LENGTH
            ? mb_substr($joined, 0, self::MAX_KEY_LENGTH, 'UTF-8')
            : $joined;
    }

    /**
     * @param  list<'avg'|'count'|'max'|'min'|'sum'>  $aggregates
     */
    public static function record(string $type, string $key, ?int $value = null, array $aggregates = ['count']): void
    {
        $class = self::PULSE_FACADE_CLASS;
        if (! class_exists($class)) {
            return;
        }

        $callable = [$class, 'record'];
        if (! is_callable($callable)) {
            return;
        }

        $entry = $value !== null
            ? $callable(type: $type, key: $key, value: $value)
            : $callable(type: $type, key: $key);

        if (! is_object($entry)) {
            return;
        }

        foreach ($aggregates as $aggregate) {
            if (method_exists($entry, $aggregate)) {
                $entry = $entry->{$aggregate}();
            }
            if (! is_object($entry)) {
                break;
            }
        }
    }

    public static function scoreBucket(float $score): string
    {
        $clamped = max(0.0, min(1.0, $score));
        $index = min(9, (int) floor($clamped * 10));
        $low = $index / 10;
        $high = ($index + 1) / 10;

        return sprintf('%.1f-%.1f', $low, $high);
    }

    public static function classBasename(string $class): string
    {
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }
}
