<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

use BackedEnum;
use Eidos\Forms\Contracts\HasColor;
use Eidos\Forms\Contracts\HasDescription;
use Eidos\Forms\Contracts\HasIcon;
use Eidos\Forms\Contracts\HasLabel;
use Eidos\Forms\Contracts\OptionProviderContract;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class EnumOptionProvider implements OptionProviderContract
{
    /**
     * @param  class-string<BackedEnum>  $enumClass
     */
    public function __construct(
        private string $enumClass,
    ) {
        if (! enum_exists($this->enumClass) || ! is_subclass_of($this->enumClass, BackedEnum::class)) {
            throw new InvalidArgumentException("Enum class [{$this->enumClass}] must be a BackedEnum.");
        }
    }

    public function search(OptionQuery $query): OptionCollection
    {
        $page = max(1, $query->page);
        $perPage = max(1, $query->perPage);
        $needle = Str::lower(trim($query->search));

        $items = [];
        foreach ($this->enumClass::cases() as $case) {
            $item = $this->toOptionItem($case);
            if ($needle !== '' && ! $this->matchesSearch($item, $needle)) {
                continue;
            }

            $items[] = $item;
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
            if ($case === null || array_key_exists($case->value, $seen)) {
                continue;
            }

            $seen[$case->value] = true;
            $resolved[] = $this->toOptionItem($case);
        }

        return $resolved;
    }

    /**
     * @param  array<int, int|string>  $values
     */
    public function validateValues(array $values, OptionContext $context): bool
    {
        foreach ($values as $value) {
            if ($this->matchCase($value) === null) {
                return false;
            }
        }

        return true;
    }

    private function toOptionItem(BackedEnum $case): OptionItem
    {
        return new OptionItem(
            value: $case->value,
            label: $case instanceof HasLabel ? $case->getLabel() : Str::headline($case->name),
            description: $case instanceof HasDescription ? $case->getDescription() : null,
            icon: $case instanceof HasIcon ? $case->getIcon() : null,
            color: $case instanceof HasColor ? $case->getColor() : null,
        );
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
