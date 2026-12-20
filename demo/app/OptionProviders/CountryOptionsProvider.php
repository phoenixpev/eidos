<?php

declare(strict_types=1);

namespace App\OptionProviders;

use App\Models\DemoCountry;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;

final class CountryOptionsProvider implements OptionProviderContract
{
    public function search(OptionQuery $query): OptionCollection
    {
        $builder = DemoCountry::query()->orderBy('name');

        if ($query->search !== '') {
            $term = '%'.addcslashes($query->search, '%_\\').'%';
            $builder->where(static function ($q) use ($term): void {
                $q->where('name', 'like', $term)
                    ->orWhere('code', 'like', $term);
            });
        }

        $total = (clone $builder)->count();
        $rows = $builder
            ->offset($query->offset())
            ->limit($query->perPage)
            ->get();

        $items = $rows->map(static fn (DemoCountry $country): OptionItem => OptionItem::make(
            value: $country->id,
            label: $country->name,
            description: "ISO: {$country->code} · Currency: {$country->currency}",
            meta: ['currency' => $country->currency, 'code' => $country->code],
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

        return DemoCountry::query()
            ->whereIn('id', $values)
            ->orderBy('name')
            ->get()
            ->map(static fn (DemoCountry $country): OptionItem => OptionItem::make(
                value: $country->id,
                label: $country->name,
                description: "ISO: {$country->code} · Currency: {$country->currency}",
                meta: ['currency' => $country->currency, 'code' => $country->code],
            ))
            ->values()
            ->all();
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        if ($values === []) {
            return true;
        }

        $unique = array_values(array_unique(array_map('strval', $values)));

        return DemoCountry::query()->whereIn('id', $unique)->count() === count($unique);
    }
}
