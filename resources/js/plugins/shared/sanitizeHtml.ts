const CONTROL_CHAR_RE = /[\x00-\x1F\x7F]/;
const DATA_IMAGE_BASE64_RE = /^data:image\/(?:png|jpeg|webp|gif);base64,[A-Za-z0-9+/=]+$/i;
const NUMERIC_DIMENSION_RE = /^\d+(?:\.\d+)?$/;
const SAFE_COLOR_RE =
    /^(?:none|currentcolor|transparent|[a-z]{3,24}|#[0-9a-f]{3,4}|#[0-9a-f]{6}|#[0-9a-f]{8}|rgba?\(\s*\d{1,3}(?:\.\d+)?%?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%?(?:\s*(?:,|\/)\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\)|hsla?\(\s*-?\d+(?:\.\d+)?(?:deg|rad|grad|turn)?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%(?:\s*(?:,|\/)\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\)|oklch\(\s*\d+(?:\.\d+)?%?\s+\d+(?:\.\d+)?%?\s+-?\d+(?:\.\d+)?(?:deg|rad|grad|turn)?(?:\s*\/\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\))$/i;
const SVG_VIEWBOX_RE = /^-?\d+(?:\.\d+)?[\s,]+-?\d+(?:\.\d+)?[\s,]+\d+(?:\.\d+)?[\s,]+\d+(?:\.\d+)?$/;
const SVG_PATH_D_RE = /^[MmLlHhVvCcSsQqTtAaZz0-9eE.,\s+\-]+$/;
const SVG_POINTS_RE = /^[0-9eE.,\s+\-]+$/;
const SVG_NUMBER_RE = /^-?\d+(?:\.\d+)?$/;
const SVG_DRAWABLE_TAGS: ReadonlySet<string> = new Set([
    'path',
    'polyline',
    'line',
    'circle',
    'rect',
]);
const UNSAFE_SVG_VALUE_RE = /(?:url\s*\(|javascript:|vbscript:|data:|expression\s*\()/i;
const SVG_LINE_CAPS = new Set(['butt', 'round', 'square']);
const SVG_LINE_JOINS = new Set(['miter', 'round', 'bevel', 'arcs', 'miter-clip']);
const SAFE_REL_TOKENS = new Set(['noopener', 'noreferrer', 'nofollow', 'ugc', 'sponsored']);

const MAX_URL_LENGTH = 2048;
const MAX_DATA_IMAGE_LENGTH = 2_000_000;
const MAX_SVG_BYTES = 512 * 1024;
const MAX_SVG_DEPTH = 32;
const MAX_SVG_PATH_LENGTH = 256_000;
const MAX_DEPTH = 64;
const MAX_ATTR_TEXT_LENGTH = 512;
const MAX_DIMENSION = 4096;
const XHTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';
const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

/**
 * Master allowlist of safe HTML tags permitted by `sanitizeHtml`.
 * Caller-supplied `allowedTags` always intersect this list and never widen it.
 */
export const MASTER_ALLOWED_TAGS: ReadonlySet<string> = new Set([
    'p',
    'br',
    'hr',
    'strong',
    'b',
    'em',
    'i',
    'u',
    's',
    'code',
    'pre',
    'blockquote',
    'ul',
    'ol',
    'li',
    'h1',
    'h2',
    'h3',
    'h4',
    'h5',
    'h6',
    'a',
    'img',
    'span',
]);

const DROPPED_SUBTREE_TAGS: ReadonlySet<string> = new Set([
    'script',
    'style',
    'iframe',
    'frame',
    'frameset',
    'object',
    'embed',
    'svg',
    'math',
    'form',
    'noscript',
    'template',
    'noembed',
    'noframes',
    'textarea',
    'title',
    'xmp',
    'plaintext',
    'applet',
    'base',
    'link',
    'meta',
    'head',
    'audio',
    'video',
    'source',
    'track',
    'canvas',
    'input',
    'button',
    'select',
    'option',
    'optgroup',
]);

const VOID_TAGS: ReadonlySet<string> = new Set(['br', 'hr', 'img']);

export function escapeHtml(text: string): string {
    return text
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function escapeXmlAttr(value: string): string {
    return value
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

function sanitizePlainAttr(raw: string | null, maxLength = MAX_ATTR_TEXT_LENGTH): string | null {
    if (raw === null) {
        return null;
    }
    const cleaned = raw.replace(/[\x00-\x1F\x7F]/g, '').trim();
    if (cleaned.length === 0) {
        return null;
    }
    return cleaned.slice(0, maxLength);
}

function clampDimension(raw: string | null): string | null {
    if (raw === null) {
        return null;
    }
    const trimmed = raw.trim();
    if (!NUMERIC_DIMENSION_RE.test(trimmed)) {
        return null;
    }
    const parsed = Number(trimmed);
    if (!Number.isFinite(parsed)) {
        return null;
    }
    const clamped = Math.min(MAX_DIMENSION, Math.max(1, Math.round(parsed)));
    return String(clamped);
}

function clampOpacity(raw: string | null): string | null {
    if (raw === null) {
        return null;
    }
    const trimmed = raw.trim();
    if (!NUMERIC_DIMENSION_RE.test(trimmed)) {
        return null;
    }
    const parsed = Number(trimmed);
    if (!Number.isFinite(parsed)) {
        return null;
    }
    return String(Math.min(1, Math.max(0, parsed)));
}

function clampStrokeWidth(raw: string | null): string | null {
    if (raw === null) {
        return null;
    }
    const trimmed = raw.trim();
    if (!NUMERIC_DIMENSION_RE.test(trimmed)) {
        return null;
    }
    const parsed = Number(trimmed);
    if (!Number.isFinite(parsed) || parsed <= 0) {
        return null;
    }
    return String(Math.min(64, Math.max(0.1, parsed)));
}

function sanitizeSvgNumber(raw: string | null, min?: number, max?: number): string | null {
    if (raw === null) {
        return null;
    }
    const trimmed = raw.trim();
    if (!SVG_NUMBER_RE.test(trimmed)) {
        return null;
    }
    const parsed = Number(trimmed);
    if (!Number.isFinite(parsed)) {
        return null;
    }
    if (min !== undefined && parsed < min) {
        return null;
    }
    if (max !== undefined && parsed > max) {
        return null;
    }
    return trimmed;
}

function sanitizeSvgColor(raw: string | null): string | null {
    if (raw === null) {
        return null;
    }
    const trimmed = raw.trim();
    if (trimmed.length === 0 || trimmed.length > 64) {
        return null;
    }
    if (CONTROL_CHAR_RE.test(trimmed) || UNSAFE_SVG_VALUE_RE.test(trimmed)) {
        return null;
    }
    return SAFE_COLOR_RE.test(trimmed) ? trimmed : null;
}

/**
 * Validates an anchor `href`: permits `http:`, `https:`, `mailto:`, and safe relative URLs (`/...`, `#...`).
 * Rejects protocol-relative `//`, backslashes, `user:pass@`, and unsafe schemes (`javascript:`, `vbscript:`, `data:`).
 */
export function sanitizeLinkUrl(rawUrl: string | null | undefined): string | null {
    if (typeof rawUrl !== 'string' || rawUrl.length === 0) {
        return null;
    }
    if (CONTROL_CHAR_RE.test(rawUrl)) {
        return null;
    }
    const trimmed = rawUrl.trim();
    if (trimmed.length === 0 || trimmed.length > MAX_URL_LENGTH) {
        return null;
    }
    if (trimmed.includes('\\') || trimmed.startsWith('//')) {
        return null;
    }

    const compact = trimmed.replace(/[\x00-\x20\x7F]+/g, '');
    if (compact.length === 0) {
        return null;
    }

    const schemeMatch = /^([a-z][a-z0-9+.\-]*):/i.exec(compact);
    if (schemeMatch) {
        const scheme = schemeMatch[1]?.toLowerCase() ?? '';
        if (scheme === 'mailto') {
            return /^mailto:/i.test(trimmed) && trimmed.length > 7 ? trimmed : null;
        }
        if (scheme !== 'http' && scheme !== 'https') {
            return null;
        }
        if (!/^https?:\/\//i.test(trimmed)) {
            return null;
        }
        try {
            const parsed = new URL(trimmed);
            const protocol = parsed.protocol.toLowerCase();
            if (protocol !== 'http:' && protocol !== 'https:') {
                return null;
            }
            if (parsed.username !== '' || parsed.password !== '' || parsed.hostname === '') {
                return null;
            }
            return parsed.href;
        } catch {
            return null;
        }
    }

    if (/^[^/?#]*:/.test(compact)) {
        return null;
    }

    return trimmed;
}

/**
 * Validates an image `src`: permits `http:`, `https:`, relative `/`, or base64 PNG/JPEG/WEBP/GIF data URIs.
 * Explicitly rejects `javascript:`, `vbscript:`, `data:text/html`, and `data:image/svg+xml`.
 */
export function sanitizeImageUrl(rawUrl: string | null | undefined): string | null {
    if (typeof rawUrl !== 'string' || rawUrl.length === 0) {
        return null;
    }
    if (CONTROL_CHAR_RE.test(rawUrl)) {
        return null;
    }
    const trimmed = rawUrl.trim();
    if (trimmed.length === 0) {
        return null;
    }

    if (trimmed.toLowerCase().startsWith('data:')) {
        if (trimmed.length > MAX_DATA_IMAGE_LENGTH) {
            return null;
        }
        return DATA_IMAGE_BASE64_RE.test(trimmed) ? trimmed : null;
    }

    if (trimmed.length > MAX_URL_LENGTH || trimmed.includes('\\')) {
        return null;
    }

    if (trimmed.startsWith('/')) {
        if (trimmed.startsWith('//') || trimmed.startsWith('/\\')) {
            return null;
        }
        return trimmed;
    }

    try {
        const parsed = new URL(trimmed);
        const protocol = parsed.protocol.toLowerCase();
        if (protocol !== 'http:' && protocol !== 'https:') {
            return null;
        }
        if (parsed.username !== '' || parsed.password !== '') {
            return null;
        }
        return parsed.href;
    } catch {
        return null;
    }
}

function resolveAllowedTags(allowedTags?: readonly string[] | null): ReadonlySet<string> {
    if (allowedTags === undefined || allowedTags === null) {
        return MASTER_ALLOWED_TAGS;
    }
    const effective = new Set<string>();
    for (const rawTag of allowedTags) {
        if (typeof rawTag !== 'string') {
            continue;
        }
        const normalized = rawTag.trim().toLowerCase();
        if (MASTER_ALLOWED_TAGS.has(normalized)) {
            effective.add(normalized);
        }
    }
    return effective;
}

function sanitizeChildren(
    sourceParent: Node,
    doc: Document,
    targetParent: Node,
    allowedTags: ReadonlySet<string>,
    depth: number,
): void {
    if (depth >= MAX_DEPTH) {
        return;
    }
    const children = sourceParent.childNodes;
    for (let i = 0; i < children.length; i += 1) {
        const child = children[i];
        if (child) {
            sanitizeNode(child, doc, targetParent, allowedTags, depth + 1);
        }
    }
}

function sanitizeNode(
    node: Node,
    doc: Document,
    targetParent: Node,
    allowedTags: ReadonlySet<string>,
    depth: number,
): void {
    if (node.nodeType === 3) {
        const text = node.nodeValue;
        if (text !== null && text.length > 0) {
            targetParent.appendChild(doc.createTextNode(text));
        }
        return;
    }

    if (node.nodeType !== 1) {
        // Strip comments, processing instructions, doctypes, and non-element nodes.
        return;
    }

    const el = node as Element;
    const tag = el.tagName.toLowerCase();

    if (
        DROPPED_SUBTREE_TAGS.has(tag) ||
        (el.namespaceURI !== null && el.namespaceURI !== '' && el.namespaceURI !== XHTML_NAMESPACE)
    ) {
        return;
    }

    if (!allowedTags.has(tag)) {
        sanitizeChildren(el, doc, targetParent, allowedTags, depth);
        return;
    }

    if (tag === 'span') {
        const hasMentionClass = el.classList.contains('fb-mention');
        const mentionId = sanitizePlainAttr(el.getAttribute('data-mention-id'), 128);
        if (!hasMentionClass || mentionId === null) {
            sanitizeChildren(el, doc, targetParent, allowedTags, depth);
            return;
        }

        const cleanSpan = doc.createElement('span');
        cleanSpan.setAttribute('class', 'fb-mention');
        cleanSpan.setAttribute('data-mention-id', mentionId);
        const mentionLabel = sanitizePlainAttr(el.getAttribute('data-mention-label'), 200);
        if (mentionLabel !== null) {
            cleanSpan.setAttribute('data-mention-label', mentionLabel);
        }
        const chipText = el.textContent ?? '';
        if (chipText.length > 0) {
            cleanSpan.appendChild(doc.createTextNode(chipText));
        }
        targetParent.appendChild(cleanSpan);
        return;
    }

    if (tag === 'a') {
        const safeHref = sanitizeLinkUrl(el.getAttribute('href'));
        if (safeHref === null) {
            sanitizeChildren(el, doc, targetParent, allowedTags, depth);
            return;
        }

        const cleanLink = doc.createElement('a');
        cleanLink.setAttribute('href', safeHref);

        const title = sanitizePlainAttr(el.getAttribute('title'), 256);
        if (title !== null) {
            cleanLink.setAttribute('title', title);
        }

        const rawTarget = el.getAttribute('target')?.trim().toLowerCase();
        if (rawTarget === '_blank') {
            cleanLink.setAttribute('target', '_blank');
            cleanLink.setAttribute('rel', 'noopener noreferrer');
        } else {
            if (rawTarget === '_self') {
                cleanLink.setAttribute('target', '_self');
            }
            const rawRel = el.getAttribute('rel');
            if (rawRel !== null) {
                const relTokens = rawRel
                    .toLowerCase()
                    .split(/\s+/)
                    .filter((token) => SAFE_REL_TOKENS.has(token));
                if (relTokens.length > 0) {
                    cleanLink.setAttribute('rel', [...new Set(relTokens)].join(' '));
                }
            }
        }

        sanitizeChildren(el, doc, cleanLink, allowedTags, depth);
        targetParent.appendChild(cleanLink);
        return;
    }

    if (tag === 'img') {
        const safeSrc = sanitizeImageUrl(el.getAttribute('src'));
        if (safeSrc === null) {
            return;
        }

        const cleanImg = doc.createElement('img');
        cleanImg.setAttribute('src', safeSrc);

        const alt = el.getAttribute('alt');
        if (alt !== null) {
            const cleanedAlt = alt.replace(/[\x00-\x1F\x7F]/g, '').slice(0, MAX_ATTR_TEXT_LENGTH);
            cleanImg.setAttribute('alt', cleanedAlt);
        }

        const title = sanitizePlainAttr(el.getAttribute('title'), 256);
        if (title !== null) {
            cleanImg.setAttribute('title', title);
        }

        const width = clampDimension(el.getAttribute('width'));
        if (width !== null) {
            cleanImg.setAttribute('width', width);
        }

        const height = clampDimension(el.getAttribute('height'));
        if (height !== null) {
            cleanImg.setAttribute('height', height);
        }

        targetParent.appendChild(cleanImg);
        return;
    }

    const cleanEl = doc.createElement(tag);
    if (!VOID_TAGS.has(tag)) {
        sanitizeChildren(el, doc, cleanEl, allowedTags, depth);
    }
    targetParent.appendChild(cleanEl);
}

/**
 * Sanitizes untrusted HTML using `DOMParser` strict allowlist tree walking (never regex).
 * Caller `allowedTags` strictly intersects `MASTER_ALLOWED_TAGS` and can never widen it.
 */
export function sanitizeHtml(
    html: string | null | undefined,
    allowedTags?: readonly string[] | null,
): string {
    if (typeof html !== 'string' || html.length === 0) {
        return '';
    }

    const effectiveAllowed = resolveAllowedTags(allowedTags);

    if (typeof DOMParser === 'undefined') {
        return escapeHtml(html);
    }

    const parsed = new DOMParser().parseFromString(html, 'text/html');
    const container = parsed.createElement('div');
    sanitizeChildren(parsed.body, parsed, container, effectiveAllowed, 0);
    return container.innerHTML;
}

function appendSvgPaintAttrs(el: Element, attrs: string[]): void {
    const fill = sanitizeSvgColor(el.getAttribute('fill'));
    if (fill !== null) {
        attrs.push(`fill="${escapeXmlAttr(fill)}"`);
    }

    const stroke = sanitizeSvgColor(el.getAttribute('stroke'));
    if (stroke !== null) {
        attrs.push(`stroke="${escapeXmlAttr(stroke)}"`);
    }

    const strokeWidth = clampStrokeWidth(el.getAttribute('stroke-width'));
    if (strokeWidth !== null) {
        attrs.push(`stroke-width="${escapeXmlAttr(strokeWidth)}"`);
    }

    const lineCap = el.getAttribute('stroke-linecap')?.trim().toLowerCase() ?? '';
    if (SVG_LINE_CAPS.has(lineCap)) {
        attrs.push(`stroke-linecap="${lineCap}"`);
    }

    const lineJoin = el.getAttribute('stroke-linejoin')?.trim().toLowerCase() ?? '';
    if (SVG_LINE_JOINS.has(lineJoin)) {
        attrs.push(`stroke-linejoin="${lineJoin}"`);
    }

    const strokeOpacity = clampOpacity(el.getAttribute('stroke-opacity'));
    if (strokeOpacity !== null) {
        attrs.push(`stroke-opacity="${escapeXmlAttr(strokeOpacity)}"`);
    }

    const fillOpacity = clampOpacity(el.getAttribute('fill-opacity'));
    if (fillOpacity !== null) {
        attrs.push(`fill-opacity="${escapeXmlAttr(fillOpacity)}"`);
    }

    const opacity = clampOpacity(el.getAttribute('opacity'));
    if (opacity !== null) {
        attrs.push(`opacity="${escapeXmlAttr(opacity)}"`);
    }
}

function serializeSvgChildren(
    parent: Element,
    depth: number,
    state: { shapeCount: number },
): string {
    if (depth > MAX_SVG_DEPTH) {
        return '';
    }

    const parts: string[] = [];
    const children = parent.childNodes;
    for (let i = 0; i < children.length; i += 1) {
        const child = children[i];
        if (!child || child.nodeType !== 1) {
            continue;
        }
        const el = child as Element;
        const localName = el.localName.toLowerCase();
        const tagName = el.tagName.toLowerCase();
        if (localName !== tagName) {
            continue;
        }
        if (
            el.namespaceURI !== null &&
            el.namespaceURI !== '' &&
            el.namespaceURI !== SVG_NAMESPACE
        ) {
            continue;
        }

        if (localName === 'g') {
            const inner = serializeSvgChildren(el, depth + 1, state);
            if (inner.length === 0) {
                continue;
            }
            const groupAttrs: string[] = [];
            appendSvgPaintAttrs(el, groupAttrs);
            const attrStr = groupAttrs.length > 0 ? ` ${groupAttrs.join(' ')}` : '';
            parts.push(`<g${attrStr}>${inner}</g>`);
            continue;
        }

        if (!SVG_DRAWABLE_TAGS.has(localName)) {
            continue;
        }

        const shapeAttrs: string[] = [];
        if (localName === 'path') {
            const rawD = el.getAttribute('d')?.trim() ?? '';
            if (
                rawD.length === 0 ||
                rawD.length > MAX_SVG_PATH_LENGTH ||
                !SVG_PATH_D_RE.test(rawD) ||
                UNSAFE_SVG_VALUE_RE.test(rawD)
            ) {
                continue;
            }
            shapeAttrs.push(`d="${escapeXmlAttr(rawD)}"`);
        } else if (localName === 'polyline') {
            const rawPoints = el.getAttribute('points')?.trim() ?? '';
            if (
                rawPoints.length === 0 ||
                rawPoints.length > MAX_SVG_PATH_LENGTH ||
                !SVG_POINTS_RE.test(rawPoints) ||
                UNSAFE_SVG_VALUE_RE.test(rawPoints)
            ) {
                continue;
            }
            shapeAttrs.push(`points="${escapeXmlAttr(rawPoints)}"`);
        } else if (localName === 'line') {
            const x1 = sanitizeSvgNumber(el.getAttribute('x1'));
            const y1 = sanitizeSvgNumber(el.getAttribute('y1'));
            const x2 = sanitizeSvgNumber(el.getAttribute('x2'));
            const y2 = sanitizeSvgNumber(el.getAttribute('y2'));
            if (x1 === null || y1 === null || x2 === null || y2 === null) {
                continue;
            }
            shapeAttrs.push(`x1="${escapeXmlAttr(x1)}"`);
            shapeAttrs.push(`y1="${escapeXmlAttr(y1)}"`);
            shapeAttrs.push(`x2="${escapeXmlAttr(x2)}"`);
            shapeAttrs.push(`y2="${escapeXmlAttr(y2)}"`);
        } else if (localName === 'circle') {
            const cx = sanitizeSvgNumber(el.getAttribute('cx'));
            const cy = sanitizeSvgNumber(el.getAttribute('cy'));
            const r = sanitizeSvgNumber(el.getAttribute('r'), 0, MAX_DIMENSION);
            if (r === null || Number(r) <= 0) {
                continue;
            }
            if (cx !== null) shapeAttrs.push(`cx="${escapeXmlAttr(cx)}"`);
            if (cy !== null) shapeAttrs.push(`cy="${escapeXmlAttr(cy)}"`);
            shapeAttrs.push(`r="${escapeXmlAttr(r)}"`);
        } else if (localName === 'rect') {
            const x = sanitizeSvgNumber(el.getAttribute('x'));
            const y = sanitizeSvgNumber(el.getAttribute('y'));
            const width = sanitizeSvgNumber(el.getAttribute('width'), 0, MAX_DIMENSION);
            const height = sanitizeSvgNumber(el.getAttribute('height'), 0, MAX_DIMENSION);
            const rx = sanitizeSvgNumber(el.getAttribute('rx'), 0, MAX_DIMENSION);
            const ry = sanitizeSvgNumber(el.getAttribute('ry'), 0, MAX_DIMENSION);
            if (width === null || Number(width) <= 0 || height === null || Number(height) <= 0) {
                continue;
            }
            if (x !== null) shapeAttrs.push(`x="${escapeXmlAttr(x)}"`);
            if (y !== null) shapeAttrs.push(`y="${escapeXmlAttr(y)}"`);
            shapeAttrs.push(`width="${escapeXmlAttr(width)}"`);
            shapeAttrs.push(`height="${escapeXmlAttr(height)}"`);
            if (rx !== null) shapeAttrs.push(`rx="${escapeXmlAttr(rx)}"`);
            if (ry !== null) shapeAttrs.push(`ry="${escapeXmlAttr(ry)}"`);
        }

        appendSvgPaintAttrs(el, shapeAttrs);
        state.shapeCount += 1;
        parts.push(`<${localName} ${shapeAttrs.join(' ')} />`);
    }

    return parts.join('');
}

/**
 * Sanitizes an SVG signature payload using a strict vector-shape XML DOM allowlist
 * (`svg`, `g`, `path`, `polyline`, `line`, `circle`, `rect` up to depth 32).
 * Rejects `<script>`, `<foreignObject>`, `<use>`, comments, doctypes, `on*`, `style`,
 * `href`/`xlink:href`, and any `url(...)` values. Returns `''` when invalid or empty.
 */
export function sanitizeSignatureSvg(svg: string | null | undefined): string {
    if (typeof svg !== 'string') {
        return '';
    }
    const trimmed = svg.trim();
    if (trimmed.length === 0 || trimmed.includes('\0')) {
        return '';
    }
    const byteLength =
        typeof TextEncoder !== 'undefined' ? new TextEncoder().encode(trimmed).length : trimmed.length;
    if (byteLength > MAX_SVG_BYTES) {
        return '';
    }
    if (
        /<!\s*(?:DOCTYPE|ENTITY)\b/i.test(trimmed) ||
        /<\?\s*xml-stylesheet\b/i.test(trimmed)
    ) {
        return '';
    }
    if (typeof DOMParser === 'undefined') {
        return '';
    }

    const parsed = new DOMParser().parseFromString(trimmed, 'image/svg+xml');
    if (parsed.doctype !== null) {
        return '';
    }
    if (parsed.querySelector('parsererror') !== null) {
        return '';
    }

    const root = parsed.documentElement;
    if (!root) {
        return '';
    }
    const rootLocalName = root.localName.toLowerCase();
    const rootTagName = root.tagName.toLowerCase();
    if (rootLocalName !== 'svg' || rootTagName !== 'svg') {
        return '';
    }
    if (
        root.namespaceURI !== null &&
        root.namespaceURI !== '' &&
        root.namespaceURI !== SVG_NAMESPACE
    ) {
        return '';
    }

    const svgAttrs: string[] = [`xmlns="${SVG_NAMESPACE}"`];

    const width = clampDimension(root.getAttribute('width'));
    if (width !== null) {
        svgAttrs.push(`width="${escapeXmlAttr(width)}"`);
    }

    const height = clampDimension(root.getAttribute('height'));
    if (height !== null) {
        svgAttrs.push(`height="${escapeXmlAttr(height)}"`);
    }

    const rawViewBox = root.getAttribute('viewBox')?.trim() ?? null;
    if (rawViewBox !== null && SVG_VIEWBOX_RE.test(rawViewBox) && !UNSAFE_SVG_VALUE_RE.test(rawViewBox)) {
        svgAttrs.push(`viewBox="${escapeXmlAttr(rawViewBox)}"`);
    }

    const rootFill = sanitizeSvgColor(root.getAttribute('fill'));
    if (rootFill !== null) {
        svgAttrs.push(`fill="${escapeXmlAttr(rootFill)}"`);
    }

    const rootStroke = sanitizeSvgColor(root.getAttribute('stroke'));
    if (rootStroke !== null) {
        svgAttrs.push(`stroke="${escapeXmlAttr(rootStroke)}"`);
    }

    if (root.getAttribute('role')?.trim() === 'img') {
        svgAttrs.push('role="img"');
    }

    const ariaLabel = sanitizePlainAttr(root.getAttribute('aria-label'), 256);
    if (ariaLabel !== null && !UNSAFE_SVG_VALUE_RE.test(ariaLabel)) {
        svgAttrs.push(`aria-label="${escapeXmlAttr(ariaLabel)}"`);
    }

    const state = { shapeCount: 0 };
    const body = serializeSvgChildren(root, 1, state);
    if (state.shapeCount === 0 || body.length === 0) {
        return '';
    }

    return `<svg ${svgAttrs.join(' ')}>${body}</svg>`;
}
