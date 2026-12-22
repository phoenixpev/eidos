<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

use BackedEnum;
use Closure;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Enums\EnumSort;
use Eidos\Forms\Support\EnumOptionResolver;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class EnumOptionProvider implements OptionProviderContract
{
    /**
     * @param  class-string<BackedEnum>  $enumClass
     * @param  list<BackedEnum>|null  $only
     * @param  list<BackedEnum>  $except
     * @param  (Closure(BackedEnum, OptionContext): bool)|null  $when
     */
    public function __construct(
        private string $enumClass,
        private ?array $only = null,
        private array $except = [],
        private ?Closure $when = null,
        private EnumSort $sort = EnumSort::Definition,
        private bool $strictMetadata = false,
    ) {
        if (! enum_exists($this->enumClass) || ! is_subclass_of($this->enumClass, BackedEnum::class)) {
            throw new InvalidArgumentException("Enum class [{$this->enumClass}] must be a BackedEnum.");
        }

        if ($this->only !== null) {
            $this->assertValidCases($this->only, 'only');
        }

        if ($this->except !== []) {
            $this->assertValidCases($this->except, 'except');
        }
    }

    /**
     * @param  class-string<BackedEnum>  $enumClass
     */
    public static function for(string $enumClass): self
    {
        return new self(
            enumClass: $enumClass,
            strictMetadata: true,
        );
    }

    /**
     * @param  list<BackedEnum>  $cases
     */
    public function only(array $cases): self
    {
        return new self(
            enumClass: $this->enumClass,
            only: array_values($cases),
            except: $this->except,
            when: $this->when,
            sort: $this->sort,
            strictMetadata: $this->strictMetadata,
        );
    }

    /**
     * @param  list<BackedEnum>  $cases
     */
    public function except(array $cases): self
    {
        return new self(
            enumClass: $this->enumClass,
            only: $this->only,
            except: array_values($cases),
            when: $this->when,
            sort: $this->sort,
            strictMetadata: $this->strictMetadata,
        );
    }

    /**
     * @param  Closure(BackedEnum, OptionContext): bool  $predicate
     */
    public function when(Closure $predicate): self
    {
        return new self(
            enumClass: $this->enumClass,
            only: $this->only,
            except: $this->except,
            when: $predicate,
            sort: $this->sort,
            strictMetadata: $this->strictMetadata,
        );
    }

    public function sortBy(EnumSort $sort): self
    {
        return new self(
            enumClass: $this->enumClass,
            only: $this->only,
            except: $this->except,
            when: $this->when,
            sort: $sort,
            strictMetadata: $this->strictMetadata,
        );
    }

    /**
     * @return class-string<BackedEnum>
     */
    public function getEnumClass(): string
    {
        return $this->enumClass;
    }

    public function search(OptionQuery $query): OptionCollection
    {
        $page = max(1, $query->page);
        $perPage = max(1, $query->perPage);
        $needle = Str::lower(trim($query->search));
        $context = $query->context ?? new OptionContext(
            dependencies: $query->dependencies,
            locale: $query->locale,
        );
        $locale = $query->locale ?? $context->locale;

        $items = [];
        foreach ($this->enumClass::cases() as $case) {
            if (! $this->isCaseAllowed($case, $context)) {
                continue;
            }

            $item = $this->toOptionItem($case, $locale);
            if ($needle !== '' && ! $this->matchesSearch($item, $needle)) {
                continue;
            }

            $items[] = $item;
        }

        if ($this->sort === EnumSort::Label) {
            usort(
                $items,
                static fn (OptionItem $a, OptionItem $b): int => strcasecmp($a->label, $b->label) ?: strcmp($a->label, $b->label),
            );
        }

        $total = count($items);
        $offset = $query->offset();
        $slice = $offset >= $total ? [] : array_slice($items, $offset, $perPage);
        $hasMore = ($offset < $total) && (($total - $offset) > $perPage);

        return new OptionCollection(
            items: $slice,
            currentPage: $page,
            perPage: $perPage,
            hasMore: $hasMore,
            total: $total,
        );
    }

    /**
     * @param  array<int, int|string>  $values
     * @return list<OptionItem>
     */
    public function resolveSelected(array $values, OptionContext $context): array
    {
        if ($values === []) {
            return [];
        }

        $resolved = [];
        /** @var array<int|string, true> $seen */
        $seen = [];

        foreach ($values as $value) {
            $case = $this->matchCase($value);
            if ($case === null || ! $this->isCaseAllowed($case, $context) || array_key_exists($case->value, $seen)) {
                continue;
            }

            $seen[$case->value] = true;
            $resolved[] = $this->toOptionItem($case, $context->locale);
        }

        return $resolved;
    }

    /**
     * @param  array<int, int|string>  $values
     */
    public function validateValues(array $values, OptionContext $context): bool
    {
        foreach ($values as $value) {
            $case = $this->matchCase($value);
            if ($case === null || ! $this->isCaseAllowed($case, $context)) {
                return false;
            }
        }

        return true;
    }

    private function toOptionItem(BackedEnum $case, ?string $locale): OptionItem
    {
        return EnumOptionResolver::resolve($case, $locale, validateColor: $this->strictMetadata);
    }

    private function isCaseAllowed(BackedEnum $case, OptionContext $context): bool
    {
        if ($this->only !== null && ! in_array($case, $this->only, true)) {
            return false;
        }

        if ($this->except !== [] && in_array($case, $this->except, true)) {
            return false;
        }

        if ($this->when !== null && ! ($this->when)($case, $context)) {
            return false;
        }

        return true;
    }

    /**
     * @param  list<BackedEnum>  $cases
     */
    private function assertValidCases(array $cases, string $method): void
    {
        foreach ($cases as $case) {
            if (! ($case instanceof $this->enumClass)) {
                throw new InvalidArgumentException("EnumOptionProvider::{$method}() expects cases of [{$this->enumClass}].");
            }
        }
    }

    private function matchesSearch(OptionItem $item, string $needle): bool
    {
        if (str_contains(Str::lower($item->label), $needle)) {
            return true;
        }

        if ($item->description !== null && str_contains(Str::lower($item->description), $needle)) {
            return true;
        }

        return str_contains(Str::lower((string) $item->value), $needle);
    }

    private function matchCase(int|string $value): ?BackedEnum
    {
        foreach ($this->enumClass::cases() as $case) {
            if ($case->value === $value) {
                return $case;
            }

            // Accept canonical integer strings (e.g. from query parameters) for int-backed enums without throwing TypeError.
            if (
                is_int($case->value)
                && is_string($value)
                && preg_match('/^-?\d+\z/', $value) === 1
                && (string) (int) $value === $value
                && (int) $value === $case->value
            ) {
                return $case;
            }
        }

        return null;
    }
}
