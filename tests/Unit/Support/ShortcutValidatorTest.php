<?php

declare(strict_types=1);

use Eidos\Forms\Support\ShortcutValidator;

it('accepts and normalizes valid keyboard shortcuts', function (string $input, string $expected): void {
    ShortcutValidator::assertValid($input);

    expect(ShortcutValidator::isValid($input))->toBeTrue();
    expect(ShortcutValidator::normalize($input))->toBe($expected);
})->with([
    'mod enter' => ['Mod+Enter', 'Mod+Enter'],
    'mod s' => ['Mod+S', 'Mod+S'],
    'mod shift enter' => ['Mod+Shift+Enter', 'Mod+Shift+Enter'],
    'alt s' => ['Alt+S', 'Alt+S'],
    'lowercase and whitespace' => [' mod + s ', 'Mod+S'],
    'modifier reordering' => ['shift+mod+enter', 'Mod+Shift+Enter'],
    'control alias' => ['control+shift+s', 'Ctrl+Shift+S'],
    'ctrl meta combo' => ['meta+ctrl+k', 'Ctrl+Meta+K'],
    'alt with reserved letter' => ['Alt+W', 'Alt+W'],
    'mod alt with R' => ['Mod+Alt+R', 'Mod+Alt+R'],
    'mod shift L' => ['Mod+Shift+L', 'Mod+Shift+L'],
    'mod slash punctuation' => ['mod+/', 'Mod+/'],
    'mod digit' => ['Mod+1', 'Mod+1'],
    'mod plus named key' => ['mod+plus', 'Mod+Plus'],
    'mod space' => ['mod+space', 'Mod+Space'],
    'mod arrow key' => ['mod+arrowdown', 'Mod+ArrowDown'],
    'escape bare' => ['Escape', 'Escape'],
    'esc alias' => ['esc', 'Escape'],
    'shift escape' => ['shift+escape', 'Shift+Escape'],
    'function key F1' => ['f1', 'F1'],
    'function key F12' => ['F12', 'F12'],
    'shift function key' => ['shift+f2', 'Shift+F2'],
    'mod function key' => ['mod+f5', 'Mod+F5'],
]);

it('rejects bare non-allowlisted keys and shift-only character shortcuts per WCAG 2.1.4', function (string $shortcut): void {
    expect(ShortcutValidator::isValid($shortcut))->toBeFalse();
    expect(static fn () => ShortcutValidator::assertValid($shortcut))
        ->toThrow(InvalidArgumentException::class, 'WCAG 2.1.4');
})->with([
    'bare lowercase letter' => ['s'],
    'bare letter a' => ['a'],
    'bare uppercase letter' => ['S'],
    'bare digit' => ['1'],
    'bare punctuation' => ['?'],
    'bare slash' => ['/'],
    'bare enter' => ['Enter'],
    'bare space' => ['Space'],
    'bare tab' => ['Tab'],
    'bare delete' => ['Delete'],
    'bare arrow' => ['ArrowUp'],
    'shift only letter' => ['Shift+s'],
    'shift only punctuation' => ['Shift+?'],
    'shift only digit' => ['Shift+1'],
    'shift only enter' => ['Shift+Enter'],
    'shift only space' => ['Shift+Space'],
    'shift only tab' => ['Shift+Tab'],
]);

it('rejects browser-reserved and OS-reserved shortcut combinations', function (string $shortcut): void {
    expect(ShortcutValidator::isValid($shortcut))->toBeFalse();
    expect(static fn () => ShortcutValidator::assertValid($shortcut))
        ->toThrow(InvalidArgumentException::class, 'reserved');
})->with([
    'Mod+W' => ['Mod+W'],
    'Mod+T' => ['Mod+T'],
    'Mod+N' => ['Mod+N'],
    'Mod+Q' => ['Mod+Q'],
    'Mod+R' => ['Mod+R'],
    'Mod+L' => ['Mod+L'],
    'Mod+Tab' => ['Mod+Tab'],
    'lowercase mod+w' => ['mod+w'],
    'Ctrl+W' => ['Ctrl+W'],
    'Meta+W' => ['Meta+W'],
    'Control+R' => ['Control+R'],
    'Meta+L' => ['Meta+L'],
    'Ctrl+Tab' => ['Ctrl+Tab'],
    'Meta+Q' => ['Meta+Q'],
    'Mod+Shift+W' => ['Mod+Shift+W'],
    'Mod+Shift+T' => ['Mod+Shift+T'],
    'Mod+Shift+N' => ['Mod+Shift+N'],
    'Mod+Shift+Q' => ['Mod+Shift+Q'],
    'Mod+Shift+R' => ['Mod+Shift+R'],
    'Mod+Shift+Tab' => ['Mod+Shift+Tab'],
    'Shift+Mod+R reordered' => ['shift+mod+r'],
    'Ctrl+Shift+T' => ['Ctrl+Shift+T'],
    'Meta+Shift+N' => ['Meta+Shift+N'],
    'Alt+Tab' => ['Alt+Tab'],
    'Alt+Shift+Tab' => ['Alt+Shift+Tab'],
    'Alt+F4' => ['Alt+F4'],
    'Alt+Shift+F4' => ['Alt+Shift+F4'],
    'Mod+Alt+W' => ['Mod+Alt+W'],
    'Ctrl+Alt+W' => ['Ctrl+Alt+W'],
    'Meta+Alt+W' => ['Meta+Alt+W'],
    'Alt+Mod+W reordered' => ['alt+mod+w'],
    'Mod+Alt+Shift+W' => ['Mod+Alt+Shift+W'],
]);

it('rejects malformed shortcut strings', function (string $shortcut): void {
    expect(ShortcutValidator::isValid($shortcut))->toBeFalse();
    expect(static fn () => ShortcutValidator::assertValid($shortcut))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => [''],
    'whitespace only' => ['   '],
    'newline control char' => ["Mod+S\n"],
    'null byte' => ["Mod+S\0"],
    'tab control char' => ["Mod+\tS"],
    'leading plus' => ['+S'],
    'trailing plus' => ['Mod+'],
    'double plus' => ['Mod++S'],
    'literal plus suffix' => ['Mod++'],
    'modifier only' => ['Mod'],
    'modifiers only' => ['Ctrl+Shift'],
    'modifier after key' => ['S+Mod'],
    'multiple keys' => ['Mod+A+B'],
    'duplicate modifier' => ['Mod+Mod+S'],
    'duplicate control alias' => ['Ctrl+Control+S'],
    'mod combined with ctrl' => ['Mod+Ctrl+S'],
    'mod combined with meta' => ['Mod+Meta+S'],
    'unknown modifier' => ['Super+S'],
    'unknown key word' => ['Mod+Save'],
    'function key F0' => ['F0'],
    'function key F13' => ['F13'],
    'non-ascii key' => ['Mod+é'],
]);
