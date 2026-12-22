import type {
    FormulaAstV2,
    FormulaBinaryOpV2,
    LookupTableSpec,
} from '../../types/engine';
import { isValidDateFormatPattern } from '../dates';
import { codePointLength, isSafeEngineKey, isTWhitespace, normalizeZero } from '../values';
import { ENGINE_LIMITS } from '../version';
import {
    FormulaCompileError,
    normalizeFunctionName,
    resolveFunctionMeta,
} from './functions';

export interface ParseFormulaOptions {
    maxLength?: number;
    maxParseDepth?: number;
    inRowScope?: boolean;
    lookupTables?: Record<string, LookupTableSpec>;
    customFunctions?: readonly string[];
    serverOnlyNamespaces?: readonly string[];
    serverOnlyFunctions?: readonly string[];
    serverOnlyTables?: readonly string[];
    allowWildcardTopLevel?: boolean;
    knownReferences?: ReadonlySet<string> | readonly string[];
}

type Token =
    | { type: 'number'; value: number; pos: number }
    | { type: 'string'; value: string; pos: number }
    | { type: 'bool'; value: boolean; pos: number }
    | { type: 'null'; pos: number }
    | { type: 'ident'; value: string; pos: number }
    | { type: 'ref'; value: string; pos: number }
    | { type: 'op'; value: string; pos: number }
    | { type: 'lparen'; pos: number }
    | { type: 'rparen'; pos: number }
    | { type: 'comma'; pos: number }
    | { type: 'eof'; pos: number };

const TWO_CHAR_OPS = new Set<string>(['==', '!=', '<=', '>=', '&&', '||']);
const ONE_CHAR_OPS = new Set<string>(['+', '-', '*', '/', '%', '<', '>', '!']);
const HEX_DIGIT_RE = /^[0-9a-fA-F]{4}$/;
const FIELD_PATH_SEGMENT_RE = /^[A-Za-z0-9_*-]+$/;
const DOLLAR_PATH_SEGMENT_RE = /^[A-Za-z0-9_-]+$/;
const SERVER_ONLY_DEFAULT_NAMESPACES = new Set<string>(['submission', 'quiz']);

function isAsciiLetter(code: number): boolean {
    return (code >= 65 && code <= 90) || (code >= 97 && code <= 122);
}

function isAsciiDigit(code: number): boolean {
    return code >= 48 && code <= 57;
}

function isIdentStart(code: number): boolean {
    return isAsciiLetter(code) || code === 95; // '_'
}

function isIdentContinue(code: number): boolean {
    return isIdentStart(code) || isAsciiDigit(code);
}

function readStringLiteral(input: string, start: number): { token: Token; nextPos: number } {
    const quote = input.charAt(start);
    let pos = start + 1;
    let out = '';

    while (pos < input.length) {
        const ch = input.charAt(pos);
        pos += 1;

        if (ch === quote) {
            return { token: { type: 'string', value: out, pos: start }, nextPos: pos };
        }

        if (ch === '\\') {
            if (pos >= input.length) {
                throw new FormulaCompileError(
                    'E_PARSE',
                    `Unterminated escape sequence at position ${pos - 1}.`,
                );
            }
            const esc = input.charAt(pos);
            pos += 1;
            switch (esc) {
                case '\\':
                    out += '\\';
                    break;
                case "'":
                    out += "'";
                    break;
                case '"':
                    out += '"';
                    break;
                case 'n':
                    out += '\n';
                    break;
                case 't':
                    out += '\t';
                    break;
                case 'u': {
                    const hex = input.slice(pos, pos + 4);
                    if (!HEX_DIGIT_RE.test(hex)) {
                        throw new FormulaCompileError(
                            'E_PARSE',
                            `Invalid unicode escape \\u${hex} at position ${pos - 2}.`,
                        );
                    }
                    const codeUnit = parseInt(hex, 16);
                    if (codeUnit >= 0xd800 && codeUnit <= 0xdfff) {
                        throw new FormulaCompileError(
                            'E_PARSE',
                            `Surrogate code point \\u${hex} is not allowed at position ${pos - 2}.`,
                        );
                    }
                    out += String.fromCharCode(codeUnit);
                    pos += 4;
                    break;
                }
                default:
                    throw new FormulaCompileError(
                        'E_PARSE',
                        `Unsupported escape sequence \\${esc} at position ${pos - 2}.`,
                    );
            }
            continue;
        }

        const code = ch.charCodeAt(0);
        if (code >= 0xd800 && code <= 0xdfff) {
            if (code <= 0xdbff && pos < input.length) {
                const nextCode = input.charCodeAt(pos);
                if (nextCode >= 0xdc00 && nextCode <= 0xdfff) {
                    out += ch + input.charAt(pos);
                    pos += 1;
                    continue;
                }
            }
            throw new FormulaCompileError(
                'E_PARSE',
                `Lone surrogate code unit is not allowed at position ${pos - 1}.`,
            );
        }

        out += ch;
    }

    throw new FormulaCompileError('E_PARSE', `Unterminated string literal at position ${start}.`);
}

function readNumberLiteral(input: string, start: number): { token: Token; nextPos: number } {
    let pos = start;
    while (pos < input.length && isAsciiDigit(input.charCodeAt(pos))) {
        pos += 1;
    }

    if (pos < input.length && input.charAt(pos) === '.') {
        if (pos + 1 >= input.length || !isAsciiDigit(input.charCodeAt(pos + 1))) {
            throw new FormulaCompileError('E_PARSE', `Invalid numeric literal at position ${start}.`);
        }
        pos += 1;
        while (pos < input.length && isAsciiDigit(input.charCodeAt(pos))) {
            pos += 1;
        }
    }

    if (pos < input.length && (input.charAt(pos) === 'e' || input.charAt(pos) === 'E')) {
        pos += 1;
        if (pos < input.length && (input.charAt(pos) === '+' || input.charAt(pos) === '-')) {
            pos += 1;
        }
        const expStart = pos;
        while (pos < input.length && isAsciiDigit(input.charCodeAt(pos))) {
            pos += 1;
        }
        if (pos === expStart) {
            throw new FormulaCompileError(
                'E_PARSE',
                `Invalid exponent in numeric literal at position ${start}.`,
            );
        }
    }

    if (
        pos < input.length &&
        (isIdentStart(input.charCodeAt(pos)) || input.charAt(pos) === '.')
    ) {
        throw new FormulaCompileError('E_PARSE', `Invalid numeric literal at position ${start}.`);
    }

    const raw = input.slice(start, pos);
    const num = Number(raw);
    if (!Number.isFinite(num)) {
        throw new FormulaCompileError('E_PARSE', `Numeric literal [${raw}] is out of range.`);
    }

    return {
        token: { type: 'number', value: normalizeZero(num), pos: start },
        nextPos: pos,
    };
}

function readPathTail(input: string, start: number, prefix: string): { path: string; nextPos: number } {
    let pos = start;
    const segments: string[] = [];

    while (true) {
        if (pos >= input.length) {
            throw new FormulaCompileError('E_PARSE', `Expected path segment after [${prefix}${segments.join('.')}].`);
        }
        const ch = input.charAt(pos);
        const code = ch.charCodeAt(0);

        if (ch === '*') {
            pos += 1;
            if (pos < input.length && isIdentContinue(input.charCodeAt(pos))) {
                throw new FormulaCompileError('E_PARSE', `Invalid wildcard segment at position ${pos - 1}.`);
            }
            segments.push('*');
        } else if (isAsciiDigit(code)) {
            const segStart = pos;
            while (pos < input.length && isAsciiDigit(input.charCodeAt(pos))) {
                pos += 1;
            }
            if (pos < input.length && isIdentStart(input.charCodeAt(pos))) {
                throw new FormulaCompileError('E_PARSE', `Invalid numeric segment at position ${segStart}.`);
            }
            segments.push(input.slice(segStart, pos));
        } else if (isIdentStart(code)) {
            const segStart = pos;
            while (pos < input.length && isIdentContinue(input.charCodeAt(pos))) {
                pos += 1;
            }
            const seg = input.slice(segStart, pos);
            if (!isSafeEngineKey(seg)) {
                throw new FormulaCompileError('E_PARSE', `Forbidden path segment [${seg}].`);
            }
            segments.push(seg);
        } else {
            throw new FormulaCompileError('E_PARSE', `Unexpected character [${ch}] in path at position ${pos}.`);
        }

        if (pos < input.length && input.charAt(pos) === '.') {
            pos += 1;
            continue;
        }
        break;
    }

    return {
        path: `${prefix}${segments.join('.')}`,
        nextPos: pos,
    };
}

function readDollarReference(input: string, start: number): { token: Token; nextPos: number } {
    const pos = start + 1;
    if (pos >= input.length) {
        throw new FormulaCompileError('E_PARSE', `Bare '$' at position ${start}.`);
    }

    if (input.charAt(pos) === '.') {
        const read = readPathTail(input, pos + 1, '$.');
        return { token: { type: 'ref', value: read.path, pos: start }, nextPos: read.nextPos };
    }

    if (isIdentStart(input.charCodeAt(pos))) {
        let end = pos;
        while (end < input.length && isIdentContinue(input.charCodeAt(end))) {
            end += 1;
        }
        const ident = input.slice(pos, end);
        if (!isSafeEngineKey(ident)) {
            throw new FormulaCompileError('E_PARSE', `Forbidden variable [$${ident}].`);
        }
        if (ident === 'index') {
            if (end < input.length && input.charAt(end) === '.') {
                throw new FormulaCompileError('E_PARSE', `'$index' cannot have property segments.`);
            }
            return { token: { type: 'ref', value: '$index', pos: start }, nextPos: end };
        }
        if (end < input.length && input.charAt(end) === '.') {
            const read = readPathTail(input, end + 1, `$${ident}.`);
            return { token: { type: 'ref', value: read.path, pos: start }, nextPos: read.nextPos };
        }
        return { token: { type: 'ref', value: `$${ident}`, pos: start }, nextPos: end };
    }

    throw new FormulaCompileError('E_PARSE', `Invalid '$' reference at position ${start}.`);
}

function readParentReference(input: string, start: number): { token: Token; nextPos: number } {
    let pos = start;
    let prefix = '';
    while (input.startsWith('../', pos)) {
        prefix += '../';
        pos += 3;
    }
    const read = readPathTail(input, pos, prefix);
    return { token: { type: 'ref', value: read.path, pos: start }, nextPos: read.nextPos };
}

function readIdentOrPath(input: string, start: number): { token: Token; nextPos: number } {
    let pos = start;
    while (pos < input.length && isIdentContinue(input.charCodeAt(pos))) {
        pos += 1;
    }
    const ident = input.slice(start, pos);

    if (pos < input.length && input.charAt(pos) === '.') {
        if (!isSafeEngineKey(ident)) {
            throw new FormulaCompileError('E_PARSE', `Forbidden path segment [${ident}].`);
        }
        const read = readPathTail(input, pos + 1, `${ident}.`);
        return { token: { type: 'ref', value: read.path, pos: start }, nextPos: read.nextPos };
    }

    let lookahead = pos;
    while (lookahead < input.length && isTWhitespace(input.charCodeAt(lookahead))) {
        lookahead += 1;
    }
    if (lookahead < input.length && input.charAt(lookahead) === '(') {
        return { token: { type: 'ident', value: ident, pos: start }, nextPos: pos };
    }

    if (ident === 'true') {
        return { token: { type: 'bool', value: true, pos: start }, nextPos: pos };
    }
    if (ident === 'false') {
        return { token: { type: 'bool', value: false, pos: start }, nextPos: pos };
    }
    if (ident === 'null') {
        return { token: { type: 'null', pos: start }, nextPos: pos };
    }

    if (!isSafeEngineKey(ident)) {
        throw new FormulaCompileError('E_PARSE', `Forbidden path segment [${ident}].`);
    }

    return { token: { type: 'ref', value: ident, pos: start }, nextPos: pos };
}

function tokenize(expression: string, maxLength: number): Token[] {
    if (codePointLength(expression) > maxLength) {
        throw new FormulaCompileError(
            'E_DEPTH',
            `Formula exceeds maximum length of ${maxLength} characters.`,
        );
    }

    const tokens: Token[] = [];
    let pos = 0;

    while (pos < expression.length) {
        const code = expression.charCodeAt(pos);
        if (isTWhitespace(code)) {
            pos += 1;
            continue;
        }

        const ch = expression.charAt(pos);

        if (ch === '(') {
            tokens.push({ type: 'lparen', pos });
            pos += 1;
            continue;
        }
        if (ch === ')') {
            tokens.push({ type: 'rparen', pos });
            pos += 1;
            continue;
        }
        if (ch === ',') {
            tokens.push({ type: 'comma', pos });
            pos += 1;
            continue;
        }

        if (pos + 1 < expression.length) {
            const pair = expression.slice(pos, pos + 2);
            if (TWO_CHAR_OPS.has(pair)) {
                tokens.push({ type: 'op', value: pair, pos });
                pos += 2;
                continue;
            }
        }

        if (ONE_CHAR_OPS.has(ch)) {
            tokens.push({ type: 'op', value: ch, pos });
            pos += 1;
            continue;
        }

        if (ch === "'" || ch === '"') {
            const read = readStringLiteral(expression, pos);
            tokens.push(read.token);
            pos = read.nextPos;
            continue;
        }

        if (isAsciiDigit(code)) {
            const read = readNumberLiteral(expression, pos);
            tokens.push(read.token);
            pos = read.nextPos;
            continue;
        }

        if (ch === '$') {
            const read = readDollarReference(expression, pos);
            tokens.push(read.token);
            pos = read.nextPos;
            continue;
        }

        if (expression.startsWith('../', pos)) {
            const read = readParentReference(expression, pos);
            tokens.push(read.token);
            pos = read.nextPos;
            continue;
        }

        if (isIdentStart(code)) {
            const read = readIdentOrPath(expression, pos);
            tokens.push(read.token);
            pos = read.nextPos;
            continue;
        }

        throw new FormulaCompileError(
            'E_PARSE',
            `Unexpected character [${ch}] at position ${pos}.`,
        );
    }

    if (tokens.length === 0) {
        throw new FormulaCompileError('E_PARSE', 'Formula expression cannot be empty.');
    }

    tokens.push({ type: 'eof', pos: expression.length });
    return tokens;
}

function pathHasWildcard(path: string): boolean {
    return path.split('.').includes('*');
}

function validateFieldLiteralPath(rawPath: string): void {
    if (rawPath === '') {
        throw new FormulaCompileError('E_PARSE', 'field() path cannot be empty.');
    }

    if (rawPath === '$index') {
        return;
    }

    if (rawPath.startsWith('$') && !rawPath.startsWith('$.')) {
        const dollarTail = rawPath.slice(1);
        if (dollarTail === '') {
            throw new FormulaCompileError('E_PARSE', `Invalid field() path [${rawPath}].`);
        }
        for (const seg of dollarTail.split('.')) {
            if (seg === '' || !isSafeEngineKey(seg) || !DOLLAR_PATH_SEGMENT_RE.test(seg)) {
                throw new FormulaCompileError('E_PARSE', `Invalid segment [${seg}] in field() path.`);
            }
        }
        return;
    }

    let remainder = rawPath;
    if (remainder.startsWith('$.')) {
        remainder = remainder.slice(2);
    } else {
        while (remainder.startsWith('../')) {
            remainder = remainder.slice(3);
        }
    }

    if (remainder === '') {
        throw new FormulaCompileError('E_PARSE', `Invalid field() path [${rawPath}].`);
    }

    const segments = remainder.split('.');
    for (const seg of segments) {
        if (seg === '' || !isSafeEngineKey(seg) || !FIELD_PATH_SEGMENT_RE.test(seg)) {
            throw new FormulaCompileError('E_PARSE', `Invalid segment [${seg}] in field() path.`);
        }
    }
}

function validateLookupRangeTable(name: string, table: LookupTableSpec): void {
    if (table.type !== 'ranges') {
        throw new FormulaCompileError(
            'E_TABLE_ORDER',
            `Lookup table [${name}] is not a ranges table.`,
        );
    }
    let prev: number | null = null;
    for (const entry of table.entries) {
        const bound = entry[0];
        if (typeof bound !== 'number' || !Number.isFinite(bound)) {
            throw new FormulaCompileError(
                'E_TABLE_ORDER',
                `Lookup range table [${name}] contains non-numeric bound.`,
            );
        }
        if (prev !== null && bound <= prev) {
            throw new FormulaCompileError(
                'E_TABLE_ORDER',
                `Lookup range table [${name}] bounds must be strictly ascending.`,
            );
        }
        prev = bound;
    }
}

interface ParserCtx {
    tokens: readonly Token[];
    cursor: number;
    maxDepth: number;
    options: ParseFormulaOptions;
    customSet: ReadonlySet<string>;
    serverOnlyFnSet: ReadonlySet<string>;
    serverOnlyNsSet: ReadonlySet<string>;
    serverOnlyTableSet: ReadonlySet<string>;
    knownRefSet: ReadonlySet<string> | null;
}

function peek(p: ParserCtx): Token {
    return p.tokens[p.cursor] ?? { type: 'eof', pos: 0 };
}

function matchOp(p: ParserCtx, ops: readonly FormulaBinaryOpV2[]): FormulaBinaryOpV2 | null {
    const tok = peek(p);
    if (tok.type !== 'op') {
        return null;
    }
    for (const op of ops) {
        if (tok.value === op) {
            p.cursor += 1;
            return op;
        }
    }
    return null;
}

function assertDepth(p: ParserCtx, depth: number): void {
    if (depth > p.maxDepth) {
        throw new FormulaCompileError(
            'E_DEPTH',
            `Formula parse depth exceeds maximum of ${p.maxDepth}.`,
        );
    }
}

function parseOr(p: ParserCtx, depth: number): FormulaAstV2 {
    assertDepth(p, depth);
    let left = parseAnd(p, depth);
    while (matchOp(p, ['||'] as const) !== null) {
        const right = parseAnd(p, depth);
        left = { type: 'binary', op: '||', left, right };
    }
    return left;
}

function parseAnd(p: ParserCtx, depth: number): FormulaAstV2 {
    let left = parseEquality(p, depth);
    while (matchOp(p, ['&&'] as const) !== null) {
        const right = parseEquality(p, depth);
        left = { type: 'binary', op: '&&', left, right };
    }
    return left;
}

function parseEquality(p: ParserCtx, depth: number): FormulaAstV2 {
    let left = parseRelational(p, depth);
    const op = matchOp(p, ['==', '!='] as const);
    if (op !== null) {
        const right = parseRelational(p, depth);
        // Non-associative per E10 §5.1.
        const nextTok = peek(p);
        if (nextTok.type === 'op' && (nextTok.value === '==' || nextTok.value === '!=')) {
            throw new FormulaCompileError(
                'E_PARSE',
                `Chained equality operator [${nextTok.value}] is not allowed.`,
            );
        }
        left = { type: 'binary', op, left, right };
    }
    return left;
}

function parseRelational(p: ParserCtx, depth: number): FormulaAstV2 {
    let left = parseAdditive(p, depth);
    const op = matchOp(p, ['<', '<=', '>', '>='] as const);
    if (op !== null) {
        const right = parseAdditive(p, depth);
        // Non-associative per E10 §5.1.
        const nextTok = peek(p);
        if (
            nextTok.type === 'op' &&
            (nextTok.value === '<' ||
                nextTok.value === '<=' ||
                nextTok.value === '>' ||
                nextTok.value === '>=')
        ) {
            throw new FormulaCompileError(
                'E_PARSE',
                `Chained relational operator [${nextTok.value}] is not allowed.`,
            );
        }
        left = { type: 'binary', op, left, right };
    }
    return left;
}

function parseAdditive(p: ParserCtx, depth: number): FormulaAstV2 {
    let left = parseTerm(p, depth);
    let op = matchOp(p, ['+', '-'] as const);
    while (op !== null) {
        const right = parseTerm(p, depth);
        left = { type: 'binary', op, left, right };
        op = matchOp(p, ['+', '-'] as const);
    }
    return left;
}

function parseTerm(p: ParserCtx, depth: number): FormulaAstV2 {
    let left = parseUnary(p, depth);
    let op = matchOp(p, ['*', '/', '%'] as const);
    while (op !== null) {
        const right = parseUnary(p, depth);
        left = { type: 'binary', op, left, right };
        op = matchOp(p, ['*', '/', '%'] as const);
    }
    return left;
}

function parseUnary(p: ParserCtx, depth: number): FormulaAstV2 {
    assertDepth(p, depth);
    const tok = peek(p);
    if (tok.type === 'op' && (tok.value === '!' || tok.value === '-')) {
        p.cursor += 1;
        const arg = parseUnary(p, depth + 1);
        return { type: 'unary', op: tok.value, arg };
    }
    return parsePrimary(p, depth);
}

function parsePrimary(p: ParserCtx, depth: number): FormulaAstV2 {
    assertDepth(p, depth);
    const tok = peek(p);

    if (tok.type === 'number') {
        p.cursor += 1;
        return { type: 'literal', value: tok.value };
    }

    if (tok.type === 'string') {
        p.cursor += 1;
        return { type: 'literal', value: tok.value };
    }

    if (tok.type === 'bool') {
        p.cursor += 1;
        return { type: 'literal', value: tok.value };
    }

    if (tok.type === 'null') {
        p.cursor += 1;
        return { type: 'literal', value: null };
    }

    if (tok.type === 'lparen') {
        p.cursor += 1;
        const expr = parseOr(p, depth + 1);
        const close = peek(p);
        if (close.type !== 'rparen') {
            throw new FormulaCompileError('E_PARSE', `Expected ')' at position ${close.pos}.`);
        }
        p.cursor += 1;
        return expr;
    }

    if (tok.type === 'ident') {
        p.cursor += 1;
        const open = peek(p);
        if (open.type !== 'lparen') {
            throw new FormulaCompileError(
                'E_PARSE',
                `Expected '(' after function name [${tok.value}].`,
            );
        }
        p.cursor += 1;

        const args: FormulaAstV2[] = [];
        if (peek(p).type !== 'rparen') {
            while (true) {
                args.push(parseOr(p, depth + 1));
                if (peek(p).type === 'comma') {
                    p.cursor += 1;
                    continue;
                }
                break;
            }
        }
        const close = peek(p);
        if (close.type !== 'rparen') {
            throw new FormulaCompileError('E_PARSE', `Expected ')' after arguments to [${tok.value}].`);
        }
        p.cursor += 1;

        return buildCallNode(p, tok.value, args);
    }

    if (tok.type === 'ref') {
        p.cursor += 1;
        validateReference(p, tok.value);
        return { type: 'ref', path: tok.value };
    }

    throw new FormulaCompileError('E_PARSE', `Unexpected token at position ${tok.pos}.`);
}

function validateReference(p: ParserCtx, path: string): void {
    if (
        p.options.inRowScope === false &&
        (path === '$index' || path.startsWith('$.') || path.startsWith('../'))
    ) {
        throw new FormulaCompileError(
            'E_SCOPE',
            `Row-scoped reference [${path}] is not allowed outside a repeater row scope.`,
        );
    }

    if (path.startsWith('$') && !path.startsWith('$.') && path !== '$index') {
        const dotIdx = path.indexOf('.');
        const ns = dotIdx >= 0 ? path.slice(1, dotIdx) : path.slice(1);
        if (p.serverOnlyNsSet.has(ns)) {
            throw new FormulaCompileError(
                'E_SERVER_ONLY',
                `Namespace [$${ns}.*] is server-only.`,
            );
        }
        if (p.knownRefSet !== null && (ns === 'context' || ns === 'user')) {
            if (path === '$user.authenticated') {
                return;
            }
            if (!p.knownRefSet.has(path)) {
                throw new FormulaCompileError(
                    'E_UNKNOWN_REFERENCE',
                    `Unknown reference [${path}].`,
                );
            }
        }
        return;
    }

    if (
        p.knownRefSet !== null &&
        path !== '$index' &&
        !path.startsWith('$.') &&
        !path.startsWith('../') &&
        !pathHasWildcard(path) &&
        !p.knownRefSet.has(path)
    ) {
        throw new FormulaCompileError(
            'E_UNKNOWN_REFERENCE',
            `Unknown reference [${path}].`,
        );
    }
}

function buildCallNode(p: ParserCtx, rawName: string, args: FormulaAstV2[]): FormulaAstV2 {
    const normalized = normalizeFunctionName(rawName);
    if (p.serverOnlyFnSet.has(normalized)) {
        throw new FormulaCompileError(
            'E_SERVER_ONLY',
            `Function [${rawName}] is server-only.`,
        );
    }

    const meta = resolveFunctionMeta(rawName);
    if (meta === undefined) {
        if (p.customSet.has(normalized)) {
            return { type: 'call', name: normalized, args };
        }
        throw new FormulaCompileError(
            'E_UNKNOWN_FUNCTION',
            `Unknown formula function [${rawName}].`,
        );
    }

    if (args.length < meta.minArgs || (meta.maxArgs !== null && args.length > meta.maxArgs)) {
        const expected =
            meta.maxArgs === null
                ? `at least ${meta.minArgs}`
                : meta.minArgs === meta.maxArgs
                  ? String(meta.minArgs)
                  : `${meta.minArgs}..${meta.maxArgs}`;
        throw new FormulaCompileError(
            'E_ARITY',
            `Function [${meta.canonical}] expects ${expected} argument(s), got ${args.length}.`,
        );
    }

    if (meta.canonical === 'field') {
        const arg0 = args[0];
        if (!arg0 || arg0.type !== 'literal' || typeof arg0.value !== 'string') {
            throw new FormulaCompileError(
                'E_PARSE',
                'field() requires a single string literal path argument.',
            );
        }
        validateFieldLiteralPath(arg0.value);
        validateReference(p, arg0.value);
        return { type: 'ref', path: arg0.value };
    }

    if (meta.canonical === 'lookup' || meta.canonical === 'lookup_range') {
        const tableArg = args[0];
        if (!tableArg || tableArg.type !== 'literal' || typeof tableArg.value !== 'string') {
            throw new FormulaCompileError(
                'E_PARSE',
                `${meta.canonical}() requires a string literal table name as its first argument.`,
            );
        }
        const tableName = tableArg.value;
        if (p.serverOnlyTableSet.has(tableName)) {
            throw new FormulaCompileError(
                'E_SERVER_ONLY',
                `Lookup table [${tableName}] is server-only.`,
            );
        }
        if (p.options.lookupTables !== undefined) {
            if (!Object.prototype.hasOwnProperty.call(p.options.lookupTables, tableName)) {
                throw new FormulaCompileError(
                    'E_UNKNOWN_TABLE',
                    `Unknown lookup table [${tableName}].`,
                );
            }
            const table = p.options.lookupTables[tableName];
            if (table === undefined) {
                throw new FormulaCompileError(
                    'E_UNKNOWN_TABLE',
                    `Unknown lookup table [${tableName}].`,
                );
            }
            if (meta.canonical === 'lookup_range') {
                validateLookupRangeTable(tableName, table);
            }
        }
    }

    if (meta.canonical === 'format_date' && args.length >= 2) {
        const patternArg = args[1];
        if (patternArg && patternArg.type === 'literal' && typeof patternArg.value === 'string') {
            if (!isValidDateFormatPattern(patternArg.value)) {
                throw new FormulaCompileError(
                    'E_FORMAT',
                    `Invalid date format pattern [${patternArg.value}].`,
                );
            }
        }
    }

    return { type: 'call', name: meta.canonical, args };
}

function validateWildcardContexts(node: FormulaAstV2, allowWildcard: boolean): void {
    switch (node.type) {
        case 'literal':
            return;
        case 'ref':
            if (pathHasWildcard(node.path) && !allowWildcard) {
                throw new FormulaCompileError(
                    'E_WILDCARD_CONTEXT',
                    `Wildcard path [${node.path}] is only allowed as a direct argument to aggregate/list functions.`,
                );
            }
            return;
        case 'unary':
            validateWildcardContexts(node.arg, false);
            return;
        case 'binary':
            validateWildcardContexts(node.left, false);
            validateWildcardContexts(node.right, false);
            return;
        case 'call': {
            const meta = resolveFunctionMeta(node.name);
            const childAllowed = meta !== undefined ? meta.allowsWildcard : false;
            for (const arg of node.args) {
                validateWildcardContexts(arg, childAllowed);
            }
            return;
        }
    }
}

/**
 * Parses an Engine v2 formula string using a hand-written recursive-descent parser
 * implementing the normative EBNF grammar in E10 §5.1. Zero eval / Function.
 */
export function parseFormula(
    expression: string,
    options: ParseFormulaOptions = {},
): FormulaAstV2 {
    const maxLength = options.maxLength ?? ENGINE_LIMITS.maxFormulaLength;
    const maxDepth = options.maxParseDepth ?? ENGINE_LIMITS.maxParseDepth;

    const tokens = tokenize(expression, maxLength);
    const knownRefSet: ReadonlySet<string> | null =
        options.knownReferences === undefined
            ? null
            : new Set<string>(options.knownReferences);

    const p: ParserCtx = {
        tokens,
        cursor: 0,
        maxDepth,
        options,
        customSet: new Set((options.customFunctions ?? []).map(normalizeFunctionName)),
        serverOnlyFnSet: new Set((options.serverOnlyFunctions ?? []).map(normalizeFunctionName)),
        serverOnlyNsSet: new Set([
            ...SERVER_ONLY_DEFAULT_NAMESPACES,
            ...(options.serverOnlyNamespaces ?? []),
        ]),
        serverOnlyTableSet: new Set(options.serverOnlyTables ?? []),
        knownRefSet,
    };

    const ast = parseOr(p, 1);
    const endTok = peek(p);
    if (endTok.type !== 'eof') {
        throw new FormulaCompileError(
            'E_PARSE',
            `Unexpected trailing token at position ${endTok.pos}.`,
        );
    }

    validateWildcardContexts(ast, options.allowWildcardTopLevel === true);
    return ast;
}

/**
 * Collects all field/variable template paths referenced by a formula string or AST.
 */
export function collectFormulaDependencies(input: string | FormulaAstV2): string[] {
    const ast = typeof input === 'string' ? parseFormula(input) : input;
    const deps = new Set<string>();

    const walk = (node: FormulaAstV2): void => {
        switch (node.type) {
            case 'literal':
                return;
            case 'ref':
                if (node.path !== '$index') {
                    deps.add(node.path);
                }
                return;
            case 'unary':
                walk(node.arg);
                return;
            case 'binary':
                walk(node.left);
                walk(node.right);
                return;
            case 'call':
                for (const arg of node.args) {
                    walk(arg);
                }
                return;
        }
    };

    walk(ast);
    return Array.from(deps);
}
