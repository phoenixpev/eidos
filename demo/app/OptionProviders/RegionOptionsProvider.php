<?php

declare(strict_types=1);

namespace App\OptionProviders;

use App\Models\DemoRegion;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;

final class RegionOptionsProvider implements OptionProviderContract
{
    public function search(OptionQuery $query): OptionCollection
    {
        $countryId = $query->dependency('country_id');
        if (! is_string($countryId) || $countryId === '') {
            return OptionCollection::empty($query->perPage);
        }

        $builder = DemoRegion::query()
            ->where('country_id', $countryId)
            ->orderBy('name');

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

        $items = $rows->map(static fn (DemoRegion $region): OptionItem => OptionItem::make(
            value: $region->id,
            label: $region->name,
            description: "Code: {$region->code}",
            meta: ['country_id' => $region->country_id, 'code' => $region->code],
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

        return DemoRegion::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get()
            ->map(static fn (DemoRegion $region): OptionItem => OptionItem::make(
                value: $region->id,
                label: $region->name,
                description: "Code: {$region->code}",
                meta: ['country_id' => $region->country_id, 'code' => $region->code],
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

        $query = DemoRegion::query()->whereIn('id', $unique);
        $countryId = $context->dependencies['country_id'] ?? null;
        if (is_string($countryId) && $countryId !== '') {
            $query->where('country_id', $countryId);
        }

        return $query->count() === count($unique);
    }
}
