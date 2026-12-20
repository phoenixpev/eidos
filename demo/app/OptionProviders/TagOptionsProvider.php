<?php

declare(strict_types=1);

namespace App\OptionProviders;

use App\Models\DemoTag;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;

final class TagOptionsProvider implements OptionProviderContract
{
    public function search(OptionQuery $query): OptionCollection
    {
        $builder = DemoTag::query()->orderBy('name');

        if ($query->search !== '') {
            $term = '%'.addcslashes($query->search, '%_\\').'%';
            $builder->where(static function ($q) use ($term): void {
                $q->where('name', 'like', $term)
                    ->orWhere('slug', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        $total = (clone $builder)->count();
        $rows = $builder
            ->offset($query->offset())
            ->limit($query->perPage)
            ->get();

        $items = $rows->map(static fn (DemoTag $tag): OptionItem => OptionItem::make(
            value: $tag->id,
            label: $tag->name,
            description: $tag->description,
            meta: ['badge' => $tag->color, 'slug' => $tag->slug],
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

        return DemoTag::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get()
            ->map(static fn (DemoTag $tag): OptionItem => OptionItem::make(
                value: $tag->id,
                label: $tag->name,
                description: $tag->description,
                meta: ['badge' => $tag->color, 'slug' => $tag->slug],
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

        return DemoTag::query()->whereIn('id', $unique)->count() === count($unique);
    }
}
