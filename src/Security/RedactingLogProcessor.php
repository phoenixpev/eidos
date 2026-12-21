<?php

declare(strict_types=1);

namespace Eidos\Forms\Security;

use Eidos\Forms\Support\Redactor;
use ReflectionMethod;
use ReflectionReference;
use stdClass;

final class RedactingLogProcessor
{
    public const DEFAULT_MAX_DEPTH = 10;

    private const CIRCULAR_MASK = '[CIRCULAR]';

    private const MONOLOG_LOG_RECORD_CLASS = 'Monolog\\LogRecord';

    /** @var array<string, true> */
    private const DEFAULT_SENSITIVE_KEYS = [
        'password' => true,
        'passwordconfirmation' => true,
        'currentpassword' => true,
        'token' => true,
        'contexttoken' => true,
        'xformcontexttoken' => true,
        'secret' => true,
        'secretkey' => true,
        'apikey' => true,
        'authorization' => true,
        'cookie' => true,
        'setcookie' => true,
        'cfturnstileresponse' => true,
        'hcaptcharesponse' => true,
        'grecaptcharesponse' => true,
        'fbhptoken' => true,
        'spamtoken' => true,
    ];

    /** @var array<string, list<string>> */
    private array $registeredPaths = [];

    private readonly int $maxDepth;

    public function __construct(int $maxDepth = self::DEFAULT_MAX_DEPTH)
    {
        $this->maxDepth = max(1, $maxDepth);
    }

    /**
     * Register additional dot-notation field paths (supporting `*` wildcards) to redact.
     *
     * @param  array<array-key, string>  $paths
     */
    public function registerPaths(array $paths): self
    {
        foreach ($paths as $path) {
            $trimmed = trim($path);
            if ($trimmed === '') {
                continue;
            }

            $normalized = strtolower($trimmed);
            if (isset($this->registeredPaths[$normalized])) {
                continue;
            }

            $segments = array_values(array_filter(
                array_map(static fn (string $segment): string => trim($segment), explode('.', $normalized)),
                static fn (string $segment): bool => $segment !== '',
            ));

            if ($segments === [] || $segments === ['*']) {
                continue;
            }

            $this->registeredPaths[$normalized] = $segments;
        }

        return $this;
    }

    /**
     * Clear dynamically registered field paths (Octane-safe per-request reset).
     */
    public function reset(): void
    {
        $this->registeredPaths = [];
    }

    /**
     * Redact sensitive keys and registered paths from a Monolog 3 LogRecord or plain array record.
     */
    public function __invoke(mixed $record): mixed
    {
        if (is_array($record)) {
            $hasLogSlots = (array_key_exists('context', $record) && is_array($record['context']))
                || (array_key_exists('extra', $record) && is_array($record['extra']));
            if (! $hasLogSlots) {
                return $this->redactArray($record, [], 0, [], []);
            }

            if (array_key_exists('context', $record) && is_array($record['context'])) {
                $record['context'] = $this->redactArray($record['context'], [], 0, [], []);
            }

            if (array_key_exists('extra', $record) && is_array($record['extra'])) {
                $record['extra'] = $this->redactArray($record['extra'], [], 0, [], []);
            }

            return $record;
        }

        if (is_object($record) && is_a($record, $this->monologLogRecordClass())) {
            $args = [];

            if (property_exists($record, 'context') && is_array($record->context) && $record->context !== []) {
                $args['context'] = $this->redactArray($record->context, [], 0, [], []);
            }

            if (property_exists($record, 'extra') && is_array($record->extra) && $record->extra !== []) {
                $args['extra'] = $this->redactArray($record->extra, [], 0, [], []);
            }

            if ($args === []) {
                return $record;
            }

            if (method_exists($record, 'with')) {
                $withMethod = new ReflectionMethod($record, 'with');
                if ($withMethod->isPublic()) {
                    return $withMethod->invokeArgs($record, $args);
                }
            }
        }

        return $record;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $segments
     * @param  array<string, true>  $seenRefs
     * @param  array<int, true>  $seenObjects
     * @return array<array-key, mixed>
     */
    private function redactArray(
        array $data,
        array $segments,
        int $depth,
        array $seenRefs,
        array $seenObjects,
    ): array {
        $result = [];

        foreach ($data as $key => $value) {
            $keyStr = is_int($key) ? (string) $key : $key;
            $nextSegments = [...$segments, strtolower($keyStr)];

            if ($this->shouldRedact($key, $nextSegments)) {
                $result[$key] = Redactor::MASK;

                continue;
            }

            $childSeenRefs = $seenRefs;
            $ref = ReflectionReference::fromArrayElement($data, $key);
            if ($ref !== null) {
                $refId = $ref->getId();
                if (isset($seenRefs[$refId])) {
                    $result[$key] = self::CIRCULAR_MASK;

                    continue;
                }

                $childSeenRefs[$refId] = true;
            }

            $result[$key] = $this->redactValue(
                $value,
                $nextSegments,
                $depth + 1,
                $childSeenRefs,
                $seenObjects,
            );
        }

        return $result;
    }

    /**
     * @param  list<string>  $segments
     * @param  array<string, true>  $seenRefs
     * @param  array<int, true>  $seenObjects
     */
    private function redactValue(
        mixed $value,
        array $segments,
        int $depth,
        array $seenRefs,
        array $seenObjects,
    ): mixed {
        if (is_array($value)) {
            if ($depth >= $this->maxDepth) {
                return Redactor::MASK;
            }

            return $this->redactArray($value, $segments, $depth, $seenRefs, $seenObjects);
        }

        if ($value instanceof stdClass) {
            if ($depth >= $this->maxDepth) {
                return Redactor::MASK;
            }

            $objectId = spl_object_id($value);
            if (isset($seenObjects[$objectId])) {
                return self::CIRCULAR_MASK;
            }

            $childSeenObjects = $seenObjects;
            $childSeenObjects[$objectId] = true;

            $vars = get_object_vars($value);
            $redacted = [];

            foreach ($vars as $prop => $propValue) {
                $propName = strval($prop);
                $nextSegments = [...$segments, strtolower($propName)];

                if ($this->shouldRedact($propName, $nextSegments)) {
                    $redacted[$propName] = Redactor::MASK;

                    continue;
                }

                $redacted[$propName] = $this->redactValue(
                    $propValue,
                    $nextSegments,
                    $depth + 1,
                    $seenRefs,
                    $childSeenObjects,
                );
            }

            return (object) $redacted;
        }

        return $value;
    }

    /**
     * @param  list<string>  $segments
     */
    private function shouldRedact(int|string $key, array $segments): bool
    {
        if (is_string($key) && isset(self::DEFAULT_SENSITIVE_KEYS[$this->normalizeKey($key)])) {
            return true;
        }

        return $this->matchesRegisteredPath($segments);
    }

    private function normalizeKey(string $key): string
    {
        return str_replace(['-', '_'], '', strtolower(trim($key)));
    }

    /**
     * @param  list<string>  $segments
     */
    private function matchesRegisteredPath(array $segments): bool
    {
        $segmentCount = count($segments);
        if ($segmentCount === 0 || $this->registeredPaths === []) {
            return false;
        }

        foreach ($this->registeredPaths as $pattern) {
            $patternCount = count($pattern);
            if ($patternCount > $segmentCount) {
                continue;
            }

            $offset = $segmentCount - $patternCount;
            $matched = true;

            for ($i = 0; $i < $patternCount; $i++) {
                $expected = $pattern[$i];
                if ($expected !== '*' && $expected !== $segments[$offset + $i]) {
                    $matched = false;
                    break;
                }
            }

            if ($matched) {
                return true;
            }
        }

        return false;
    }

    // Returned as plain string so PHPStan does not rely on monolog/monolog as a direct dependency.
    private function monologLogRecordClass(): string
    {
        return self::MONOLOG_LOG_RECORD_CLASS;
    }
}
