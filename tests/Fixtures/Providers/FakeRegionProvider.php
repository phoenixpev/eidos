<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Providers;

use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;

final class FakeRegionProvider implements OptionProviderContract
{
    /** @var array<string, list<array{value: string, label: string, description: string}>> */
    private const REGIONS_BY_COUNTRY = [
        'US' => [
            ['value' => 'CA', 'label' => 'California', 'description' => 'Pacific Coast'],
            ['value' => 'NY', 'label' => 'New York', 'description' => 'Northeast'],
            ['value' => 'TX', 'label' => 'Texas', 'description' => 'South Central'],
            ['value' => 'WA', 'label' => 'Washington', 'description' => 'Pacific Northwest'],
        ],
        'GB' => [
            ['value' => 'LDN', 'label' => 'London', 'description' => 'Greater London'],
            ['value' => 'MAN', 'label' => 'Manchester', 'description' => 'North West'],
            ['value' => 'EDI', 'label' => 'Edinburgh', 'description' => 'Scotland'],
        ],
        'DE' => [
            ['value' => 'BER', 'label' => 'Berlin', 'description' => 'Capital'],
            ['value' => 'MUC', 'label' => 'Munich', 'description' => 'Bavaria'],
        ],
    ];

    public function search(OptionQuery $query): OptionCollection
    {
        $country = $query->dependency('country_id');
        if (! is_string($country) || ! isset(self::REGIONS_BY_COUNTRY[$country])) {
            return OptionCollection::empty($query->perPage);
        }

        $items = self::REGIONS_BY_COUNTRY[$country];
        if ($query->search !== '') {
            $needle = strtolower($query->search);
            $items = array_values(array_filter(
                $items,
                static fn (array $item): bool => str_contains(strtolower($item['label']), $needle)
                    || str_contains(strtolower($item['value']), $needle),
            ));
        }

        $total = count($items);
        $slice = array_slice($items, $query->offset(), $query->perPage);
        $hasMore = ($query->offset() + count($slice)) < $total;

        return OptionCollection::make(
            items: array_map(
                static fn (array $item): OptionItem => OptionItem::make(
                    value: $item['value'],
                    label: $item['label'],
                    description: $item['description'],
                ),
                $slice,
            ),
            currentPage: $query->page,
            perPage: $query->perPage,
            hasMore: $hasMore,
            total: $total,
        );
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        $resolved = [];
        $all = array_merge(...array_values(self::REGIONS_BY_COUNTRY));

        foreach ($values as $value) {
            foreach ($all as $item) {
                if ($item['value'] === (string) $value) {
                    $resolved[] = OptionItem::make(
                        value: $item['value'],
                        label: $item['label'],
                        description: $item['description'],
                    );

                    break;
                }
            }
        }

        return $resolved;
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        $country = $context->dependency('country_id');
        if (! is_string($country) || ! isset(self::REGIONS_BY_COUNTRY[$country])) {
            return false;
        }

        $allowed = array_column(self::REGIONS_BY_COUNTRY[$country], 'value');

        foreach ($values as $value) {
            if (! in_array((string) $value, $allowed, true)) {
                return false;
            }
        }

        return true;
    }
}
