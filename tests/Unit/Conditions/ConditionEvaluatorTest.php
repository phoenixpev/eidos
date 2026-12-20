<?php

declare(strict_types=1);

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Enums\Operator;

dataset('condition_ast_parity', static function (): array {
    $fixturePath = __DIR__.'/../../fixtures/condition-ast-cases.json';
    $raw = file_get_contents($fixturePath);
    if ($raw === false) {
        throw new RuntimeException("Unable to read condition AST parity fixture at [{$fixturePath}].");
    }

    /** @var array{version: int, cases: list<array{name: string, ast: array<string, mixed>|null, state: array<string, mixed>, frames: list<array<string, mixed>>, expected: bool}>} $decoded */
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $dataset = [];

    foreach ($decoded['cases'] as $index => $case) {
        $label = sprintf('%03d: %s', $index + 1, $case['name']);
        $dataset[$label] = [
            $case['ast'],
            $case['state'],
            $case['frames'],
            $case['expected'],
        ];
    }

    return $dataset;
});

it('loads exactly 115 canonical shared AST parity cases', function (): void {
    $fixturePath = __DIR__.'/../../fixtures/condition-ast-cases.json';
    $decoded = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['cases'])->toHaveCount(115);
});

it('matches canonical PHP/TS condition AST parity fixture', function (
    ?array $ast,
    array $state,
    array $frames,
    bool $expected,
): void {
    $evaluator = new ConditionEvaluator;

    expect($evaluator->evaluate($ast, $state, $frames))->toBe($expected);
})->with('condition_ast_parity');

it('serializes Condition fluent builders cleanly and extracts deduplicated dependencies', function (): void {
    $condition = Condition::and(
        Condition::equals('account_type', 'business'),
        Condition::or(
            Condition::filled('tax_id'),
            Condition::not(Condition::in('country', ['US', 'CA'])),
        ),
        Condition::gt('$.qty', 2),
        Condition::equals('account_type', 'business'),
    );

    expect($condition->toArray())->toBe([
        'and' => [
            ['op' => 'equals', 'field' => 'account_type', 'value' => 'business'],
            [
                'or' => [
                    ['op' => 'filled', 'field' => 'tax_id'],
                    [
                        'not' => ['op' => 'in', 'field' => 'country', 'value' => ['US', 'CA']],
                    ],
                ],
            ],
            ['op' => 'gt', 'field' => '$.qty', 'value' => 2],
            ['op' => 'equals', 'field' => 'account_type', 'value' => 'business'],
        ],
    ]);

    expect($condition->getDependencies())->toBe(['account_type', 'tax_id', 'country', '$.qty']);
    expect(Condition::fromArray($condition->toArray())->toArray())->toBe($condition->toArray());
});

it('rejects malformed condition AST definitions', function (): void {
    expect(static fn () => Condition::fromArray(['op' => 'bogus_op', 'field' => 'x']))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => Condition::fromArray(['op' => Operator::Equals->value, 'field' => '']))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => Condition::fromArray(['and' => 'not-an-array']))
        ->toThrow(InvalidArgumentException::class);
});
