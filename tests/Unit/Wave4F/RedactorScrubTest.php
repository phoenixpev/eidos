<?php

declare(strict_types=1);

use Eidos\Forms\Support\Redactor;

it('scrubs submitted strings of length >= 4 case-insensitively and longest-first', function (): void {
    $message = 'Upstream error for ALICE@EXAMPLE.TEST using secret-token-1234 and secret and café and short abc and ééé and 42';
    $scrubbed = Redactor::scrub($message, [
        'secret',
        'secret-token-1234',
        'alice@example.test',
        'café', // 4 UTF-8 chars -> scrubbed
        'ééé',  // 3 UTF-8 chars -> NOT scrubbed
        'abc',  // 3 ASCII chars -> NOT scrubbed
        '   ',  // whitespace -> ignored
        Redactor::MASK,
        42,
        true,
        null,
    ]);

    expect($scrubbed)->not->toContain('ALICE@EXAMPLE.TEST')
        ->and($scrubbed)->not->toContain('secret-token-1234')
        ->and($scrubbed)->not->toContain('secret')
        ->and($scrubbed)->not->toContain('café')
        ->and($scrubbed)->toContain('abc')
        ->and($scrubbed)->toContain('ééé')
        ->and($scrubbed)->toContain('42')
        ->and($scrubbed)->toBe('Upstream error for [REDACTED] using [REDACTED] and [REDACTED] and [REDACTED] and short abc and ééé and 42');
});

it('handles nested arrays, empty inputs, and dot-path redaction', function (): void {
    expect(Redactor::scrub('', ['secret']))->toBe('')
        ->and(Redactor::scrub('unchanged message', []))->toBe('unchanged message');

    $nested = [
        'profile' => ['email' => 'deep-secret@test.local'],
        'items' => [['code' => 'ZXCV-9876']],
    ];
    expect(Redactor::scrub('Leaked deep-secret@test.local and ZXCV-9876!', $nested))
        ->toBe('Leaked [REDACTED] and [REDACTED]!');

    $redacted = Redactor::redact([
        'name' => 'Public',
        'password' => 'hunter2',
        'items' => [
            ['label' => 'A', 'secret' => 's1'],
            ['label' => 'B', 'secret' => 's2'],
        ],
    ], ['password', 'items.*.secret']);

    expect($redacted)->toBe([
        'name' => 'Public',
        'password' => Redactor::MASK,
        'items' => [
            ['label' => 'A', 'secret' => Redactor::MASK],
            ['label' => 'B', 'secret' => Redactor::MASK],
        ],
    ]);
});
