<?php

declare(strict_types=1);

namespace Eidos\Forms\Casts;

use Eidos\Forms\Contracts\CastContract;

/**
 * @template TEnum of \BackedEnum
 */
final class EnumCast implements CastContract
{
    /**
     * @param  class-string<TEnum>  $enumClass
     */
    public function __construct(
        public readonly string $enumClass,
    ) {
        if (! enum_exists($enumClass) || ! is_subclass_of($enumClass, \BackedEnum::class)) {
            throw new \InvalidArgumentException("Class [{$enumClass}] must be a backed enum.");
        }
    }

    public function toFrontend(mixed $value): int|string|null
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        try {
            return $this->enumClass::tryFrom($value)?->value;
        } catch (\TypeError) {
            return null;
        }
    }

    /**
     * @return TEnum|null
     */
    public function fromFrontend(mixed $value): ?\BackedEnum
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof $this->enumClass) {
            return $value;
        }

        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        try {
            return $this->enumClass::tryFrom($value);
        } catch (\TypeError) {
            return null;
        }
    }
}
