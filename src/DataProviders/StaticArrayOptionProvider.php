<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

use Eidos\Forms\Contracts\OptionProviderContract;

final class StaticArrayOptionProvider implements OptionProviderContract
{
    /** @var list<OptionItem> */
    private readonly array $items;

    /** @var array<string, OptionItem> */
    private readonly array $indexed;

    /**
     * @param  array<int|string, OptionItem|string|int|float|bool|array<string, mixed>>  $options
     */
    public function __construct(array $options)
    {
        $items = [];
        $indexed = [];

        $isList = array_is_list($options);
        foreach ($options as $key => $entry) {
            $item = self::normalizeEntry($key, $entry, $isList);
            if ($item === null) {
                continue;
            }

            $items[] = $item;
            $indexed[(string) $item->value] = $item;
        }

        $this->items = $items;
        $this->indexed = $indexed;
    }

    /**
     * @param  array<int|string, OptionItem|string|int|float|bool|array<string, mixed>>  $options
     */
    public static function from(array $options): self
    {
        return new self($options);
    }

    public function search(OptionQuery $query): OptionCollection
    {
        $needle = trim($query->search);
        $perPage = max(1, min(500, $query->perPage));
        $page = max(1, $query->page);
        $offset = ($page - 1) * $perPage;

        $matched = [];
        foreach ($this->items as $item) {
            if ($needle !== '') {
                $inLabel = mb_stripos($item->label, $needle, 0, 'UTF-8') !== false;
                $inValue = mb_stripos((string) $item->value, $needle, 0, 'UTF-8') !== false;
                $inDesc = $item->description !== null && mb_stripos($item->description, $needle, 0, 'UTF-8') !== false;
                if (! $inLabel && ! $inValue && ! $inDesc) {
                    continue;
                }
            }

            $matched[] = $item;
        }

        $total = count($matched);
        $slice = array_slice($matched, $offset, $perPage);
        $hasMore = ($offset + count($slice)) < $total;

        return OptionCollection::make(
            items: array_values($slice),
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
        $resolved = [];
        $seen = [];

        foreach ($values as $value) {
            $lookupKey = (string) $value;
            if (isset($seen[$lookupKey]) || ! isset($this->indexed[$lookupKey])) {
                continue;
            }

            $seen[$lookupKey] = true;
            $resolved[] = $this->indexed[$lookupKey];
        }

        return $resolved;
    }

    /**
     * @param  array<int, int|string>  $values
     */
    public function validateValues(array $values, OptionContext $context): bool
    {
        foreach ($values as $value) {
            $lookupKey = (string) $value;
            if (! isset($this->indexed[$lookupKey])) {
                return false;
            }

            if ($this->indexed[$lookupKey]->disabled) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<OptionItem>
     */
    public function all(): array
    {
        return $this->items;
    }

    private static function normalizeEntry(int|string $key, mixed $entry, bool $isList): ?OptionItem
    {
        if ($entry instanceof OptionItem) {
            return $entry;
        }

        if (is_array($entry)) {
            $rawValue = $entry['value'] ?? ($isList ? null : $key);
            if (! is_string($rawValue) && ! is_int($rawValue)) {
                return null;
            }

            $rawLabel = $entry['label'] ?? (string) $rawValue;
            $label = is_scalar($rawLabel) ? (string) $rawLabel : (string) $rawValue;
            $description = isset($entry['description']) && is_string($entry['description']) ? $entry['description'] : null;
            $group = isset($entry['group']) && is_string($entry['group']) ? $entry['group'] : null;
            $disabled = ($entry['disabled'] ?? false) === true;
            $icon = isset($entry['icon']) && is_string($entry['icon']) ? $entry['icon'] : null;
            $color = isset($entry['color']) && is_string($entry['color']) ? $entry['color'] : null;
            /** @var array<string, mixed> $meta */
            $meta = isset($entry['meta']) && is_array($entry['meta']) ? $entry['meta'] : [];

            return OptionItem::make($rawValue, $label, $description, $group, $disabled, $meta, $icon, $color);
        }

        if (is_string($entry) || is_int($entry) || is_float($entry) || is_bool($entry)) {
            $label = is_bool($entry) ? ($entry ? 'true' : 'false') : (string) $entry;
            $value = $isList && (is_string($entry) || is_int($entry)) ? $entry : $key;

            return OptionItem::make($value, $label);
        }

        return null;
    }
}
