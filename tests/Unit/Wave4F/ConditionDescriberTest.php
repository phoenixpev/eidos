<?php

declare(strict_types=1);

use Eidos\Forms\Print\ConditionDescriber;

it('describes simple, compound, between, and negated condition ASTs using labels, numbers, and option labels', function (): void {
    $describer = new ConditionDescriber;
    $schema = [
        'nodes' => [
            [
                'component' => 'step',
                'name' => 'review',
                'label' => 'Review',
                'children' => [
                    [
                        'component' => 'radio_group',
                        'name' => 'status',
                        'label' => 'Status',
                        'number' => '1.1',
                        'options' => [
                            ['value' => 'yes', 'label' => 'Yes, employed'],
                            ['value' => 'no', 'label' => 'No'],
                        ],
                    ],
                    [
                        'component' => 'number',
                        'name' => 'score',
                        'label' => 'Score',
                        'number' => '1.2',
                    ],
                ],
            ],
        ],
    ];

    expect($describer->describe([], $schema, 'en'))->toBeNull();

    $simple = $describer->describe(['op' => 'equals', 'field' => 'status', 'value' => 'yes'], $schema, 'en');
    expect($simple)->toBe("Answer only if 'Status' (question 1.1) is 'Yes, employed'.");

    $compound = $describer->describe([
        'op' => 'and',
        'rules' => [
            ['op' => 'filled', 'field' => 'status'],
            ['op' => 'between', 'field' => 'score', 'value' => [10, 20]],
        ],
    ], $schema, 'en');
    expect($compound)->toBe("Answer only if 'Status' (question 1.1) is answered and 'Score' (question 1.2) is between 10 and 20.");

    $negated = $describer->describe([
        'not' => ['op' => 'is_true', 'field' => 'status'],
    ], $schema, 'en');
    expect($negated)->toBe("Answer only if not ('Status' (question 1.1) is selected).");
});

it('maps server conditions, computed variables, and excessive nesting to safe plain-text fallbacks', function (): void {
    $describer = new ConditionDescriber;
    $schema = ['nodes' => []];

    expect($describer->describe(['op' => 'server', 'key' => 'is_vip'], $schema, 'en'))
        ->toBe('Office use: this question may apply depending on your other answers.');

    expect($describer->describe(['op' => 'equals', 'field' => '$risk_score', 'value' => 5], $schema, 'en'))
        ->toBe('Office use: this question may apply depending on your other answers.');

    expect($describer->describe(['op' => 'regex', 'field' => 'code', 'value' => '^[A-Z]+$'], $schema, 'en'))
        ->toBe('Answer if this applies to you.');

    $tooDeep = [
        'not' => ['not' => ['not' => ['not' => ['op' => 'filled', 'field' => 'a']]]],
    ];
    expect($describer->describe($tooDeep, $schema, 'en'))->toBe('Answer if this applies to you.');
});

it('describes step jump and end_early routing rules', function (): void {
    $describer = new ConditionDescriber;
    $schema = [
        'nodes' => [
            ['component' => 'step', 'name' => 'summary', 'label' => 'Summary Step'],
            ['component' => 'radio_group', 'name' => 'skip', 'label' => 'Skip', 'number' => '1'],
        ],
    ];

    expect($describer->describeJumpRule([
        'type' => 'jump',
        'when' => ['op' => 'equals', 'field' => 'skip', 'value' => 'yes'],
        'target' => 'summary',
    ], $schema, 'en'))->toBe("If 'Skip' (question 1) is 'yes', go to Summary Step.");

    expect($describer->describeJumpRule([
        'type' => 'end_early',
        'when' => ['op' => 'is_true', 'field' => 'skip'],
    ], $schema, 'en'))->toBe("If 'Skip' (question 1) is selected, stop and proceed to the end of this form.");

    expect($describer->describeJumpRule(['type' => 'jump'], $schema, 'en'))->toBeNull();
});
