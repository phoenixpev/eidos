import { codePointLength } from './values';
import { ENGINE_LIMITS } from './version';

const ALLOWED_UNICODE_CATEGORIES = new Set<string>(['L', 'M', 'N', 'P', 'S', 'Z']);
const ESCAPED_SYNTAX_CHARS = new Set<string>([
    '^',
    '$',
    '\\',
    '.',
    '*',
    '+',
    '?',
    '(',
    ')',
    '[',
    ']',
    '{',
    '}',
    '|',
    '/',
]);
const ESCAPED_CONTROL_CHARS = new Set<string>(['t', 'n', 'r', 'f', 'v']);

export class PortableRegexError extends Error {
    constructor(message: string) {
        super(message);
        this.name = 'PortableRegexError';
        Object.setPrototypeOf(this, new.target.prototype);
    }
}

interface GroupFrame {
    hasQuantifier: boolean;
}

interface QuantifierParseResult {
    text: string;
    nextIndex: number;
}

const COMPILED_CACHE = new Map<string, RegExp>();
const MAX_COMPILED_CACHE = 256;

function parseQuantifier(pattern: string, start: number): QuantifierParseResult | null {
    const ch = pattern.charAt(start);
    let end = start;

    if (ch === '*' || ch === '+' || ch === '?') {
        end = start + 1;
    } else if (ch === '{') {
        let i = start + 1;
        while (i < pattern.length && pattern.charAt(i) >= '0' && pattern.charAt(i) <= '9') {
            i += 1;
        }
        if (i === start + 1) {
            throw new PortableRegexError(`Invalid brace quantifier at position ${start}.`);
        }
        const minStr = pattern.slice(start + 1, i);
        if (pattern.charAt(i) === ',') {
            i += 1;
            const maxStart = i;
            while (i < pattern.length && pattern.charAt(i) >= '0' && pattern.charAt(i) <= '9') {
                i += 1;
            }
            if (i > maxStart) {
                const maxVal = Number(pattern.slice(maxStart, i));
                const minVal = Number(minStr);
                if (minVal > maxVal) {
                    throw new PortableRegexError(
                        `Quantifier bounds out of order {${minVal},${maxVal}}.`,
                    );
                }
            }
        }
        if (pattern.charAt(i) !== '}') {
            throw new PortableRegexError(`Unterminated brace quantifier at position ${start}.`);
        }
        end = i + 1;
    } else {
        return null;
    }

    // Reject possessive quantifiers (*+, ++, ?+, {n,m}+)
    if (pattern.charAt(end) === '+') {
        throw new PortableRegexError(`Possessive quantifiers are not supported at position ${start}.`);
    }

    // Optional lazy modifier '?'
    if (pattern.charAt(end) === '?') {
        end += 1;
    }

    return {
        text: pattern.slice(start, end),
        nextIndex: end,
    };
}

function parseUnicodeProperty(pattern: string, slashIndex: number): { text: string; nextIndex: number } {
    if (pattern.charAt(slashIndex + 2) !== '{') {
        throw new PortableRegexError(`Malformed \\p escape at position ${slashIndex}.`);
    }
    const closeIdx = pattern.indexOf('}', slashIndex + 3);
    if (closeIdx === -1) {
        throw new PortableRegexError(`Unterminated \\p escape at position ${slashIndex}.`);
    }
    const category = pattern.slice(slashIndex + 3, closeIdx);
    if (!ALLOWED_UNICODE_CATEGORIES.has(category)) {
        throw new PortableRegexError(
            `Unicode category \\p{${category}} is not allowed in PortableRegex.`,
        );
    }
    return {
        text: `\\p{${category}}`,
        nextIndex: closeIdx + 1,
    };
}

interface CharClassToken {
    output: string;
    codePoint: number | null;
    isShorthand: boolean;
    nextIndex: number;
}

function readCharClassAtom(pattern: string, pos: number): CharClassToken {
    const ch = pattern.charAt(pos);
    if (ch === '\\') {
        if (pos + 1 >= pattern.length) {
            throw new PortableRegexError(`Trailing backslash inside character class at ${pos}.`);
        }
        const esc = pattern.charAt(pos + 1);
        if (esc === 'd') {
            return { output: '0-9', codePoint: null, isShorthand: true, nextIndex: pos + 2 };
        }
        if (esc === 'w') {
            return {
                output: 'A-Za-z0-9_',
                codePoint: null,
                isShorthand: true,
                nextIndex: pos + 2,
            };
        }
        if (esc === 's') {
            return {
                output: '\\t\\n\\v\\f\\r ',
                codePoint: null,
                isShorthand: true,
                nextIndex: pos + 2,
            };
        }
        if (esc === 'p') {
            const prop = parseUnicodeProperty(pattern, pos);
            return { output: prop.text, codePoint: null, isShorthand: true, nextIndex: prop.nextIndex };
        }
        if (esc === '-' || ESCAPED_SYNTAX_CHARS.has(esc)) {
            return {
                output: `\\${esc}`,
                codePoint: esc.codePointAt(0) ?? null,
                isShorthand: false,
                nextIndex: pos + 2,
            };
        }
        if (ESCAPED_CONTROL_CHARS.has(esc)) {
            const cpMap: Record<string, number> = { t: 9, n: 10, v: 11, f: 12, r: 13 };
            return {
                output: `\\${esc}`,
                codePoint: cpMap[esc] ?? null,
                isShorthand: false,
                nextIndex: pos + 2,
            };
        }
        throw new PortableRegexError(`Disallowed escape \\${esc} in character class at ${pos}.`);
    }

    const cp = pattern.codePointAt(pos);
    const charLen = cp !== undefined && cp > 0xffff ? 2 : 1;
    return {
        output: pattern.slice(pos, pos + charLen),
        codePoint: cp ?? null,
        isShorthand: false,
        nextIndex: pos + charLen,
    };
}

function parseCharClass(pattern: string, start: number): { output: string; nextIndex: number } {
    let pos = start + 1;
    let out = '[';

    if (pos < pattern.length && pattern.charAt(pos) === '^') {
        out += '^';
        pos += 1;
    }

    let atomCount = 0;
    while (pos < pattern.length) {
        if (pattern.charAt(pos) === ']') {
            if (atomCount === 0) {
                throw new PortableRegexError(`Empty character class at position ${start}.`);
            }
            return { output: `${out}]`, nextIndex: pos + 1 };
        }

        const first = readCharClassAtom(pattern, pos);
        pos = first.nextIndex;
        atomCount += 1;

        if (pos < pattern.length && pattern.charAt(pos) === '-' && pattern.charAt(pos + 1) !== ']') {
            if (pos + 1 >= pattern.length) {
                throw new PortableRegexError(`Unterminated character class at position ${start}.`);
            }
            const second = readCharClassAtom(pattern, pos + 1);
            if (first.isShorthand || second.isShorthand) {
                throw new PortableRegexError(
                    `Shorthand escape cannot be used as a character range endpoint at ${pos}.`,
                );
            }
            if (
                first.codePoint !== null &&
                second.codePoint !== null &&
                first.codePoint > second.codePoint
            ) {
                throw new PortableRegexError(`Character range out of order at position ${pos}.`);
            }
            out += `${first.output}-${second.output}`;
            pos = second.nextIndex;
            continue;
        }

        out += first.output;
    }

    throw new PortableRegexError(`Unterminated character class at position ${start}.`);
}

function markAllGroupsQuantified(groups: readonly GroupFrame[]): void {
    for (const frame of groups) {
        frame.hasQuantifier = true;
    }
}

/**
 * Validates and rewrites a regex pattern to the portable subset defined in E10 §9.4.
 * Rewrites `\d` -> `[0-9]`, `\w` -> `[A-Za-z0-9_]`, `\s` -> `[\t\n\v\f\r ]`.
 * Rejects backreferences, lookaround, atomic/possessive groups, inline flags, `\b`,
 * nested-quantifier groups (ReDoS guard), and patterns longer than 512 chars.
 */
export function compilePortableRegex(
    pattern: string,
    maxLength: number = ENGINE_LIMITS.maxRegexPatternLength,
): string {
    if (codePointLength(pattern) > maxLength) {
        throw new PortableRegexError(`Regex pattern exceeds maximum length of ${maxLength}.`);
    }

    const groups: GroupFrame[] = [];
    let output = '';
    let pos = 0;
    let lastAtom: 'none' | 'char' | 'group' | 'assertion' = 'none';
    let lastClosedGroupHadQuantifier = false;

    while (pos < pattern.length) {
        const ch = pattern.charAt(pos);

        if (ch === '\\') {
            if (pos + 1 >= pattern.length) {
                throw new PortableRegexError(`Trailing backslash at position ${pos}.`);
            }
            const esc = pattern.charAt(pos + 1);

            if (esc >= '1' && esc <= '9') {
                throw new PortableRegexError(
                    `Backreferences (\\${esc}) are not supported in PortableRegex.`,
                );
            }
            if (esc === 'b' || esc === 'B') {
                throw new PortableRegexError(
                    `Word boundaries (\\${esc}) are not supported in PortableRegex.`,
                );
            }
            if (esc === 'd') {
                output += '[0-9]';
                pos += 2;
                lastAtom = 'char';
                continue;
            }
            if (esc === 'w') {
                output += '[A-Za-z0-9_]';
                pos += 2;
                lastAtom = 'char';
                continue;
            }
            if (esc === 's') {
                output += '[\\t\\n\\v\\f\\r ]';
                pos += 2;
                lastAtom = 'char';
                continue;
            }
            if (esc === 'p') {
                const prop = parseUnicodeProperty(pattern, pos);
                output += prop.text;
                pos = prop.nextIndex;
                lastAtom = 'char';
                continue;
            }
            if (ESCAPED_SYNTAX_CHARS.has(esc) || ESCAPED_CONTROL_CHARS.has(esc)) {
                output += `\\${esc}`;
                pos += 2;
                lastAtom = 'char';
                continue;
            }
            throw new PortableRegexError(`Disallowed escape \\${esc} at position ${pos}.`);
        }

        if (ch === '[') {
            const cls = parseCharClass(pattern, pos);
            output += cls.output;
            pos = cls.nextIndex;
            lastAtom = 'char';
            continue;
        }

        if (ch === ']') {
            throw new PortableRegexError(`Unmatched ']' at position ${pos}.`);
        }

        if (ch === '(') {
            if (pattern.charAt(pos + 1) === '?') {
                if (pattern.charAt(pos + 2) === ':') {
                    output += '(?:';
                    pos += 3;
                    groups.push({ hasQuantifier: false });
                    lastAtom = 'none';
                    continue;
                }
                throw new PortableRegexError(
                    `Unsupported group construct at position ${pos} (lookaround, atomic groups, inline flags, and named groups are rejected).`,
                );
            }
            output += '(';
            pos += 1;
            groups.push({ hasQuantifier: false });
            lastAtom = 'none';
            continue;
        }

        if (ch === ')') {
            const closed = groups.pop();
            if (closed === undefined) {
                throw new PortableRegexError(`Unmatched ')' at position ${pos}.`);
            }
            output += ')';
            pos += 1;
            lastAtom = 'group';
            lastClosedGroupHadQuantifier = closed.hasQuantifier;
            continue;
        }

        if (ch === '|') {
            output += '|';
            pos += 1;
            lastAtom = 'none';
            continue;
        }

        if (ch === '^' || ch === '$') {
            output += ch;
            pos += 1;
            lastAtom = 'assertion';
            continue;
        }

        if (ch === '*' || ch === '+' || ch === '?' || ch === '{') {
            if (lastAtom !== 'char' && lastAtom !== 'group') {
                throw new PortableRegexError(`Nothing to quantify at position ${pos}.`);
            }
            if (lastAtom === 'group' && lastClosedGroupHadQuantifier) {
                throw new PortableRegexError(
                    `Quantified group containing a quantifier is rejected at position ${pos} (ReDoS guard).`,
                );
            }
            const q = parseQuantifier(pattern, pos);
            if (q === null) {
                throw new PortableRegexError(`Invalid quantifier at position ${pos}.`);
            }
            output += q.text;
            pos = q.nextIndex;
            markAllGroupsQuantified(groups);
            lastAtom = 'none';
            lastClosedGroupHadQuantifier = false;
            continue;
        }

        if (ch === '}') {
            throw new PortableRegexError(`Unmatched '}' at position ${pos}.`);
        }

        const cp = pattern.codePointAt(pos);
        const charLen = cp !== undefined && cp > 0xffff ? 2 : 1;
        output += pattern.slice(pos, pos + charLen);
        pos += charLen;
        lastAtom = 'char';
    }

    if (groups.length > 0) {
        throw new PortableRegexError('Unclosed group in regex pattern.');
    }

    return output;
}

/**
 * Compiles and executes a portable regex pattern against `subject`.
 * Returns `false` for invalid patterns, unsupported flags, or subjects exceeding 10,000 code points.
 */
export function testPortableRegex(
    pattern: string,
    subject: string,
    flags?: 'i',
): boolean {
    if (flags !== undefined && flags !== 'i') {
        return false;
    }

    if (codePointLength(subject) > ENGINE_LIMITS.maxRegexSubjectLength) {
        return false;
    }

    const flagStr = flags === 'i' ? 'ui' : 'u';
    const cacheKey = `${flagStr}:${pattern}`;
    let regex = COMPILED_CACHE.get(cacheKey);

    if (regex === undefined) {
        try {
            const compiled = compilePortableRegex(pattern);
            regex = new RegExp(compiled, flagStr);
        } catch {
            return false;
        }

        if (COMPILED_CACHE.size >= MAX_COMPILED_CACHE) {
            const oldestKey = COMPILED_CACHE.keys().next().value;
            if (oldestKey !== undefined) {
                COMPILED_CACHE.delete(oldestKey);
            }
        }
        COMPILED_CACHE.set(cacheKey, regex);
    }

    return regex.test(subject);
}
