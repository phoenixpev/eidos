import { describe, expect, it } from 'vitest';
import {
    formatShortcutDisplay,
    matchesShortcut,
    parseShortcut,
    toAriaKeyShortcuts,
} from '@/engine/shortcuts';

function makeKeyEvent(init: KeyboardEventInit = {}): KeyboardEvent {
    return new KeyboardEvent('keydown', {
        bubbles: true,
        cancelable: true,
        ...init,
    });
}

describe('shortcuts engine', () => {
    describe('parseShortcut', () => {
        it('parses canonical modifier combinations and normalizes case', () => {
            expect(parseShortcut('Mod+Enter')).toEqual({
                raw: 'Mod+Enter',
                mod: true,
                ctrl: false,
                meta: false,
                alt: false,
                shift: false,
                key: 'Enter',
            });

            expect(parseShortcut('mod+shift+s')).toEqual({
                raw: 'mod+shift+s',
                mod: true,
                ctrl: false,
                meta: false,
                alt: false,
                shift: true,
                key: 's',
            });

            expect(parseShortcut('Control+Alt+ArrowDown')).toEqual({
                raw: 'Control+Alt+ArrowDown',
                mod: false,
                ctrl: true,
                meta: false,
                alt: true,
                shift: false,
                key: 'ArrowDown',
            });

            expect(parseShortcut('Cmd+Option+Space')).toEqual({
                raw: 'Cmd+Option+Space',
                mod: false,
                ctrl: false,
                meta: true,
                alt: true,
                shift: false,
                key: ' ',
            });
        });

        it('accepts allowlisted bare keys (Escape, F1-F12) and rejects bare printables or Enter per WCAG 2.1.4', () => {
            expect(parseShortcut('Escape')?.key).toBe('Escape');
            expect(parseShortcut('esc')?.key).toBe('Escape');
            expect(parseShortcut('F2')?.key).toBe('F2');
            expect(parseShortcut('f12')?.key).toBe('F12');

            expect(parseShortcut('s')).toBeNull();
            expect(parseShortcut('1')).toBeNull();
            expect(parseShortcut('?')).toBeNull();
            expect(parseShortcut('Shift+s')).toBeNull();
            expect(parseShortcut('Enter')).toBeNull();
            expect(parseShortcut('Space')).toBeNull();
            expect(parseShortcut('Tab')).toBeNull();
        });

        it('rejects empty, malformed, modifier-only, and multi-key combos', () => {
            expect(parseShortcut('')).toBeNull();
            expect(parseShortcut('   ')).toBeNull();
            expect(parseShortcut('Mod+')).toBeNull();
            expect(parseShortcut('Mod')).toBeNull();
            expect(parseShortcut('Ctrl+Shift')).toBeNull();
            expect(parseShortcut('Mod+A+B')).toBeNull();
            expect(parseShortcut('++')).toBeNull();
            expect(parseShortcut('Mod+ +')).toBeNull();
            expect(parseShortcut('Mod+UnknownKey')).toBeNull();
        });

        it('supports literal plus shortcuts via Plus alias or trailing ++', () => {
            expect(parseShortcut('Mod+Plus')?.key).toBe('+');
            expect(parseShortcut('Mod++')?.key).toBe('+');
            expect(parseShortcut('Mod+Shift++')).toMatchObject({
                mod: true,
                shift: true,
                key: '+',
            });
        });
    });

    describe('matchesShortcut', () => {
        it('maps Mod to Ctrl on non-Mac and Meta on Mac without matching wrong modifiers', () => {
            const ctrlEnter = makeKeyEvent({ key: 'Enter', ctrlKey: true });
            const metaEnter = makeKeyEvent({ key: 'Enter', metaKey: true });
            const ctrlShiftEnter = makeKeyEvent({ key: 'Enter', ctrlKey: true, shiftKey: true });
            const ctrlMetaEnter = makeKeyEvent({ key: 'Enter', ctrlKey: true, metaKey: true });

            expect(matchesShortcut(ctrlEnter, 'Mod+Enter', false)).toBe(true);
            expect(matchesShortcut(metaEnter, 'Mod+Enter', false)).toBe(false);
            expect(matchesShortcut(ctrlShiftEnter, 'Mod+Enter', false)).toBe(false);
            expect(matchesShortcut(ctrlMetaEnter, 'Mod+Enter', false)).toBe(false);

            expect(matchesShortcut(metaEnter, 'Mod+Enter', true)).toBe(true);
            expect(matchesShortcut(ctrlEnter, 'Mod+Enter', true)).toBe(false);
            expect(matchesShortcut(ctrlMetaEnter, 'Mod+Enter', true)).toBe(false);
        });

        it('matches letter keys case-insensitively and handles macOS Option+letter via event.code', () => {
            expect(matchesShortcut(makeKeyEvent({ key: 's', ctrlKey: true }), 'Mod+S', false)).toBe(
                true,
            );
            expect(matchesShortcut(makeKeyEvent({ key: 'S', ctrlKey: true }), 'Mod+S', false)).toBe(
                true,
            );
            expect(
                matchesShortcut(
                    makeKeyEvent({ key: 'ß', code: 'KeyS', altKey: true }),
                    'Alt+S',
                    true,
                ),
            ).toBe(true);
            expect(
                matchesShortcut(
                    makeKeyEvent({ key: 'x', code: '', altKey: true }),
                    'Alt+S',
                    true,
                ),
            ).toBe(false);
        });

        it('matches Space/Spacebar and Escape/Esc aliases and rejects invalid combos', () => {
            expect(matchesShortcut(makeKeyEvent({ key: ' ', ctrlKey: true }), 'Mod+Space', false)).toBe(
                true,
            );
            expect(
                matchesShortcut(makeKeyEvent({ key: 'Spacebar', ctrlKey: true }), 'Mod+Space', false),
            ).toBe(true);
            expect(matchesShortcut(makeKeyEvent({ key: 'Escape' }), 'Escape', false)).toBe(true);
            expect(matchesShortcut(makeKeyEvent({ key: 'Esc' }), 'Escape', false)).toBe(true);
            expect(matchesShortcut(makeKeyEvent({ key: 's' }), 's', false)).toBe(false);
            expect(matchesShortcut(makeKeyEvent({ key: 'Enter' }), 'Enter', false)).toBe(false);
        });
    });

    describe('toAriaKeyShortcuts', () => {
        it('formats Mod combos as space-separated Control and Meta WAI-ARIA tokens', () => {
            expect(toAriaKeyShortcuts('Mod+Enter')).toBe('Control+Enter Meta+Enter');
            expect(toAriaKeyShortcuts('Mod+s')).toBe('Control+S Meta+S');
            expect(toAriaKeyShortcuts('Mod+Shift+Enter')).toBe(
                'Control+Shift+Enter Meta+Shift+Enter',
            );
            expect(toAriaKeyShortcuts('Mod+Space')).toBe('Control+Space Meta+Space');
        });

        it('formats explicit modifiers and bare allowlisted keys', () => {
            expect(toAriaKeyShortcuts('Ctrl+Enter')).toBe('Control+Enter');
            expect(toAriaKeyShortcuts('Meta+S')).toBe('Meta+S');
            expect(toAriaKeyShortcuts('Alt+S')).toBe('Alt+S');
            expect(toAriaKeyShortcuts('Escape')).toBe('Escape');
            expect(toAriaKeyShortcuts('s')).toBe('');
            expect(toAriaKeyShortcuts('invalid+')).toBe('');
        });
    });

    describe('formatShortcutDisplay', () => {
        it('renders compact Mac glyphs and standard Windows/Linux labels', () => {
            expect(formatShortcutDisplay('Mod+Enter', true)).toBe('⌘↵');
            expect(formatShortcutDisplay('Mod+Enter', false)).toBe('Ctrl+Enter');

            expect(formatShortcutDisplay('Mod+S', true)).toBe('⌘S');
            expect(formatShortcutDisplay('Mod+S', false)).toBe('Ctrl+S');

            expect(formatShortcutDisplay('Mod+Shift+Enter', true)).toBe('⇧⌘↵');
            expect(formatShortcutDisplay('Mod+Shift+Enter', false)).toBe('Ctrl+Shift+Enter');

            expect(formatShortcutDisplay('Ctrl+Alt+S', true)).toBe('⌃⌥S');
            expect(formatShortcutDisplay('Ctrl+Alt+S', false)).toBe('Ctrl+Alt+S');

            expect(formatShortcutDisplay('Escape', true)).toBe('Esc');
            expect(formatShortcutDisplay('Escape', false)).toBe('Esc');
            expect(formatShortcutDisplay('Mod+Space', true)).toBe('⌘Space');
            expect(formatShortcutDisplay('Mod+Space', false)).toBe('Ctrl+Space');
            expect(formatShortcutDisplay('s', false)).toBe('');
        });
    });
});
