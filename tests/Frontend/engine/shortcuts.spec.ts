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

        it('supports literal plus shortcuts via Plus alias and rejects raw ++ segments', () => {
            expect(parseShortcut('Mod+Plus')?.key).toBe('+');
            expect(parseShortcut('Mod+Shift+Plus')).toMatchObject({
                mod: true,
                shift: true,
                key: '+',
            });

            expect(parseShortcut('Mod++')).toBeNull();
            expect(parseShortcut('Mod+Shift++')).toBeNull();
            expect(parseShortcut('+')).toBeNull();
        });

        it('supports the Insert named key alias when modified and rejects bare Insert', () => {
            expect(parseShortcut('Mod+Insert')).toMatchObject({
                mod: true,
                key: 'Insert',
            });
            expect(parseShortcut('Insert')).toBeNull();
        });

        it('rejects control chars, empty segments, duplicate/conflicting modifiers, modifier-after-key, and browser-reserved combos', () => {
            // Control characters
            expect(parseShortcut('Mod+\nS')).toBeNull();
            expect(parseShortcut('Mod+\tS')).toBeNull();
            expect(parseShortcut('Mod+\x00S')).toBeNull();
            expect(parseShortcut('Mod+S\x7F')).toBeNull();

            // Empty + segments
            expect(parseShortcut('Mod+ +S')).toBeNull();
            expect(parseShortcut('Mod++S')).toBeNull();
            expect(parseShortcut('+S')).toBeNull();

            // Duplicate modifiers
            expect(parseShortcut('Mod+Mod+S')).toBeNull();
            expect(parseShortcut('Ctrl+Control+S')).toBeNull();
            expect(parseShortcut('Meta+Cmd+S')).toBeNull();
            expect(parseShortcut('Alt+Option+S')).toBeNull();
            expect(parseShortcut('Shift+Shift+S')).toBeNull();

            // Conflicting Mod with Ctrl or Meta (Ctrl+Meta remains allowed)
            expect(parseShortcut('Mod+Ctrl+S')).toBeNull();
            expect(parseShortcut('Mod+Meta+S')).toBeNull();
            expect(parseShortcut('Mod+Cmd+S')).toBeNull();
            expect(parseShortcut('Ctrl+Meta+S')).toMatchObject({
                mod: false,
                ctrl: true,
                meta: true,
                key: 's',
            });

            // Modifier-after-key
            expect(parseShortcut('S+Mod')).toBeNull();
            expect(parseShortcut('Mod+S+Shift')).toBeNull();
            expect(parseShortcut('A+Ctrl+S')).toBeNull();

            // Browser-reserved with primary modifier (no Alt, no Shift)
            for (const key of ['W', 'T', 'N', 'Q', 'R', 'L', 'Tab']) {
                expect(parseShortcut(`Mod+${key}`)).toBeNull();
                expect(parseShortcut(`Ctrl+${key}`)).toBeNull();
                expect(parseShortcut(`Meta+${key}`)).toBeNull();
            }

            // Browser-reserved with primary modifier + Shift (no Alt)
            for (const key of ['W', 'T', 'N', 'Q', 'R', 'Tab']) {
                expect(parseShortcut(`Mod+Shift+${key}`)).toBeNull();
                expect(parseShortcut(`Ctrl+Shift+${key}`)).toBeNull();
                expect(parseShortcut(`Meta+Shift+${key}`)).toBeNull();
            }
            // Mod+Shift+L is not reserved
            expect(parseShortcut('Mod+Shift+L')).toMatchObject({
                mod: true,
                shift: true,
                key: 'l',
            });

            // Mod+Alt+W (macOS Close All Windows) vs safe Mod+Alt+S / Ctrl+Alt+S
            expect(parseShortcut('Mod+Alt+W')).toBeNull();
            expect(parseShortcut('Mod+Alt+S')).toMatchObject({
                mod: true,
                alt: true,
                key: 's',
            });
            expect(parseShortcut('Ctrl+Alt+S')).toMatchObject({
                ctrl: true,
                alt: true,
                key: 's',
            });

            // Alt-only reserved OS/browser combos
            expect(parseShortcut('Alt+Tab')).toBeNull();
            expect(parseShortcut('Alt+Shift+Tab')).toBeNull();
            expect(parseShortcut('Alt+F4')).toBeNull();
            expect(parseShortcut('Alt+Shift+F4')).toBeNull();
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
            expect(toAriaKeyShortcuts('Mod+Plus')).toBe('Control+Plus Meta+Plus');
            expect(toAriaKeyShortcuts('Ctrl+Plus')).toBe('Control+Plus');
            expect(toAriaKeyShortcuts('Mod+Insert')).toBe('Control+Insert Meta+Insert');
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
            expect(formatShortcutDisplay('Mod+Plus', true)).toBe('⌘+');
            expect(formatShortcutDisplay('Mod+Plus', false)).toBe('Ctrl+Plus');
            expect(formatShortcutDisplay('Mod+Insert', false)).toBe('Ctrl+Insert');
            expect(formatShortcutDisplay('s', false)).toBe('');
        });
    });
});
