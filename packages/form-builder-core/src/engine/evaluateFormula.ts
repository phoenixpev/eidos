import type {
    EngineValue,
    EvaluateFormulaV2Options,
    EvaluationContext,
    FormulaAstV2,
    RepeaterRowScope,
} from '../types';
import {
    isEmptyValue,
    isEvaluationContext,
    toEvaluationScope,
    valuesEqual,
} from './evaluateCondition';
import { evaluateFormulaAst, evaluateFormulaV2 } from './formula';
import { getByPath, getWildcardByPath, isSafeKey } from './path';

export const MAX_EXPRESSION_LENGTH = 2048;
export const MAX_AST_DEPTH = 32;
export const MAX_FUNCTION_ARGS = 32;
export const MAX_WILDCARD_ITEMS = 10000;
export const MAX_CONCAT_LENGTH = 16384;
export const MAX_CASCADE_PASSES = 10;

const MAX_ADD_DAYS = 365000;
const MS_PER_DAY = 86_400_000;

export type FormulaBinaryOp =
    | '+'
    | '-'
    | '*'
    | '/'
    | '%'
    | '=='
    | '!='
    | '<'
    | '<='
    | '>'
    | '>='
    | '&&'
    | '||';

export type FormulaUnaryOp = '-' | '+' | '!';

export type FormulaAst =
    | { type: 'literal'; value: number | string | boolean | null }
    | { type: 'ref'; path: string }
    | { type: 'var'; name: string }
    | { type: 'unary'; op: FormulaUnaryOp; arg: FormulaAst }
    | { type: 'binary'; op: FormulaBinaryOp; left: FormulaAst; right: FormulaAst }
    | { type: 'call'; fn: string; args: FormulaAst[] };

export interface FormulaDependencies {
    fields: string[];
    variables: string[];
}

export type FormulaErrorCode =
    | 'formula_empty'
    | 'formula_too_long'
    | 'formula_depth_exceeded'
    | 'unknown_function'
    | 'invalid_arity'
    | 'invalid_path'
    | 'syntax_error'
    | 'invalid_ast';

export interface EvaluateFormulaOptions {
    rowScope?: RepeaterRowScope | null;
    variables?: Record<string, unknown>;
    today?: string | null;
    version?: 1 | 2;
    context?: EvaluationContext;
    customFunctions?: EvaluateFormulaV2Options['customFunctions'];
    maxWildcardItems?: number;
    onError?: EvaluateFormulaV2Options['onError'];
}

export class FormulaError extends Error {
    public readonly code: FormulaErrorCode;
    public readonly context: Record<string, unknown>;

    constructor(
        message: string,
        code: FormulaErrorCode,
        context: Record<string, unknown> = {},
    ) {
        super(message);
        this.name = 'FormulaError';
        this.code = code;
        this.context = context;
        Object.setPrototypeOf(this, new.target.prototype);
    }
}

interface ArityBounds {
    readonly min: number;
    readonly max: number;
}

const FUNCTION_ARITIES: ReadonlyMap<string, ArityBounds> = new Map<string, ArityBounds>([
    ['round', { min: 1, max: 2 }],
    ['floor', { min: 1, max: 1 }],
    ['ceil', { min: 1, max: 1 }],
    ['abs', { min: 1, max: 1 }],
    ['min', { min: 1, max: MAX_FUNCTION_ARGS }],
    ['max', { min: 1, max: MAX_FUNCTION_ARGS }],
    ['clamp', { min: 3, max: 3 }],
    ['sum', { min: 1, max: MAX_FUNCTION_ARGS }],
    ['avg', { min: 1, max: MAX_FUNCTION_ARGS }],
    ['count', { min: 1, max: 1 }],
    ['countfilled', { min: 1, max: MAX_FUNCTION_ARGS }],
    ['iif', { min: 3, max: 3 }],
    ['coalesce', { min: 1, max: MAX_FUNCTION_ARGS }],
    ['ifempty', { min: 2, max: 2 }],
    ['today', { min: 0, max: 0 }],
    ['adddays', { min: 2, max: 2 }],
    ['diffdays', { min: 2, max: 2 }],
    ['concat', { min: 1, max: MAX_FUNCTION_ARGS }],
    ['lower', { min: 1, max: 1 }],
    ['upper', { min: 1, max: 1 }],
    ['len', { min: 1, max: 1 }],
]);

const TWO_CHAR_OPS = new Set<string>(['==', '!=', '<=', '>=', '&&', '||']);
const ONE_CHAR_OPS = new Set<string>(['+', '-', '*', '/', '%', '<', '>', '!']);
const UNARY_OPS = new Set<FormulaUnaryOp>(['-', '+', '!']);

const SEGMENT_PATTERN = '(?:[A-Za-z_][A-Za-z0-9_]*|[0-9]+|\\*)';
const SEGMENTS_PATTERN = `${SEGMENT_PATTERN}(?:\\.${SEGMENT_PATTERN})*`;
const RELATIVE_REMAINDER_RE = new RegExp(`^${SEGMENTS_PATTERN}$`);
const ROOT_PATH_RE = new RegExp(`^[A-Za-z_][A-Za-z0-9_]*(?:\\.${SEGMENT_PATTERN})*$`);
const VARIABLE_NAME_RE = /^[A-Za-z_][A-Za-z0-9_]*$/;
const NUMERIC_STRING_RE = /^[+-]?(?:\d+\.?\d*|\.\d+)$/;
const ISO_DATE_STRICT_RE = /^(\d{4})-(\d{2})-(\d{2})$/;
const ISO_DATE_PREFIX_RE = /^(\d{4})-(\d{2})-(\d{2})/;

function utf8ByteLength(input: string): number {
    let bytes = 0;
    for (let i = 0; i < input.length; i += 1) {
        const code = input.charCodeAt(i);
        if (code < 0x80) {
            bytes += 1;
        } else if (code < 0x800) {
            bytes += 2;
        } else if (code >= 0xd800 && code <= 0xdbff) {
            const next = input.charCodeAt(i + 1);
            if (next >= 0xdc00 && next <= 0xdfff) {
                bytes += 4;
                i += 1;
            } else {
                // Lone high surrogate encodes as U+FFFD (3 bytes).
                bytes += 3;
            }
        } else {
            bytes += 3;
        }
    }
    return bytes;
}

type Token =
    | { type: 'number'; value: number; pos: number }
    | { type: 'string'; value: string; pos: number }
    | { type: 'bool'; value: boolean; pos: number }
    | { type: 'null'; value: null; pos: number }
    | { type: 'var'; value: string; pos: number }
    | { type: 'path'; value: string; pos: number }
    | { type: 'ident'; value: string; pos: number }
    | { type: 'op'; value: string; pos: number }
    | { type: 'lparen'; value: '('; pos: number }
    | { type: 'rparen'; value: ')'; pos: number }
    | { type: 'comma'; value: ','; pos: number }
    | { type: 'eof'; value: null; pos: number };

interface ParserState {
    readonly tokens: readonly Token[];
    cursor: number;
}

function normalizeZero(value: number): number {
    return value === 0 ? 0 : value;
}

function isWhitespace(ch: string): boolean {
    return ch === ' ' || ch === '\t' || ch === '\r' || ch === '\n';
}

function isDigit(ch: string): boolean {
    return ch >= '0' && ch <= '9';
}

function isIdentStart(ch: string): boolean {
    return (ch >= 'A' && ch <= 'Z') || (ch >= 'a' && ch <= 'z') || ch === '_';
}

function isIdentContinue(ch: string): boolean {
    return isIdentStart(ch) || isDigit(ch);
}

function assertDepth(depth: number): void {
    if (depth > MAX_AST_DEPTH) {
        throw new FormulaError(
            `Formula exceeds maximum nesting depth of ${MAX_AST_DEPTH}.`,
            'formula_depth_exceeded',
            { maxDepth: MAX_AST_DEPTH },
        );
    }
}

function validatePath(path: string): void {
    if (path === '') {
        throw new FormulaError('Invalid formula path []: Path cannot be empty.', 'invalid_path', {
            path,
        });
    }

    let remainder: string;
    if (path.startsWith('$.')) {
        remainder = path.slice(2);
        if (!RELATIVE_REMAINDER_RE.test(remainder)) {
            throw new FormulaError(`Invalid formula path [${path}].`, 'invalid_path', { path });
        }
    } else if (path.startsWith('../')) {
        remainder = path;
        while (remainder.startsWith('../')) {
            remainder = remainder.slice(3);
        }
        if (!RELATIVE_REMAINDER_RE.test(remainder)) {
            throw new FormulaError(`Invalid formula path [${path}].`, 'invalid_path', { path });
        }
    } else {
        if (!ROOT_PATH_RE.test(path)) {
            throw new FormulaError(`Invalid formula path [${path}].`, 'invalid_path', { path });
        }
        remainder = path;
    }

    for (const segment of remainder.split('.')) {
        if (!isSafeKey(segment)) {
            throw new FormulaError(
                `Invalid formula path [${path}]: Forbidden path segment [${segment}].`,
                'invalid_path',
                { path },
            );
        }
    }
}

function validateVariableName(name: string): void {
    if (!VARIABLE_NAME_RE.test(name)) {
        throw new FormulaError(
            `Invalid formula path [$${name}]: Invalid variable identifier.`,
            'invalid_path',
            { path: `$${name}` },
        );
    }
}

function validateFunctionCall(fn: string, argCount: number): void {
    const bounds = FUNCTION_ARITIES.get(fn);
    if (!bounds) {
        throw new FormulaError(
            `Unknown or disallowed formula function [${fn}].`,
            'unknown_function',
            { function: fn },
        );
    }

    if (argCount > MAX_FUNCTION_ARGS || argCount < bounds.min || argCount > bounds.max) {
        const expected =
            bounds.min === bounds.max ? String(bounds.min) : `${bounds.min}..${bounds.max}`;
        throw new FormulaError(
            `Formula function [${fn}] expects ${expected} argument(s), got ${argCount}.`,
            'invalid_arity',
            { function: fn, expected, actual: argCount },
        );
    }
}

function getAstDepth(node: FormulaAst): number {
    switch (node.type) {
        case 'literal':
        case 'ref':
        case 'var':
            return 1;
        case 'unary':
            return 1 + getAstDepth(node.arg);
        case 'binary':
            return 1 + Math.max(getAstDepth(node.left), getAstDepth(node.right));
        case 'call': {
            if (node.args.length === 0) {
                return 1;
            }
            let maxChild = 0;
            for (const arg of node.args) {
                const childDepth = getAstDepth(arg);
                if (childDepth > maxChild) {
                    maxChild = childDepth;
                }
            }
            return 1 + maxChild;
        }
    }
}

function readStringToken(expression: string, startPos: number): { token: Token; nextPos: number } {
    const length = expression.length;
    const quote = expression.charAt(startPos);
    let pos = startPos + 1;
    let result = '';

    while (pos < length) {
        const ch = expression.charAt(pos);
        pos += 1;

        if (ch === quote) {
            return {
                token: { type: 'string', value: result, pos: startPos },
                nextPos: pos,
            };
        }

        if (ch === '\\') {
            if (pos >= length) {
                throw new FormulaError(
                    'Unterminated escape sequence in string literal.',
                    'syntax_error',
                    { position: pos - 1 },
                );
            }
            const escaped = expression.charAt(pos);
            pos += 1;

            switch (escaped) {
                case '\\':
                    result += '\\';
                    break;
                case "'":
                    result += "'";
                    break;
                case '"':
                    result += '"';
                    break;
                case 'n':
                    result += '\n';
                    break;
                case 't':
                    result += '\t';
                    break;
                case 'r':
                    result += '\r';
                    break;
                default:
                    throw new FormulaError(
                        `Invalid escape sequence [\\${escaped}] at position ${pos - 2}.`,
                        'syntax_error',
                        { position: pos - 2 },
                    );
            }
            continue;
        }

        result += ch;
    }

    throw new FormulaError('Unterminated string literal.', 'syntax_error', {
        position: startPos,
    });
}

function readNumberToken(expression: string, startPos: number): { token: Token; nextPos: number } {
    const length = expression.length;
    let pos = startPos;

    while (pos < length && isDigit(expression.charAt(pos))) {
        pos += 1;
    }

    if (pos < length && expression.charAt(pos) === '.') {
        if (pos + 1 >= length || !isDigit(expression.charAt(pos + 1))) {
            throw new FormulaError(
                `Invalid numeric literal at position ${startPos}.`,
                'syntax_error',
                { position: startPos },
            );
        }
        pos += 1;
        while (pos < length && isDigit(expression.charAt(pos))) {
            pos += 1;
        }
    }

    if (
        pos < length &&
        (isIdentStart(expression.charAt(pos)) || expression.charAt(pos) === '.')
    ) {
        throw new FormulaError(
            `Invalid numeric literal at position ${startPos}.`,
            'syntax_error',
            { position: startPos },
        );
    }

    const raw = expression.slice(startPos, pos);
    const num = Number(raw);
    if (!Number.isFinite(num)) {
        throw new FormulaError(
            `Numeric literal [${raw}] is out of range.`,
            'syntax_error',
            { position: startPos },
        );
    }

    return {
        token: { type: 'number', value: normalizeZero(num), pos: startPos },
        nextPos: pos,
    };
}

function readPathSegments(
    expression: string,
    startPos: number,
    prefix: string,
): { path: string; nextPos: number } {
    const length = expression.length;
    let pos = startPos;
    const segments: string[] = [];

    while (true) {
        const partial = `${prefix}${segments.join('.')}`;

        if (pos >= length) {
            throw new FormulaError(
                `Invalid formula path [${partial}]: Expected path segment.`,
                'invalid_path',
                { path: partial },
            );
        }

        const ch = expression.charAt(pos);

        if (ch === '*') {
            pos += 1;
            if (pos < length && isIdentContinue(expression.charAt(pos))) {
                const invalidPath = `${partial}.*`;
                throw new FormulaError(
                    `Invalid formula path [${invalidPath}]: Wildcard segment cannot have trailing characters.`,
                    'invalid_path',
                    { path: invalidPath },
                );
            }
            segments.push('*');
        } else if (isDigit(ch)) {
            const segStart = pos;
            while (pos < length && isDigit(expression.charAt(pos))) {
                pos += 1;
            }
            if (pos < length && isIdentStart(expression.charAt(pos))) {
                const invalidPath = `${partial}${expression.slice(segStart, pos)}`;
                throw new FormulaError(
                    `Invalid formula path [${invalidPath}]: Numeric path segment cannot be followed by identifier characters.`,
                    'invalid_path',
                    { path: invalidPath },
                );
            }
            segments.push(expression.slice(segStart, pos));
        } else if (isIdentStart(ch)) {
            const segStart = pos;
            while (pos < length && isIdentContinue(expression.charAt(pos))) {
                pos += 1;
            }
            const segment = expression.slice(segStart, pos);
            if (!isSafeKey(segment)) {
                const invalidPath = `${prefix}${[...segments, segment].join('.')}`;
                throw new FormulaError(
                    `Invalid formula path [${invalidPath}]: Forbidden path segment [${segment}].`,
                    'invalid_path',
                    { path: invalidPath },
                );
            }
            segments.push(segment);
        } else {
            throw new FormulaError(
                `Invalid formula path [${partial}]: Invalid character [${ch}] in path.`,
                'invalid_path',
                { path: partial },
            );
        }

        if (pos < length && expression.charAt(pos) === '.') {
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

function readDollarToken(expression: string, startPos: number): { token: Token; nextPos: number } {
    const length = expression.length;
    const pos = startPos + 1;

    if (pos >= length) {
        throw new FormulaError(
            'Invalid formula path [$]: Bare [$] is not a valid path or variable.',
            'invalid_path',
            { path: '$' },
        );
    }

    const nextCh = expression.charAt(pos);

    if (nextCh === '.') {
        const read = readPathSegments(expression, pos + 1, '$.');
        return {
            token: { type: 'path', value: read.path, pos: startPos },
            nextPos: read.nextPos,
        };
    }

    if (isIdentStart(nextCh)) {
        let endPos = pos;
        while (endPos < length && isIdentContinue(expression.charAt(endPos))) {
            endPos += 1;
        }
        return {
            token: { type: 'var', value: expression.slice(pos, endPos), pos: startPos },
            nextPos: endPos,
        };
    }

    const invalid = `$${nextCh}`;
    throw new FormulaError(
        `Invalid formula path [${invalid}]: Invalid [$] reference.`,
        'invalid_path',
        { path: invalid },
    );
}

function readParentPathToken(
    expression: string,
    startPos: number,
): { token: Token; nextPos: number } {
    const length = expression.length;
    let pos = startPos;
    let prefix = '';

    while (pos + 2 < length && expression.slice(pos, pos + 3) === '../') {
        prefix += '../';
        pos += 3;
    }

    const read = readPathSegments(expression, pos, prefix);
    return {
        token: { type: 'path', value: read.path, pos: startPos },
        nextPos: read.nextPos,
    };
}

function readIdentifierToken(
    expression: string,
    startPos: number,
): { token: Token; nextPos: number } {
    const length = expression.length;
    let pos = startPos;

    while (pos < length && isIdentContinue(expression.charAt(pos))) {
        pos += 1;
    }

    const ident = expression.slice(startPos, pos);

    // Dot immediately following identifier -> root FIELD_PATH (overrides keywords like `true.flag`).
    if (pos < length && expression.charAt(pos) === '.') {
        if (!isSafeKey(ident)) {
            throw new FormulaError(
                `Invalid formula path [${ident}]: Forbidden path segment [${ident}].`,
                'invalid_path',
                { path: ident },
            );
        }
        const read = readPathSegments(expression, pos + 1, `${ident}.`);
        return {
            token: { type: 'path', value: read.path, pos: startPos },
            nextPos: read.nextPos,
        };
    }

    // '(' following identifier (ignoring whitespace) -> function call (overrides keywords like `true()`).
    let lookahead = pos;
    while (lookahead < length && isWhitespace(expression.charAt(lookahead))) {
        lookahead += 1;
    }
    if (lookahead < length && expression.charAt(lookahead) === '(') {
        return {
            token: { type: 'ident', value: ident, pos: startPos },
            nextPos: pos,
        };
    }

    if (ident === 'true') {
        return { token: { type: 'bool', value: true, pos: startPos }, nextPos: pos };
    }
    if (ident === 'false') {
        return { token: { type: 'bool', value: false, pos: startPos }, nextPos: pos };
    }
    if (ident === 'null') {
        return { token: { type: 'null', value: null, pos: startPos }, nextPos: pos };
    }

    if (!isSafeKey(ident)) {
        throw new FormulaError(
            `Invalid formula path [${ident}]: Forbidden path segment [${ident}].`,
            'invalid_path',
            { path: ident },
        );
    }

    return {
        token: { type: 'path', value: ident, pos: startPos },
        nextPos: pos,
    };
}

function tokenize(expression: string): Token[] {
    if (utf8ByteLength(expression) > MAX_EXPRESSION_LENGTH) {
        throw new FormulaError(
            `Formula expression exceeds maximum length of ${MAX_EXPRESSION_LENGTH} UTF-8 bytes.`,
            'formula_too_long',
            { maxLength: MAX_EXPRESSION_LENGTH },
        );
    }

    if (expression.trim() === '') {
        throw new FormulaError('Formula expression cannot be empty.', 'formula_empty');
    }

    const tokens: Token[] = [];
    const length = expression.length;
    let pos = 0;

    while (pos < length) {
        const ch = expression.charAt(pos);

        if (isWhitespace(ch)) {
            pos += 1;
            continue;
        }

        if (ch === '(') {
            tokens.push({ type: 'lparen', value: '(', pos });
            pos += 1;
            continue;
        }

        if (ch === ')') {
            tokens.push({ type: 'rparen', value: ')', pos });
            pos += 1;
            continue;
        }

        if (ch === ',') {
            tokens.push({ type: 'comma', value: ',', pos });
            pos += 1;
            continue;
        }

        if (pos + 1 < length) {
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

        if (ch === '"' || ch === "'") {
            const read = readStringToken(expression, pos);
            tokens.push(read.token);
            pos = read.nextPos;
            continue;
        }

        if (isDigit(ch)) {
            const read = readNumberToken(expression, pos);
            tokens.push(read.token);
            pos = read.nextPos;
            continue;
        }

        if (ch === '$') {
            const read = readDollarToken(expression, pos);
            tokens.push(read.token);
            pos = read.nextPos;
            continue;
        }

        if (ch === '.' && expression.slice(pos, pos + 3) === '../') {
            const read = readParentPathToken(expression, pos);
            tokens.push(read.token);
            pos = read.nextPos;
            continue;
        }

        if (isIdentStart(ch)) {
            const read = readIdentifierToken(expression, pos);
            tokens.push(read.token);
            pos = read.nextPos;
            continue;
        }

        throw new FormulaError(
            `Unexpected character [${ch}] at position ${pos}.`,
            'syntax_error',
            { position: pos },
        );
    }

    tokens.push({ type: 'eof', value: null, pos: length });
    return tokens;
}

function peekToken(state: ParserState): Token {
    const token = state.tokens[state.cursor];
    if (!token) {
        const last = state.tokens[state.tokens.length - 1];
        return last ?? { type: 'eof', value: null, pos: 0 };
    }
    return token;
}

function matchOp<T extends string>(state: ParserState, allowed: readonly T[]): T | null {
    const token = peekToken(state);
    if (token.type !== 'op') {
        return null;
    }
    for (const op of allowed) {
        if (token.value === op) {
            state.cursor += 1;
            return op;
        }
    }
    return null;
}

function parseOr(state: ParserState, depth: number): FormulaAst {
    assertDepth(depth);
    let left = parseAnd(state, depth);

    while (matchOp(state, ['||'] as const) !== null) {
        const right = parseAnd(state, depth);
        left = { type: 'binary', op: '||', left, right };
    }

    return left;
}

function parseAnd(state: ParserState, depth: number): FormulaAst {
    let left = parseEquality(state, depth);

    while (matchOp(state, ['&&'] as const) !== null) {
        const right = parseEquality(state, depth);
        left = { type: 'binary', op: '&&', left, right };
    }

    return left;
}

function parseEquality(state: ParserState, depth: number): FormulaAst {
    let left = parseComparison(state, depth);

    let op = matchOp(state, ['==', '!='] as const);
    while (op !== null) {
        const right = parseComparison(state, depth);
        left = { type: 'binary', op, left, right };
        op = matchOp(state, ['==', '!='] as const);
    }

    return left;
}

function parseComparison(state: ParserState, depth: number): FormulaAst {
    let left = parseAdditive(state, depth);

    let op = matchOp(state, ['<', '<=', '>', '>='] as const);
    while (op !== null) {
        const right = parseAdditive(state, depth);
        left = { type: 'binary', op, left, right };
        op = matchOp(state, ['<', '<=', '>', '>='] as const);
    }

    return left;
}

function parseAdditive(state: ParserState, depth: number): FormulaAst {
    let left = parseMultiplicative(state, depth);

    let op = matchOp(state, ['+', '-'] as const);
    while (op !== null) {
        const right = parseMultiplicative(state, depth);
        left = { type: 'binary', op, left, right };
        op = matchOp(state, ['+', '-'] as const);
    }

    return left;
}

function parseMultiplicative(state: ParserState, depth: number): FormulaAst {
    let left = parseUnary(state, depth);

    let op = matchOp(state, ['*', '/', '%'] as const);
    while (op !== null) {
        const right = parseUnary(state, depth);
        left = { type: 'binary', op, left, right };
        op = matchOp(state, ['*', '/', '%'] as const);
    }

    return left;
}

function parseUnary(state: ParserState, depth: number): FormulaAst {
    assertDepth(depth);

    const op = matchOp(state, ['-', '+', '!'] as const);
    if (op !== null) {
        const arg = parseUnary(state, depth + 1);
        return { type: 'unary', op, arg };
    }

    return parsePrimary(state, depth);
}

function parseFunctionCall(state: ParserState, depth: number): FormulaAst {
    const identToken = peekToken(state);
    if (identToken.type !== 'ident') {
        throw new FormulaError(
            `Expected function name at position ${identToken.pos}.`,
            'syntax_error',
            { position: identToken.pos },
        );
    }
    state.cursor += 1;
    const canonicalFn = identToken.value.toLowerCase();

    const openParen = peekToken(state);
    if (openParen.type !== 'lparen') {
        throw new FormulaError(
            `Expected '(' after function name [${identToken.value}] at position ${openParen.pos}.`,
            'syntax_error',
            { position: openParen.pos },
        );
    }
    state.cursor += 1;

    const bounds = FUNCTION_ARITIES.get(canonicalFn);
    if (!bounds) {
        throw new FormulaError(
            `Unknown or disallowed formula function [${canonicalFn}].`,
            'unknown_function',
            { function: canonicalFn },
        );
    }

    const args: FormulaAst[] = [];
    if (peekToken(state).type !== 'rparen') {
        while (true) {
            args.push(parseOr(state, depth + 1));

            if (args.length > MAX_FUNCTION_ARGS) {
                const expected =
                    bounds.min === bounds.max
                        ? String(bounds.min)
                        : `${bounds.min}..${bounds.max}`;
                throw new FormulaError(
                    `Formula function [${canonicalFn}] expects ${expected} argument(s), got ${args.length}.`,
                    'invalid_arity',
                    { function: canonicalFn, expected, actual: args.length },
                );
            }

            if (peekToken(state).type === 'comma') {
                state.cursor += 1;
                continue;
            }

            break;
        }
    }

    const closing = peekToken(state);
    if (closing.type !== 'rparen') {
        throw new FormulaError(
            `Expected ')' to close function [${identToken.value}] at position ${closing.pos}.`,
            'syntax_error',
            { position: closing.pos },
        );
    }
    state.cursor += 1;

    validateFunctionCall(canonicalFn, args.length);
    return { type: 'call', fn: canonicalFn, args };
}

function parsePrimary(state: ParserState, depth: number): FormulaAst {
    const token = peekToken(state);

    switch (token.type) {
        case 'number':
        case 'string':
        case 'bool':
        case 'null':
            state.cursor += 1;
            return { type: 'literal', value: token.value };

        case 'var':
            state.cursor += 1;
            validateVariableName(token.value);
            return { type: 'var', name: token.value };

        case 'path':
            state.cursor += 1;
            validatePath(token.value);
            return { type: 'ref', path: token.value };

        case 'ident':
            return parseFunctionCall(state, depth);

        case 'lparen': {
            state.cursor += 1;
            const expr = parseOr(state, depth + 1);
            const closing = peekToken(state);
            if (closing.type !== 'rparen') {
                throw new FormulaError(
                    `Expected closing parenthesis at position ${closing.pos}.`,
                    'syntax_error',
                    { position: closing.pos },
                );
            }
            state.cursor += 1;
            return expr;
        }

        default:
            throw new FormulaError(
                `Unexpected token at position ${token.pos}.`,
                'syntax_error',
                { position: token.pos },
            );
    }
}

/**
 * Parses a formula expression string into a canonical JSON `FormulaAst`.
 * Parity-locked with PHP `Eidos\Forms\Formulas\FormulaLexer` and `FormulaParser`.
 */
export function parseFormula(expression: string): FormulaAst {
    const tokens = tokenize(expression);
    const state: ParserState = { tokens, cursor: 0 };

    const ast = parseOr(state, 1);

    const trailing = peekToken(state);
    if (trailing.type !== 'eof') {
        throw new FormulaError(
            `Unexpected token at position ${trailing.pos}.`,
            'syntax_error',
            { position: trailing.pos },
        );
    }

    if (getAstDepth(ast) > MAX_AST_DEPTH) {
        throw new FormulaError(
            `Formula exceeds maximum nesting depth of ${MAX_AST_DEPTH}.`,
            'formula_depth_exceeded',
            { maxDepth: MAX_AST_DEPTH },
        );
    }

    return ast;
}

/**
 * Extracts deduplicated field paths and computed variable names (without leading `$`).
 */
export function collectFormulaDependencies(ast: FormulaAst): FormulaDependencies {
    const fields: string[] = [];
    const seenFields = new Set<string>();
    const variables: string[] = [];
    const seenVariables = new Set<string>();

    const walk = (node: FormulaAst): void => {
        switch (node.type) {
            case 'literal':
                return;
            case 'ref':
                if (node.path && !seenFields.has(node.path)) {
                    seenFields.add(node.path);
                    fields.push(node.path);
                }
                return;
            case 'var':
                if (node.name && !seenVariables.has(node.name)) {
                    seenVariables.add(node.name);
                    variables.push(node.name);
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
    return { fields, variables };
}

function toNumber(value: unknown): number | null {
    if (typeof value === 'number') {
        return Number.isFinite(value) ? normalizeZero(value) : null;
    }

    if (typeof value === 'string') {
        const trimmed = value.trim();
        if (trimmed === '' || !NUMERIC_STRING_RE.test(trimmed)) {
            return null;
        }
        const parsed = Number(trimmed);
        return Number.isFinite(parsed) ? normalizeZero(parsed) : null;
    }

    return null;
}

function toBool(value: unknown): boolean {
    if (value === null || value === undefined || value === false || value === '') {
        return false;
    }

    if (Array.isArray(value)) {
        return value.length > 0;
    }

    if (typeof value === 'number') {
        return Number.isFinite(value) && value !== 0;
    }

    return true;
}

function parseIsoDate(
    value: unknown,
    allowPrefix: boolean,
): { year: number; month: number; day: number } | null {
    if (typeof value !== 'string') {
        return null;
    }

    const pattern = allowPrefix ? ISO_DATE_PREFIX_RE : ISO_DATE_STRICT_RE;
    const match = pattern.exec(value);
    if (!match || match[1] === undefined || match[2] === undefined || match[3] === undefined) {
        return null;
    }

    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);

    if (year < 1 || month < 1 || month > 12 || day < 1 || day > 31) {
        return null;
    }

    const dt = new Date(0);
    dt.setUTCFullYear(year, month - 1, day);
    dt.setUTCHours(0, 0, 0, 0);

    if (
        dt.getUTCFullYear() !== year ||
        dt.getUTCMonth() + 1 !== month ||
        dt.getUTCDate() !== day
    ) {
        return null;
    }

    return { year, month, day };
}

function formatUtcDate(date: Date): string {
    const year = String(date.getUTCFullYear()).padStart(4, '0');
    const month = String(date.getUTCMonth() + 1).padStart(2, '0');
    const day = String(date.getUTCDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

function compareOrdered(left: unknown, right: unknown): number | null {
    const numA = toNumber(left);
    const numB = toNumber(right);

    if (numA !== null && numB !== null) {
        return numA < numB ? -1 : numA > numB ? 1 : 0;
    }

    if (
        typeof left === 'string' &&
        typeof right === 'string' &&
        parseIsoDate(left, false) !== null &&
        parseIsoDate(right, false) !== null
    ) {
        return left < right ? -1 : left > right ? 1 : 0;
    }

    return null;
}

function collectNumbers(args: unknown[]): number[] {
    const numbers: number[] = [];

    for (const arg of args) {
        if (Array.isArray(arg)) {
            for (const item of arg) {
                const num = toNumber(item);
                if (num !== null) {
                    numbers.push(num);
                }
            }
        } else {
            const num = toNumber(arg);
            if (num !== null) {
                numbers.push(num);
            }
        }
    }

    return numbers;
}

function fnRound(args: unknown[]): number | null {
    const n = toNumber(args[0]);
    if (n === null) {
        return null;
    }

    let precision = 0;
    if (args.length >= 2) {
        const p = toNumber(args[1]);
        if (p === null || Math.floor(p) !== p || p < 0 || p > 10) {
            return null;
        }
        precision = p;
    }

    if (n === 0) {
        return 0;
    }

    const absN = Math.abs(n);
    const absStr = String(absN);
    let rounded: number;

    if (absStr.includes('e') || absStr.includes('E')) {
        if (absN >= 1e21) {
            rounded = n;
        } else {
            const factor = 10 ** precision;
            rounded = Math.sign(n) * (Math.round(absN * factor) / factor);
        }
    } else {
        const shifted = Number(`${absStr}e+${precision}`);
        const roundedInt = Math.round(shifted);
        const roundedIntStr = String(roundedInt);
        rounded =
            roundedIntStr.includes('e') || roundedIntStr.includes('E')
                ? Math.sign(n) * (roundedInt / 10 ** precision)
                : Math.sign(n) * Number(`${roundedIntStr}e-${precision}`);
    }

    return Number.isFinite(rounded) ? normalizeZero(rounded) : null;
}

function fnUnaryMath(value: unknown, op: (n: number) => number): number | null {
    const n = toNumber(value);
    if (n === null) {
        return null;
    }
    const result = op(n);
    return Number.isFinite(result) ? normalizeZero(result) : null;
}

function fnMin(args: unknown[]): number | null {
    const numbers = collectNumbers(args);
    const first = numbers[0];
    if (first === undefined) {
        return null;
    }
    let best = first;
    for (let i = 1; i < numbers.length; i += 1) {
        const candidate = numbers[i];
        if (candidate !== undefined && candidate < best) {
            best = candidate;
        }
    }
    return normalizeZero(best);
}

function fnMax(args: unknown[]): number | null {
    const numbers = collectNumbers(args);
    const first = numbers[0];
    if (first === undefined) {
        return null;
    }
    let best = first;
    for (let i = 1; i < numbers.length; i += 1) {
        const candidate = numbers[i];
        if (candidate !== undefined && candidate > best) {
            best = candidate;
        }
    }
    return normalizeZero(best);
}

function fnClamp(value: unknown, loValue: unknown, hiValue: unknown): number | null {
    const x = toNumber(value);
    const lo = toNumber(loValue);
    const hi = toNumber(hiValue);

    if (x === null || lo === null || hi === null || lo > hi) {
        return null;
    }

    return normalizeZero(Math.min(Math.max(x, lo), hi));
}

function fnSum(args: unknown[]): number | null {
    const numbers = collectNumbers(args);
    if (numbers.length === 0) {
        return 0;
    }

    let total = 0;
    for (const num of numbers) {
        total += num;
    }

    return Number.isFinite(total) ? normalizeZero(total) : null;
}

function fnAvg(args: unknown[]): number | null {
    const numbers = collectNumbers(args);
    if (numbers.length === 0) {
        return null;
    }

    let total = 0;
    for (const num of numbers) {
        total += num;
    }

    const avg = total / numbers.length;
    return Number.isFinite(avg) ? normalizeZero(avg) : null;
}

function fnCount(value: unknown): number {
    if (Array.isArray(value)) {
        return value.length;
    }
    if (value === null || value === undefined) {
        return 0;
    }
    return 1;
}

function fnCountFilled(args: unknown[]): number {
    let count = 0;

    for (const arg of args) {
        if (Array.isArray(arg)) {
            for (const element of arg) {
                if (!isEmptyValue(element)) {
                    count += 1;
                }
            }
        } else if (!isEmptyValue(arg)) {
            count += 1;
        }
    }

    return count;
}

function fnToday(today: string | null | undefined): string {
    if (today !== null && today !== undefined) {
        return today;
    }
    return formatUtcDate(new Date());
}

function fnAddDays(dateValue: unknown, daysValue: unknown): string | null {
    const parsed = parseIsoDate(dateValue, true);
    if (parsed === null) {
        return null;
    }

    const n = toNumber(daysValue);
    if (n === null) {
        return null;
    }

    const rawTruncated = Math.trunc(n);
    const days = rawTruncated === 0 ? 0 : rawTruncated;
    if (days < -MAX_ADD_DAYS || days > MAX_ADD_DAYS) {
        return null;
    }

    const dt = new Date(0);
    dt.setUTCFullYear(parsed.year, parsed.month - 1, parsed.day + days);
    dt.setUTCHours(0, 0, 0, 0);

    if (Number.isNaN(dt.getTime())) {
        return null;
    }

    return formatUtcDate(dt);
}

function fnDiffDays(aValue: unknown, bValue: unknown): number | null {
    const a = parseIsoDate(aValue, false);
    const b = parseIsoDate(bValue, false);

    if (a === null || b === null) {
        return null;
    }

    const dtA = new Date(0);
    dtA.setUTCFullYear(a.year, a.month - 1, a.day);
    dtA.setUTCHours(0, 0, 0, 0);

    const dtB = new Date(0);
    dtB.setUTCFullYear(b.year, b.month - 1, b.day);
    dtB.setUTCHours(0, 0, 0, 0);

    const diff = Math.round((dtA.getTime() - dtB.getTime()) / MS_PER_DAY);
    return Number.isFinite(diff) ? normalizeZero(diff) : null;
}

function fnConcat(args: unknown[]): string {
    let result = '';
    let codePointLength = 0;

    for (const arg of args) {
        if (codePointLength >= MAX_CONCAT_LENGTH) {
            break;
        }

        let piece = '';
        if (arg === null || arg === undefined) {
            piece = '';
        } else if (typeof arg === 'boolean') {
            piece = arg ? 'true' : 'false';
        } else if (typeof arg === 'string') {
            piece = arg;
        } else if (typeof arg === 'number') {
            piece = Number.isFinite(arg) ? String(normalizeZero(arg)) : '';
        }

        if (piece === '') {
            continue;
        }

        const pieceCodePoints = Array.from(piece);
        const remaining = MAX_CONCAT_LENGTH - codePointLength;

        if (pieceCodePoints.length > remaining) {
            result += pieceCodePoints.slice(0, remaining).join('');
            break;
        }

        result += piece;
        codePointLength += pieceCodePoints.length;
    }

    return result;
}

function fnCase(value: unknown, mode: 'lower' | 'upper'): string | null {
    if (typeof value === 'string') {
        return mode === 'lower' ? value.toLowerCase() : value.toUpperCase();
    }

    if (typeof value === 'number' && Number.isFinite(value)) {
        const str = String(normalizeZero(value));
        return mode === 'lower' ? str.toLowerCase() : str.toUpperCase();
    }

    return null;
}

function fnLen(value: unknown): number | null {
    if (typeof value === 'string') {
        return Array.from(value).length;
    }
    if (Array.isArray(value)) {
        return value.length;
    }
    if (value === null || value === undefined) {
        return 0;
    }
    return null;
}

function resolveRefPath(
    path: string,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
): unknown {
    validatePath(path);

    if (path.includes('*')) {
        return getWildcardByPath(state, path, rowScope, MAX_WILDCARD_ITEMS);
    }

    return getByPath(state, path, rowScope);
}

function readVariable(variables: Record<string, unknown>, name: string): unknown {
    validateVariableName(name);

    if (!isSafeKey(name) || !Object.prototype.hasOwnProperty.call(variables, name)) {
        return null;
    }

    const value = variables[name];
    return value === undefined ? null : value;
}

function evaluateNode(
    node: FormulaAst,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    variables: Record<string, unknown>,
    today: string | null | undefined,
    depth: number,
): unknown {
    assertDepth(depth);

    switch (node.type) {
        case 'literal': {
            if (typeof node.value === 'number') {
                if (!Number.isFinite(node.value)) {
                    throw new FormulaError('Literal numeric value must be finite.', 'invalid_ast');
                }
                return normalizeZero(node.value);
            }
            if (
                node.value === null ||
                typeof node.value === 'string' ||
                typeof node.value === 'boolean'
            ) {
                return node.value;
            }
            throw new FormulaError(
                'Literal AST node [value] must be a scalar or null.',
                'invalid_ast',
            );
        }

        case 'ref':
            return resolveRefPath(node.path, state, rowScope);

        case 'var':
            return readVariable(variables, node.name);

        case 'unary': {
            if (!UNARY_OPS.has(node.op)) {
                throw new FormulaError(
                    `Unsupported unary operator [${String(node.op)}].`,
                    'invalid_ast',
                );
            }
            const value = evaluateNode(node.arg, state, rowScope, variables, today, depth + 1);
            if (node.op === '!') {
                return !toBool(value);
            }
            const num = toNumber(value);
            if (num === null) {
                return null;
            }
            return node.op === '-' ? normalizeZero(-num) : num;
        }

        case 'binary': {
            const op = node.op;

            if (op === '&&') {
                const left = evaluateNode(node.left, state, rowScope, variables, today, depth + 1);
                if (!toBool(left)) {
                    return false;
                }
                return toBool(
                    evaluateNode(node.right, state, rowScope, variables, today, depth + 1),
                );
            }

            if (op === '||') {
                const left = evaluateNode(node.left, state, rowScope, variables, today, depth + 1);
                if (toBool(left)) {
                    return true;
                }
                return toBool(
                    evaluateNode(node.right, state, rowScope, variables, today, depth + 1),
                );
            }

            const left = evaluateNode(node.left, state, rowScope, variables, today, depth + 1);
            const right = evaluateNode(node.right, state, rowScope, variables, today, depth + 1);

            if (op === '==') {
                return valuesEqual(left, right);
            }
            if (op === '!=') {
                return !valuesEqual(left, right);
            }

            if (op === '<' || op === '<=' || op === '>' || op === '>=') {
                const cmp = compareOrdered(left, right);
                if (cmp === null) {
                    return false;
                }
                switch (op) {
                    case '<':
                        return cmp < 0;
                    case '<=':
                        return cmp <= 0;
                    case '>':
                        return cmp > 0;
                    case '>=':
                        return cmp >= 0;
                }
            }

            if (op !== '+' && op !== '-' && op !== '*' && op !== '/' && op !== '%') {
                throw new FormulaError(
                    `Unsupported binary operator [${String(op)}].`,
                    'invalid_ast',
                );
            }

            const a = toNumber(left);
            const b = toNumber(right);
            if (a === null || b === null) {
                return null;
            }

            if ((op === '/' || op === '%') && b === 0) {
                return null;
            }

            let result: number;
            switch (op) {
                case '+':
                    result = a + b;
                    break;
                case '-':
                    result = a - b;
                    break;
                case '*':
                    result = a * b;
                    break;
                case '/':
                    result = a / b;
                    break;
                case '%':
                    result = a % b;
                    break;
            }

            return Number.isFinite(result) ? normalizeZero(result) : null;
        }

        case 'call':
            return evaluateCall(node.fn, node.args, state, rowScope, variables, today, depth);

        default:
            throw new FormulaError(
                `Unsupported formula AST node type [${String((node as { type?: unknown }).type)}].`,
                'invalid_ast',
            );
    }
}

function evaluateCall(
    fn: string,
    args: FormulaAst[],
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    variables: Record<string, unknown>,
    today: string | null | undefined,
    depth: number,
): unknown {
    validateFunctionCall(fn, args.length);

    // Lazy / short-circuiting functions.
    if (fn === 'iif') {
        const condNode = args[0];
        const thenNode = args[1];
        const elseNode = args[2];
        if (!condNode || !thenNode || !elseNode) {
            throw new FormulaError(
                `Formula function [iif] expects 3 argument(s), got ${args.length}.`,
                'invalid_arity',
                { function: 'iif', expected: '3', actual: args.length },
            );
        }
        const cond = evaluateNode(condNode, state, rowScope, variables, today, depth + 1);
        return evaluateNode(
            toBool(cond) ? thenNode : elseNode,
            state,
            rowScope,
            variables,
            today,
            depth + 1,
        );
    }

    if (fn === 'coalesce') {
        for (const arg of args) {
            const val = evaluateNode(arg, state, rowScope, variables, today, depth + 1);
            if (val !== null && val !== undefined && val !== '') {
                return val;
            }
        }
        return null;
    }

    if (fn === 'ifempty') {
        const targetNode = args[0];
        const fallbackNode = args[1];
        if (!targetNode || !fallbackNode) {
            throw new FormulaError(
                `Formula function [ifempty] expects 2 argument(s), got ${args.length}.`,
                'invalid_arity',
                { function: 'ifempty', expected: '2', actual: args.length },
            );
        }
        const val = evaluateNode(targetNode, state, rowScope, variables, today, depth + 1);
        if (isEmptyValue(val)) {
            return evaluateNode(fallbackNode, state, rowScope, variables, today, depth + 1);
        }
        return val;
    }

    const evaluated: unknown[] = [];
    for (const arg of args) {
        evaluated.push(evaluateNode(arg, state, rowScope, variables, today, depth + 1));
    }

    switch (fn) {
        case 'round':
            return fnRound(evaluated);
        case 'floor':
            return fnUnaryMath(evaluated[0], Math.floor);
        case 'ceil':
            return fnUnaryMath(evaluated[0], Math.ceil);
        case 'abs':
            return fnUnaryMath(evaluated[0], Math.abs);
        case 'min':
            return fnMin(evaluated);
        case 'max':
            return fnMax(evaluated);
        case 'clamp':
            return fnClamp(evaluated[0], evaluated[1], evaluated[2]);
        case 'sum':
            return fnSum(evaluated);
        case 'avg':
            return fnAvg(evaluated);
        case 'count':
            return fnCount(evaluated[0]);
        case 'countfilled':
            return fnCountFilled(evaluated);
        case 'today':
            return fnToday(today);
        case 'adddays':
            return fnAddDays(evaluated[0], evaluated[1]);
        case 'diffdays':
            return fnDiffDays(evaluated[0], evaluated[1]);
        case 'concat':
            return fnConcat(evaluated);
        case 'lower':
            return fnCase(evaluated[0], 'lower');
        case 'upper':
            return fnCase(evaluated[0], 'upper');
        case 'len':
            return fnLen(evaluated[0]);
        default:
            throw new FormulaError(
                `Unknown or disallowed formula function [${fn}].`,
                'unknown_function',
                { function: fn },
            );
    }
}

function toFormulaAstV2(node: FormulaAst | FormulaAstV2): FormulaAstV2 {
    switch (node.type) {
        case 'literal':
        case 'ref':
            return node;
        case 'var':
            return { type: 'ref', path: `$${node.name}` };
        case 'unary':
            if (node.op === '+') {
                return {
                    type: 'binary',
                    op: '+',
                    left: { type: 'literal', value: 0 },
                    right: toFormulaAstV2(node.arg),
                };
            }
            return {
                type: 'unary',
                op: node.op,
                arg: toFormulaAstV2(node.arg),
            };
        case 'binary':
            return {
                type: 'binary',
                op: node.op,
                left: toFormulaAstV2(node.left),
                right: toFormulaAstV2(node.right),
            };
        case 'call':
            if ('name' in node) {
                return {
                    type: 'call',
                    name: node.name,
                    args: node.args.map((arg) => toFormulaAstV2(arg)),
                };
            }
            return {
                type: 'call',
                name: node.fn,
                args: node.args.map((arg) => toFormulaAstV2(arg)),
            };
    }
}

function buildDefaultFormulaContext(
    state: Record<string, unknown>,
    options: EvaluateFormulaOptions,
): EvaluationContext {
    const todayMs =
        typeof options.today === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(options.today)
            ? Date.parse(`${options.today}T12:00:00.000Z`)
            : Number.NaN;
    const nowFn = Number.isFinite(todayMs) ? () => todayMs : () => Date.now();
    return {
        state,
        scope: toEvaluationScope(options.rowScope),
        computed: options.variables ?? {},
        variables: {
            context: {},
            user: { authenticated: false },
        },
        lookupTables: {},
        serverFlags: {},
        isHidden: () => false,
        engine: {
            timezone: 'UTC',
            locale: 'en',
            now: nowFn,
        },
    };
}

/**
 * Evaluates a pre-parsed `FormulaAst` or expression string against form `state`,
 * optional repeater `rowScope`, computed `variables`, and optional `today` ISO date override.
 * Keeps legacy v1 semantics on raw state calls and delegates Engine v2 calls
 * (`EvaluationContext`, `options.context`, or `options.version === 2`) to `engine/formula`.
 * Parity-locked with PHP `Eidos\Forms\Formulas\FormulaEvaluator`.
 */
export function evaluateFormula(
    formula: string,
    context: EvaluationContext,
    options?: EvaluateFormulaV2Options,
): EngineValue;
export function evaluateFormula(
    formula: FormulaAstV2,
    context: EvaluationContext,
    options?: EvaluateFormulaV2Options,
): EngineValue;
export function evaluateFormula(
    formula: FormulaAst | string,
    state: Record<string, unknown>,
    options?: EvaluateFormulaOptions,
): unknown;
export function evaluateFormula(
    formula: FormulaAst | FormulaAstV2 | string,
    stateOrContext: Record<string, unknown> | EvaluationContext,
    options: EvaluateFormulaOptions | EvaluateFormulaV2Options = {},
): unknown {
    if (isEvaluationContext(stateOrContext)) {
        const v2Options = options as EvaluateFormulaV2Options;
        if (typeof formula === 'string') {
            return evaluateFormulaV2(formula, stateOrContext, v2Options);
        }
        return evaluateFormulaAst(toFormulaAstV2(formula), stateOrContext, v2Options);
    }

    const legacyOptions = options as EvaluateFormulaOptions;
    if (legacyOptions.context || legacyOptions.version === 2) {
        const ctx = legacyOptions.context ?? buildDefaultFormulaContext(stateOrContext, legacyOptions);
        const v2Options: EvaluateFormulaV2Options = {
            ...(legacyOptions.customFunctions !== undefined
                ? { customFunctions: legacyOptions.customFunctions }
                : {}),
            ...(legacyOptions.maxWildcardItems !== undefined
                ? { maxWildcardItems: legacyOptions.maxWildcardItems }
                : {}),
            ...(legacyOptions.onError !== undefined ? { onError: legacyOptions.onError } : {}),
        };
        if (typeof formula === 'string') {
            return evaluateFormulaV2(formula, ctx, v2Options);
        }
        return evaluateFormulaAst(toFormulaAstV2(formula), ctx, v2Options);
    }

    const ast =
        typeof formula === 'string'
            ? parseFormula(formula)
            : (formula as FormulaAst);
    const rowScope = legacyOptions.rowScope ?? null;
    const variables = legacyOptions.variables ?? {};
    const today = legacyOptions.today ?? null;

    return evaluateNode(ast, stateOrContext, rowScope, variables, today, 1);
}
