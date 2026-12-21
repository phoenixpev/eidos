<?php

declare(strict_types=1);

use Eidos\Forms\Support\AnswerPiper;

dataset('answer_piping_parity', static function (): array {
    $fixturePath = __DIR__.'/../../fixtures/answer-piping-cases.json';
    $raw = file_get_contents($fixturePath);
    if ($raw === false) {
        throw new RuntimeException("Unable to read answer piping parity fixture at [{$fixturePath}].");
    }

    /**
     * @var array{
     *     version: int,
     *     cases: list<array{
     *         name: string,
     *         template: string,
     *         state: array<string, mixed>,
     *         frames: list<array<string, mixed>>,
     *         variables: array<string, mixed>,
     *         redactedPaths: list<string>,
     *         expected: string
     *     }>
     * } $decoded
     */
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $dataset = [];

    foreach ($decoded['cases'] as $index => $case) {
        $label = sprintf('%02d: %s', $index + 1, $case['name']);
        $dataset[$label] = [
            $case['template'],
            $case['state'],
            $case['frames'],
            $case['variables'],
            $case['redactedPaths'],
            $case['expected'],
        ];
    }

    return $dataset;
});

it('loads version 1 shared answer-piping parity fixture with at least 25 canonical cases', function (): void {
    $fixturePath = __DIR__.'/../../fixtures/answer-piping-cases.json';
    /** @var array{version: int, cases: list<array<string, mixed>>} $decoded */
    $decoded = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['version'])->toBe(1);
    expect(count($decoded['cases']))->toBeGreaterThanOrEqual(25);
});

it('matches canonical PHP/TS answer-piping parity fixture', function (
    string $template,
    array $state,
    array $frames,
    array $variables,
    array $redactedPaths,
    string $expected,
): void {
    expect(AnswerPiper::interpolate($template, $state, $frames, $variables, $redactedPaths))
        ->toBe($expected);
})->with('answer_piping_parity');

it('escapes HTML special characters strictly in interpolateHtml and stays single-pass', function (): void {
    $state = [
        'payload' => '<img src=x onerror=alert(1)> & "quotes" \'single\'',
        'injected' => '{{ secret }}',
        'secret' => 'NEVER_EXPOSED',
    ];

    expect(AnswerPiper::interpolateHtml('Bio: {{ payload }} | {{ injected }}', $state))
        ->toBe('Bio: &lt;img src=x onerror=alert(1)&gt; &amp; &quot;quotes&quot; &#039;single&#039; | {{ secret }}');
});

it('normalizes negative zero to positive zero across coercion and numeric filters', function (): void {
    expect(AnswerPiper::interpolate('{{ n }}|{{ n | number:2 }}|{{ n | currency:USD }}', ['n' => -0.0]))
        ->toBe('0|0.00|$0.00');
});

it('matches normalized repeater and root-resolved redactedPaths without conflating variable namespace', function (): void {
    $state = [
        'password' => 'root-secret',
        'items' => [
            ['token' => 'tok-0', 'label' => 'Row 0'],
        ],
    ];
    $frames = [['label' => 'Row 0']];
    $variables = ['password' => 'computed-non-redacted'];

    expect(AnswerPiper::interpolate(
        '[{{ items.0.token }}]|[{{ items.0.token | fallback:"masked" }}]',
        $state,
        [],
        [],
        ['items.*.token'],
    ))->toBe('[]|[masked]');

    expect(AnswerPiper::interpolate(
        '[{{ items.0.token }}]',
        $state,
        [],
        [],
        ['items.token'],
    ))->toBe('[]');

    expect(AnswerPiper::interpolate(
        '[{{ ../password }}]|[{{ $password }}]',
        $state,
        $frames,
        $variables,
        ['password'],
    ))->toBe('[]|[computed-non-redacted]');
});

it('enforces exact 8192 char length boundary and 64 placeholder budget excluding escapes', function (): void {
    $suffix = '{{ name }}';
    $exact8192 = str_repeat('a', 8192 - strlen($suffix)).$suffix;
    $over8192 = str_repeat('a', 8193 - strlen($suffix)).$suffix;

    expect(AnswerPiper::interpolate($exact8192, ['name' => 'Ok']))
        ->toBe(str_repeat('a', 8192 - strlen($suffix)).'Ok');
    expect(AnswerPiper::interpolate($over8192, ['name' => 'Ok']))
        ->toBe($over8192);

    $sixtyFourWithEscape = '\\{{ name }} '.implode(' ', array_fill(0, 64, '{{ x }}')).' {{ x }}';
    expect(AnswerPiper::interpolate($sixtyFourWithEscape, ['name' => 'No', 'x' => '1']))
        ->toBe('{{ name }} '.implode(' ', array_fill(0, 64, '1')).' {{ x }}');
});

it('coerces stdClass objects identically to associative arrays and leaves invalid targets literal', function (): void {
    $range = (object) ['start' => '2026-03-01', 'end' => '2026-03-05'];
    $file = (object) ['token' => 't1', 'name' => 'invoice.pdf'];
    $option = (object) ['value' => 'a', 'label' => 'Alpha'];
    $unknown = (object) ['other' => 'ignored'];

    expect(AnswerPiper::interpolate(
        '{{ r }}|{{ f }}|{{ o }}|[{{ u }}]|{{ $ }}|{{ $. }}|{{ ../ }}|{{ a b }}',
        ['r' => $range, 'f' => $file, 'o' => $option, 'u' => $unknown],
    ))->toBe('2026-03-01 – 2026-03-05|invoice.pdf|Alpha|[]|{{ $ }}|{{ $. }}|{{ ../ }}|{{ a b }}');
});

it('redacts relative repeater paths via framePrefixes and conservatively without framePrefixes', function (): void {
    $row = ['api_key' => 'sk-live-secret', 'public_note' => 'safe-note'];
    $nestedRow = ['label' => 'inner'];
    $state = [
        'label' => 'root-public-label',
        'items' => [$row],
        'public_items' => [$row],
    ];

    // Precise matching when framePrefixes are supplied (matching TS interpolate.ts).
    expect(AnswerPiper::interpolate(
        '[{{ $.api_key }}]|[{{ $.public_note }}]',
        $state,
        [$row],
        [],
        ['items.*.api_key'],
        ['items.0'],
    ))->toBe('[]|[safe-note]');

    expect(AnswerPiper::interpolateHtml(
        'Key={{ $.api_key }}|Note={{ $.public_note }}',
        $state,
        [$row],
        [],
        ['items.api_key'],
        ['items.0'],
    ))->toBe('Key=|Note=safe-note');

    expect(AnswerPiper::interpolate(
        '[{{ $.api_key }}]',
        $state,
        [$row],
        [],
        ['secret_items.*.api_key'],
        ['public_items.0'],
    ))->toBe('[sk-live-secret]');

    expect(AnswerPiper::interpolate(
        '[{{ ../api_key }}]',
        $state,
        [$row, $nestedRow],
        [],
        ['items.0.api_key'],
        ['items.0', 'items.0.sub.1'],
    ))->toBe('[]');

    // Conservative suffix fallback when frames are present but framePrefixes are omitted.
    foreach ([['items.*.api_key'], ['items.api_key'], ['items.0.api_key']] as $redactedPaths) {
        expect(AnswerPiper::interpolate(
            '[{{ $.api_key }}]',
            $state,
            [$row],
            [],
            $redactedPaths,
        ))->toBe('[]');

        expect(AnswerPiper::interpolate(
            '[{{ ../api_key }}]',
            $state,
            [$row, $nestedRow],
            [],
            $redactedPaths,
        ))->toBe('[]');
    }

    // Root-resolved ../label at depth 1 must not be falsely redacted by items.label.
    expect(AnswerPiper::interpolate(
        '[{{ ../label }}]',
        $state,
        [$row],
        [],
        ['items.label'],
    ))->toBe('[root-public-label]');

    // Consecutive numeric segments match collapsed and wildcard redactedPaths.
    expect(AnswerPiper::interpolate(
        '[{{ items.0.1.token }}]',
        ['items' => [[['token' => 'nested-secret']]]],
        [],
        [],
        ['items.token'],
    ))->toBe('[]');

    expect(AnswerPiper::interpolate(
        '[{{ items.0.1.token }}]',
        ['items' => [[['token' => 'nested-secret']]]],
        [],
        [],
        ['items.*.*.token'],
    ))->toBe('[]');
});
