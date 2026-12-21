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
    insert: 'Insert',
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
    '+': 'Plus',
};

const CONTROL_CHAR_PATTERN = /[\x00-\x1F\x7F]/;
const FUNCTION_KEY_PATTERN = /^f([1-9]|1[0-2])$/i;
const SINGLE_LETTER_PATTERN = /^[a-z]$/i;

const RESERVED_WITH_PRIMARY_MOD = new Set(['W', 'T', 'N', 'Q', 'R', 'L', 'Tab']);
const RESERVED_WITH_PRIMARY_MOD_AND_SHIFT = new Set(['W', 'T', 'N', 'Q', 'R', 'Tab']);

const MODIFIER_TOKENS = new Set([
    'mod',
    'ctrl',
    'control',
    'meta',
    'cmd',
    'command',
    'alt',
    'option',
    'shift',
]);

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

    const parts = trimmed.split('+').map((part) => part.trim());
    if (parts.some((part) => part.length === 0)) {
        return null;
    }
    return parts;
}

function isBrowserReserved(
    mod: boolean,
    ctrl: boolean,
    meta: boolean,
    alt: boolean,
    shift: boolean,
    key: string,
): boolean {
    const hasPrimaryModifier = mod || ctrl || meta;
    const canonicalKey = SINGLE_LETTER_PATTERN.test(key) ? key.toUpperCase() : key;

    if (hasPrimaryModifier && !alt) {
        if (!shift && RESERVED_WITH_PRIMARY_MOD.has(canonicalKey)) {
            return true;
        }
        if (shift && RESERVED_WITH_PRIMARY_MOD_AND_SHIFT.has(canonicalKey)) {
            return true;
        }
    }

    if (mod && alt && !shift && canonicalKey === 'W') {
        return true;
    }

    if (alt && !hasPrimaryModifier && (canonicalKey === 'Tab' || canonicalKey === 'F4')) {
        return true;
    }

    return false;
}

function formatKeyForAria(key: string): string {
    if (key === ' ') {
        return 'Space';
    }
    if (key === '+') {
        return 'Plus';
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
    if (typeof combo !== 'string' || CONTROL_CHAR_PATTERN.test(combo)) {
        return null;
    }

    const tokens = tokenizeCombo(combo);
    if (!tokens || tokens.length === 0) {
        return null;
    }

    const rawKey = tokens[tokens.length - 1];
    if (!rawKey || MODIFIER_TOKENS.has(rawKey.toLowerCase())) {
        return null;
    }

    let mod = false;
    let ctrl = false;
    let meta = false;
    let alt = false;
    let shift = false;

    for (const token of tokens.slice(0, -1)) {
        const lower = token.toLowerCase();
        switch (lower) {
            case 'mod':
                if (mod) return null;
                mod = true;
                break;
            case 'ctrl':
            case 'control':
                if (ctrl) return null;
                ctrl = true;
                break;
            case 'meta':
            case 'cmd':
            case 'command':
                if (meta) return null;
                meta = true;
                break;
            case 'alt':
            case 'option':
                if (alt) return null;
                alt = true;
                break;
            case 'shift':
                if (shift) return null;
                shift = true;
                break;
            default:
                // Reject unknown modifiers and modifier-after-key (e.g. "S+Mod", "Mod+A+B")
                return null;
        }
    }

    if (mod && (ctrl || meta)) {
        return null;
    }

    const key = normalizeKeyToken(rawKey);
    if (!key) {
        return null;
    }

    // WCAG 2.1.4: disallow bare printable keys (and Shift-only printables / bare Enter)
    // unless accompanied by a primary modifier or explicitly allowlisted (Escape, F1-F12).
    const hasPrimaryModifier = mod || ctrl || meta || alt;
    if (!hasPrimaryModifier && !isAllowlistedBareKey(key)) {
        return null;
    }

    if (isBrowserReserved(mod, ctrl, meta, alt, shift, key)) {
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
