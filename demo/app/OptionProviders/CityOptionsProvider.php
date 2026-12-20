<?php

declare(strict_types=1);

namespace App\OptionProviders;

use App\Models\DemoCity;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;

final class CityOptionsProvider implements OptionProviderContract
{
    public function search(OptionQuery $query): OptionCollection
    {
        $regionId = $query->dependency('region_id');
        if (! is_numeric($regionId) || (int) $regionId <= 0) {
            return OptionCollection::empty($query->perPage);
        }

        $builder = DemoCity::query()
            ->where('region_id', (int) $regionId)
            ->orderBy('name');

        if ($query->search !== '') {
            $term = '%'.addcslashes($query->search, '%_\\').'%';
            $builder->where(static function ($q) use ($term): void {
                $q->where('name', 'like', $term)
                    ->orWhere('postal_code', 'like', $term);
            });
        }

        $total = (clone $builder)->count();
        $rows = $builder
            ->offset($query->offset())
            ->limit($query->perPage)
            ->get();

        $items = $rows->map(static fn (DemoCity $city): OptionItem => OptionItem::make(
            value: $city->id,
            label: $city->name,
            description: $city->postal_code !== null ? "Postal: {$city->postal_code}" : null,
            meta: ['region_id' => $city->region_id, 'population' => $city->population],
        ))->values()->all();

        return OptionCollection::make(
            items: $items,
            currentPage: $query->page,
            perPage: $query->perPage,
            hasMore: ($query->offset() + $rows->count()) < $total,
            total: $total,
        );
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        if ($values === []) {
            return [];
        }

        $ids = array_values(array_filter($values, static fn (int|string $v): bool => is_numeric($v)));
        if ($ids === []) {
            return [];
        }

        return DemoCity::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get()
            ->map(static fn (DemoCity $city): OptionItem => OptionItem::make(
                value: $city->id,
                label: $city->name,
                description: $city->postal_code !== null ? "Postal: {$city->postal_code}" : null,
                meta: ['region_id' => $city->region_id, 'population' => $city->population],
            ))
            ->values()
            ->all();
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        if ($values === []) {
            return true;
        }

        $unique = array_values(array_unique(array_map('intval', array_filter($values, static fn (int|string $v): bool => is_numeric($v)))));
        if (count($unique) !== count(array_unique(array_map('strval', $values)))) {
            return false;
        }

        $query = DemoCity::query()->whereIn('id', $unique);
        $regionId = $context->dependencies['region_id'] ?? null;
        if (is_numeric($regionId) && (int) $regionId > 0) {
            $query->where('region_id', (int) $regionId);
        }

        return $query->count() === count($unique);
    }
}
