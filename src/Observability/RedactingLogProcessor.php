<?php

declare(strict_types=1);

namespace Eidos\Forms\Observability;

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
use Throwable;

/**
 * Monolog-compatible processor (supports both Monolog 2 array records and Monolog 3 LogRecord objects)
 * that redacts secret keys and any field marked redacted(), encrypted(), sensitive(), or pii() on the
 * active FormBuilderContext form.
 */
final class RedactingLogProcessor
{
    /** @var list<string> */
    private const DEFAULT_SECRET_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'secret',
        'token',
        'contextToken',
        '_contextToken',
        '_token',
        'authorization',
        'cookie',
        'api_key',
        'apiKey',
        'ssn',
        'card_number',
        'cvv',
        'tenant_id',
        'form_builder.tenant_id',
    ];

    private readonly Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function __invoke(mixed $record): mixed
    {
        $sensitivePaths = $this->collectSensitivePaths();

        if (is_array($record)) {
            $context = $this->normalizeAssocArray($record['context'] ?? []);
            $extra = $this->normalizeAssocArray($record['extra'] ?? []);
            $redactedContext = $this->redactRecursive($context, $sensitivePaths);
            $redactedExtra = $this->redactRecursive($extra, $sensitivePaths);
            $message = is_string($record['message'] ?? null) ? $record['message'] : '';
            $secretValues = $this->extractRedactedValues($context, $sensitivePaths);

            $record['context'] = $redactedContext;
            $record['extra'] = $redactedExtra;
            if ($message !== '' && $secretValues !== []) {
                $record['message'] = Redactor::scrub($message, $secretValues);
            }

            return $record;
        }

        if (is_object($record) && method_exists($record, 'with')) {
            $rawContext = property_exists($record, 'context') ? $record->context : [];
            $rawExtra = property_exists($record, 'extra') ? $record->extra : [];
            $rawMessage = property_exists($record, 'message') ? $record->message : '';

            $context = $this->normalizeAssocArray($rawContext);
            $extra = $this->normalizeAssocArray($rawExtra);
            $redactedContext = $this->redactRecursive($context, $sensitivePaths);
            $redactedExtra = $this->redactRecursive($extra, $sensitivePaths);
            $message = is_string($rawMessage) ? $rawMessage : '';
            $secretValues = $this->extractRedactedValues($context, $sensitivePaths);

            $updates = [
                'context' => $redactedContext,
                'extra' => $redactedExtra,
            ];

            if ($message !== '' && $secretValues !== []) {
                $updates['message'] = Redactor::scrub($message, $secretValues);
            }

            return $record->with(...$updates);
        }

        return $record;
    }

    /**
     * @return list<string>
     */
    private function collectSensitivePaths(): array
    {
        $paths = self::DEFAULT_SECRET_KEYS;

        if (! $this->container->bound(FormBuilderContext::class)) {
            return $paths;
        }

        try {
            $context = $this->container->make(FormBuilderContext::class);
            if (! $context instanceof FormBuilderContext) {
                return $paths;
            }

            $form = $context->form();
            if (! $form instanceof AbstractForm) {
                return $paths;
            }

            $this->walkSensitiveFields($form->resolvedSchema(), null, $paths);
        } catch (Throwable) {
            // Never disrupt logging if resolving form schema fails.
        }

        return array_values(array_unique($paths));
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
     * @param  array<string, mixed>  $data
     * @param  list<string>  $sensitivePaths
     * @return array<string, mixed>
     */
    private function redactRecursive(array $data, array $sensitivePaths): array
    {
        $result = Redactor::redact($data, $sensitivePaths);

        /** @var array<string, true> $lookup */
        $lookup = [];
        foreach ($sensitivePaths as $path) {
            $lookup[strtolower($path)] = true;
            $segments = explode('.', $path);
            $last = end($segments);
            if ($last !== false && $last !== '' && $last !== '*') {
                $lookup[strtolower($last)] = true;
            }
        }

        /** @var array<string, mixed> $masked */
        $masked = $this->maskMatchingKeys($result, $lookup);

        return $masked;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, true>  $lookup
     * @return array<array-key, mixed>
     */
    private function maskMatchingKeys(array $data, array $lookup): array
    {
        /** @var array<array-key, mixed> $out */
        $out = [];

        foreach ($data as $key => $value) {
            $lowerKey = strtolower((string) $key);
            if (isset($lookup[$lowerKey])) {
                $out[$key] = Redactor::MASK;

                continue;
            }

            if (is_array($value)) {
                $out[$key] = $this->maskMatchingKeys($value, $lookup);

                continue;
            }

            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<string>  $sensitivePaths
     * @return list<string>
     */
    private function extractRedactedValues(array $context, array $sensitivePaths): array
    {
        /** @var array<string, true> $lookup */
        $lookup = [];
        foreach ($sensitivePaths as $path) {
            $lookup[strtolower($path)] = true;
        }

        $values = [];
        $this->collectSecretStrings($context, $lookup, $values);

        return $values;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, true>  $lookup
     * @param  list<string>  $collected
     */
    private function collectSecretStrings(array $data, array $lookup, array &$collected): void
    {
        foreach ($data as $key => $value) {
            $lowerKey = strtolower((string) $key);
            if (isset($lookup[$lowerKey])) {
                if (is_string($value) && strlen(trim($value)) >= 4 && $value !== Redactor::MASK) {
                    $collected[] = $value;
                }

                continue;
            }

            if (is_array($value)) {
                $this->collectSecretStrings($value, $lookup, $collected);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeAssocArray(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }

        /** @var array<string, mixed> $out */
        $out = [];
        foreach ($input as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }
}
