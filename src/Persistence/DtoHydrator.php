<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use InvalidArgumentException;
use ReflectionClass;

final class DtoHydrator
{
    /**
     * Instantiate a plain PHP DTO via constructor named arguments.
     *
     * @template TObject of object
     *
     * @param  class-string<TObject>  $dtoClass
     * @param  array<string, mixed>  $data
     * @return TObject
     */
    public function hydrate(string $dtoClass, array $data): object
    {
        if (! class_exists($dtoClass)) {
            throw new InvalidArgumentException("DTO class [{$dtoClass}] does not exist.");
        }

        $reflection = new ReflectionClass($dtoClass);
        if (! $reflection->isInstantiable()) {
            throw new InvalidArgumentException("DTO class [{$dtoClass}] is not instantiable.");
        }

        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return $reflection->newInstance();
        }

        /** @var array<string, mixed> $arguments */
        $arguments = [];

        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (array_key_exists($name, $data)) {
                $arguments[$name] = $data[$name];

                continue;
            }

            if ($parameter->isDefaultValueAvailable()) {
                $arguments[$name] = $parameter->getDefaultValue();

                continue;
            }

            if ($parameter->isVariadic()) {
                continue;
            }

            throw new InvalidArgumentException(
                "Missing required parameter [{$name}] when hydrating DTO [{$dtoClass}].",
            );
        }

        return $reflection->newInstanceArgs($arguments);
    }
}
