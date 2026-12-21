import { describe, expect, it } from 'vitest';
import { renderSafeMarkdown } from '@/plugins/markdown';
import {
    sanitizeHtml,
    sanitizeImageUrl,
    sanitizeLinkUrl,
    sanitizeSignatureSvg,
} from '@/plugins/rich-text';

describe('sanitizeHtml', () => {
    it('strips dangerous elements and their subtrees completely including PHP parity tags', () => {
        const payload = [
            '<script>alert("xss")</script>',
            '<style>body{display:none}</style>',
            '<iframe src="https://evil.example">fallback</iframe>',
            '<object data="evil.swf"><param name="x" value="1"></object>',
            '<embed src="evil.swf">',
            '<audio src="a.mp3">audio fallback</audio>',
            '<video src="v.mp4"><source src="v.webm"><track src="t.vtt"></video>',
            '<canvas>canvas fallback</canvas>',
            '<select><optgroup label="g"><option>1</option></optgroup></select>',
            // Keep nested <svg><script> in its own assertion below: happy-dom 21's HTML parser
            // swallows trailing siblings after <script> inside <svg>.
            '<svg><circle r="5"/></svg>',
            '<math><mtext>evil</mtext></math>',
            '<form action="https://evil.example"><input name="pw"></form>',
            '<!-- secret comment -->',
            '<p>Safe content</p>',
        ].join('');

        const clean = sanitizeHtml(payload);

        expect(clean).toBe('<p>Safe content</p>');
        expect(clean).not.toContain('<script');
        expect(clean).not.toContain('alert(');
        expect(clean).not.toContain('<style');
        expect(clean).not.toContain('<iframe');
        expect(clean).not.toContain('<object');
        expect(clean).not.toContain('<embed');
        expect(clean).not.toContain('<audio');
        expect(clean).not.toContain('<video');
        expect(clean).not.toContain('<source');
        expect(clean).not.toContain('<track');
        expect(clean).not.toContain('<canvas');
        expect(clean).not.toContain('<optgroup');
        expect(clean).not.toContain('<svg');
        expect(clean).not.toContain('<math');
        expect(clean).not.toContain('<form');
        expect(clean).not.toContain('<!--');

        expect(sanitizeHtml('<p>Before</p><frame src="https://evil.example">')).toBe('<p>Before</p>');
        expect(sanitizeHtml('<p>Before</p><frameset><frame src="x"></frameset>')).toBe('<p>Before</p>');
        expect(sanitizeHtml('<p>Before</p><plaintext><b>raw</b>')).toBe('<p>Before</p>');

        const nestedSvgScript = sanitizeHtml(
            '<p>Before</p><svg><script>alert(1)</script><circle r="5"/></svg>',
        );
        expect(nestedSvgScript).toBe('<p>Before</p>');
        expect(sanitizeHtml('<svg><script>alert(1)</script><circle r="5"/></svg>')).toBe('');
    });

    it('strips all event handlers, style, srcdoc, and formaction attributes', () => {
        const payload =
            '<p onclick="alert(1)" onmouseover="evil()" style="color:red" srcdoc="<script>" formaction="https://evil.example">Hello</p>' +
            '<strong ONFOCUS="alert(2)">Bold</strong>';

        const clean = sanitizeHtml(payload);

        expect(clean).toBe('<p>Hello</p><strong>Bold</strong>');
        expect(clean.toLowerCase()).not.toContain('onclick');
        expect(clean.toLowerCase()).not.toContain('onmouseover');
        expect(clean.toLowerCase()).not.toContain('onfocus');
        expect(clean.toLowerCase()).not.toContain('style=');
        expect(clean.toLowerCase()).not.toContain('srcdoc');
        expect(clean.toLowerCase()).not.toContain('formaction');
    });

    it('validates anchor hrefs including relative links, target="_self", rel="sponsored", and unwraps bare anchors', () => {
        expect(sanitizeLinkUrl('https://example.com/docs')).toBe('https://example.com/docs');
        expect(sanitizeLinkUrl('http://example.com')).toBe('http://example.com/');
        expect(sanitizeLinkUrl('mailto:team@example.com')).toBe('mailto:team@example.com');
        expect(sanitizeLinkUrl('/docs')).toBe('/docs');
        expect(sanitizeLinkUrl('#anchor')).toBe('#anchor');
        expect(sanitizeLinkUrl('./guide')).toBe('./guide');
        expect(sanitizeLinkUrl('?tab=1')).toBe('?tab=1');
        expect(sanitizeLinkUrl('javascript:alert(1)')).toBeNull();
        expect(sanitizeLinkUrl('java script:alert(1)')).toBeNull();
        expect(sanitizeLinkUrl('vbscript:msgbox(1)')).toBeNull();
        expect(sanitizeLinkUrl('data:text/html,<script>alert(1)</script>')).toBeNull();
        expect(sanitizeLinkUrl('java\tscript:alert(1)')).toBeNull();
        expect(sanitizeLinkUrl('//evil.example/path')).toBeNull();
        expect(sanitizeLinkUrl('/\\evil.example/path')).toBeNull();
        expect(sanitizeLinkUrl('\\evil')).toBeNull();
        expect(sanitizeLinkUrl('https://user:pass@example.com')).toBeNull();
        expect(sanitizeLinkUrl('user:pass@example.com')).toBeNull();

        const clean = sanitizeHtml(
            '<a href="https://example.com" target="_blank" onclick="x()">Docs</a>' +
                '<a href="/docs" target="_self" rel="sponsored nofollow evil">Internal</a>' +
                '<a href="#section">Jump</a>' +
                '<a target="_blank" rel="noopener">BareAnchor</a>' +
                '<a href="javascript:alert(1)">Bad</a>' +
                '<a href="vbscript:evil()">VbBad</a>' +
                '<a href="data:text/html;base64,PHNjcmlwdD4=">DataBad</a>',
        );

        expect(clean).toContain('href="https://example.com/"');
        expect(clean).toContain('target="_blank"');
        expect(clean).toContain('rel="noopener noreferrer"');
        expect(clean).toContain('href="/docs" target="_self" rel="sponsored nofollow"');
        expect(clean).toContain('href="#section"');
        expect(clean).toContain('BareAnchor');
        expect(clean).not.toContain('<a target="_blank"');
        expect(clean).toContain('Bad');
        expect(clean).toContain('VbBad');
        expect(clean).toContain('DataBad');
        expect(clean).not.toContain('javascript:');
        expect(clean).not.toContain('vbscript:');
        expect(clean).not.toContain('data:text/html');
        expect(clean).not.toContain('onclick');
    });

    it('preserves hr and img[title], validates image src URLs, and clamps width/height to 1..4096', () => {
        expect(sanitizeImageUrl('https://example.com/a.png')).toBe('https://example.com/a.png');
        expect(sanitizeImageUrl('http://example.com/a.jpg')).toBe('http://example.com/a.jpg');
        expect(sanitizeImageUrl('/uploads/photo.webp')).toBe('/uploads/photo.webp');
        expect(sanitizeImageUrl('data:image/png;base64,iVBORw0KGgo=')).toBe(
            'data:image/png;base64,iVBORw0KGgo=',
        );
        expect(sanitizeImageUrl('data:image/svg+xml;base64,PHN2Zz4=')).toBeNull();
        expect(sanitizeImageUrl('data:text/html;base64,PHNjcmlwdD4=')).toBeNull();
        expect(sanitizeImageUrl('javascript:alert(1)')).toBeNull();
        expect(sanitizeImageUrl('//evil.example/pic.png')).toBeNull();

        const clean = sanitizeHtml(
            '<hr>' +
                '<img src="javascript:alert(1)" onerror="evil()">' +
                '<img src="data:image/svg+xml;base64,PHN2Zz4=" alt="svg">' +
                '<img src="/images/ok.png" alt="Logo" title="Company logo" width="99999" height="0" onerror="x()">' +
                '<img src="https://example.com/pic.webp" width="not-a-number" height="240">',
        );

        expect(clean).toContain('<hr>');
        expect(clean).not.toContain('javascript:');
        expect(clean).not.toContain('svg+xml');
        expect(clean).not.toContain('onerror');
        expect(clean).toContain('src="/images/ok.png"');
        expect(clean).toContain('title="Company logo"');
        expect(clean).toContain('width="4096"');
        expect(clean).toContain('height="1"');
        expect(clean).toContain('src="https://example.com/pic.webp"');
        expect(clean).toContain('height="240"');
        expect(clean).not.toContain('not-a-number');
    });

    it('preserves mention chips only when both class and id are present and caps label at 200 chars', () => {
        const longLabel = 'A'.repeat(250);
        const clean = sanitizeHtml(
            `<p>Hi <span class="fb-mention evil" data-mention-id="u-42" data-mention-label="${longLabel}" onclick="evil()"><strong>@Alice</strong></span> and <span class="fb-mention">NoId</span> and <span data-mention-id="u-9">NoClass</span> and <span class="fake" onclick="evil()">Bob</span></p>`,
        );

        expect(clean).toBe(
            `<p>Hi <span class="fb-mention" data-mention-id="u-42" data-mention-label="${'A'.repeat(200)}">@Alice</span> and NoId and NoClass and Bob</p>`,
        );
        expect(clean).not.toContain('onclick');
        expect(clean).not.toContain('evil');
        expect(clean).not.toContain('class="fake"');
    });

    it('strictly intersects caller allowedTags with the master safe list and never widens it', () => {
        const input = '<p>Hello <strong>world</strong> <script>alert(1)</script><em>em</em></p>';

        expect(sanitizeHtml(input, ['p', 'script', 'iframe'])).toBe('<p>Hello world em</p>');
        expect(sanitizeHtml(input, [])).toBe('Hello world em');
    });
});

describe('sanitizeSignatureSvg', () => {
    it('keeps valid vector shapes, g groups, accessibility attrs, opacities, and oklch/CSS4 colors', () => {
        const mixed =
            '<svg xmlns="http://www.w3.org/2000/svg" width="320" height="120" viewBox="0 0 320 120" role="img" aria-label="Applicant signature" onload="alert(1)">' +
            '<script>alert(1)</script>' +
            '<foreignObject><div>evil</div></foreignObject>' +
            '<use href="https://evil.example/sprite.svg#a" />' +
            '<text x="10" y="20">spoof</text>' +
            '<g stroke="oklch(0.6 0.2 250 / 0.8)" stroke-opacity="1.5" fill-opacity="0.25">' +
            '<path d="M10 10 L100 50" fill="none" stroke="#111827" stroke-width="2" stroke-linecap="round" onclick="evil()" href="javascript:alert(1)" xlink:href="#x" />' +
            '<circle cx="50" cy="40" r="8" fill="rgb(17 24 39 / 0.5)" />' +
            '<rect x="10" y="20" width="30" height="15" rx="2" ry="2" fill="hsl(210deg 80% 40% / 50%)" />' +
            '<line x1="0" y1="0" x2="20" y2="20" stroke="#000" />' +
            '<polyline points="0,0 10,15 25,5" fill="none" stroke="#111" />' +
            '</g>' +
            '<path d="M0 0 L20 20" fill="url(#evil)" stroke="url(https://evil.example/x)" />' +
            '</svg>';

        const clean = sanitizeSignatureSvg(mixed);

        expect(clean).toContain('<svg xmlns="http://www.w3.org/2000/svg"');
        expect(clean).toContain('viewBox="0 0 320 120"');
        expect(clean).toContain('role="img"');
        expect(clean).toContain('aria-label="Applicant signature"');
        expect(clean).toContain('<g stroke="oklch(0.6 0.2 250 / 0.8)" stroke-opacity="1" fill-opacity="0.25">');
        expect(clean).toContain('d="M10 10 L100 50"');
        expect(clean).toContain('stroke="#111827"');
        expect(clean).toContain('<circle cx="50" cy="40" r="8" fill="rgb(17 24 39 / 0.5)" />');
        expect(clean).toContain('<rect x="10" y="20" width="30" height="15" rx="2" ry="2" fill="hsl(210deg 80% 40% / 50%)" />');
        expect(clean).toContain('<line x1="0" y1="0" x2="20" y2="20" stroke="#000" />');
        expect(clean).toContain('<polyline points="0,0 10,15 25,5" fill="none" stroke="#111" />');
        expect(clean).not.toContain('<script');
        expect(clean).not.toContain('<foreignObject');
        expect(clean).not.toContain('<use');
        expect(clean).not.toContain('<text');
        expect(clean).not.toContain('onload');
        expect(clean).not.toContain('onclick');
        expect(clean).not.toContain('href=');
        expect(clean).not.toContain('url(');
    });

    it('rejects empty SVGs, empty groups, excessive nesting, doctypes, and malformed XML', () => {
        expect(sanitizeSignatureSvg('<svg xmlns="http://www.w3.org/2000/svg"></svg>')).toBe('');
        expect(sanitizeSignatureSvg('<svg><g></g></svg>')).toBe('');
        expect(sanitizeSignatureSvg('<svg><g><script>alert(1)</script></g></svg>')).toBe('');
        expect(sanitizeSignatureSvg('<svg><script>alert(1)</script></svg>')).toBe('');
        expect(sanitizeSignatureSvg('<svg><foreignObject><p>x</p></foreignObject></svg>')).toBe('');
        expect(sanitizeSignatureSvg('<svg><use xlink:href="#x"/></svg>')).toBe('');
        const deep = `${'<g>'.repeat(33)}<path d="M0 0 L1 1"/>${'</g>'.repeat(33)}`;
        expect(sanitizeSignatureSvg(`<svg>${deep}</svg>`)).toBe('');
        expect(
            sanitizeSignatureSvg(
                '<!DOCTYPE svg [<!ENTITY xxe "boom">]><svg><path d="M0 0 L1 1"/></svg>',
            ),
        ).toBe('');
        expect(
            sanitizeSignatureSvg(
                '<?xml-stylesheet type="text/xsl" href="evil.xsl"?><svg><path d="M0 0 L1 1"/></svg>',
            ),
        ).toBe('');
        expect(sanitizeSignatureSvg('<svg><path d="M0 0 L1 1"')).toBe('');
        expect(sanitizeSignatureSvg('')).toBe('');
    });

    it('enforces positive geometry for circle/rect, all 4 coords for line, and allows ASCII named colors', () => {
        expect(sanitizeSignatureSvg('<svg><circle cx="10" cy="10" r="0" stroke="black" /></svg>')).toBe('');
        expect(sanitizeSignatureSvg('<svg><rect x="0" y="0" width="0" height="10" stroke="black" /></svg>')).toBe('');
        expect(sanitizeSignatureSvg('<svg><rect x="0" y="0" width="10" height="0" stroke="black" /></svg>')).toBe('');
        expect(sanitizeSignatureSvg('<svg><line x1="0" y1="0" stroke="black" /></svg>')).toBe('');

        const namedColorSvg = sanitizeSignatureSvg(
            '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0 L20 20" stroke="black" fill="none" /></svg>',
        );
        expect(namedColorSvg).toContain('stroke="black"');
        expect(namedColorSvg).toContain('fill="none"');
    });
});

describe('renderSafeMarkdown', () => {
    it('renders core markdown constructs safely', () => {
        const md = [
            '# Title',
            '',
            'Paragraph with **bold**, *italic*, ~~strike~~, and `<code>`.',
            '',
            '> Quoted **line**',
            '',
            '- Item A',
            '- Item B',
            '',
            '1. First',
            '2. Second',
            '',
            '```ts',
            'const x = "<script>";',
            '```',
            '',
            '---',
            '',
            '[Safe](https://example.com) and [Bad](javascript:alert(1))',
            '![Pic](/img/a.png) and ![BadSvg](data:image/svg+xml;base64,PHN2Zz4=)',
        ].join('\n');

        const html = renderSafeMarkdown(md);

        expect(html).toContain('<h1>Title</h1>');
        expect(html).toContain('<strong>bold</strong>');
        expect(html).toContain('<em>italic</em>');
        expect(html).toContain('<s>strike</s>');
        expect(html).toContain('<code>&lt;code&gt;</code>');
        expect(html).toContain('<blockquote><p>Quoted <strong>line</strong></p></blockquote>');
        expect(html).toContain('<ul><li>Item A</li><li>Item B</li></ul>');
        expect(html).toContain('<ol><li>First</li><li>Second</li></ol>');
        expect(html).toContain('<pre><code>const x = "&lt;script&gt;";</code></pre>');
        expect(html).toContain('<hr>');
        expect(html).toContain('href="https://example.com/"');
        expect(html).toContain('rel="noopener noreferrer"');
        expect(html).not.toContain('javascript:');
        expect(html).toContain('src="/img/a.png"');
        expect(html).not.toContain('svg+xml');
    });

    it('escapes raw HTML when allowHtml is false and sanitizes when allowHtml is true', () => {
        const payload = 'Hello <script>alert(1)</script> <b onclick="evil()">bold</b>';

        const escaped = renderSafeMarkdown(payload, false);
        expect(escaped).toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
        expect(escaped).toContain('&lt;b onclick=');
        expect(escaped).not.toContain('<script');

        const sanitized = renderSafeMarkdown(payload, true);
        expect(sanitized).not.toContain('<script');
        expect(sanitized).not.toContain('alert(1)');
        expect(sanitized).not.toContain('onclick');
        expect(sanitized).toContain('<b>bold</b>');
    });
});
