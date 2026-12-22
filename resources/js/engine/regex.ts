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
    hasOverlappingAlternation: boolean;
    startOffset: number;
    branches: UnboundedBranchState[];
}

interface UnboundedBranchState {
    total: number;
    overlap: number;
    lastSet: CharClassSet | null;
    hasPrefixBreak: boolean;
    leadingTotal: number;
    leadingOverlap: number;
    leadingFirstSet: CharClassSet | null;
}

interface ClosedGroupAnalysis {
    hasOverlappingAlternation: boolean;
    total: number;
    overlap: number;
    lastSet: CharClassSet | null;
    hasPrefixBreak: boolean;
    leadingTotal: number;
    leadingOverlap: number;
    leadingFirstSet: CharClassSet | null;
}

interface QuantifierParseResult {
    text: string;
    nextIndex: number;
    canRepeatMultiple: boolean;
    unbounded: boolean;
}

interface CharClassSet {
    all: boolean;
    ranges: Array<[number, number]>;
    unicodeProps: Set<string>;
}

const MAX_ADJACENT_UNBOUNDED_TOTAL = 3;
const MAX_ADJACENT_UNBOUNDED_OVERLAPPING = 2;
const MAX_CODE_POINT = 0x10ffff;

const COMPILED_CACHE = new Map<string, RegExp>();
const MAX_COMPILED_CACHE = 256;

function foldAsciiCase(cp: number, caseInsensitive: boolean): Array<[number, number]> {
    if (!caseInsensitive) {
        return [[cp, cp]];
    }
    if (cp >= 65 && cp <= 90) {
        return [
            [cp, cp],
            [cp + 32, cp + 32],
        ];
    }
    if (cp >= 97 && cp <= 122) {
        return [
            [cp - 32, cp - 32],
            [cp, cp],
        ];
    }
    return [[cp, cp]];
}

function addCodePointRange(
    target: CharClassSet,
    start: number,
    end: number,
    caseInsensitive: boolean,
): void {
    const lo = Math.min(start, end);
    const hi = Math.max(start, end);
    target.ranges.push([lo, hi]);
    if (!caseInsensitive) {
        return;
    }
    if (lo <= 90 && hi >= 65) {
        const a = Math.max(lo, 65) + 32;
        const b = Math.min(hi, 90) + 32;
        target.ranges.push([a, b]);
    }
    if (lo <= 122 && hi >= 97) {
        const a = Math.max(lo, 97) - 32;
        const b = Math.min(hi, 122) - 32;
        target.ranges.push([a, b]);
    }
}

function normalizeRanges(ranges: ReadonlyArray<[number, number]>): Array<[number, number]> {
    if (ranges.length === 0) {
        return [];
    }
    const sorted = [...ranges].sort((a, b) => a[0] - b[0] || a[1] - b[1]);
    const first = sorted[0];
    if (!first) {
        return [];
    }
    const merged: Array<[number, number]> = [[first[0], first[1]]];
    for (let i = 1; i < sorted.length; i += 1) {
        const curr = sorted[i];
        const last = merged[merged.length - 1];
        if (!curr || !last) {
            continue;
        }
        if (curr[0] <= last[1] + 1) {
            if (curr[1] > last[1]) {
                last[1] = curr[1];
            }
        } else {
            merged.push([curr[0], curr[1]]);
        }
    }
    return merged;
}

function complementRanges(ranges: ReadonlyArray<[number, number]>): Array<[number, number]> {
    const complement: Array<[number, number]> = [];
    let cursor = 0;
    for (const [lo, hi] of ranges) {
        if (lo > cursor) {
            complement.push([cursor, lo - 1]);
        }
        cursor = Math.max(cursor, hi + 1);
        if (cursor > MAX_CODE_POINT) {
            break;
        }
    }
    if (cursor <= MAX_CODE_POINT) {
        complement.push([cursor, MAX_CODE_POINT]);
    }
    return complement;
}

function createEmptyBranchState(): UnboundedBranchState {
    return {
        total: 0,
        overlap: 0,
        lastSet: null,
        hasPrefixBreak: false,
        leadingTotal: 0,
        leadingOverlap: 0,
        leadingFirstSet: null,
    };
}

function createEmptyCharSet(): CharClassSet {
    return { all: false, ranges: [], unicodeProps: new Set<string>() };
}

function mergeCharSets(target: CharClassSet, source: CharClassSet): void {
    if (source.all) {
        target.all = true;
        return;
    }
    for (const range of source.ranges) {
        target.ranges.push(range);
    }
    for (const prop of source.unicodeProps) {
        target.unicodeProps.add(prop);
    }
}

function asciiRangeMatchesUnicodeProp(prop: string, lo: number, hi: number): boolean {
    if (hi > 127) {
        return true;
    }
    for (let cp = lo; cp <= hi; cp += 1) {
        const isLetter = (cp >= 65 && cp <= 90) || (cp >= 97 && cp <= 122);
        const isDigit = cp >= 48 && cp <= 57;
        const isSpace = cp === 32;
        const isAsciiPunct =
            (cp >= 33 && cp <= 47 && cp !== 36 && cp !== 43 && cp !== 60 && cp !== 61 && cp !== 62) ||
            (cp >= 58 && cp <= 64 && cp !== 60 && cp !== 61 && cp !== 62) ||
            (cp >= 91 && cp <= 96 && cp !== 94 && cp !== 96) ||
            (cp >= 123 && cp <= 126 && cp !== 124 && cp !== 126);
        const isAsciiSym = cp === 36 || cp === 43 || cp === 60 || cp === 61 || cp === 62 || cp === 94 || cp === 96 || cp === 124 || cp === 126;
        if (prop === 'L' && isLetter) return true;
        if (prop === 'N' && isDigit) return true;
        if (prop === 'Z' && isSpace) return true;
        if (prop === 'P' && isAsciiPunct) return true;
        if (prop === 'S' && isAsciiSym) return true;
        if (prop === 'M') return false;
    }
    return false;
}

function charSetsOverlap(a: CharClassSet, b: CharClassSet): boolean {
    if (a.all || b.all) {
        return true;
    }
    for (const prop of a.unicodeProps) {
        if (b.unicodeProps.has(prop)) {
            return true;
        }
        for (const [bLo, bHi] of b.ranges) {
            if (asciiRangeMatchesUnicodeProp(prop, bLo, bHi)) {
                return true;
            }
        }
    }
    for (const prop of b.unicodeProps) {
        for (const [aLo, aHi] of a.ranges) {
            if (asciiRangeMatchesUnicodeProp(prop, aLo, aHi)) {
                return true;
            }
        }
    }
    for (const [aLo, aHi] of a.ranges) {
        for (const [bLo, bHi] of b.ranges) {
            if (aLo <= bHi && bLo <= aHi) {
                return true;
            }
        }
    }
    return false;
}

function splitTopLevelAlternations(expr: string): string[] {
    const branches: string[] = [];
    let depth = 0;
    let inClass = false;
    let escaped = false;
    let start = 0;

    for (let i = 0; i < expr.length; i += 1) {
        const ch = expr.charAt(i);
        if (escaped) {
            escaped = false;
            continue;
        }
        if (ch === '\\') {
            escaped = true;
            continue;
        }
        if (inClass) {
            if (ch === ']') {
                inClass = false;
            }
            continue;
        }
        if (ch === '[') {
            inClass = true;
            continue;
        }
        if (ch === '(') {
            depth += 1;
            continue;
        }
        if (ch === ')') {
            depth = Math.max(0, depth - 1);
            continue;
        }
        if (ch === '|' && depth === 0) {
            branches.push(expr.slice(start, i));
            start = i + 1;
        }
    }
    branches.push(expr.slice(start));
    return branches;
}

function decodeSimpleEscapeCodePoint(esc: string): number | null {
    switch (esc) {
        case 't':
            return 9;
        case 'n':
            return 10;
        case 'v':
            return 11;
        case 'f':
            return 12;
        case 'r':
            return 13;
        default:
            return esc.codePointAt(0) ?? null;
    }
}

function parseCompiledCharClassSet(
    expr: string,
    start: number,
    caseInsensitive: boolean,
): { set: CharClassSet; nextIndex: number } {
    const set = createEmptyCharSet();
    let pos = start + 1;
    let negated = false;
    let hasUnknown = false;
    if (expr.charAt(pos) === '^') {
        negated = true;
        pos += 1;
    }

    const readAtom = (): { cp: number | null; prop: string | null } => {
        const ch = expr.charAt(pos);
        if (ch === '\\') {
            if (expr.charAt(pos + 1) === 'p' && expr.charAt(pos + 2) === '{') {
                const closeIdx = expr.indexOf('}', pos + 3);
                if (closeIdx !== -1) {
                    const prop = expr.slice(pos + 3, closeIdx);
                    pos = closeIdx + 1;
                    return { cp: null, prop };
                }
            }
            const cp = decodeSimpleEscapeCodePoint(expr.charAt(pos + 1));
            pos += 2;
            return { cp, prop: null };
        }
        const cp = expr.codePointAt(pos) ?? null;
        pos += cp !== null && cp > 0xffff ? 2 : 1;
        return { cp, prop: null };
    };

    const finalize = (nextIndex: number): { set: CharClassSet; nextIndex: number } => {
        if (negated) {
            if (hasUnknown || set.unicodeProps.size > 0) {
                return {
                    set: { all: true, ranges: [], unicodeProps: new Set<string>() },
                    nextIndex,
                };
            }
            return {
                set: {
                    all: false,
                    ranges: complementRanges(normalizeRanges(set.ranges)),
                    unicodeProps: new Set<string>(),
                },
                nextIndex,
            };
        }
        if (hasUnknown) {
            set.all = true;
        }
        return { set, nextIndex };
    };

    while (pos < expr.length) {
        if (expr.charAt(pos) === ']') {
            return finalize(pos + 1);
        }
        const first = readAtom();
        if (first.prop !== null) {
            set.unicodeProps.add(first.prop);
            continue;
        }
        if (pos < expr.length && expr.charAt(pos) === '-' && expr.charAt(pos + 1) !== ']') {
            pos += 1;
            const second = readAtom();
            if (first.cp !== null && second.cp !== null) {
                addCodePointRange(set, first.cp, second.cp, caseInsensitive);
            } else {
                hasUnknown = true;
            }
            continue;
        }
        if (first.cp !== null) {
            for (const [lo, hi] of foldAsciiCase(first.cp, caseInsensitive)) {
                set.ranges.push([lo, hi]);
            }
        } else {
            hasUnknown = true;
        }
    }
    return finalize(expr.length);
}

function computeFirstCharSet(
    expr: string,
    caseInsensitive: boolean,
): { set: CharClassSet; canMatchEmpty: boolean } {
    const out = createEmptyCharSet();
    let canMatchEmpty = false;
    const branches = splitTopLevelAlternations(expr);

    for (const branch of branches) {
        if (branch.length === 0) {
            canMatchEmpty = true;
            continue;
        }
        let pos = 0;
        let branchEmpty = true;

        while (pos < branch.length) {
            const ch = branch.charAt(pos);
            const atomSet = createEmptyCharSet();
            let atomEnd = pos;

            if (ch === '^' || ch === '$') {
                pos += 1;
                continue;
            }
            if (ch === '.') {
                atomSet.all = true;
                atomEnd = pos + 1;
            } else if (ch === '\\') {
                if (branch.charAt(pos + 1) === 'p' && branch.charAt(pos + 2) === '{') {
                    const closeIdx = branch.indexOf('}', pos + 3);
                    if (closeIdx !== -1) {
                        atomSet.unicodeProps.add(branch.slice(pos + 3, closeIdx));
                        atomEnd = closeIdx + 1;
                    } else {
                        atomSet.all = true;
                        atomEnd = branch.length;
                    }
                } else {
                    const cp = decodeSimpleEscapeCodePoint(branch.charAt(pos + 1));
                    if (cp !== null) {
                        for (const [lo, hi] of foldAsciiCase(cp, caseInsensitive)) {
                            atomSet.ranges.push([lo, hi]);
                        }
                    } else {
                        atomSet.all = true;
                    }
                    atomEnd = pos + 2;
                }
            } else if (ch === '[') {
                const parsed = parseCompiledCharClassSet(branch, pos, caseInsensitive);
                mergeCharSets(atomSet, parsed.set);
                atomEnd = parsed.nextIndex;
            } else if (ch === '(') {
                const startInner = branch.startsWith('(?:', pos) ? pos + 3 : pos + 1;
                let depth = 1;
                let inClass = false;
                let escaped = false;
                let closeIdx = startInner;
                while (closeIdx < branch.length && depth > 0) {
                    const c = branch.charAt(closeIdx);
                    if (escaped) {
                        escaped = false;
                    } else if (c === '\\') {
                        escaped = true;
                    } else if (inClass) {
                        if (c === ']') inClass = false;
                    } else if (c === '[') {
                        inClass = true;
                    } else if (c === '(') {
                        depth += 1;
                    } else if (c === ')') {
                        depth -= 1;
                    }
                    closeIdx += 1;
                }
                const inner = computeFirstCharSet(
                    branch.slice(startInner, Math.max(startInner, closeIdx - 1)),
                    caseInsensitive,
                );
                mergeCharSets(atomSet, inner.set);
                atomEnd = closeIdx;
                let optional = inner.canMatchEmpty;
                const nextCh = branch.charAt(atomEnd);
                if (nextCh === '?' || nextCh === '*') {
                    optional = true;
                } else if (nextCh === '{' && /^\{0[,}]/.test(branch.slice(atomEnd))) {
                    optional = true;
                }
                mergeCharSets(out, atomSet);
                if (!optional) {
                    branchEmpty = false;
                    break;
                }
                const q = parseQuantifier(branch, atomEnd);
                pos = q ? q.nextIndex : atomEnd;
                continue;
            } else {
                const cp = branch.codePointAt(pos);
                const charLen = cp !== undefined && cp > 0xffff ? 2 : 1;
                if (cp !== undefined) {
                    for (const [lo, hi] of foldAsciiCase(cp, caseInsensitive)) {
                        atomSet.ranges.push([lo, hi]);
                    }
                }
                atomEnd = pos + charLen;
            }

            let optional = false;
            const nextCh = branch.charAt(atomEnd);
            if (nextCh === '?' || nextCh === '*') {
                optional = true;
            } else if (nextCh === '{' && /^\{0[,}]/.test(branch.slice(atomEnd))) {
                optional = true;
            }
            mergeCharSets(out, atomSet);
            if (!optional) {
                branchEmpty = false;
                break;
            }
            const q = parseQuantifier(branch, atomEnd);
            pos = q ? q.nextIndex : atomEnd;
        }

        if (branchEmpty) {
            canMatchEmpty = true;
        }
    }

    return { set: out, canMatchEmpty };
}

function unwrapSingleGroup(expr: string): string {
    let current = expr;
    while (current.startsWith('(') && current.endsWith(')')) {
        const startInner = current.startsWith('(?:') ? 3 : 1;
        let depth = 1;
        let inClass = false;
        let escaped = false;
        let idx = startInner;
        while (idx < current.length && depth > 0) {
            const ch = current.charAt(idx);
            if (escaped) {
                escaped = false;
            } else if (ch === '\\') {
                escaped = true;
            } else if (inClass) {
                if (ch === ']') inClass = false;
            } else if (ch === '[') {
                inClass = true;
            } else if (ch === '(') {
                depth += 1;
            } else if (ch === ')') {
                depth -= 1;
            }
            idx += 1;
        }
        if (depth === 0 && idx === current.length) {
            current = current.slice(startInner, current.length - 1);
            continue;
        }
        break;
    }
    return current;
}

function groupHasOverlappingAlternation(
    innerCompiled: string,
    caseInsensitive: boolean,
): boolean {
    const branches = splitTopLevelAlternations(unwrapSingleGroup(innerCompiled));
    if (branches.length < 2) {
        return false;
    }
    const sets: CharClassSet[] = [];
    for (const branch of branches) {
        if (branch.length === 0) {
            return true;
        }
        const first = computeFirstCharSet(branch, caseInsensitive);
        if (first.canMatchEmpty) {
            return true;
        }
        for (const existing of sets) {
            if (charSetsOverlap(existing, first.set)) {
                return true;
            }
        }
        sets.push(first.set);
    }
    return false;
}

function assertUnboundedLimits(total: number, overlap: number, pos: number): void {
    if (total > MAX_ADJACENT_UNBOUNDED_TOTAL || overlap > MAX_ADJACENT_UNBOUNDED_OVERLAPPING) {
        throw new PortableRegexError(
            `Excessive adjacent unbounded quantifiers are rejected at position ${pos} (ReDoS guard).`,
        );
    }
}

function resetBranch(branch: UnboundedBranchState): void {
    branch.total = 0;
    branch.overlap = 0;
    branch.lastSet = null;
    branch.hasPrefixBreak = true;
}

function recordUnboundedAtom(
    branch: UnboundedBranchState,
    atomSet: CharClassSet,
    pos: number,
): void {
    const overlapsPrev = branch.lastSet !== null && charSetsOverlap(branch.lastSet, atomSet);
    const prevTotal = branch.total;
    const prevOverlap = branch.overlap;
    branch.total += 1;
    branch.overlap = overlapsPrev ? prevOverlap + 1 : 1;
    branch.lastSet = atomSet;

    if (!branch.hasPrefixBreak) {
        if (branch.leadingTotal === 0) {
            branch.leadingFirstSet = atomSet;
            branch.leadingTotal = 1;
            branch.leadingOverlap = 1;
        } else {
            branch.leadingTotal += 1;
            if (branch.leadingOverlap === prevTotal && overlapsPrev) {
                branch.leadingOverlap += 1;
            }
        }
    }

    assertUnboundedLimits(branch.total, branch.overlap, pos);
}

function analyzeClosedGroup(
    closed: GroupFrame,
    innerCompiled: string,
    caseInsensitive: boolean,
): ClosedGroupAnalysis {
    const hasOverlappingAlternation =
        closed.hasOverlappingAlternation ||
        groupHasOverlappingAlternation(innerCompiled, caseInsensitive);
    let total = 0;
    let overlap = 0;
    let lastSet: CharClassSet | null = null;
    let hasPrefixBreak = true;
    let leadingTotal = 0;
    let leadingOverlap = 0;
    let leadingFirstSet: CharClassSet | null = null;

    for (const branch of closed.branches) {
        if (branch.total > total) {
            total = branch.total;
        }
        if (branch.overlap > overlap) {
            overlap = branch.overlap;
        }
        if (branch.lastSet !== null) {
            if (lastSet === null) {
                lastSet = createEmptyCharSet();
            }
            mergeCharSets(lastSet, branch.lastSet);
        }
        if (!branch.hasPrefixBreak) {
            hasPrefixBreak = false;
        }
        if (branch.leadingTotal > leadingTotal) {
            leadingTotal = branch.leadingTotal;
        }
        if (branch.leadingOverlap > leadingOverlap) {
            leadingOverlap = branch.leadingOverlap;
        }
        if (branch.leadingFirstSet !== null) {
            if (leadingFirstSet === null) {
                leadingFirstSet = createEmptyCharSet();
            }
            mergeCharSets(leadingFirstSet, branch.leadingFirstSet);
        }
    }

    return {
        hasOverlappingAlternation,
        total,
        overlap,
        lastSet,
        hasPrefixBreak,
        leadingTotal,
        leadingOverlap,
        leadingFirstSet,
    };
}

function mergeGroupIntoBranch(
    branch: UnboundedBranchState,
    group: ClosedGroupAnalysis,
    pos: number,
): void {
    if (branch.total > 0 && group.leadingTotal > 0) {
        const junctionTotal = branch.total + group.leadingTotal;
        const overlapsJunction =
            branch.lastSet !== null &&
            group.leadingFirstSet !== null &&
            charSetsOverlap(branch.lastSet, group.leadingFirstSet);
        const junctionOverlap = overlapsJunction ? branch.overlap + group.leadingOverlap : 0;
        assertUnboundedLimits(junctionTotal, junctionOverlap, pos);
    }

    if (!group.hasPrefixBreak) {
        if (group.total === 0) {
            return;
        }
        const overlapsJunction =
            branch.lastSet !== null &&
            group.leadingFirstSet !== null &&
            charSetsOverlap(branch.lastSet, group.leadingFirstSet);
        const prevTotal = branch.total;
        const prevOverlap = branch.overlap;
        branch.total += group.total;
        if (group.overlap === group.total && overlapsJunction) {
            branch.overlap = prevOverlap + group.overlap;
        } else {
            branch.overlap = group.overlap;
        }
        branch.lastSet = group.lastSet;

        if (!branch.hasPrefixBreak) {
            if (branch.leadingTotal === 0) {
                branch.leadingTotal = group.leadingTotal;
                branch.leadingOverlap = group.leadingOverlap;
                branch.leadingFirstSet = group.leadingFirstSet;
            } else {
                branch.leadingTotal += group.leadingTotal;
                if (branch.leadingOverlap === prevTotal && overlapsJunction) {
                    branch.leadingOverlap += group.leadingOverlap;
                }
            }
        }
        assertUnboundedLimits(branch.total, branch.overlap, pos);
        return;
    }

    branch.total = group.total;
    branch.overlap = group.overlap;
    branch.lastSet = group.lastSet;
    branch.hasPrefixBreak = true;
}

function getCurrentBranch(groups: readonly GroupFrame[]): UnboundedBranchState {
    const frame = groups[groups.length - 1];
    if (!frame) {
        throw new PortableRegexError('Invalid regex group stack state.');
    }
    const branch = frame.branches[frame.branches.length - 1];
    if (!branch) {
        throw new PortableRegexError('Invalid regex branch stack state.');
    }
    return branch;
}

function parseQuantifier(pattern: string, start: number): QuantifierParseResult | null {
    const ch = pattern.charAt(start);
    let end = start;
    let canRepeatMultiple = false;
    let unbounded = false;

    if (ch === '*') {
        end = start + 1;
        canRepeatMultiple = true;
        unbounded = true;
    } else if (ch === '+') {
        end = start + 1;
        canRepeatMultiple = true;
        unbounded = true;
    } else if (ch === '?') {
        end = start + 1;
        canRepeatMultiple = false;
        unbounded = false;
    } else if (ch === '{') {
        let i = start + 1;
        while (i < pattern.length && pattern.charAt(i) >= '0' && pattern.charAt(i) <= '9') {
            i += 1;
        }
        if (i === start + 1) {
            throw new PortableRegexError(`Invalid brace quantifier at position ${start}.`);
        }
        const minVal = Number(pattern.slice(start + 1, i));
        let maxVal: number | null = minVal;
        if (pattern.charAt(i) === ',') {
            i += 1;
            const maxStart = i;
            while (i < pattern.length && pattern.charAt(i) >= '0' && pattern.charAt(i) <= '9') {
                i += 1;
            }
            if (i > maxStart) {
                maxVal = Number(pattern.slice(maxStart, i));
                if (minVal > maxVal) {
                    throw new PortableRegexError(
                        `Quantifier bounds out of order {${minVal},${maxVal}}.`,
                    );
                }
            } else {
                maxVal = null;
                unbounded = true;
            }
        }
        if (pattern.charAt(i) !== '}') {
            throw new PortableRegexError(`Unterminated brace quantifier at position ${start}.`);
        }
        canRepeatMultiple = maxVal === null || maxVal > 1;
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
        canRepeatMultiple,
        unbounded,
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
    caseInsensitive: boolean = false,
): string {
    if (codePointLength(pattern) > maxLength) {
        throw new PortableRegexError(`Regex pattern exceeds maximum length of ${maxLength}.`);
    }

    const groups: GroupFrame[] = [
        {
            hasQuantifier: false,
            hasOverlappingAlternation: false,
            startOffset: 0,
            branches: [createEmptyBranchState()],
        },
    ];
    let output = '';
    let pos = 0;
    let lastAtom: 'none' | 'char' | 'group' | 'assertion' = 'none';
    let lastClosedGroupHadQuantifier = false;
    let lastClosedGroupHasOverlappingAlt = false;
    let lastClosedGroupAnalysis: ClosedGroupAnalysis | null = null;
    let lastAtomStartOffset = 0;

    const flushUnquantifiedAtom = (atPos: number): void => {
        if (lastAtom === 'char') {
            resetBranch(getCurrentBranch(groups));
        } else if (lastAtom === 'group' && lastClosedGroupAnalysis !== null) {
            mergeGroupIntoBranch(getCurrentBranch(groups), lastClosedGroupAnalysis, atPos);
        }
        lastAtom = 'none';
        lastClosedGroupHadQuantifier = false;
        lastClosedGroupHasOverlappingAlt = false;
        lastClosedGroupAnalysis = null;
    };

    while (pos < pattern.length) {
        const ch = pattern.charAt(pos);

        if (ch === '\\') {
            flushUnquantifiedAtom(pos);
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
            lastAtomStartOffset = output.length;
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
            flushUnquantifiedAtom(pos);
            lastAtomStartOffset = output.length;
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
            flushUnquantifiedAtom(pos);
            if (pattern.charAt(pos + 1) === '?') {
                if (pattern.charAt(pos + 2) === ':') {
                    output += '(?:';
                    pos += 3;
                    groups.push({
                        hasQuantifier: false,
                        hasOverlappingAlternation: false,
                        startOffset: output.length,
                        branches: [createEmptyBranchState()],
                    });
                    lastAtom = 'none';
                    continue;
                }
                throw new PortableRegexError(
                    `Unsupported group construct at position ${pos} (lookaround, atomic groups, inline flags, and named groups are rejected).`,
                );
            }
            output += '(';
            pos += 1;
            groups.push({
                hasQuantifier: false,
                hasOverlappingAlternation: false,
                startOffset: output.length,
                branches: [createEmptyBranchState()],
            });
            lastAtom = 'none';
            continue;
        }

        if (ch === ')') {
            flushUnquantifiedAtom(pos);
            if (groups.length <= 1) {
                throw new PortableRegexError(`Unmatched ')' at position ${pos}.`);
            }
            const closed = groups.pop();
            if (closed === undefined) {
                throw new PortableRegexError(`Unmatched ')' at position ${pos}.`);
            }
            const innerCompiled = output.slice(closed.startOffset);
            const analysis = analyzeClosedGroup(closed, innerCompiled, caseInsensitive);
            const parent = groups[groups.length - 1];
            if (parent !== undefined) {
                if (closed.hasQuantifier) {
                    parent.hasQuantifier = true;
                }
                if (analysis.hasOverlappingAlternation) {
                    parent.hasOverlappingAlternation = true;
                }
            }
            lastAtomStartOffset =
                closed.startOffset -
                (output.slice(Math.max(0, closed.startOffset - 3), closed.startOffset) === '(?:'
                    ? 3
                    : 1);
            output += ')';
            pos += 1;
            lastAtom = 'group';
            lastClosedGroupHadQuantifier = closed.hasQuantifier;
            lastClosedGroupHasOverlappingAlt = analysis.hasOverlappingAlternation;
            lastClosedGroupAnalysis = analysis;
            continue;
        }

        if (ch === '|') {
            flushUnquantifiedAtom(pos);
            output += '|';
            pos += 1;
            const frame = groups[groups.length - 1];
            if (frame !== undefined) {
                frame.branches.push(createEmptyBranchState());
            }
            lastAtom = 'none';
            continue;
        }

        if (ch === '^' || ch === '$') {
            flushUnquantifiedAtom(pos);
            output += ch;
            pos += 1;
            lastAtom = 'assertion';
            resetBranch(getCurrentBranch(groups));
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
            if (
                lastAtom === 'group' &&
                q.canRepeatMultiple &&
                lastClosedGroupHasOverlappingAlt
            ) {
                throw new PortableRegexError(
                    `Quantified group with overlapping alternation is rejected at position ${pos} (ReDoS guard).`,
                );
            }
            if (q.unbounded) {
                const atomExpr = output.slice(lastAtomStartOffset);
                const atomFirst = computeFirstCharSet(atomExpr, caseInsensitive).set;
                recordUnboundedAtom(getCurrentBranch(groups), atomFirst, pos);
            } else {
                resetBranch(getCurrentBranch(groups));
            }
            output += q.text;
            pos = q.nextIndex;
            markAllGroupsQuantified(groups);
            lastAtom = 'none';
            lastClosedGroupHadQuantifier = false;
            lastClosedGroupHasOverlappingAlt = false;
            lastClosedGroupAnalysis = null;
            continue;
        }

        if (ch === '}') {
            throw new PortableRegexError(`Unmatched '}' at position ${pos}.`);
        }

        flushUnquantifiedAtom(pos);
        lastAtomStartOffset = output.length;
        const cp = pattern.codePointAt(pos);
        const charLen = cp !== undefined && cp > 0xffff ? 2 : 1;
        output += pattern.slice(pos, pos + charLen);
        pos += charLen;
        lastAtom = 'char';
    }

    if (groups.length !== 1) {
        throw new PortableRegexError('Unclosed group in regex pattern.');
    }

    flushUnquantifiedAtom(pos);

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

    const caseInsensitive = flags === 'i';
    const flagStr = caseInsensitive ? 'ui' : 'u';
    const cacheKey = `${flagStr}:${pattern}`;
    let regex = COMPILED_CACHE.get(cacheKey);

    if (regex === undefined) {
        try {
            const compiled = compilePortableRegex(
                pattern,
                ENGINE_LIMITS.maxRegexPatternLength,
                caseInsensitive,
            );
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
