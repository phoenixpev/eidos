<?php

declare(strict_types=1);

namespace Eidos\Forms\Security;

use ArrayObject;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\FormBuilderContext;
use Eidos\Forms\Support\Redactor;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Support\Arrayable;
use ReflectionMethod;
use ReflectionReference;
use stdClass;
use Throwable;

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
        'xformguesttoken' => true,
        'guesttoken' => true,
        'handofftoken' => true,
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
        'xformbuildersignature' => true,
        'webhooksecret' => true,
        'accesstoken' => true,
        'refreshtoken' => true,
        'idtoken' => true,
        'clientsecret' => true,
        'privatekey' => true,
        'xapikey' => true,
        'xcsrftoken' => true,
        'xxsrftoken' => true,
        'sessionid' => true,
        'edittoken' => true,
        'tenantid' => true,
        'formbuilder.tenantid' => true,
    ];

    /** @var array<string, list<string>> */
    private array $registeredPaths = [];

    /** @var array<int, array<string, list<string>>> */
    private array $effectivePathsCache = [];

    private bool $resolvingPaths = false;

    private readonly int $maxDepth;

    private readonly ?Container $container;

    public function __construct(int $maxDepth = self::DEFAULT_MAX_DEPTH, ?Container $container = null)
    {
        $this->maxDepth = max(1, $maxDepth);
        $this->container = $container;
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
            $this->effectivePathsCache = [];
        }

        return $this;
    }

    /**
     * Clear dynamically registered field paths (Octane-safe per-request reset).
     */
    public function reset(): void
    {
        $this->registeredPaths = [];
        $this->effectivePathsCache = [];
        $this->resolvingPaths = false;
    }

    /**
     * Redact sensitive keys and registered paths from a Monolog 3 LogRecord or plain array record.
     */
    public function __invoke(mixed $record): mixed
    {
        try {
            return $this->processRecord($record);
        } catch (Throwable) {
            return $this->failClosedRecord($record);
        }
    }

    private function processRecord(mixed $record): mixed
    {
        $effectivePaths = $this->resolveEffectivePaths();

        if (is_array($record)) {
            $hasLogSlots = (array_key_exists('context', $record) && is_array($record['context']))
                || (array_key_exists('extra', $record) && is_array($record['extra']));
            if (! $hasLogSlots) {
                $secretValues = [];
                $this->collectSecretValues($record, [], 0, [], [], $effectivePaths, $secretValues);
                $redacted = $this->redactArray($record, [], 0, [], [], $effectivePaths);

                return $secretValues !== [] ? $this->scrubStringsArray($redacted, 0, [], [], $secretValues) : $redacted;
            }

            $secretValues = [];
            if (array_key_exists('context', $record) && is_array($record['context'])) {
                $this->collectSecretValues($record['context'], [], 0, [], [], $effectivePaths, $secretValues);
            }
            if (array_key_exists('extra', $record) && is_array($record['extra'])) {
                $this->collectSecretValues($record['extra'], [], 0, [], [], $effectivePaths, $secretValues);
            }
            $secretValues = array_values(array_unique($secretValues));

            if (array_key_exists('context', $record) && is_array($record['context'])) {
                $redactedContext = $this->redactArray($record['context'], [], 0, [], [], $effectivePaths);
                $record['context'] = $secretValues !== [] ? $this->scrubStringsArray($redactedContext, 0, [], [], $secretValues) : $redactedContext;
            }

            if (array_key_exists('extra', $record) && is_array($record['extra'])) {
                $redactedExtra = $this->redactArray($record['extra'], [], 0, [], [], $effectivePaths);
                $record['extra'] = $secretValues !== [] ? $this->scrubStringsArray($redactedExtra, 0, [], [], $secretValues) : $redactedExtra;
            }

            if ($secretValues !== [] && is_string($record['message'] ?? null) && $record['message'] !== '') {
                $record['message'] = Redactor::scrub($record['message'], $secretValues);
            }

            return $record;
        }

        if (is_object($record) && is_a($record, $this->monologLogRecordClass())) {
            $rawContext = property_exists($record, 'context') && is_array($record->context) ? $record->context : [];
            $rawExtra = property_exists($record, 'extra') && is_array($record->extra) ? $record->extra : [];
            $rawMessage = property_exists($record, 'message') && is_string($record->message) ? $record->message : '';

            $secretValues = [];
            if ($rawContext !== []) {
                $this->collectSecretValues($rawContext, [], 0, [], [], $effectivePaths, $secretValues);
            }
            if ($rawExtra !== []) {
                $this->collectSecretValues($rawExtra, [], 0, [], [], $effectivePaths, $secretValues);
            }
            $secretValues = array_values(array_unique($secretValues));

            $args = [];

            if ($rawContext !== []) {
                $redactedContext = $this->redactArray($rawContext, [], 0, [], [], $effectivePaths);
                $args['context'] = $secretValues !== [] ? $this->scrubStringsArray($redactedContext, 0, [], [], $secretValues) : $redactedContext;
            }

            if ($rawExtra !== []) {
                $redactedExtra = $this->redactArray($rawExtra, [], 0, [], [], $effectivePaths);
                $args['extra'] = $secretValues !== [] ? $this->scrubStringsArray($redactedExtra, 0, [], [], $secretValues) : $redactedExtra;
            }

            if ($secretValues !== [] && $rawMessage !== '') {
                $scrubbedMessage = Redactor::scrub($rawMessage, $secretValues);
                if ($scrubbedMessage !== $rawMessage) {
                    $args['message'] = $scrubbedMessage;
                }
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

    private function failClosedRecord(mixed $record): mixed
    {
        if (is_array($record)) {
            $hasLogSlots = (array_key_exists('context', $record) && is_array($record['context']))
                || (array_key_exists('extra', $record) && is_array($record['extra']));
            if (! $hasLogSlots) {
                return ['redaction_error' => Redactor::MASK];
            }

            if (array_key_exists('context', $record) && is_array($record['context'])) {
                $record['context'] = ['redaction_error' => Redactor::MASK];
            }

            if (array_key_exists('extra', $record) && is_array($record['extra'])) {
                $record['extra'] = ['redaction_error' => Redactor::MASK];
            }

            return $record;
        }

        if (is_object($record) && is_a($record, $this->monologLogRecordClass()) && method_exists($record, 'with')) {
            try {
                $args = [];
                if (property_exists($record, 'context') && is_array($record->context) && $record->context !== []) {
                    $args['context'] = ['redaction_error' => Redactor::MASK];
                }

                if (property_exists($record, 'extra') && is_array($record->extra) && $record->extra !== []) {
                    $args['extra'] = ['redaction_error' => Redactor::MASK];
                }

                if ($args === []) {
                    return $record;
                }

                $withMethod = new ReflectionMethod($record, 'with');
                if ($withMethod->isPublic()) {
                    return $withMethod->invokeArgs($record, $args);
                }
            } catch (Throwable) {
                // Fall through to returning a fully masked fallback payload.
            }
        }

        return ['redaction_error' => Redactor::MASK];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $segments
     * @param  array<string, true>  $seenRefs
     * @param  array<int, true>  $seenObjects
     * @param  array<string, list<string>>  $effectivePaths
     * @return array<array-key, mixed>
     */
    private function redactArray(
        array $data,
        array $segments,
        int $depth,
        array $seenRefs,
        array $seenObjects,
        array $effectivePaths,
    ): array {
        $result = [];

        foreach ($data as $key => $value) {
            $keyStr = is_int($key) ? (string) $key : $key;
            $nextSegments = $this->appendSegments($segments, $keyStr);

            if ($this->shouldRedact($key, $nextSegments, $effectivePaths)) {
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
                $effectivePaths,
            );
        }

        return $result;
    }

    /**
     * @param  list<string>  $segments
     * @param  array<string, true>  $seenRefs
     * @param  array<int, true>  $seenObjects
     * @param  array<string, list<string>>  $effectivePaths
     */
    private function redactValue(
        mixed $value,
        array $segments,
        int $depth,
        array $seenRefs,
        array $seenObjects,
        array $effectivePaths,
    ): mixed {
        if ($value instanceof Throwable) {
            return $value;
        }

        if (is_array($value)) {
            if ($depth >= $this->maxDepth) {
                return Redactor::MASK;
            }

            return $this->redactArray($value, $segments, $depth, $seenRefs, $seenObjects, $effectivePaths);
        }

        if ($value instanceof ArrayObject) {
            if ($depth >= $this->maxDepth) {
                return Redactor::MASK;
            }

            $objectId = spl_object_id($value);
            if (isset($seenObjects[$objectId])) {
                return self::CIRCULAR_MASK;
            }

            $childSeenObjects = $seenObjects;
            $childSeenObjects[$objectId] = true;

            return $this->redactArray($value->getArrayCopy(), $segments, $depth, $seenRefs, $childSeenObjects, $effectivePaths);
        }

        if ($value instanceof Arrayable) {
            if ($depth >= $this->maxDepth) {
                return Redactor::MASK;
            }

            $objectId = spl_object_id($value);
            if (isset($seenObjects[$objectId])) {
                return self::CIRCULAR_MASK;
            }

            $childSeenObjects = $seenObjects;
            $childSeenObjects[$objectId] = true;

            return $this->redactArray($value->toArray(), $segments, $depth, $seenRefs, $childSeenObjects, $effectivePaths);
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
                $nextSegments = $this->appendSegments($segments, $propName);

                if ($this->shouldRedact($propName, $nextSegments, $effectivePaths)) {
                    $redacted[$propName] = Redactor::MASK;

                    continue;
                }

                $redacted[$propName] = $this->redactValue(
                    $propValue,
                    $nextSegments,
                    $depth + 1,
                    $seenRefs,
                    $childSeenObjects,
                    $effectivePaths,
                );
            }

            return (object) $redacted;
        }

        return $value;
    }

    /**
     * Collect dynamic sensitive field paths from the active FormBuilderContext without mutating static state.
     *
     * @return array<string, list<string>>
     */
    private function resolveEffectivePaths(): array
    {
        if ($this->resolvingPaths) {
            return $this->registeredPaths;
        }

        $paths = $this->registeredPaths;
        $container = $this->container ?? IlluminateContainer::getInstance();

        if (! $container->bound(FormBuilderContext::class)) {
            return $paths;
        }

        $this->resolvingPaths = true;
        try {
            $context = $container->make(FormBuilderContext::class);
            $form = $context->form();
            if (! $form instanceof AbstractForm) {
                return $paths;
            }

            $formObjectId = spl_object_id($form);
            if (array_key_exists($formObjectId, $this->effectivePathsCache)) {
                return $this->effectivePathsCache[$formObjectId];
            }

            $dynamic = [];
            $this->walkSensitiveFields($form->resolvedSchema(), null, $dynamic);
            foreach ($dynamic as $path) {
                $normalized = strtolower(trim($path));
                if ($normalized === '' || isset($paths[$normalized])) {
                    continue;
                }

                $segments = array_values(array_filter(
                    array_map(static fn (string $segment): string => trim($segment), explode('.', $normalized)),
                    static fn (string $segment): bool => $segment !== '',
                ));
                if ($segments !== [] && $segments !== ['*']) {
                    $paths[$normalized] = $segments;
                }
            }

            $this->effectivePathsCache[$formObjectId] = $paths;
        } catch (Throwable) {
            // Never disrupt logging if resolving form schema fails.
        } finally {
            $this->resolvingPaths = false;
        }

        return $paths;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  list<string>  $paths
     */
    private function walkSensitiveFields(array $nodes, ?string $prefix, array &$paths): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                if ($node instanceof BlockBuilder) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    foreach ($node->getBlocks() as $block) {
                        $this->walkSensitiveFields(
                            $block->getSchema(),
                            "{$containerPath}.*.{$node->getDataKey()}",
                            $paths,
                        );
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    $this->walkSensitiveFields(
                        [...$node->getChildren(), ...$node->getPivotSchema()],
                        "{$containerPath}.*",
                        $paths,
                    );

                    continue;
                }

                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->walkSensitiveFields($node->getChildren(), $nextPrefix, $paths);

                continue;
            }

            if (! $node instanceof AbstractField) {
                continue;
            }

            if (
                $node->isRedacted()
                || $node->isEncrypted()
                || $node->isSensitive()
                || $node->hasPii()
            ) {
                $fullPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($fullPath !== '') {
                    $paths[] = $fullPath;
                }
                if ($node->getName() !== '') {
                    $paths[] = $node->getName();
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $segments
     * @param  array<string, true>  $seenRefs
     * @param  array<int, true>  $seenObjects
     * @param  array<string, list<string>>  $effectivePaths
     * @param  list<string>  $collected
     */
    private function collectSecretValues(
        array $data,
        array $segments,
        int $depth,
        array $seenRefs,
        array $seenObjects,
        array $effectivePaths,
        array &$collected,
    ): void {
        if ($depth >= $this->maxDepth) {
            return;
        }

        foreach ($data as $key => $value) {
            $keyStr = is_int($key) ? (string) $key : $key;
            $nextSegments = $this->appendSegments($segments, $keyStr);

            if ($this->shouldRedact($key, $nextSegments, $effectivePaths)) {
                $this->appendSecretString($value, $collected);

                continue;
            }

            $childSeenRefs = $seenRefs;
            $ref = ReflectionReference::fromArrayElement($data, $key);
            if ($ref !== null) {
                $refId = $ref->getId();
                if (isset($seenRefs[$refId])) {
                    continue;
                }

                $childSeenRefs[$refId] = true;
            }

            if ($value instanceof Throwable) {
                continue;
            }

            if (is_array($value)) {
                $this->collectSecretValues($value, $nextSegments, $depth + 1, $childSeenRefs, $seenObjects, $effectivePaths, $collected);

                continue;
            }

            if ($value instanceof ArrayObject || $value instanceof Arrayable || $value instanceof stdClass) {
                $objectId = spl_object_id($value);
                if (isset($seenObjects[$objectId])) {
                    continue;
                }
                $childSeenObjects = $seenObjects;
                $childSeenObjects[$objectId] = true;
                $nested = $value instanceof ArrayObject
                    ? $value->getArrayCopy()
                    : ($value instanceof Arrayable ? $value->toArray() : get_object_vars($value));
                $this->collectSecretValues($nested, $nextSegments, $depth + 1, $childSeenRefs, $childSeenObjects, $effectivePaths, $collected);
            }
        }
    }

    /**
     * @param  list<string>  $collected
     */
    private function appendSecretString(mixed $value, array &$collected): void
    {
        if (is_string($value) && strlen(trim($value)) >= 4 && $value !== Redactor::MASK) {
            $collected[] = $value;
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, true>  $seenRefs
     * @param  array<int, true>  $seenObjects
     * @param  list<string>  $secretValues
     * @return array<array-key, mixed>
     */
    private function scrubStringsArray(
        array $data,
        int $depth,
        array $seenRefs,
        array $seenObjects,
        array $secretValues,
    ): array {
        if ($depth >= $this->maxDepth) {
            return $data;
        }

        $result = [];
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $result[$key] = ($value === Redactor::MASK || $value === self::CIRCULAR_MASK || $value === '')
                    ? $value
                    : Redactor::scrub($value, $secretValues);

                continue;
            }

            if ($value instanceof Throwable) {
                $result[$key] = $value;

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

            if (is_array($value)) {
                $result[$key] = $this->scrubStringsArray($value, $depth + 1, $childSeenRefs, $seenObjects, $secretValues);

                continue;
            }

            if ($value instanceof stdClass) {
                $objectId = spl_object_id($value);
                if (isset($seenObjects[$objectId])) {
                    $result[$key] = self::CIRCULAR_MASK;

                    continue;
                }

                $childSeenObjects = $seenObjects;
                $childSeenObjects[$objectId] = true;
                $result[$key] = (object) $this->scrubStringsArray(get_object_vars($value), $depth + 1, $childSeenRefs, $childSeenObjects, $secretValues);

                continue;
            }

            $result[$key] = $value;
        }

        return $result;
    }

    /**
     * @param  list<string>  $segments
     * @return list<string>
     */
    private function appendSegments(array $segments, string $key): array
    {
        if (! str_contains($key, '.')) {
            return [...$segments, strtolower($key)];
        }

        $parts = array_values(array_filter(
            array_map(static fn (string $part): string => strtolower(trim($part)), explode('.', $key)),
            static fn (string $part): bool => $part !== '',
        ));

        return [...$segments, ...$parts];
    }

    /**
     * @param  list<string>  $segments
     * @param  array<string, list<string>>  $effectivePaths
     */
    private function shouldRedact(int|string $key, array $segments, array $effectivePaths): bool
    {
        if (is_string($key) && isset(self::DEFAULT_SENSITIVE_KEYS[$this->normalizeKey($key)])) {
            return true;
        }

        return $this->matchesRegisteredPath($segments, $effectivePaths);
    }

    private function normalizeKey(string $key): string
    {
        return str_replace(['-', '_'], '', strtolower(trim($key)));
    }

    /**
     * @param  list<string>  $segments
     * @param  array<string, list<string>>  $effectivePaths
     */
    private function matchesRegisteredPath(array $segments, array $effectivePaths): bool
    {
        $segmentCount = count($segments);
        if ($segmentCount === 0 || $effectivePaths === []) {
            return false;
        }

        foreach ($effectivePaths as $pattern) {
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
