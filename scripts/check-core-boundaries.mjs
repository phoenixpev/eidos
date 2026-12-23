#!/usr/bin/env node
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, isAbsolute, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { gzipSync } from 'node:zlib';

const __dirname = dirname(fileURLToPath(import.meta.url));
const repoRoot = resolve(__dirname, '..');

const CORE_SRC_DIR = resolve(repoRoot, 'packages/form-builder-core/src');
const CORE_DIST_DIR = resolve(repoRoot, 'packages/form-builder-core/dist');
const CORE_BROWSER_DIR = resolve(CORE_SRC_DIR, 'browser');
const RESOURCES_JS_DIR = resolve(repoRoot, 'resources/js');

const DOM_GLOBALS = new Set([
    'document',
    'window',
    'navigator',
    'HTMLElement',
    'localStorage',
    'indexedDB',
]);

const BUNDLE_FORBIDDEN_PATTERNS = [
    { label: 'plugins/', test: (spec) => /(^|[\\/])plugins([\\/]|$)/.test(spec) },
    { label: 'admin', test: (spec) => /(^|[\\/])admin(\.[cm]?js)?$/.test(spec) || /(^|[\\/])admin([\\/]|$)/.test(spec) },
    { label: 'pages', test: (spec) => /(^|[\\/])pages(\.[cm]?js)?$/.test(spec) || /(^|[\\/])pages([\\/]|$)/.test(spec) },
    { label: 'testing/', test: (spec) => /(^|[\\/])testing([\\/]|$)/.test(spec) },
];

const DATA_PARITY_PAIRS = [
    {
        core: 'packages/form-builder-core/src/data/locale-data.json',
        canonical: 'resources/engine/locale-data.json',
    },
    {
        core: 'packages/form-builder-core/src/data/units.json',
        canonical: 'resources/units/units.json',
    },
];

const EMBED_LOADER_PRIMARY = 'dist/embed/loader.js';
const EMBED_LOADER_CANDIDATES = [
    EMBED_LOADER_PRIMARY,
    'embed/loader.js',
];
const EMBED_LOADER_MAX_GZIP_BYTES = 3072;

const JS_EXTENSIONS = new Set(['.ts', '.tsx', '.mts', '.cts', '.js', '.jsx', '.mjs', '.cjs']);
const REGEX_PRECEDING_KEYWORDS = new Set([
    'return',
    'throw',
    'case',
    'in',
    'of',
    'typeof',
    'void',
    'delete',
    'new',
    'yield',
    'await',
    'else',
    'do',
    'instanceof',
    'export',
    'default',
]);
const CONDITIONAL_HEADER_KEYWORDS = new Set(['if', 'while', 'for', 'with']);
const REGEX_PRECEDING_PUNCT = new Set([
    '(',
    '[',
    '{',
    ',',
    ';',
    ':',
    '?',
    '=',
    '!',
    '&',
    '|',
    '^',
    '~',
    '+',
    '-',
    '*',
    '%',
    '<',
    '>',
]);

function toRelPath(absPath) {
    return relative(repoRoot, absPath).replace(/\\/g, '/');
}

function isInsideDir(filePath, dirPath) {
    const rel = relative(dirPath, filePath);
    return rel !== '' && rel !== '..' && !rel.startsWith('../') && !rel.startsWith('..\\') && !isAbsolute(rel);
}

function isRelativeModuleSpecifier(specifier) {
    return (
        (specifier.startsWith('./') || specifier.startsWith('../')) &&
        !specifier.includes('\\')
    );
}

function checkCoreRelativeSpecifier(filePath, specifier, line, allowedDir, allowedLabel, rule, violations) {
    const rel = toRelPath(filePath);
    if (!isRelativeModuleSpecifier(specifier)) {
        violations.push({
            file: rel,
            line,
            rule,
            message: `Forbidden non-relative import "${specifier}". Only relative "./" or "../" imports within ${allowedLabel} are allowed.`,
        });
        return;
    }

    const cleanSpecifier = specifier.split(/[?#]/, 1)[0];
    const resolved = resolve(dirname(filePath), cleanSpecifier);
    if (!isInsideDir(resolved, allowedDir)) {
        violations.push({
            file: rel,
            line,
            rule,
            message: `Forbidden relative import "${specifier}" escapes ${allowedLabel}.`,
        });
    }
}

function walkFiles(dir, predicate) {
    if (!existsSync(dir)) {
        return [];
    }
    const results = [];
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const fullPath = resolve(dir, entry.name);
        if (entry.isDirectory()) {
            results.push(...walkFiles(fullPath, predicate));
        } else if (entry.isFile() && predicate(fullPath)) {
            results.push(fullPath);
        }
    }
    results.sort();
    return results;
}

function getExtension(filePath) {
    const idx = filePath.lastIndexOf('.');
    return idx === -1 ? '' : filePath.slice(idx).toLowerCase();
}

function lineNumberAt(text, index) {
    let line = 1;
    for (let i = 0; i < index; i += 1) {
        if (text.charCodeAt(i) === 10) {
            line += 1;
        }
    }
    return line;
}

function isIdentStart(ch) {
    return /[A-Za-z_$]/.test(ch);
}

function isIdentPart(ch) {
    return /[A-Za-z0-9_$]/.test(ch);
}

function blankPreservingNewlines(chars, start, end) {
    for (let i = start; i < end; i += 1) {
        if (chars[i] !== '\n') {
            chars[i] = ' ';
        }
    }
}

/**
 * Lexes JS/TS source into comment-stripped text, comment+string+regex-stripped text,
 * and module specifiers extracted strictly from code tokens.
 * Preserves exact character offsets and line numbers across all outputs.
 */
function scanScript(source) {
    const len = source.length;
    const noComments = source.split('');
    const codeOnly = source.split('');
    const specifiers = [];
    const tokens = [];
    const templateBraceStack = [];
    const parenIsConditionalStack = [];

    let line = 1;
    let i = 0;
    let canStartRegex = true;

    const pushToken = (type, value, tokLine) => {
        const t = { type, value, line: tokLine };
        tokens.push(t);
        const n = tokens.length;
        if (type === 'string' && n >= 2) {
            const prev = tokens[n - 2];
            const prev2 = n >= 3 ? tokens[n - 3] : null;
            const prev3 = n >= 4 ? tokens[n - 4] : null;

            if (prev.type === 'ident' && prev.value === 'import' && prev2?.value !== '.') {
                specifiers.push({ specifier: value, line: tokLine, kind: 'import' });
            } else if (prev.type === 'ident' && prev.value === 'from' && prev2?.value !== '.') {
                specifiers.push({ specifier: value, line: tokLine, kind: 'from' });
            } else if (
                prev.type === 'punct' &&
                prev.value === '(' &&
                prev2?.type === 'ident' &&
                prev3?.value !== '.' &&
                (prev2.value === 'import' || (prev2.value === 'require' && prev3?.value !== 'function'))
            ) {
                specifiers.push({
                    specifier: value,
                    line: tokLine,
                    kind: prev2.value === 'import' ? 'dynamic-import' : 'require',
                });
            }
        }
    };

    const scanTemplateText = () => {
        const textStart = i;
        let hasInterpolation = false;
        let rawValue = '';

        while (i < len) {
            const ch = source[i];
            if (ch === '\\' && i + 1 < len) {
                if (source[i + 1] === '\n') {
                    line += 1;
                } else {
                    rawValue += source[i + 1];
                }
                i += 2;
                continue;
            }
            if (ch === '`') {
                blankPreservingNewlines(codeOnly, textStart, i + 1);
                i += 1;
                canStartRegex = false;
                return { closed: true, hasInterpolation, rawValue };
            }
            if (ch === '$' && source[i + 1] === '{') {
                hasInterpolation = true;
                blankPreservingNewlines(codeOnly, textStart, i + 2);
                i += 2;
                templateBraceStack.push(0);
                canStartRegex = true;
                return { closed: false, hasInterpolation, rawValue };
            }
            if (ch === '\n') {
                line += 1;
            }
            rawValue += ch;
            i += 1;
        }

        blankPreservingNewlines(codeOnly, textStart, len);
        return { closed: true, hasInterpolation, rawValue };
    };

    while (i < len) {
        const ch = source[i];
        const next = i + 1 < len ? source[i + 1] : '';

        if (ch === ' ' || ch === '\t' || ch === '\r' || ch === '\v' || ch === '\f') {
            i += 1;
            continue;
        }
        if (ch === '\n') {
            line += 1;
            i += 1;
            continue;
        }

        // Line comment
        if (ch === '/' && next === '/') {
            const start = i;
            i += 2;
            while (i < len && source[i] !== '\n') {
                i += 1;
            }
            blankPreservingNewlines(noComments, start, i);
            blankPreservingNewlines(codeOnly, start, i);
            continue;
        }

        // Block comment
        if (ch === '/' && next === '*') {
            const start = i;
            i += 2;
            while (i < len) {
                if (source[i] === '\n') {
                    line += 1;
                }
                if (source[i] === '*' && source[i + 1] === '/') {
                    i += 2;
                    break;
                }
                i += 1;
            }
            blankPreservingNewlines(noComments, start, i);
            blankPreservingNewlines(codeOnly, start, i);
            continue;
        }

        // Single or double quoted string
        if (ch === "'" || ch === '"') {
            const quote = ch;
            const start = i;
            const startLine = line;
            let value = '';
            i += 1;
            while (i < len) {
                const sc = source[i];
                if (sc === '\\' && i + 1 < len) {
                    if (source[i + 1] === '\n') {
                        line += 1;
                    } else {
                        value += source[i + 1];
                    }
                    i += 2;
                    continue;
                }
                if (sc === quote) {
                    i += 1;
                    break;
                }
                if (sc === '\n') {
                    line += 1;
                }
                value += sc;
                i += 1;
            }
            blankPreservingNewlines(codeOnly, start, i);
            pushToken('string', value, startLine);
            canStartRegex = false;
            continue;
        }

        // Template literal
        if (ch === '`') {
            const startLine = line;
            codeOnly[i] = ' ';
            i += 1;
            const res = scanTemplateText();
            if (res.closed && !res.hasInterpolation) {
                pushToken('string', res.rawValue, startLine);
            } else {
                pushToken('punct', '`', startLine);
            }
            continue;
        }

        // Regex literal
        if (ch === '/' && canStartRegex) {
            const start = i;
            let inCharClass = false;
            i += 1;
            while (i < len) {
                const rc = source[i];
                if (rc === '\\' && i + 1 < len) {
                    if (source[i + 1] === '\n') {
                        line += 1;
                    }
                    i += 2;
                    continue;
                }
                if (rc === '[') {
                    inCharClass = true;
                } else if (rc === ']') {
                    inCharClass = false;
                } else if (rc === '/' && !inCharClass) {
                    i += 1;
                    while (i < len && /[a-z]/i.test(source[i])) {
                        i += 1;
                    }
                    break;
                } else if (rc === '\n') {
                    // Unterminated regex literal on line
                    line += 1;
                    i += 1;
                    break;
                }
                i += 1;
            }
            blankPreservingNewlines(codeOnly, start, i);
            pushToken('regex', '', line);
            canStartRegex = false;
            continue;
        }

        // Closing brace may resume an active template literal
        if (ch === '}') {
            if (templateBraceStack.length > 0) {
                const top = templateBraceStack[templateBraceStack.length - 1];
                if (top === 0) {
                    templateBraceStack.pop();
                    codeOnly[i] = ' ';
                    i += 1;
                    scanTemplateText();
                    continue;
                }
                templateBraceStack[templateBraceStack.length - 1] = top - 1;
            }
            pushToken('punct', '}', line);
            canStartRegex = false;
            i += 1;
            continue;
        }

        if (ch === '{') {
            if (templateBraceStack.length > 0) {
                templateBraceStack[templateBraceStack.length - 1] += 1;
            }
            pushToken('punct', '{', line);
            canStartRegex = true;
            i += 1;
            continue;
        }

        if (ch === '(') {
            const prev = tokens.length > 0 ? tokens[tokens.length - 1] : null;
            const prev2 = tokens.length > 1 ? tokens[tokens.length - 2] : null;
            const isCond =
                prev?.type === 'ident' &&
                CONDITIONAL_HEADER_KEYWORDS.has(prev.value) &&
                prev2?.value !== '.';
            parenIsConditionalStack.push(isCond);
            pushToken('punct', '(', line);
            canStartRegex = true;
            i += 1;
            continue;
        }

        if (ch === ')') {
            const isCond = parenIsConditionalStack.pop() ?? false;
            pushToken('punct', ')', line);
            canStartRegex = isCond;
            i += 1;
            continue;
        }

        // Identifier / keyword
        if (isIdentStart(ch)) {
            const start = i;
            const startLine = line;
            i += 1;
            while (i < len && isIdentPart(source[i])) {
                i += 1;
            }
            const word = source.slice(start, i);
            pushToken('ident', word, startLine);
            canStartRegex = REGEX_PRECEDING_KEYWORDS.has(word);
            continue;
        }

        // Number literal
        if (/[0-9]/.test(ch)) {
            const startLine = line;
            i += 1;
            while (i < len && /[0-9A-Za-z_.]/.test(source[i])) {
                i += 1;
            }
            pushToken('number', '', startLine);
            canStartRegex = false;
            continue;
        }

        // Punctuation / operator
        pushToken('punct', ch, line);
        canStartRegex = REGEX_PRECEDING_PUNCT.has(ch);
        i += 1;
    }

    return {
        noComments: noComments.join(''),
        codeOnly: codeOnly.join(''),
        specifiers,
    };
}

/**
 * Strips comments from a .vue SFC while avoiding HTML apostrophes/quotes inside <template>.
 */
function stripVueComments(source) {
    const out = source.split('');
    const blockRe = /<(script|style)\b[^>]*>([\s\S]*?)<\/\1>/gi;
    const htmlRanges = [];
    let lastEnd = 0;
    let match;

    while ((match = blockRe.exec(source)) !== null) {
        const tagName = match[1].toLowerCase();
        const openEnd = match.index + match[0].indexOf('>') + 1;
        const inner = match[2];
        const closeStart = openEnd + inner.length;

        if (match.index > lastEnd) {
            htmlRanges.push([lastEnd, match.index]);
        }

        if (tagName === 'script') {
            const cleaned = scanScript(inner).noComments;
            for (let k = 0; k < cleaned.length; k += 1) {
                out[openEnd + k] = cleaned[k];
            }
        } else {
            // Strip CSS /* ... */ comments inside <style>
            let j = openEnd;
            while (j < closeStart) {
                if (source[j] === '/' && source[j + 1] === '*') {
                    const commentStart = j;
                    j += 2;
                    while (j < closeStart && !(source[j] === '*' && source[j + 1] === '/')) {
                        j += 1;
                    }
                    j = Math.min(closeStart, j + 2);
                    blankPreservingNewlines(out, commentStart, j);
                    continue;
                }
                j += 1;
            }
        }

        lastEnd = match.index + match[0].length;
    }

    if (lastEnd < source.length) {
        htmlRanges.push([lastEnd, source.length]);
    }

    for (const [start, end] of htmlRanges) {
        const segment = source.slice(start, end);
        const commentRe = /<!--[\s\S]*?-->/g;
        let cm;
        while ((cm = commentRe.exec(segment)) !== null) {
            blankPreservingNewlines(out, start + cm.index, start + cm.index + cm[0].length);
        }
    }

    return out.join('');
}

function findPrevNonWhitespace(text, index) {
    let i = index - 1;
    while (i >= 0 && /\s/.test(text[i])) {
        i -= 1;
    }
    return i;
}

function readPrevIdentifier(text, endInclusive) {
    let i = endInclusive;
    while (i >= 0 && isIdentPart(text[i])) {
        i -= 1;
    }
    return text.slice(i + 1, endInclusive + 1);
}

function checkDynamicCodeExecution(filePath, noCommentsText, violations) {
    const rel = toRelPath(filePath);
    const patterns = [
        { re: /\beval\s*\(/g, label: 'eval(' },
        { re: /\bnew\s+Function\s*\(/g, label: 'new Function(' },
    ];

    for (const { re, label } of patterns) {
        let m;
        while ((m = re.exec(noCommentsText)) !== null) {
            violations.push({
                file: rel,
                line: lineNumberAt(noCommentsText, m.index),
                rule: 'no-dynamic-eval',
                message: `Forbidden ${label} usage detected.`,
            });
        }
    }
}

function checkCoreFiles(violations) {
    const coreTsFiles = walkFiles(CORE_SRC_DIR, (f) => getExtension(f) === '.ts');
    let checkedBrowserFiles = 0;

    for (const filePath of coreTsFiles) {
        const rel = toRelPath(filePath);
        const source = readFileSync(filePath, 'utf8');
        const scanned = scanScript(source);
        const isBrowserFile = isInsideDir(filePath, CORE_BROWSER_DIR);
        if (isBrowserFile) {
            checkedBrowserFiles += 1;
        }

        // 1. Strict zero-bare-specifier import allowlist (relative "./" or "../" within core src only)
        for (const { specifier, line } of scanned.specifiers) {
            checkCoreRelativeSpecifier(
                filePath,
                specifier,
                line,
                CORE_SRC_DIR,
                'packages/form-builder-core/src/',
                'core-import-boundary',
                violations,
            );
        }

        // 2. DOM globals outside src/browser/**
        if (!isBrowserFile) {
            const identRe = /\b(document|window|navigator|HTMLElement|localStorage|indexedDB)\b/g;
            let m;
            while ((m = identRe.exec(scanned.codeOnly)) !== null) {
                const name = m[1];
                if (!DOM_GLOBALS.has(name)) {
                    continue;
                }
                const prevIdx = findPrevNonWhitespace(scanned.codeOnly, m.index);
                if (prevIdx >= 0 && scanned.codeOnly[prevIdx] === '.') {
                    const objIdx = findPrevNonWhitespace(
                        scanned.codeOnly,
                        prevIdx > 0 && scanned.codeOnly[prevIdx - 1] === '?' ? prevIdx - 1 : prevIdx,
                    );
                    const objName = objIdx >= 0 ? readPrevIdentifier(scanned.codeOnly, objIdx) : '';
                    if (objName !== 'globalThis' && objName !== 'self') {
                        continue;
                    }
                }
                violations.push({
                    file: rel,
                    line: lineNumberAt(scanned.codeOnly, m.index),
                    rule: 'core-dom-global',
                    message: `Forbidden DOM global "${name}" outside packages/form-builder-core/src/browser/.`,
                });
            }
        }

        // 3. No eval( / new Function(
        checkDynamicCodeExecution(filePath, scanned.noComments, violations);
    }

    return { total: coreTsFiles.length, browser: checkedBrowserFiles };
}

function checkResourcesJsEval(violations) {
    const files = walkFiles(
        RESOURCES_JS_DIR,
        (f) => JS_EXTENSIONS.has(getExtension(f)) || getExtension(f) === '.vue',
    );

    for (const filePath of files) {
        const source = readFileSync(filePath, 'utf8');
        const noComments =
            getExtension(filePath) === '.vue' ? stripVueComments(source) : scanScript(source).noComments;
        checkDynamicCodeExecution(filePath, noComments, violations);
    }

    return files.length;
}

function checkDataParity(violations) {
    for (const pair of DATA_PARITY_PAIRS) {
        const corePath = resolve(repoRoot, pair.core);
        const canonicalPath = resolve(repoRoot, pair.canonical);

        if (!existsSync(corePath)) {
            violations.push({
                file: pair.core,
                line: 1,
                rule: 'data-parity',
                message: `Missing core data file (${pair.core}).`,
            });
            continue;
        }
        if (!existsSync(canonicalPath)) {
            violations.push({
                file: pair.canonical,
                line: 1,
                rule: 'data-parity',
                message: `Missing canonical data file (${pair.canonical}).`,
            });
            continue;
        }

        const coreBuf = readFileSync(corePath);
        const canonicalBuf = readFileSync(canonicalPath);
        if (!coreBuf.equals(canonicalBuf)) {
            violations.push({
                file: pair.core,
                line: 1,
                rule: 'data-parity',
                message: `Byte mismatch vs ${pair.canonical} (${coreBuf.byteLength} vs ${canonicalBuf.byteLength} bytes).`,
            });
        }
    }

    return DATA_PARITY_PAIRS.length;
}

function checkBundles(violations, { requireBundles = false } = {}) {
    const checkedBundles = [];
    const bundleTargets = [
        { path: 'dist/index.js', isCore: false, allowTestingPath: false },
        { path: 'packages/form-builder-core/dist/index.js', isCore: true, allowTestingPath: false },
        { path: 'packages/form-builder-core/dist/browser/index.js', isCore: true, allowTestingPath: false },
        { path: 'packages/form-builder-core/dist/testing/index.js', isCore: true, allowTestingPath: true },
        { path: 'packages/form-builder-core/dist/embed-protocol/index.js', isCore: true, allowTestingPath: false },
    ];

    for (const target of bundleTargets) {
        const abs = resolve(repoRoot, target.path);
        if (!existsSync(abs)) {
            if (requireBundles) {
                violations.push({
                    file: target.path,
                    line: 1,
                    rule: 'bundle-missing',
                    message: `Required bundle "${target.path}" is missing (--require-bundles).`,
                });
            }
            continue;
        }
        checkedBundles.push(target.path);
        const source = readFileSync(abs, 'utf8');
        const scanned = scanScript(source);

        for (const { specifier, line } of scanned.specifiers) {
            for (const rule of BUNDLE_FORBIDDEN_PATTERNS) {
                if (target.allowTestingPath && rule.label === 'testing/') {
                    continue;
                }
                if (rule.test(specifier)) {
                    violations.push({
                        file: target.path,
                        line,
                        rule: 'bundle-isolation',
                        message: `Bundle imports/references forbidden module "${specifier}" (matches ${rule.label}).`,
                    });
                }
            }
            if (target.isCore) {
                checkCoreRelativeSpecifier(
                    abs,
                    specifier,
                    line,
                    CORE_DIST_DIR,
                    'packages/form-builder-core/dist/',
                    'core-bundle-isolation',
                    violations,
                );
            }
        }
    }

    const rootBundleExists = existsSync(resolve(repoRoot, 'dist/index.js'));
    const primaryLoaderExists = existsSync(resolve(repoRoot, EMBED_LOADER_PRIMARY));
    if ((requireBundles || rootBundleExists) && !primaryLoaderExists) {
        violations.push({
            file: EMBED_LOADER_PRIMARY,
            line: 1,
            rule: 'embed-loader-missing',
            message:
                `Required embed loader "${EMBED_LOADER_PRIMARY}" is missing ` +
                `(required when --require-bundles is set or dist/index.js exists) ` +
                `so the <= ${EMBED_LOADER_MAX_GZIP_BYTES} byte gzip budget cannot be skipped.`,
        });
    }

    const embedSizes = [];
    for (const rel of EMBED_LOADER_CANDIDATES) {
        const abs = resolve(repoRoot, rel);
        if (!existsSync(abs)) {
            continue;
        }
        const gzBytes = gzipSync(readFileSync(abs)).byteLength;
        embedSizes.push(`${rel}=${gzBytes}/${EMBED_LOADER_MAX_GZIP_BYTES}B`);
        if (gzBytes > EMBED_LOADER_MAX_GZIP_BYTES) {
            violations.push({
                file: rel,
                line: 1,
                rule: 'embed-loader-size',
                message: `Gzip size ${gzBytes} bytes exceeds limit of ${EMBED_LOADER_MAX_GZIP_BYTES} bytes.`,
            });
        }
    }

    return { checkedBundles, embedSizes };
}

function main() {
    const args = process.argv.slice(2);
    const requireBundles = args.includes('--require-bundles');
    const unknownArgs = args.filter((arg) => arg !== '--require-bundles');
    if (unknownArgs.length > 0) {
        console.error(`Unknown argument(s): ${unknownArgs.join(', ')}`);
        console.error('Usage: node scripts/check-core-boundaries.mjs [--require-bundles]');
        process.exit(2);
    }

    const violations = [];

    const coreStats = checkCoreFiles(violations);
    const resourcesCount = checkResourcesJsEval(violations);
    const parityCount = checkDataParity(violations);
    const bundleStats = checkBundles(violations, { requireBundles });

    if (violations.length > 0) {
        for (const v of violations) {
            console.error(`${v.file}:${v.line}: [${v.rule}] ${v.message}`);
        }
        console.error(`\nCore boundary check FAILED (${violations.length} violation${violations.length === 1 ? '' : 's'}).`);
        process.exit(1);
    }

    const bundleSummary =
        bundleStats.checkedBundles.length > 0
            ? bundleStats.checkedBundles.join(', ')
            : 'skipped (not built)';
    const embedSummary =
        bundleStats.embedSizes.length > 0
            ? bundleStats.embedSizes.join(', ')
            : 'skipped (not present)';

    console.log(
        `Core boundaries OK: core=${coreStats.total} files (${coreStats.browser} browser), ` +
            `resources/js=${resourcesCount} files, data-parity=${parityCount} pairs, ` +
            `bundles=[${bundleSummary}], embed-loader=[${embedSummary}].`,
    );
}

main();
