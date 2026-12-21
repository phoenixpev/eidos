<?php

declare(strict_types=1);

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\BlockContract;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Support\SchemaPatcher;

/**
 * @param  list<NodeContract>  $nodes
 * @return list<string>
 */
function patcherNodeNames(array $nodes): array
{
    return array_map(
        static fn (NodeContract $node): string => $node->getName(),
        $nodes,
    );
}

it('inserts nodes before and after targets at root and nested levels', function (): void {
    $schema = [
        TextInput::make('first_name'),
        Section::make('Contact', 'contact')->schema([
            TextInput::make('email'),
        ]),
    ];

    $patched = SchemaPatcher::make($schema)
        ->insertAfter('first_name', TextInput::make('last_name'))
        ->insertBefore('email', [
            TextInput::make('phone'),
            TextInput::make('mobile'),
        ])
        ->apply();

    expect(patcherNodeNames($patched))->toBe(['first_name', 'last_name', 'contact']);

    $contact = $patched[2];
    expect($contact)->toBeInstanceOf(ContainerContract::class);
    /** @var ContainerContract $contact */
    expect(patcherNodeNames($contact->getChildren()))->toBe(['phone', 'mobile', 'email']);
    expect(patcherNodeNames($schema))->toBe(['first_name', 'contact']);
});

it('appends and prepends nodes at root and inside target containers', function (): void {
    $schema = [
        Section::make('Details', 'details')->schema([
            TextInput::make('title'),
        ]),
    ];

    $patched = SchemaPatcher::make($schema)
        ->prepend(TextInput::make('banner'), into: 'details')
        ->append(TextInput::make('notes'), into: 'details')
        ->prepend(TextInput::make('header'))
        ->append(TextInput::make('footer'))
        ->apply();

    expect(patcherNodeNames($patched))->toBe(['header', 'details', 'footer']);

    /** @var ContainerContract $details */
    $details = $patched[1];
    expect(patcherNodeNames($details->getChildren()))->toBe(['banner', 'title', 'notes']);
});

it('modifies fields and nodes via in-place mutation or replacement return value', function (): void {
    $originalField = TextInput::make('email')->label('Email');
    $originalSection = Section::make('Account', 'account')->schema([$originalField]);

    $patched = SchemaPatcher::make([$originalSection])
        ->modifyNode('account', static function (NodeContract $node): void {
            if ($node instanceof Section) {
                $node->label('Updated Account');
            }
        })
        ->modifyField('email', static function (NodeContract $node): void {
            if ($node instanceof TextInput) {
                $node->label('Work Email')->required();
            }
        })
        ->modifyField('email', static fn (): NodeContract => TextInput::make('work_email')->label('Primary Email'))
        ->apply();

    expect($originalSection->getLabel())->toBe('Account');
    expect($originalField->getName())->toBe('email');
    expect($originalField->getLabel())->toBe('Email');
    expect($originalField->isRequired([]))->toBeFalse();

    /** @var Section $patchedSection */
    $patchedSection = $patched[0];
    expect($patchedSection->getLabel())->toBe('Updated Account');
    expect(patcherNodeNames($patchedSection->getChildren()))->toBe(['work_email']);
});

it('replaces and removes fields and container nodes without mutating inputs', function (): void {
    $replacementTemplate = TextInput::make('slug')->label('Slug');
    $schema = [
        TextInput::make('title'),
        TextInput::make('legacy'),
        Section::make('Meta', 'meta')->schema([
            TextInput::make('keywords'),
        ]),
    ];

    $patcher = SchemaPatcher::make($schema)
        ->replaceNode('title', $replacementTemplate)
        ->removeField('legacy')
        ->removeNode('meta');

    $first = $patcher->apply();
    $second = $patcher->apply();

    expect(patcherNodeNames($first))->toBe(['slug']);
    expect(patcherNodeNames($second))->toBe(['slug']);
    expect(spl_object_id($first[0]))->not->toBe(spl_object_id($replacementTemplate));
    expect(spl_object_id($first[0]))->not->toBe(spl_object_id($second[0]));
    expect(patcherNodeNames($schema))->toBe(['title', 'legacy', 'meta']);
});

it('moves nodes before, after, and into containers accurately across sibling and nested positions', function (): void {
    $schema = [
        TextInput::make('a'),
        TextInput::make('b'),
        TextInput::make('c'),
        Section::make('Target', 'target')->schema([
            TextInput::make('inside'),
        ]),
    ];

    $patched = SchemaPatcher::make($schema)
        ->moveField('a', after: 'c')
        ->moveField('b', into: 'target')
        ->moveField('c', before: 'inside')
        ->moveField('target', before: 'target')
        ->apply();

    expect(patcherNodeNames($patched))->toBe(['a', 'target']);

    /** @var ContainerContract $target */
    $target = $patched[1];
    expect(patcherNodeNames($target->getChildren()))->toBe(['c', 'inside', 'b']);
});

it('supports dotted effective paths across prefixed groups and bare depth-first names', function (): void {
    $schema = [
        Group::make('')->prefix('billing')->schema([
            TextInput::make('postcode')->label('Billing Postcode'),
        ]),
        Group::make('shipping_group')->prefix('shipping')->schema([
            TextInput::make('postcode')->label('Shipping Postcode'),
        ]),
    ];

    $patched = SchemaPatcher::make($schema)
        ->modifyField('shipping.postcode', static function (NodeContract $node): void {
            if ($node instanceof TextInput) {
                $node->label('Updated Shipping Postcode');
            }
        })
        ->modifyField('postcode', static function (NodeContract $node): void {
            if ($node instanceof TextInput) {
                $node->label('First Depth-First Postcode');
            }
        })
        ->insertAfter('billing.postcode', TextInput::make('country'))
        ->apply();

    /** @var ContainerContract $billing */
    $billing = $patched[0];
    /** @var ContainerContract $shipping */
    $shipping = $patched[1];

    expect(patcherNodeNames($billing->getChildren()))->toBe(['postcode', 'country']);
    expect($billing->getChildren()[0]->toArray()['label'])->toBe('First Depth-First Postcode');
    expect($shipping->getChildren()[0]->toArray()['label'])->toBe('Updated Shipping Postcode');
});

it('deep-clones containers, repeater pivot schemas, and block builder blocks', function (): void {
    $pivotField = TextInput::make('role');
    $repeater = Repeater::make('members')->pivotSchema([$pivotField]);

    $blockField = TextInput::make('heading')->label('Original Heading');
    $heroBlock = Block::make('hero', 'Hero Banner')->schema([$blockField]);
    $builder = BlockBuilder::make('content')->blocks([$heroBlock]);

    $schema = [$repeater, $builder];
    $patcher = SchemaPatcher::make($schema);

    $first = $patcher->apply();
    $second = $patcher->apply();

    /** @var Repeater $firstRepeater */
    $firstRepeater = $first[0];
    /** @var Repeater $secondRepeater */
    $secondRepeater = $second[0];

    expect(spl_object_id($firstRepeater))->not->toBe(spl_object_id($repeater));
    expect(spl_object_id($firstRepeater->getPivotSchema()[0]))->not->toBe(spl_object_id($pivotField));
    expect(spl_object_id($firstRepeater->getPivotSchema()[0]))->not->toBe(spl_object_id($secondRepeater->getPivotSchema()[0]));

    /** @var BlockBuilder $firstBuilder */
    $firstBuilder = $first[1];
    /** @var BlockBuilder $secondBuilder */
    $secondBuilder = $second[1];

    $firstHero = $firstBuilder->getBlock('hero');
    $secondHero = $secondBuilder->getBlock('hero');
    expect($firstHero)->toBeInstanceOf(Block::class);
    expect($secondHero)->toBeInstanceOf(Block::class);
    /** @var Block $firstHero */
    /** @var Block $secondHero */
    expect(spl_object_id($firstHero))->not->toBe(spl_object_id($heroBlock));
    expect(spl_object_id($firstHero->getSchema()[0]))->not->toBe(spl_object_id($blockField));
    expect(spl_object_id($firstHero->getSchema()[0]))->not->toBe(spl_object_id($secondHero->getSchema()[0]));

    $firstHeading = $firstHero->getSchema()[0];
    expect($firstHeading)->toBeInstanceOf(TextInput::class);
    /** @var TextInput $firstHeading */
    $firstHeading->label('Mutated Heading');
    expect($blockField->getLabel())->toBe('Original Heading');
    expect($secondHero->getSchema()[0]->toArray()['label'])->toBe('Original Heading');
});

it('allows chaining operations against nodes inserted earlier in the queue', function (): void {
    $patched = SchemaPatcher::make([TextInput::make('a')])
        ->append(TextInput::make('b'))
        ->insertAfter('b', TextInput::make('c'))
        ->removeField('a')
        ->apply();

    expect(patcherNodeNames($patched))->toBe(['b', 'c']);
});

it('rejects moving a container into itself or its own descendant', function (): void {
    $schema = [
        Section::make('Section A', 'section_a')->schema([
            Section::make('Nested', 'nested')->schema([
                TextInput::make('child_inside_section_a'),
            ]),
        ]),
    ];

    expect(static fn () => SchemaPatcher::make($schema)
        ->moveField('section_a', into: 'section_a')
        ->apply())
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => SchemaPatcher::make($schema)
        ->moveField('section_a', into: 'child_inside_section_a')
        ->apply())
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => SchemaPatcher::make($schema)
        ->moveField('section_a', before: 'child_inside_section_a')
        ->apply())
        ->toThrow(InvalidArgumentException::class);
});

it('requires exactly one destination on moveField and a mutable container for into targets', function (): void {
    $schema = [TextInput::make('a'), TextInput::make('b')];

    expect(static fn () => SchemaPatcher::make($schema)->moveField('a'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => SchemaPatcher::make($schema)->moveField('a', before: 'b', after: 'b'))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => SchemaPatcher::make($schema)->moveField('a', into: 'b')->apply())
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => SchemaPatcher::make($schema)->append(TextInput::make('c'), into: 'a')->apply())
        ->toThrow(InvalidArgumentException::class);

    $blockBuilderSchema = [
        TextInput::make('a'),
        BlockBuilder::make('content')->blocks([
            Block::make('text', 'Text')->schema([TextInput::make('body')]),
        ]),
    ];

    expect(static fn () => SchemaPatcher::make($blockBuilderSchema)->append(TextInput::make('x'), into: 'content')->apply())
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => SchemaPatcher::make($blockBuilderSchema)->prepend(TextInput::make('x'), into: 'content')->apply())
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => SchemaPatcher::make($blockBuilderSchema)->moveField('a', into: 'content')->apply())
        ->toThrow(InvalidArgumentException::class);
});

it('clones custom non-Block BlockContract instances inside BlockBuilder', function (): void {
    $customBlock = new class implements BlockContract
    {
        public function getType(): string
        {
            return 'custom_widget';
        }

        public function getLabel(): string
        {
            return 'Custom Widget';
        }

        public function getDescription(): ?string
        {
            return null;
        }

        public function getIcon(): ?string
        {
            return null;
        }

        public function getMaxInstances(): ?int
        {
            return null;
        }

        public function getVisibleCondition(): ?Condition
        {
            return null;
        }

        public function canBeSeen(array $context = []): bool
        {
            return true;
        }

        public function getSchema(): array
        {
            return [TextInput::make('title')];
        }
    };

    $patcher = SchemaPatcher::make([
        BlockBuilder::make('content')->blocks([$customBlock]),
    ]);

    $first = $patcher->apply();
    $second = $patcher->apply();

    /** @var BlockBuilder $firstBuilder */
    $firstBuilder = $first[0];
    /** @var BlockBuilder $secondBuilder */
    $secondBuilder = $second[0];

    $firstCustom = $firstBuilder->getBlock('custom_widget');
    $secondCustom = $secondBuilder->getBlock('custom_widget');

    expect($firstCustom)->not->toBeNull();
    expect($secondCustom)->not->toBeNull();
    expect(spl_object_id($firstCustom))->not->toBe(spl_object_id($customBlock));
    expect(spl_object_id($firstCustom))->not->toBe(spl_object_id($secondCustom));
});

it('throws on missing targets by default and safely no-ops when ignoreMissing is enabled', function (): void {
    $schema = [TextInput::make('email')];

    expect(static fn () => SchemaPatcher::make($schema)->removeField('missing')->apply())
        ->toThrow(InvalidArgumentException::class);

    $patched = SchemaPatcher::make($schema)
        ->ignoreMissing()
        ->insertBefore('missing', TextInput::make('x'))
        ->insertAfter('missing', TextInput::make('y'))
        ->append(TextInput::make('z'), into: 'missing')
        ->prepend(TextInput::make('w'), into: 'missing')
        ->modifyNode('missing', static function (): void {})
        ->replaceNode('missing', TextInput::make('r'))
        ->removeNode('missing')
        ->moveField('email', before: 'missing')
        ->apply();

    expect(patcherNodeNames($patched))->toBe(['email']);
});

it('rejects empty, control-character, malformed, and prototype-pollution targets', function (string $target): void {
    expect(static fn () => SchemaPatcher::make()->removeField($target))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => [''],
    'whitespace' => ['   '],
    'newline' => ["email\n"],
    'leading dot' => ['.email'],
    'trailing dot' => ['email.'],
    'double dot' => ['billing..postcode'],
    'proto' => ['__proto__'],
    'nested proto' => ['billing.__proto__.x'],
    'constructor' => ['constructor'],
    'prototype' => ['prototype'],
]);

it('enforces the MAX_OPERATIONS cap of 256 queued operations', function (): void {
    $patcher = SchemaPatcher::make();

    for ($i = 0; $i < SchemaPatcher::MAX_OPERATIONS; $i++) {
        $patcher->append(TextInput::make("field_{$i}"));
    }

    expect($patcher->count())->toBe(SchemaPatcher::MAX_OPERATIONS);
    expect(count($patcher))->toBe(SchemaPatcher::MAX_OPERATIONS);

    expect(static fn () => $patcher->append(TextInput::make('overflow')))
        ->toThrow(OverflowException::class);
});
