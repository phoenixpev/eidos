export interface ParsedShortcut {
    raw: string;
    mod: boolean;
    ctrl: boolean;
    meta: boolean;
    alt: boolean;
    shift: boolean;
    key: string;
}

const SPECIAL_KEY_ALIASES: Record<string, string> = {
    enter: 'Enter',
    return: 'Enter',
    esc: 'Escape',
    escape: 'Escape',
    space: ' ',
    spacebar: ' ',
    tab: 'Tab',
    backspace: 'Backspace',
    delete: 'Delete',
    del: 'Delete',
    arrowup: 'ArrowUp',
    up: 'ArrowUp',
    arrowdown: 'ArrowDown',
    down: 'ArrowDown',
    arrowleft: 'ArrowLeft',
    left: 'ArrowLeft',
    arrowright: 'ArrowRight',
    right: 'ArrowRight',
    home: 'Home',
    end: 'End',
    pageup: 'PageUp',
    pagedown: 'PageDown',
    plus: '+',
};

const MAC_KEY_DISPLAY: Record<string, string> = {
    Enter: '↵',
    Escape: 'Esc',
    ' ': 'Space',
    Backspace: '⌫',
    Delete: '⌦',
    Tab: '⇥',
    ArrowUp: '↑',
    ArrowDown: '↓',
    ArrowLeft: '←',
    ArrowRight: '→',
    PageUp: 'PgUp',
    PageDown: 'PgDn',
};

const STANDARD_KEY_DISPLAY: Record<string, string> = {
    Escape: 'Esc',
    ' ': 'Space',
};

const FUNCTION_KEY_PATTERN = /^f([1-9]|1[0-2])$/i;
const SINGLE_LETTER_PATTERN = /^[a-z]$/i;

function normalizeKeyToken(token: string): string | null {
    const trimmed = token.trim();
    if (!trimmed) {
        return null;
    }

    const lower = trimmed.toLowerCase();
    if (SPECIAL_KEY_ALIASES[lower]) {
        return SPECIAL_KEY_ALIASES[lower];
    }

    const fnMatch = FUNCTION_KEY_PATTERN.exec(trimmed);
    if (fnMatch) {
        return `F${fnMatch[1]}`;
    }

    if (SINGLE_LETTER_PATTERN.test(trimmed)) {
        return lower;
    }

    if (trimmed.length === 1) {
        return trimmed;
    }

    return null;
}

function isAllowlistedBareKey(key: string): boolean {
    return key === 'Escape' || FUNCTION_KEY_PATTERN.test(key);
}

function tokenizeCombo(combo: string): string[] | null {
    const trimmed = combo.trim();
    if (!trimmed) {
        return null;
    }

    if (trimmed === '+') {
        return ['+'];
    }

    if (trimmed.endsWith('++')) {
        const prefix = trimmed.slice(0, -2);
        const prefixParts = prefix.split('+').map((part) => part.trim());
        if (prefixParts.some((part) => part.length === 0)) {
            return null;
        }
        return [...prefixParts, '+'];
    }

    const parts = trimmed.split('+').map((part) => part.trim());
    if (parts.some((part) => part.length === 0)) {
        return null;
    }
    return parts;
}

function formatKeyForAria(key: string): string {
    if (key === ' ') {
        return 'Space';
    }
    if (SINGLE_LETTER_PATTERN.test(key)) {
        return key.toUpperCase();
    }
    return key;
}

export function detectIsMac(): boolean {
    if (typeof navigator === 'undefined') {
        return false;
    }
    const nav = navigator as Navigator & { userAgentData?: { platform?: string } };
    const platform = nav.userAgentData?.platform ?? navigator.platform ?? navigator.userAgent ?? '';
    return /mac|iphone|ipad|ipod/i.test(platform);
}

export function parseShortcut(combo: string): ParsedShortcut | null {
    if (typeof combo !== 'string') {
        return null;
    }

    const tokens = tokenizeCombo(combo);
    if (!tokens || tokens.length === 0) {
        return null;
    }

    let mod = false;
    let ctrl = false;
    let meta = false;
    let alt = false;
    let shift = false;
    let key: string | null = null;

    for (const token of tokens) {
        const lower = token.toLowerCase();
        switch (lower) {
            case 'mod':
                mod = true;
                break;
            case 'ctrl':
            case 'control':
                ctrl = true;
                break;
            case 'meta':
            case 'cmd':
            case 'command':
                meta = true;
                break;
            case 'alt':
            case 'option':
                alt = true;
                break;
            case 'shift':
                shift = true;
                break;
            default: {
                if (key !== null) {
                    return null;
                }
                const normalized = normalizeKeyToken(token);
                if (!normalized) {
                    return null;
                }
                key = normalized;
                break;
            }
        }
    }

    if (key === null) {
        return null;
    }

    // WCAG 2.1.4: disallow bare printable keys (and Shift-only printables / bare Enter)
    // unless accompanied by a primary modifier or explicitly allowlisted (Escape, F1-F12).
    const hasPrimaryModifier = mod || ctrl || meta || alt;
    if (!hasPrimaryModifier && !isAllowlistedBareKey(key)) {
        return null;
    }

    return {
        raw: combo.trim(),
        mod,
        ctrl,
        meta,
        alt,
        shift,
        key,
    };
}

export function matchesShortcut(
    event: KeyboardEvent,
    combo: string,
    isMac: boolean = detectIsMac(),
): boolean {
    const parsed = parseShortcut(combo);
    if (!parsed || typeof event.key !== 'string') {
        return false;
    }

    const expectCtrl = parsed.ctrl || (parsed.mod && !isMac);
    const expectMeta = parsed.meta || (parsed.mod && isMac);

    if (event.ctrlKey !== expectCtrl) {
        return false;
    }
    if (event.metaKey !== expectMeta) {
        return false;
    }
    if (event.altKey !== parsed.alt) {
        return false;
    }
    if (event.shiftKey !== parsed.shift) {
        return false;
    }

    if (parsed.key === ' ') {
        return event.key === ' ' || event.key === 'Spacebar';
    }

    if (parsed.key === 'Escape') {
        return event.key === 'Escape' || event.key === 'Esc';
    }

    if (event.key.toLowerCase() === parsed.key.toLowerCase()) {
        return true;
    }

    // macOS Option+<letter> often emits a dead/symbol character in event.key (e.g. "ß" for Option+S).
    if (
        parsed.alt &&
        SINGLE_LETTER_PATTERN.test(parsed.key) &&
        event.code === `Key${parsed.key.toUpperCase()}`
    ) {
        return true;
    }

    return false;
}

export function toAriaKeyShortcuts(combo: string): string {
    const parsed = parseShortcut(combo);
    if (!parsed) {
        return '';
    }

    const ariaKey = formatKeyForAria(parsed.key);
    const buildChord = (withCtrl: boolean, withMeta: boolean): string => {
        const parts: string[] = [];
        if (withCtrl) parts.push('Control');
        if (withMeta) parts.push('Meta');
        if (parsed.alt) parts.push('Alt');
        if (parsed.shift) parts.push('Shift');
        parts.push(ariaKey);
        return parts.join('+');
    };

    if (parsed.mod && !parsed.ctrl && !parsed.meta) {
        return `${buildChord(true, false)} ${buildChord(false, true)}`;
    }

    return buildChord(parsed.ctrl || parsed.mod, parsed.meta || parsed.mod);
}

export function formatShortcutDisplay(
    combo: string,
    isMac: boolean = detectIsMac(),
): string {
    const parsed = parseShortcut(combo);
    if (!parsed) {
        return '';
    }

    if (isMac) {
        const mods: string[] = [];
        if (parsed.ctrl) mods.push('⌃');
        if (parsed.alt) mods.push('⌥');
        if (parsed.shift) mods.push('⇧');
        if (parsed.meta || parsed.mod) mods.push('⌘');

        const keyDisplay =
            MAC_KEY_DISPLAY[parsed.key] ??
            (SINGLE_LETTER_PATTERN.test(parsed.key) ? parsed.key.toUpperCase() : parsed.key);

        return `${mods.join('')}${keyDisplay}`;
    }

    const parts: string[] = [];
    if (parsed.ctrl || parsed.mod) parts.push('Ctrl');
    if (parsed.alt) parts.push('Alt');
    if (parsed.shift) parts.push('Shift');
    if (parsed.meta) parts.push('Meta');

    const keyDisplay =
        STANDARD_KEY_DISPLAY[parsed.key] ??
        (SINGLE_LETTER_PATTERN.test(parsed.key) ? parsed.key.toUpperCase() : parsed.key);
    parts.push(keyDisplay);

    return parts.join('+');
}
