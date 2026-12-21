import { escapeHtml, sanitizeHtml, sanitizeImageUrl, sanitizeLinkUrl } from './sanitizeHtml';

const MAX_BLOCK_DEPTH = 16;
const MAX_INLINE_DEPTH = 16;

const FENCE_OPEN_RE = /^ {0,3}(`{3,}|~{3,})/;
const HEADING_RE = /^ {0,3}(#{1,6})(?:[ \t]+(.*?))?[ \t]*#*$/;
const HR_RE = /^ {0,3}(?:(?:\*[ \t]*){3,}|(?:-[ \t]*){3,}|(?:_[ \t]*){3,})$/;
const BLOCKQUOTE_RE = /^ {0,3}> ?/;
const UL_ITEM_RE = /^ {0,3}[-*+][ \t]+(.*)$/;
const OL_ITEM_RE = /^ {0,3}\d+[.)][ \t]+(.*)$/;
const WORD_CHAR_RE = /[A-Za-z0-9]/;

function isClosingFence(line: string, markerChar: string, markerLen: number): boolean {
    const trimmed = line.replace(/^ {0,3}/, '');
    if (!trimmed.startsWith(markerChar.repeat(markerLen))) {
        return false;
    }
    let idx = 0;
    while (idx < trimmed.length && trimmed[idx] === markerChar) {
        idx += 1;
    }
    return trimmed.slice(idx).trim().length === 0;
}

function findMatchingDelimiter(
    input: string,
    startIndex: number,
    delimiter: string,
    requireWordBoundary: boolean,
): number {
    const len = delimiter.length;
    let idx = startIndex + len;
    while (idx <= input.length - len) {
        if (input[idx] === '\\') {
            idx += 2;
            continue;
        }
        if (input[idx] === '`') {
            let tickEnd = idx;
            while (tickEnd < input.length && input[tickEnd] === '`') {
                tickEnd += 1;
            }
            const tickCount = tickEnd - idx;
            const closeTick = input.indexOf('`'.repeat(tickCount), tickEnd);
            idx = closeTick === -1 ? tickEnd : closeTick + tickCount;
            continue;
        }
        if (input.startsWith(delimiter, idx)) {
            const prevChar = input[idx - 1] ?? '';
            const nextChar = input[idx + len] ?? '';
            if (prevChar !== ' ' && prevChar !== '\t') {
                if (!requireWordBoundary || !WORD_CHAR_RE.test(nextChar)) {
                    return idx;
                }
            }
        }
        idx += 1;
    }
    return -1;
}

function parseLinkTarget(
    input: string,
    openParenIndex: number,
): { url: string; title: string | null; endIndex: number } | null {
    if (input[openParenIndex] !== '(') {
        return null;
    }

    let idx = openParenIndex + 1;
    while (idx < input.length && (input[idx] === ' ' || input[idx] === '\t')) {
        idx += 1;
    }

    let url = '';
    if (input[idx] === '<') {
        const closeAngle = input.indexOf('>', idx + 1);
        if (closeAngle === -1) {
            return null;
        }
        url = input.slice(idx + 1, closeAngle).trim();
        idx = closeAngle + 1;
    } else {
        let depth = 0;
        const urlStart = idx;
        while (idx < input.length) {
            const ch = input[idx];
            if (ch === '\\' && idx + 1 < input.length) {
                idx += 2;
                continue;
            }
            if (ch === '(') {
                depth += 1;
            } else if (ch === ')') {
                if (depth === 0) {
                    break;
                }
                depth -= 1;
            } else if (ch === ' ' || ch === '\t') {
                break;
            }
            idx += 1;
        }
        url = input.slice(urlStart, idx);
    }

    while (idx < input.length && (input[idx] === ' ' || input[idx] === '\t')) {
        idx += 1;
    }

    let title: string | null = null;
    const quote = input[idx];
    if (quote === '"' || quote === "'") {
        const closeQuote = input.indexOf(quote, idx + 1);
        if (closeQuote === -1) {
            return null;
        }
        title = input.slice(idx + 1, closeQuote);
        idx = closeQuote + 1;
        while (idx < input.length && (input[idx] === ' ' || input[idx] === '\t')) {
            idx += 1;
        }
    }

    if (input[idx] !== ')') {
        return null;
    }

    return { url, title, endIndex: idx + 1 };
}

function findClosingBracket(input: string, openIndex: number): number {
    let depth = 0;
    let idx = openIndex;
    while (idx < input.length) {
        const ch = input[idx];
        if (ch === '\\' && idx + 1 < input.length) {
            idx += 2;
            continue;
        }
        if (ch === '[') {
            depth += 1;
        } else if (ch === ']') {
            depth -= 1;
            if (depth === 0) {
                return idx;
            }
        }
        idx += 1;
    }
    return -1;
}

function renderInline(input: string, allowHtml: boolean, depth = 0): string {
    if (depth >= MAX_INLINE_DEPTH) {
        return allowHtml ? input : escapeHtml(input);
    }

    let output = '';
    let i = 0;
    const len = input.length;

    while (i < len) {
        const ch = input[i] ?? '';

        // Backslash escape for ASCII punctuation
        if (ch === '\\' && i + 1 < len) {
            const next = input[i + 1] ?? '';
            if (/[\\`*_{}[\]()#+\-.!~>]/.test(next)) {
                output += escapeHtml(next);
                i += 2;
                continue;
            }
        }

        // Inline code span (supports multi-backtick fences)
        if (ch === '`') {
            let tickEnd = i;
            while (tickEnd < len && input[tickEnd] === '`') {
                tickEnd += 1;
            }
            const fence = '`'.repeat(tickEnd - i);
            const closeIdx = input.indexOf(fence, tickEnd);
            if (closeIdx !== -1) {
                const rawCode = input.slice(tickEnd, closeIdx);
                const trimmedCode =
                    rawCode.length >= 2 && rawCode.startsWith(' ') && rawCode.endsWith(' ')
                        ? rawCode.slice(1, -1)
                        : rawCode;
                output += `<code>${escapeHtml(trimmedCode)}</code>`;
                i = closeIdx + fence.length;
                continue;
            }
            output += fence;
            i = tickEnd;
            continue;
        }

        // Image: ![alt](url "title")
        if (ch === '!' && input[i + 1] === '[') {
            const closeBracket = findClosingBracket(input, i + 1);
            if (closeBracket !== -1 && input[closeBracket + 1] === '(') {
                const target = parseLinkTarget(input, closeBracket + 1);
                if (target !== null) {
                    const alt = input.slice(i + 2, closeBracket);
                    const safeSrc = sanitizeImageUrl(target.url);
                    if (safeSrc !== null) {
                        const titleAttr =
                            target.title !== null ? ` title="${escapeHtml(target.title)}"` : '';
                        output += `<img src="${escapeHtml(safeSrc)}" alt="${escapeHtml(alt)}"${titleAttr}>`;
                    }
                    i = target.endIndex;
                    continue;
                }
            }
        }

        // Link: [label](url "title")
        if (ch === '[') {
            const closeBracket = findClosingBracket(input, i);
            if (closeBracket !== -1 && input[closeBracket + 1] === '(') {
                const target = parseLinkTarget(input, closeBracket + 1);
                if (target !== null) {
                    const labelHtml = renderInline(input.slice(i + 1, closeBracket), allowHtml, depth + 1);
                    const safeHref = sanitizeLinkUrl(target.url);
                    if (safeHref !== null) {
                        const titleAttr =
                            target.title !== null ? ` title="${escapeHtml(target.title)}"` : '';
                        output += `<a href="${escapeHtml(safeHref)}" target="_blank" rel="noopener noreferrer"${titleAttr}>${labelHtml}</a>`;
                    } else {
                        output += labelHtml;
                    }
                    i = target.endIndex;
                    continue;
                }
            }
        }

        // Strikethrough: ~~text~~
        if (ch === '~' && input[i + 1] === '~') {
            const closeIdx = findMatchingDelimiter(input, i, '~~', false);
            if (closeIdx > i + 2) {
                output += `<s>${renderInline(input.slice(i + 2, closeIdx), allowHtml, depth + 1)}</s>`;
                i = closeIdx + 2;
                continue;
            }
        }

        // Bold + Italic: ***text*** or ___text___
        if ((ch === '*' || ch === '_') && input.startsWith(ch.repeat(3), i)) {
            const boundary = ch === '_';
            const prevChar = input[i - 1] ?? '';
            const nextChar = input[i + 3] ?? '';
            if (
                nextChar !== ' ' &&
                nextChar !== '\t' &&
                (!boundary || !WORD_CHAR_RE.test(prevChar))
            ) {
                const closeIdx = findMatchingDelimiter(input, i, ch.repeat(3), boundary);
                if (closeIdx > i + 3) {
                    const inner = renderInline(input.slice(i + 3, closeIdx), allowHtml, depth + 1);
                    output += `<strong><em>${inner}</em></strong>`;
                    i = closeIdx + 3;
                    continue;
                }
            }
        }

        // Bold: **text** or __text__
        if ((ch === '*' || ch === '_') && input[i + 1] === ch) {
            const boundary = ch === '_';
            const prevChar = input[i - 1] ?? '';
            const nextChar = input[i + 2] ?? '';
            if (
                nextChar !== ' ' &&
                nextChar !== '\t' &&
                (!boundary || !WORD_CHAR_RE.test(prevChar))
            ) {
                const closeIdx = findMatchingDelimiter(input, i, ch.repeat(2), boundary);
                if (closeIdx > i + 2) {
                    const inner = renderInline(input.slice(i + 2, closeIdx), allowHtml, depth + 1);
                    output += `<strong>${inner}</strong>`;
                    i = closeIdx + 2;
                    continue;
                }
            }
        }

        // Italic: *text* or _text_
        if (ch === '*' || ch === '_') {
            const boundary = ch === '_';
            const prevChar = input[i - 1] ?? '';
            const nextChar = input[i + 1] ?? '';
            if (
                nextChar !== '' &&
                nextChar !== ' ' &&
                nextChar !== '\t' &&
                nextChar !== ch &&
                (!boundary || !WORD_CHAR_RE.test(prevChar))
            ) {
                const closeIdx = findMatchingDelimiter(input, i, ch, boundary);
                if (closeIdx > i + 1) {
                    const inner = renderInline(input.slice(i + 1, closeIdx), allowHtml, depth + 1);
                    output += `<em>${inner}</em>`;
                    i = closeIdx + 1;
                    continue;
                }
            }
        }

        output += allowHtml ? ch : escapeHtml(ch);
        i += 1;
    }

    return output;
}

function isBlockStart(line: string): boolean {
    return (
        line.trim() === '' ||
        FENCE_OPEN_RE.test(line) ||
        HEADING_RE.test(line) ||
        HR_RE.test(line) ||
        BLOCKQUOTE_RE.test(line) ||
        UL_ITEM_RE.test(line) ||
        OL_ITEM_RE.test(line)
    );
}

function renderBlocks(lines: readonly string[], allowHtml: boolean, depth = 0): string {
    if (depth >= MAX_BLOCK_DEPTH) {
        const fallback = lines.map((line) => (allowHtml ? line : escapeHtml(line))).join('<br>');
        return fallback ? `<p>${fallback}</p>` : '';
    }

    const blocks: string[] = [];
    let i = 0;

    while (i < lines.length) {
        const line = lines[i] ?? '';

        if (line.trim() === '') {
            i += 1;
            continue;
        }

        // Fenced code block
        const fenceMatch = FENCE_OPEN_RE.exec(line);
        if (fenceMatch) {
            const fence = fenceMatch[1] ?? '```';
            const markerChar = fence[0] ?? '`';
            const markerLen = fence.length;
            const codeLines: string[] = [];
            i += 1;
            while (i < lines.length) {
                const current = lines[i] ?? '';
                if (isClosingFence(current, markerChar, markerLen)) {
                    i += 1;
                    break;
                }
                codeLines.push(current);
                i += 1;
            }
            blocks.push(`<pre><code>${escapeHtml(codeLines.join('\n'))}</code></pre>`);
            continue;
        }

        // Heading
        const headingMatch = HEADING_RE.exec(line);
        if (headingMatch) {
            const level = Math.min(6, Math.max(1, (headingMatch[1] ?? '#').length));
            const content = (headingMatch[2] ?? '').trim();
            blocks.push(`<h${level}>${renderInline(content, allowHtml)}</h${level}>`);
            i += 1;
            continue;
        }

        // Horizontal rule
        if (HR_RE.test(line)) {
            blocks.push('<hr>');
            i += 1;
            continue;
        }

        // Blockquote
        if (BLOCKQUOTE_RE.test(line)) {
            const quoteLines: string[] = [];
            while (i < lines.length) {
                const current = lines[i] ?? '';
                if (!BLOCKQUOTE_RE.test(current)) {
                    break;
                }
                quoteLines.push(current.replace(BLOCKQUOTE_RE, ''));
                i += 1;
            }
            blocks.push(`<blockquote>${renderBlocks(quoteLines, allowHtml, depth + 1)}</blockquote>`);
            continue;
        }

        // Unordered list
        if (UL_ITEM_RE.test(line)) {
            const items: string[] = [];
            while (i < lines.length) {
                const current = lines[i] ?? '';
                const match = UL_ITEM_RE.exec(current);
                if (!match) {
                    break;
                }
                items.push(`<li>${renderInline(match[1] ?? '', allowHtml)}</li>`);
                i += 1;
            }
            blocks.push(`<ul>${items.join('')}</ul>`);
            continue;
        }

        // Ordered list
        if (OL_ITEM_RE.test(line)) {
            const items: string[] = [];
            while (i < lines.length) {
                const current = lines[i] ?? '';
                const match = OL_ITEM_RE.exec(current);
                if (!match) {
                    break;
                }
                items.push(`<li>${renderInline(match[1] ?? '', allowHtml)}</li>`);
                i += 1;
            }
            blocks.push(`<ol>${items.join('')}</ol>`);
            continue;
        }

        // Paragraph
        const paragraphLines: string[] = [line];
        i += 1;
        while (i < lines.length) {
            const current = lines[i] ?? '';
            if (isBlockStart(current)) {
                break;
            }
            paragraphLines.push(current);
            i += 1;
        }
        const paragraphHtml = paragraphLines
            .map((pLine) => renderInline(pLine, allowHtml))
            .join('<br>');
        blocks.push(`<p>${paragraphHtml}</p>`);
    }

    return blocks.join('\n');
}

/**
 * Deterministically renders Markdown into sanitized HTML.
 * When `allowHtml` is `false` (default), raw HTML tokens are escaped prior to sanitization.
 * Output is ALWAYS piped through `sanitizeHtml()`.
 */
export function renderSafeMarkdown(
    markdown: string | null | undefined,
    allowHtml = false,
): string {
    if (typeof markdown !== 'string' || markdown.length === 0) {
        return '';
    }
    const normalized = markdown.replace(/\r\n?/g, '\n');
    const rawHtml = renderBlocks(normalized.split('\n'), allowHtml);
    return sanitizeHtml(rawHtml);
}
