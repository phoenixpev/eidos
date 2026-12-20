<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Providers;

use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;

final class FakeUserProvider implements OptionProviderContract
{
    /** @var list<array{value: string, label: string, description: string, adminOnly?: bool}> */
    private const USERS = [
        ['value' => 'u_1', 'label' => 'Alice Mercer', 'description' => 'alice@example.test'],
        ['value' => 'u_2', 'label' => 'Bob Vance', 'description' => 'bob@example.test'],
        ['value' => 'u_3', 'label' => 'Carol Danvers', 'description' => 'carol@example.test'],
        ['value' => 'u_4', 'label' => 'Dave Lister', 'description' => 'dave@example.test'],
        ['value' => 'u_admin', 'label' => 'Root Admin', 'description' => 'admin@example.test', 'adminOnly' => true],
    ];

    public function search(OptionQuery $query): OptionCollection
    {
        $isAdmin = $query->context?->user !== null
            && method_exists($query->context->user, 'isAdmin')
            && $query->context->user->isAdmin();

        $items = array_values(array_filter(
            self::USERS,
            static function (array $user) use ($isAdmin, $query): bool {
                if (($user['adminOnly'] ?? false) && ! $isAdmin) {
                    return false;
                }

                if ($query->search !== '') {
                    $needle = strtolower($query->search);

                    return str_contains(strtolower($user['label']), $needle)
                        || str_contains(strtolower($user['description']), $needle);
                }

                return true;
            },
        ));

        $total = count($items);
        $slice = array_slice($items, $query->offset(), $query->perPage);
        $hasMore = ($query->offset() + count($slice)) < $total;

        return OptionCollection::make(
            items: array_map(
                static fn (array $user): OptionItem => OptionItem::make(
                    value: $user['value'],
                    label: $user['label'],
                    description: $user['description'],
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
        foreach ($values as $value) {
            foreach (self::USERS as $user) {
                if ($user['value'] === (string) $value) {
                    $resolved[] = OptionItem::make(
                        value: $user['value'],
                        label: $user['label'],
                        description: $user['description'],
                    );

                    break;
                }
            }
        }

        return $resolved;
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        $isAdmin = $context->user !== null
            && method_exists($context->user, 'isAdmin')
            && $context->user->isAdmin();

        $allowed = [];
        foreach (self::USERS as $user) {
            if (($user['adminOnly'] ?? false) && ! $isAdmin) {
                continue;
            }
            $allowed[] = $user['value'];
        }

        foreach ($values as $value) {
            if (! in_array((string) $value, $allowed, true)) {
                return false;
            }
        }

        return true;
    }
}
