<?php

declare(strict_types=1);

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Formulas\FormulaAst;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Formulas\FormulaParser;
use Eidos\Forms\Support\PathResolver;

/**
 * @return array{
 *     version: int,
 *     today: string,
 *     parseCases: list<array{name: string, expression: string, expectedAst: array<string, mixed>}>,
 *     invalidCases: list<array{name: string, expression: string, expectedErrorCode: string}>,
 *     evalCases: list<array{name: string, expression: string, state: array<string, mixed>, frames: list<array<string, mixed>>, variables: array<string, mixed>, today: string, expected: mixed}>
 * }
 */
function loadFormulaFixture(): array
{
    $fixturePath = __DIR__.'/../../fixtures/formula-cases.json';
    $raw = file_get_contents($fixturePath);
    if ($raw === false) {
        throw new RuntimeException("Unable to read formula parity fixture at [{$fixturePath}].");
    }

    /** @var array{version: int, today: string, parseCases: list<array{name: string, expression: string, expectedAst: array<string, mixed>}>, invalidCases: list<array{name: string, expression: string, expectedErrorCode: string}>, evalCases: list<array{name: string, expression: string, state: array<string, mixed>, frames: list<array<string, mixed>>, variables: array<string, mixed>, today: string, expected: mixed}>} $decoded */
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

    return $decoded;
}

dataset('formula_parse_parity', static function (): array {
    $dataset = [];
    foreach (loadFormulaFixture()['parseCases'] as $index => $case) {
        $dataset[sprintf('%03d: %s', $index + 1, $case['name'])] = [
            $case['expression'],
            $case['expectedAst'],
        ];
    }

    return $dataset;
});

dataset('formula_invalid_parity', static function (): array {
    $dataset = [];
    foreach (loadFormulaFixture()['invalidCases'] as $index => $case) {
        $dataset[sprintf('%03d: %s', $index + 1, $case['name'])] = [
            $case['expression'],
            $case['expectedErrorCode'],
        ];
    }

    return $dataset;
});

dataset('formula_eval_parity', static function (): array {
    $dataset = [];
    foreach (loadFormulaFixture()['evalCases'] as $index => $case) {
        $dataset[sprintf('%03d: %s', $index + 1, $case['name'])] = [
            $case['expression'],
            $case['state'],
            $case['frames'],
            $case['variables'],
            $case['today'],
            $case['expected'],
        ];
    }

    return $dataset;
});

it('loads a canonical v1 formula parity fixture with at least 60 cases', function (): void {
    $fixture = loadFormulaFixture();
    $total = count($fixture['parseCases']) + count($fixture['invalidCases']) + count($fixture['evalCases']);

    expect($fixture['version'])->toBe(1);
    expect($total)->toBeGreaterThanOrEqual(60);
});

it('matches canonical PHP/TS formula parseCases and round-trips FormulaAst', function (
    string $expression,
    array $expectedAst,
): void {
    $parser = new FormulaParser;
    $ast = $parser->parse($expression);

    expect($ast->toArray())->toBe($expectedAst);
    expect(FormulaAst::fromArray($expectedAst)->toArray())->toBe($expectedAst);
})->with('formula_parse_parity');

it('rejects canonical PHP/TS formula invalidCases with exact error codes', function (
    string $expression,
    string $expectedErrorCode,
): void {
    $parser = new FormulaParser;

    try {
        $parser->parse($expression);
        $this->fail("Expected FormulaException [{$expectedErrorCode}] for [{$expression}].");
    } catch (FormulaException $e) {
        expect($e->errorCode)->toBe($expectedErrorCode);
    }
})->with('formula_invalid_parity');

it('matches canonical PHP/TS formula evalCases for both expression strings and pre-parsed ASTs', function (
    string $expression,
    array $state,
    array $frames,
    array $variables,
    string $today,
    mixed $expected,
): void {
    $parser = new FormulaParser;
    $evaluator = new FormulaEvaluator($parser);
    $ast = $parser->parse($expression);

    foreach ([$evaluator->evaluate($expression, $state, $frames, $variables, $today), $evaluator->evaluate($ast, $state, $frames, $variables, $today)] as $actual) {
        if (is_int($expected) || is_float($expected)) {
            expect(is_int($actual) || is_float($actual))->toBeTrue();
            expect(is_finite((float) $actual))->toBeTrue();
            expect((float) $actual)->toBe((float) $expected);
            if ((float) $actual === 0.0) {
                expect(fdiv(1.0, (float) $actual))->toBe(INF);
            }
        } else {
            expect($actual)->toBe($expected);
        }
    }
})->with('formula_eval_parity');

it('extracts deduplicated field and variable dependencies in traversal order', function (): void {
    $ast = (new FormulaParser)->parse('iif($discount > 0, $.qty * $discount + items.*.total, $.qty + ../currency + $tax)');

    expect($ast->getDependencies())->toBe([
        'fields' => ['$.qty', 'items.*.total', '../currency'],
        'variables' => ['discount', 'tax'],
    ]);
});

it('validates FormulaAst::fromArray strictly against malformed nodes, depth, arity, and forbidden paths', function (): void {
    expect(static fn () => FormulaAst::fromArray(['type' => 'literal', 'value' => NAN]))
        ->toThrow(FormulaException::class);

    expect(static fn () => FormulaAst::fromArray(['type' => 'literal', 'value' => INF]))
        ->toThrow(FormulaException::class);

    expect(static fn () => FormulaAst::fromArray(['type' => 'literal', 'value' => ['nested']]))
        ->toThrow(FormulaException::class);

    expect(static fn () => FormulaAst::fromArray(['type' => 'unary', 'op' => '~', 'arg' => ['type' => 'literal', 'value' => 1]]))
        ->toThrow(FormulaException::class);

    expect(static fn () => FormulaAst::fromArray(['type' => 'binary', 'op' => '**', 'left' => ['type' => 'literal', 'value' => 1], 'right' => ['type' => 'literal', 'value' => 2]]))
        ->toThrow(FormulaException::class);

    expect(static fn () => FormulaAst::fromArray(['type' => 'call', 'fn' => 'Round', 'args' => [['type' => 'literal', 'value' => 1]]]))
        ->toThrow(FormulaException::class);

    expect(static fn () => FormulaAst::fromArray(['type' => 'call', 'fn' => 'abs', 'args' => [0 => ['type' => 'literal', 'value' => 1], 2 => ['type' => 'literal', 'value' => 2]]]))
        ->toThrow(FormulaException::class);

    expect(static fn () => FormulaAst::fromArray(['type' => 'ref', 'path' => 'a.__proto__.b']))
        ->toThrow(FormulaException::class);

    expect(static fn () => FormulaAst::fromArray(['type' => 'var', 'name' => '1bad']))
        ->toThrow(FormulaException::class);

    $deepAst = ['type' => 'literal', 'value' => 1];
    for ($i = 0; $i < FormulaAst::MAX_AST_DEPTH; $i++) {
        $deepAst = ['type' => 'unary', 'op' => '-', 'arg' => $deepAst];
    }

    try {
        FormulaAst::fromArray($deepAst);
        $this->fail('Expected formula_depth_exceeded.');
    } catch (FormulaException $e) {
        expect($e->errorCode)->toBe('formula_depth_exceeded');
    }

    $exactAst = ['type' => 'literal', 'value' => 1];
    for ($i = 0; $i < FormulaAst::MAX_AST_DEPTH - 1; $i++) {
        $exactAst = ['type' => 'unary', 'op' => '-', 'arg' => $exactAst];
    }
    expect(FormulaAst::fromArray($exactAst)->depth())->toBe(FormulaAst::MAX_AST_DEPTH);
});

it('caps concat output at MAX_CONCAT_LENGTH UTF-8 code points', function (): void {
    $evaluator = new FormulaEvaluator;
    $chunk = str_repeat('é', 10000);

    $result = $evaluator->evaluate(
        'concat(a, b)',
        ['a' => $chunk, 'b' => $chunk],
    );

    expect(is_string($result))->toBeTrue();
    expect(mb_strlen($result, 'UTF-8'))->toBe(FormulaAst::MAX_CONCAT_LENGTH);
});

it('enforces wildcard item cap of 10000 and returns null when exceeded', function (): void {
    $rowsAtLimit = array_fill(0, 10000, ['v' => 1]);
    $rowsOverLimit = array_fill(0, 10001, ['v' => 1]);

    expect(PathResolver::resolveWildcard(['items' => $rowsAtLimit], 'items.*.v'))->toHaveCount(10000);
    expect(PathResolver::resolveWildcard(['items' => $rowsOverLimit], 'items.*.v'))->toBeNull();

    $evaluator = new FormulaEvaluator;
    expect($evaluator->evaluate('sum(items.*.v)', ['items' => $rowsAtLimit]))->toBe(10000.0);
    expect($evaluator->evaluate('sum(items.*.v)', ['items' => $rowsOverLimit]))->toBe(0);
    expect($evaluator->evaluate('count(items.*.v)', ['items' => $rowsOverLimit]))->toBe(0);
});

it('normalizes negative zero to positive zero across operations', function (): void {
    $evaluator = new FormulaEvaluator;

    foreach (['-0', '0 * -5', 'round(-0.001, 2)', 'ceil(-0.5)', '-0.0 % 2'] as $expr) {
        $result = $evaluator->evaluate($expr, []);
        expect($result)->toBe(0.0);
        expect(fdiv(1.0, (float) $result))->toBe(INF);
    }
});

it('resolves wildcard paths across frames, missing leaves, and non-list values', function (): void {
    $root = [
        'items' => [
            ['name' => 'A', 'tags' => ['x', 'y']],
            ['other' => 1],
            ['name' => 'C', 'tags' => 'not-a-list'],
        ],
        'map' => ['k1' => 1, 'k2' => 2],
    ];

    expect(PathResolver::resolveWildcard($root, 'items.*.name'))->toBe(['A', null, 'C']);
    expect(PathResolver::resolveWildcard($root, 'items.*.tags.*'))->toBe(['x', 'y']);
    expect(PathResolver::resolveWildcard($root, 'map.*'))->toBe([]);
    expect(PathResolver::resolveWildcard($root, 'missing.*.x'))->toBe([]);
    expect(PathResolver::resolveWildcard($root, '../../x', [['a' => 1]]))->toBe([]);
    expect(PathResolver::resolveWildcard($root, '../items.*.name', [$root['items'][0]]))->toBe(['A', null, 'C']);
});

it('supports computed $var references inside ConditionEvaluator without breaking existing paths', function (): void {
    $evaluator = new ConditionEvaluator;

    $cond = Condition::and(
        Condition::gte('$risk_score', 80),
        Condition::equals('$.status', 'pending'),
        Condition::equals('../currency', 'USD'),
    );

    $state = ['currency' => 'USD'];
    $frames = [['status' => 'pending']];

    expect($evaluator->evaluate($cond, $state, $frames, ['risk_score' => 85]))->toBeTrue();
    expect($evaluator->evaluate($cond, $state, $frames, ['risk_score' => 50]))->toBeFalse();
    expect($evaluator->evaluate($cond, $state, $frames))->toBeFalse();

    expect($evaluator->evaluate(Condition::where('$missing', Operator::Empty), [], [], []))->toBeTrue();
    expect($evaluator->evaluate(Condition::equals('$foo.bar', 'x'), ['$foo' => ['bar' => 'x']], [], ['foo' => 'wrong']))->toBeTrue();
    expect($evaluator->evaluate(Condition::equals("\$risk_score\n", 85), [], [], ['risk_score' => 85]))->toBeFalse();
});
