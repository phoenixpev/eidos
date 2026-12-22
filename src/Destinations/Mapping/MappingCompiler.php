<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Mapping;

use Eidos\Forms\Exceptions\InvalidDestinationConfigException;

final class MappingCompiler
{
    /**
     * Compile a destination mapping array into a JSON-serializable spec.
     *
     * @param  array<string, Map|string>  $mapping
     * @return array<string, array<string, mixed>>
     *
     * @throws InvalidDestinationConfigException
     */
    public function compile(array $mapping): array
    {
        $compiled = [];

        foreach ($mapping as $target => $rawEntry) {
            $entry = Map::normalize($rawEntry);

            if ($entry->hasClosure()) {
                throw new InvalidDestinationConfigException(
                    "Mapping entry [{$target}] contains a PHP closure and cannot be serialized to a mapping spec.",
                );
            }

            $spec = [
                'source' => $entry->getSource(),
            ];

            match ($entry->getSource()) {
                'field' => $spec['path'] = $entry->getPath() ?? '',
                'meta' => $spec['key'] = $entry->getPath() ?? '',
                'constant' => $spec['value'] = $entry->getConstantValue(),
                'formula' => $spec['expression'] = $entry->getPath() ?? '',
                'template' => $spec['template'] = $entry->getPath() ?? '',
                default => throw new InvalidDestinationConfigException(
                    "Unsupported mapping source [{$entry->getSource()}] for [{$target}].",
                ),
            };

            $transforms = [];
            foreach ($entry->getTransforms() as $transform) {
                $op = $transform['op'];
                $args = $transform['args'];

                if ($op === 'callable') {
                    throw new InvalidDestinationConfigException(
                        "Mapping entry [{$target}] contains a callable transform and cannot be serialized.",
                    );
                }

                if ($op === 'format' && ($args[0] ?? null) instanceof MapFormat) {
                    $transforms[] = ['format', $args[0]->toArray()];

                    continue;
                }

                $transforms[] = $args === [] ? [$op] : [$op, ...$args];
            }

            if ($transforms !== []) {
                $spec['transforms'] = $transforms;
            }

            if ($entry->getWhenAst() !== null) {
                $spec['when'] = $entry->getWhenAst();
            }

            $compiled[$target] = $spec;
        }

        return $compiled;
    }

    /**
     * Reconstruct Map objects from a JSON-decoded mapping spec.
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, Map>
     *
     * @throws InvalidDestinationConfigException
     */
    public function fromSpec(array $spec): array
    {
        $mapping = [];

        foreach ($spec as $target => $rawEntry) {
            if (is_string($rawEntry)) {
                $mapping[$target] = Map::field($rawEntry);

                continue;
            }

            if (! is_array($rawEntry)) {
                throw new InvalidDestinationConfigException("Mapping entry [{$target}] must be a string or spec object.");
            }

            $source = $rawEntry['source'] ?? null;
            if (! is_string($source)) {
                throw new InvalidDestinationConfigException("Mapping entry [{$target}] requires a string [source].");
            }

            $map = match ($source) {
                'field' => Map::field(is_string($rawEntry['path'] ?? null) ? $rawEntry['path'] : ''),
                'meta' => Map::meta(is_string($rawEntry['key'] ?? null) ? $rawEntry['key'] : ''),
                'constant' => Map::constant($rawEntry['value'] ?? null),
                'formula' => Map::formula(is_string($rawEntry['expression'] ?? null) ? $rawEntry['expression'] : ''),
                'template' => Map::template(is_string($rawEntry['template'] ?? null) ? $rawEntry['template'] : ''),
                'callback', 'closure' => throw new InvalidDestinationConfigException(
                    "Mapping entry [{$target}] uses a closure source which is not permitted in serialized specs.",
                ),
                default => throw new InvalidDestinationConfigException(
                    "Unsupported mapping source [{$source}] for [{$target}].",
                ),
            };

            $transforms = $rawEntry['transforms'] ?? [];
            if (is_array($transforms)) {
                foreach ($transforms as $step) {
                    if (! is_array($step) || ! is_string($step[0] ?? null)) {
                        throw new InvalidDestinationConfigException("Invalid transform definition for [{$target}].");
                    }

                    $this->applyTransformSpec($map, $target, $step[0], $step[1] ?? null, $step[2] ?? null);
                }
            }

            if (is_array($rawEntry['when'] ?? null)) {
                /** @var array<string, mixed> $whenAst */
                $whenAst = $rawEntry['when'];
                $map->when($whenAst);
            }

            $mapping[$target] = $map;
        }

        return $mapping;
    }

    private function applyTransformSpec(Map $map, string $target, string $op, mixed $arg1, mixed $arg2): void
    {
        match ($op) {
            'trim' => $map->trim(),
            'lower' => $map->lower(),
            'upper' => $map->upper(),
            'default' => $map->default($arg1),
            'map' => $this->applyMapLookup($map, $target, $arg1),
            'join' => $map->join(is_string($arg1) ? $arg1 : ', '),
            'first' => $map->first(),
            'count' => $map->count(),
            'format' => $this->applyFormat($map, $target, $arg1),
            'truncate' => $map->truncate(
                is_int($arg1) ? $arg1 : (is_numeric($arg1) ? (int) $arg1 : 0),
                is_string($arg2) ? $arg2 : '',
            ),
            'cast' => $map->cast(is_string($arg1) ? $arg1 : 'string'),
            default => throw new InvalidDestinationConfigException("Unsupported transform [{$op}] for [{$target}]."),
        };
    }

    private function applyMapLookup(Map $map, string $target, mixed $arg1): void
    {
        if (! is_array($arg1)) {
            throw new InvalidDestinationConfigException("Transform [map] for [{$target}] requires an array lookup table.");
        }

        $map->using($arg1);
    }

    private function applyFormat(Map $map, string $target, mixed $arg1): void
    {
        if (! is_array($arg1)) {
            throw new InvalidDestinationConfigException("Transform [format] for [{$target}] requires a format spec array.");
        }

        /** @var array<string, mixed> $arg1 */
        $map->format(MapFormat::fromArray($arg1));
    }
}
