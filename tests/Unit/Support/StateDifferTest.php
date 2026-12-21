<?php

declare(strict_types=1);

use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\StateDiffer;

it('returns an empty diff when before and after states match including associative key order', function (): void {
    $old = [
        'title' => 'Order #1',
        'meta' => ['a' => 1, 'b' => 2],
        'items' => [['sku' => 'A', 'secret' => 's1']],
        'api_secret' => 'top-secret',
    ];
    $new = [
        'title' => 'Order #1',
        'meta' => ['b' => 2, 'a' => 1],
        'items' => [['sku' => 'A', 'secret' => 's1']],
        'api_secret' => 'top-secret',
    ];

    expect(StateDiffer::diff($old, $new, ['api_secret', 'items.*.secret']))->toBe([]);
});

it('emits only changed scalar fields and treats type differences as changes', function (): void {
    $old = [
        'title' => 'Draft',
        'status' => 'open',
        'count' => 1,
        'active' => false,
        'notes' => '',
    ];
    $new = [
        'title' => 'Published',
        'status' => 'open',
        'count' => '1',
        'active' => 0,
        'notes' => null,
    ];

    expect(StateDiffer::diff($old, $new))->toBe([
        'title' => ['old' => 'Draft', 'new' => 'Published'],
        'count' => ['old' => 1, 'new' => '1'],
        'active' => ['old' => false, 'new' => 0],
        'notes' => ['old' => '', 'new' => null],
    ]);
});

it('omits unchanged redacted fields and masks changed redacted fields while preserving null transitions', function (): void {
    $old = [
        'unchanged_secret' => 'same',
        'both_null_secret' => null,
        'rotated_secret' => 'old-value',
        'added_secret' => null,
        'cleared_secret' => 'present',
    ];
    $new = [
        'unchanged_secret' => 'same',
        'both_null_secret' => null,
        'rotated_secret' => 'new-value',
        'added_secret' => 'created',
        'cleared_secret' => null,
        'missing_to_set' => 'brand-new',
        'missing_to_null' => null,
    ];

    $redacted = [
        'unchanged_secret',
        'both_null_secret',
        'rotated_secret',
        'added_secret',
        'cleared_secret',
        'missing_to_set',
        'missing_to_null',
    ];

    expect(StateDiffer::diff($old, $new, $redacted))->toBe([
        'rotated_secret' => ['old' => Redactor::MASK, 'new' => Redactor::MASK],
        'added_secret' => ['old' => null, 'new' => Redactor::MASK],
        'cleared_secret' => ['old' => Redactor::MASK, 'new' => null],
        'missing_to_set' => ['old' => null, 'new' => Redactor::MASK],
    ]);
});

it('handles nested associative groups and omits unchanged redacted sibling fields', function (): void {
    $old = [
        'billing' => [
            'city' => 'London',
            'tax_id' => 'GB111',
            'token' => 'unchanged-token',
            'pin' => null,
        ],
    ];
    $new = [
        'billing' => [
            'city' => 'Paris',
            'tax_id' => 'GB222',
            'token' => 'unchanged-token',
            'pin' => '1234',
        ],
    ];

    expect(StateDiffer::diff($old, $new, ['billing.tax_id', 'billing.token', 'billing.pin']))->toBe([
        'billing.city' => ['old' => 'London', 'new' => 'Paris'],
        'billing.tax_id' => ['old' => Redactor::MASK, 'new' => Redactor::MASK],
        'billing.pin' => ['old' => null, 'new' => Redactor::MASK],
    ]);
});

it('masks nested redacted fields when a group transitions from null or is redacted as a whole', function (): void {
    $diff = StateDiffer::diff(
        old: [
            'secret_group' => ['a' => '1'],
        ],
        new: [
            'secret_group' => ['a' => '2'],
            'credentials' => ['user' => 'alice', 'password' => 'hunter2', 'backup_code' => null],
        ],
        redactedPaths: ['secret_group', 'credentials.password', 'credentials.backup_code'],
    );

    expect($diff)->toBe([
        'secret_group' => ['old' => Redactor::MASK, 'new' => Redactor::MASK],
        'credentials' => [
            'old' => null,
            'new' => ['user' => 'alice', 'password' => Redactor::MASK, 'backup_code' => null],
        ],
    ]);
});

it('handles associative group cleared to empty array', function (): void {
    $diff = StateDiffer::diff(
        old: ['meta' => ['note' => 'hi', 'secret' => 's1']],
        new: ['meta' => []],
        redactedPaths: ['meta.secret'],
    );

    expect($diff)->toBe([
        'meta.note' => ['old' => 'hi', 'new' => null],
        'meta.secret' => ['old' => Redactor::MASK, 'new' => null],
    ]);
});

it('masks redacted child paths in changed repeaters and deeply nested repeaters while preserving nulls', function (): void {
    $old = [
        'items' => [
            ['name' => 'Widget', 'secret' => 'old-secret'],
            ['name' => 'Gadget', 'secret' => null],
        ],
        'orders' => [
            ['lines' => [['sku' => 'X', 'token' => 't1']]],
        ],
    ];
    $new = [
        'items' => [
            ['name' => 'Widget', 'secret' => 'new-secret'],
            ['name' => 'Gadget', 'secret' => 'added-secret'],
        ],
        'orders' => [
            ['lines' => [['sku' => 'X', 'token' => 't2']]],
        ],
    ];

    expect(StateDiffer::diff($old, $new, ['items.*.secret', 'orders.*.lines.*.token']))->toBe([
        'items' => [
            'old' => [
                ['name' => 'Widget', 'secret' => Redactor::MASK],
                ['name' => 'Gadget', 'secret' => null],
            ],
            'new' => [
                ['name' => 'Widget', 'secret' => Redactor::MASK],
                ['name' => 'Gadget', 'secret' => Redactor::MASK],
            ],
        ],
        'orders' => [
            'old' => [
                ['lines' => [['sku' => 'X', 'token' => Redactor::MASK]]],
            ],
            'new' => [
                ['lines' => [['sku' => 'X', 'token' => Redactor::MASK]]],
            ],
        ],
    ]);
});

it('treats simple list arrays as order-sensitive', function (): void {
    expect(StateDiffer::diff(['tags' => ['a', 'b']], ['tags' => ['b', 'a']]))->toBe([
        'tags' => ['old' => ['a', 'b'], 'new' => ['b', 'a']],
    ]);

    expect(StateDiffer::diff(['tags' => ['a', 'b']], ['tags' => ['a', 'b']]))->toBe([]);
});
