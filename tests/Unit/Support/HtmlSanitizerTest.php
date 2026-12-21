<?php

declare(strict_types=1);

use Eidos\Forms\Support\HtmlSanitizer;

it('returns empty string for empty input', function (): void {
    $sanitizer = new HtmlSanitizer;

    expect($sanitizer->sanitize(''))->toBe('');
    expect($sanitizer->stripHtmlForMarkdown(''))->toBe('');
});

it('preserves default safe rich-text formatting tags', function (): void {
    $sanitizer = new HtmlSanitizer;
    $html = '<h1>Title</h1><p><strong>Bold</strong> <b>B</b> <em>Em</em> <i>I</i> <u>U</u> <s>S</s></p>'
        .'<blockquote><p>Quote</p></blockquote>'
        .'<ul><li>One</li><li>Two</li></ul><ol><li>First</li></ol>'
        .'<pre><code>echo 1;</code></pre><p>Line<br>Break</p>'
        .'<h2>H2</h2><h3>H3</h3><h4>H4</h4><h5>H5</h5><h6>H6</h6>';

    $clean = $sanitizer->sanitize($html);

    expect($clean)
        ->toContain('<h1>Title</h1>')
        ->toContain('<strong>Bold</strong>')
        ->toContain('<b>B</b>')
        ->toContain('<em>Em</em>')
        ->toContain('<i>I</i>')
        ->toContain('<u>U</u>')
        ->toContain('<s>S</s>')
        ->toContain('<blockquote><p>Quote</p></blockquote>')
        ->toContain('<ul><li>One</li><li>Two</li></ul>')
        ->toContain('<ol><li>First</li></ol>')
        ->toContain('<pre><code>echo 1;</code></pre>')
        ->toContain('<br>')
        ->toContain('<h2>H2</h2>')
        ->toContain('<h6>H6</h6>');
});

it('strips dangerous elements along with their contents and HTML comments', function (string $payload): void {
    $sanitizer = new HtmlSanitizer;

    expect($sanitizer->sanitize($payload.'<p>Safe</p>'))->toBe('<p>Safe</p>');
})->with([
    'script tag' => ['<script>alert("xss")</script>'],
    'uppercase script' => ['<SCRIPT SRC="https://evil.test/x.js">evil()</SCRIPT>'],
    'style tag' => ['<style>body{background:url(javascript:alert(1))}</style>'],
    'iframe tag' => ['<iframe src="https://evil.test" srcdoc="<script>alert(1)</script>">fallback</iframe>'],
    'object tag' => ['<object data="evil.swf"><param name="x" value="y"></object>'],
    'embed tag' => ['<embed src="evil.swf">'],
    'inline svg' => ['<svg onload="alert(1)"><script>alert(2)</script></svg>'],
    'inline math' => ['<math><mi>x</mi></math>'],
    'form and input' => ['<form action="https://evil.test"><input name="pw" value="123"></form>'],
    'meta tag' => ['<meta http-equiv="refresh" content="0;url=javascript:alert(1)">'],
    'link tag' => ['<link rel="stylesheet" href="https://evil.test/x.css">'],
    'template tag' => ['<template><script>alert(1)</script></template>'],
    'noscript tag' => ['<noscript><img src="x" onerror="alert(1)"></noscript>'],
    'html comment' => ['<!-- <script>alert(1)</script> -->'],
]);

it('unwraps disallowed benign wrapper elements while keeping safe children', function (): void {
    $sanitizer = new HtmlSanitizer;

    expect($sanitizer->sanitize('<div><font color="red"><strong>Hello</strong></font></div>'))
        ->toBe('<strong>Hello</strong>');
});

it('strips event handlers, style, srcdoc, formaction, and unknown attributes', function (): void {
    $sanitizer = new HtmlSanitizer;
    $html = '<p onclick="alert(1)" OnMouseOver="evil()" style="color:red" id="x" srcdoc="bad" formaction="bad" data-foo="bar">Text</p>';

    expect($sanitizer->sanitize($html))->toBe('<p>Text</p>');
});

it('enforces safe link schemes, target=_blank rel hardening, and title hygiene', function (): void {
    $sanitizer = new HtmlSanitizer;

    expect($sanitizer->sanitize('<a href="https://example.com" title="Site" target="_blank">Go</a>'))
        ->toBe('<a href="https://example.com" title="Site" target="_blank" rel="noopener noreferrer">Go</a>');

    expect($sanitizer->sanitize('<a href="http://example.com" rel="nofollow evil">HTTP</a>'))
        ->toBe('<a href="http://example.com" rel="nofollow">HTTP</a>');

    expect($sanitizer->sanitize('<a href="mailto:hello@example.com">Mail</a>'))
        ->toBe('<a href="mailto:hello@example.com">Mail</a>');

    expect($sanitizer->sanitize('<a href="/docs/guide#intro">Docs</a>'))
        ->toBe('<a href="/docs/guide#intro">Docs</a>');

    expect($sanitizer->sanitize('<a href="https://example.com" target="evil">Bad target</a>'))
        ->toBe('<a href="https://example.com">Bad target</a>');
});

it('strips unsafe link href schemes and orphaned target=_blank', function (string $href): void {
    $sanitizer = new HtmlSanitizer;

    expect($sanitizer->sanitize('<a href="'.$href.'" target="_blank">Click</a>'))
        ->toBe('Click');
})->with([
    'javascript' => ['javascript:alert(1)'],
    'mixed case javascript' => ['JaVaScRiPt:alert(1)'],
    'entity encoded javascript' => ['&#106;avascript:alert(1)'],
    'tabbed javascript' => ["java\tscript:alert(1)"],
    'vbscript' => ['vbscript:msgbox(1)'],
    'data html' => ['data:text/html,<script>alert(1)</script>'],
    'data svg' => ['data:image/svg+xml;base64,PHN2Zz4='],
    'file scheme' => ['file:///etc/passwd'],
    'protocol relative' => ['//evil.test/steal'],
    'backslash relative' => ['/\\evil.test/steal'],
    'bare mailto' => ['mailto:'],
]);

it('validates image sources, removes invalid img tags, and clamps width and height', function (): void {
    $sanitizer = new HtmlSanitizer;
    $validPngData = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    // Exact spec §6 vector
    expect($sanitizer->sanitize('<img src="javascript:alert(1)" onerror="evil()"><p onclick="x()">Safe</p>'))
        ->toBe('<p>Safe</p>');

    expect($sanitizer->sanitize('<img src="data:image/svg+xml;base64,PHN2Zz4=" alt="bad">'))
        ->toBe('');

    expect($sanitizer->sanitize('<img src="data:text/html;base64,PHNjcmlwdD4=" alt="bad">'))
        ->toBe('');

    expect($sanitizer->sanitize('<img src="//evil.test/tracker.png" alt="bad">'))
        ->toBe('');

    expect($sanitizer->sanitize('<img alt="missing src">'))
        ->toBe('');

    expect($sanitizer->sanitize('<img src="https://example.com/photo.png" alt="Photo" width="9999" height="320" onerror="x()">'))
        ->toBe('<img src="https://example.com/photo.png" alt="Photo" width="4096" height="320">');

    expect($sanitizer->sanitize('<img src="/uploads/avatar.webp" width="0" height="-5">'))
        ->toBe('<img src="/uploads/avatar.webp">');

    expect($sanitizer->sanitize('<img src="/uploads/pic.png" width="50%" height="abc">'))
        ->toBe('<img src="/uploads/pic.png">');

    expect($sanitizer->sanitize('<img src="'.$validPngData.'" alt="dot">'))
        ->toBe('<img src="'.$validPngData.'" alt="dot">');
});

it('preserves mention span attributes and restricts class strictly to fb-mention', function (): void {
    $sanitizer = new HtmlSanitizer;

    expect($sanitizer->sanitize('<span class="evil fb-mention text-red-500" data-mention-id="user-42" data-mention-label="Alice" data-extra="no" onclick="x()">@Alice</span>'))
        ->toBe('<span class="fb-mention" data-mention-id="user-42" data-mention-label="Alice">@Alice</span>');

    expect($sanitizer->sanitize('<span class="evil other">Plain</span>'))
        ->toBe('Plain');
});

it('intersects caller allowedTags with master allowlist and never widens it', function (): void {
    $sanitizer = new HtmlSanitizer;

    expect($sanitizer->sanitize('<p><strong>Hi</strong> <em>there</em><script>alert(1)</script><iframe>x</iframe><svg><path d="M0 0"/></svg></p>', ['p', 'strong', 'script', 'iframe', 'svg']))
        ->toBe('<p><strong>Hi</strong> there</p>');

    expect($sanitizer->sanitize('<p><strong>Plain</strong><script>alert(1)</script></p>', []))
        ->toBe('Plain');
});

it('sanitizes valid signature SVGs and strips disallowed elements and attributes', function (): void {
    $sanitizer = new HtmlSanitizer;
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 300 100" width="300" height="100" onload="alert(1)">'
        .'<!-- comment -->'
        .'<script>alert(1)</script>'
        .'<foreignObject><div>bad</div></foreignObject>'
        .'<use xlink:href="#evil"/>'
        .'<image href="https://evil.test/x.png"/>'
        .'<a href="https://evil.test"><path d="M0 0"/></a>'
        .'<style>path{fill:red}</style>'
        .'<animate attributeName="d" to="M1 1"/>'
        .'<set attributeName="fill" to="red"/>'
        .'<svg><path d="M1 1"/></svg>'
        .'<g>'
        .'<path d="M10 10 L50 50" fill="none" stroke="#111111" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" opacity="0.9" onclick="alert(1)" style="filter:url(#x)"/>'
        .'<polyline points="0,0 10,10 20,5" stroke="url(#grad)"/>'
        .'<line x1="0" y1="0" x2="10" y2="10" stroke="black"/>'
        .'<circle cx="5" cy="5" r="3" fill="none" stroke="#000"/>'
        .'<rect x="1" y="1" width="10" height="10" rx="2" ry="2" fill="none" stroke="#000"/>'
        .'</g>'
        .'</svg>';

    $clean = $sanitizer->sanitizeSignatureSvg($svg);

    expect($clean)
        ->toContain('xmlns="http://www.w3.org/2000/svg"')
        ->toContain('viewBox="0 0 300 100"')
        ->toContain('<path d="M10 10 L50 50" fill="none" stroke="#111111" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" opacity="0.9"')
        ->toContain('<polyline points="0,0 10,10 20,5"')
        ->toContain('<line x1="0" y1="0" x2="10" y2="10" stroke="black"')
        ->toContain('<circle cx="5" cy="5" r="3" fill="none" stroke="#000"')
        ->toContain('<rect x="1" y="1" width="10" height="10" rx="2" ry="2" fill="none" stroke="#000"')
        ->not->toContain('script')
        ->not->toContain('foreignObject')
        ->not->toContain('<use')
        ->not->toContain('<image')
        ->not->toContain('<a ')
        ->not->toContain('<style')
        ->not->toContain('<animate')
        ->not->toContain('<set')
        ->not->toContain('onload')
        ->not->toContain('onclick')
        ->not->toContain('xlink')
        ->not->toContain('url(')
        ->not->toContain('comment')
        ->and(substr_count($clean, '<svg'))->toBe(1);
});

it('rejects invalid signature SVG payloads including DOCTYPE, ENTITY, wrong root, and oversized input', function (string $svg): void {
    $sanitizer = new HtmlSanitizer;

    expect(static fn () => $sanitizer->sanitizeSignatureSvg($svg))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => ['   '],
    'malformed xml' => ['<svg><path d="M0 0"></svg>'],
    'non-svg root' => ['<div><path d="M0 0"/></div>'],
    'uppercase SVG root' => ['<SVG><path d="M0 0"/></SVG>'],
    'doctype' => ['<!DOCTYPE svg SYSTEM "http://evil.test/dtd"><svg/>'],
    'xxe entity' => ['<!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><svg><path d="&xxe;"/></svg>'],
    'xml-stylesheet' => ['<?xml-stylesheet type="text/xsl" href="evil.xsl"?><svg/>'],
    'invalid namespace' => ['<svg xmlns="http://evil.test/ns"><path d="M0 0"/></svg>'],
    'null byte' => ["<svg>\0</svg>"],
    'oversized over 512kb' => ['<svg><path d="'.str_repeat('M0 0 ', 110_000).'"/></svg>'],
]);

it('strips raw HTML in markdown while preserving code blocks, inline code, blockquotes, and comparisons', function (): void {
    $sanitizer = new HtmlSanitizer;
    $markdown = implode("\n", [
        '> Quoted line',
        '',
        'Check a < b and 1 < 2 and <https://example.com> plus <javascript:alert(1)>.',
        '',
        'Inline `<script>keep()</script>` and ``<div>keep</div>`` stay.',
        '',
        '```html',
        '<script>alert("fenced")</script>',
        '```',
        '',
        '~~~html',
        '<iframe src="https://evil.test"></iframe>',
        '~~~',
        '',
        '<script>alert(1)</script><style>body{}</style><iframe src="x">inner</iframe><embed src="x.swf">After embed',
        '<img src="x" alt="a > b" onerror="alert(1)"><div class="x">Clean</div><!-- hidden -->',
    ]);

    $clean = $sanitizer->stripHtmlForMarkdown($markdown);

    expect($clean)
        ->toContain('> Quoted line')
        ->toContain('Check a < b and 1 < 2 and <https://example.com> plus .')
        ->toContain('Inline `<script>keep()</script>` and ``<div>keep</div>`` stay.')
        ->toContain("```html\n<script>alert(\"fenced\")</script>\n```")
        ->toContain("~~~html\n<iframe src=\"https://evil.test\"></iframe>\n~~~")
        ->toContain('After embed')
        ->toContain('Clean')
        ->not->toContain('alert(1)')
        ->not->toContain('<style>')
        ->not->toContain('inner')
        ->not->toContain('<embed')
        ->not->toContain('<img')
        ->not->toContain('<div class="x">')
        ->not->toContain('hidden')
        ->not->toContain('<javascript:');
});

it('handles CommonMark backtick fences and sanitizeMarkdownHtml safely', function (): void {
    $sanitizer = new HtmlSanitizer;

    $fenced = implode("\n", [
        '````html',
        '```',
        '<script>inside4()</script>',
        '```',
        '   ````',
        '',
        '~~~html',
        '```',
        '<iframe src="https://evil.test"></iframe>',
        '~~~',
        '',
        '<script>outside()</script>',
    ]);

    $stripped = $sanitizer->stripHtmlForMarkdown($fenced);
    expect($stripped)
        ->toContain('<script>inside4()</script>')
        ->toContain('<iframe src="https://evil.test"></iframe>')
        ->not->toContain('<script>outside()</script>');

    $permissiveInput = implode("\n", [
        '<p onclick="evil()"><strong>Safe</strong> <a href="https://example.com" target="_blank">Link</a> <a href="javascript:alert(1)">Bad</a></p>',
        '<script>alert(1)</script>',
        'Inline `<script>keep()</script>` stays.',
        '```html',
        '<script>fenced()</script>',
        '```',
    ]);

    $permissiveClean = $sanitizer->sanitizeMarkdownHtml($permissiveInput);
    expect($permissiveClean)
        ->toContain('<p><strong>Safe</strong>')
        ->toContain('href="https://example.com"')
        ->toContain('rel="noopener noreferrer"')
        ->toContain('Bad')
        ->not->toContain('onclick=')
        ->not->toContain('javascript:')
        ->not->toContain('<script>alert(1)</script>')
        ->toContain('Inline `<script>keep()</script>` stays.')
        ->toContain('<script>fenced()</script>');
});

it('enforces input size, URL length, data-image length, userinfo, and backslash URL restrictions', function (): void {
    $sanitizer = new HtmlSanitizer;

    expect(static fn () => $sanitizer->sanitize(str_repeat('a', 2_000_001)))
        ->toThrow(InvalidArgumentException::class);

    $longUrl = 'https://example.com/'.str_repeat('a', 2048);
    expect($sanitizer->sanitize('<a href="'.$longUrl.'">Too long</a>'))->toBe('Too long');
    expect($sanitizer->sanitize('<img src="'.$longUrl.'" alt="long">'))->toBe('');

    $oversizedDataImage = 'data:image/png;base64,'.str_repeat('A', 1_500_000);
    expect($sanitizer->sanitize('<img src="'.$oversizedDataImage.'" alt="huge">'))->toBe('');

    expect(HtmlSanitizer::MAX_INPUT_BYTES)->toBe(2_000_000);

    expect($sanitizer->sanitize('<a href="https://user:pass@example.com/path">Creds</a>'))->toBe('Creds');
    expect($sanitizer->sanitize('<a href="https://example.com\evil">Backslash</a>'))->toBe('Backslash');
    expect($sanitizer->sanitize('<img src="https://user:pass@example.com/a.png" alt="bad">'))->toBe('');
    expect($sanitizer->sanitize('<img src="https://example.com\a.png" alt="bad">'))->toBe('');
});

it('rejects empty and zero-stroke signature SVGs and permits oklch colors', function (): void {
    $sanitizer = new HtmlSanitizer;

    $blankSvgs = [
        'empty root' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
        'empty path d' => '<svg xmlns="http://www.w3.org/2000/svg"><path d="   "/></svg>',
        'zero radius circle' => '<svg xmlns="http://www.w3.org/2000/svg"><circle cx="5" cy="5" r="0"/></svg>',
        'zero width rect' => '<svg xmlns="http://www.w3.org/2000/svg"><rect x="0" y="0" width="0" height="10"/></svg>',
        'empty polyline' => '<svg xmlns="http://www.w3.org/2000/svg"><polyline points="   "/></svg>',
    ];

    foreach ($blankSvgs as $svg) {
        expect(static fn () => $sanitizer->sanitizeSignatureSvg($svg))
            ->toThrow(InvalidArgumentException::class);
    }

    $oklchSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 50"><path d="M0 0 L10 10" fill="none" stroke="oklch(0.62 0.21 260)"/><path d="M10 10 L20 20" stroke="oklch(0.62 0.21 260 / 0.5)"/></svg>';
    expect($sanitizer->sanitizeSignatureSvg($oklchSvg))
        ->toContain('stroke="oklch(0.62 0.21 260)"')
        ->toContain('stroke="oklch(0.62 0.21 260 / 0.5)"');

    expect($sanitizer->sanitize('<p>Text<img src="https://example.com/a.png" alt="no"></p>', ['p']))
        ->toBe('<p>Text</p>');
});

it('strips colon-tag XSS vectors and preserves only strict safe URI autolinks in markdown modes', function (): void {
    $sanitizer = new HtmlSanitizer;

    $colonVectors = [
        '<x:img tabindex="0" autofocus onfocus="alert(1)">' => ['x:img', 'onfocus', 'autofocus'],
        '<https:x tabindex="0" autofocus onfocus="alert(1)">' => ['https:x', 'onfocus', 'autofocus'],
        '<a:b style="position:fixed" onmouseover="alert(1)">x</a:b>' => ['a:b', 'onmouseover', 'position:fixed'],
        '<svg:script>alert(1)</svg:script>' => ['svg:script', 'alert(1)'],
        '<div><svg:script>alert(1)</svg:script></div>' => ['svg:script', 'alert(1)'],
        '<https://user:pass@evil.example>' => ['evil.example', 'user:pass'],
    ];

    foreach ($colonVectors as $input => $forbidden) {
        $stripped = $sanitizer->stripHtmlForMarkdown($input);
        $sanitized = $sanitizer->sanitizeMarkdownHtml($input);

        foreach ($forbidden as $needle) {
            expect($stripped)->not->toContain($needle);
            expect($sanitized)->not->toContain($needle);
        }
    }

    expect($sanitizer->stripHtmlForMarkdown('<a:b style="position:fixed" onmouseover="alert(1)">x</a:b>'))->toBe('x');
    expect($sanitizer->sanitizeMarkdownHtml('<a:b style="position:fixed" onmouseover="alert(1)">x</a:b>'))->toBe('x');

    $safeAutolinks = 'Visit <https://example.com/docs> or <mailto:alice@example.com>.';
    expect($sanitizer->stripHtmlForMarkdown($safeAutolinks))->toBe($safeAutolinks);
    expect($sanitizer->sanitizeMarkdownHtml($safeAutolinks))->toBe($safeAutolinks);
});

it('handles nested HTML reconstruction and backtick info-string vectors safely', function (): void {
    $sanitizer = new HtmlSanitizer;

    expect($sanitizer->stripHtmlForMarkdown('<img<br> src=x onerror=alert(1)>'))
        ->not->toContain('<img')
        ->not->toContain('onerror');
    expect($sanitizer->sanitizeMarkdownHtml('<img<br> src=x onerror=alert(1)>'))
        ->not->toContain('<img ');

    expect($sanitizer->stripHtmlForMarkdown('<sc<b>ript>alert(1)</sc<b>ript>'))
        ->not->toContain('<script')
        ->not->toContain('alert(1)');
    expect($sanitizer->sanitizeMarkdownHtml('<sc<b>ript>alert(1)</sc<b>ript>'))
        ->not->toContain('<script');

    expect($sanitizer->stripHtmlForMarkdown('<sc<div></div>ript>alert(1)</sc<div></div>ript>'))
        ->not->toContain('<script')
        ->not->toContain('alert(1)');
    expect($sanitizer->sanitizeMarkdownHtml('<sc<div></div>ript>alert(1)</sc<div></div>ript>'))
        ->not->toContain('<script')
        ->not->toContain('alert(1)');

    $badInfoString = "```foo`\n<script>alert(1)</script>";
    expect($sanitizer->stripHtmlForMarkdown($badInfoString))->not->toContain('<script')->not->toContain('alert(1)');
    expect($sanitizer->sanitizeMarkdownHtml($badInfoString))->not->toContain('<script')->not->toContain('alert(1)');
});

it('sanitizes 30k repeated unclosed and paired tags in linear time without amplification', function (): void {
    $sanitizer = new HtmlSanitizer;

    $unclosed = str_repeat('<b>', 30_000);
    $startUnclosed = hrtime(true);
    $unclosedOutput = $sanitizer->sanitizeMarkdownHtml($unclosed);
    $unclosedSeconds = (hrtime(true) - $startUnclosed) / 1_000_000_000;

    expect($unclosedSeconds)->toBeLessThan(2.0)
        ->and($unclosedOutput)->not->toContain('<b>');

    $paired = str_repeat('<b></b>', 30_000);
    $startPaired = hrtime(true);
    $pairedOutput = $sanitizer->sanitizeMarkdownHtml($paired);
    $pairedSeconds = (hrtime(true) - $startPaired) / 1_000_000_000;

    expect($pairedSeconds)->toBeLessThan(2.0)
        ->and($pairedOutput)->not->toContain('<b>');

    expect($sanitizer->sanitizeMarkdownHtml('<b>unclosed and <p>para</p>'))
        ->toBe('<b></b>unclosed and <p>para</p>');
    expect($sanitizer->sanitizeMarkdownHtml(str_repeat('<b>', 2_000)))
        ->toBe(str_repeat('<b></b>', 2_000));
});

it('prevents backtick-desync XSS and preserves code spans inside paired tags', function (): void {
    $sanitizer = new HtmlSanitizer;

    $desync = '<b>hello `</b>` <script>alert(1)</script> `foo`';
    expect($sanitizer->sanitizeMarkdownHtml($desync))
        ->toBe('<b></b>hello `</b>`  `foo`')
        ->not->toContain('<script')
        ->not->toContain('alert(1)');
    expect($sanitizer->stripHtmlForMarkdown($desync))
        ->toBe('hello `</b>`  `foo`')
        ->not->toContain('<script')
        ->not->toContain('alert(1)');

    $desyncP = '<p>`</p>`<script>alert(1)</script>';
    expect($sanitizer->sanitizeMarkdownHtml($desyncP))
        ->toBe('<p></p>`</p>`')
        ->not->toContain('<script')
        ->not->toContain('alert(1)');
    expect($sanitizer->stripHtmlForMarkdown($desyncP))
        ->toBe('`</p>`')
        ->not->toContain('<script')
        ->not->toContain('alert(1)');

    $scriptInCode = 'Do not use `<script>` here. <b>Important</b>';
    expect($sanitizer->sanitizeMarkdownHtml($scriptInCode))->toBe($scriptInCode);
    expect($sanitizer->stripHtmlForMarkdown($scriptInCode))->toBe('Do not use `<script>` here. Important');

    $nestedCodeInTag = '<b>outer `<b>` inner</b>';
    expect($sanitizer->sanitizeMarkdownHtml($nestedCodeInTag))->toBe($nestedCodeInTag);
    expect($sanitizer->stripHtmlForMarkdown($nestedCodeInTag))->toBe('outer `<b>` inner');

    expect($sanitizer->sanitizeMarkdownHtml('<`<script>alert(1)</script>`'))
        ->toBe('<`<script>alert(1)</script>`');
    expect($sanitizer->sanitizeMarkdownHtml('<<<script>alert(1)</script>'))
        ->toBe('<<');
});

it('strips HTML5 non-alphanumeric tag names while preserving CommonMark email autolinks', function (): void {
    $sanitizer = new HtmlSanitizer;

    $vectors = [
        '<a_b tabindex="0" autofocus onfocus="alert(1)">',
        '<a.b tabindex="0" autofocus onfocus="alert(1)">',
        '<a@b tabindex="0" autofocus onfocus="alert(1)">',
        '<a+b tabindex="0" autofocus onfocus="alert(1)">',
        '<a$b tabindex="0" autofocus onfocus="alert(1)">',
        '<svg:script>alert(1)</svg:script>',
    ];

    foreach ($vectors as $vector) {
        expect($sanitizer->stripHtmlForMarkdown($vector))->toBe('');
        expect($sanitizer->sanitizeMarkdownHtml($vector))->toBe('');
    }

    expect($sanitizer->stripHtmlForMarkdown('<alice@example.com>'))->toBe('<alice@example.com>');
    expect($sanitizer->sanitizeMarkdownHtml('<alice@example.com>'))->toBe('<alice@example.com>');
    expect($sanitizer->stripHtmlForMarkdown('x < 5 and y > 2'))->toBe('x < 5 and y > 2');
    expect($sanitizer->sanitizeMarkdownHtml('x < 5 and y > 2'))->toBe('x < 5 and y > 2');
});

it('guards against PCRE2 reqchar, distinct backtick, and deep nesting DoS vectors', function (): void {
    $sanitizer = new HtmlSanitizer;

    $ltA = str_repeat('<a', 200_000);
    $t0 = hrtime(true);
    expect($sanitizer->sanitizeMarkdownHtml($ltA))->toBe($ltA);
    expect((hrtime(true) - $t0) / 1_000_000_000)->toBeLessThan(2.0);

    $t1 = hrtime(true);
    expect($sanitizer->stripHtmlForMarkdown($ltA))->toBe($ltA);
    expect((hrtime(true) - $t1) / 1_000_000_000)->toBeLessThan(2.0);

    $ltOnly = str_repeat('<', 1_900_000);
    $t2 = hrtime(true);
    expect($sanitizer->sanitizeMarkdownHtml($ltOnly))->toBe($ltOnly);
    expect((hrtime(true) - $t2) / 1_000_000_000)->toBeLessThan(2.0);

    $ticks = '';
    for ($i = 1; $i <= 200; $i++) {
        $ticks .= str_repeat('`', $i).' ';
    }
    $tickPayload = $ticks.str_repeat('a', 1_000_000).'<b>safe</b>';
    $t3 = hrtime(true);
    expect($sanitizer->sanitizeMarkdownHtml($tickPayload))->toEndWith('<b>safe</b>');
    expect((hrtime(true) - $t3) / 1_000_000_000)->toBeLessThan(2.0);

    $deepNested = str_repeat('<div>', 10_000).'x'.str_repeat('</div>', 10_000);
    $t4 = hrtime(true);
    $deepOutput = $sanitizer->sanitizeMarkdownHtml($deepNested);
    expect((hrtime(true) - $t4) / 1_000_000_000)->toBeLessThan(2.0)
        ->and($deepOutput)->not->toContain('<div>')
        ->and($deepOutput)->toContain('&lt;div>');

    $t5 = hrtime(true);
    expect(static fn () => $sanitizer->sanitize(str_repeat('<div>', 10_000)))
        ->toThrow(InvalidArgumentException::class);
    expect((hrtime(true) - $t5) / 1_000_000_000)->toBeLessThan(2.0);

    expect(HtmlSanitizer::exceedsMaxNestingDepth(str_repeat('<div>', 256).'x'.str_repeat('</div>', 256)))->toBeFalse()
        ->and(HtmlSanitizer::exceedsMaxNestingDepth(str_repeat('<div>', 257).'x'.str_repeat('</div>', 257)))->toBeTrue()
        ->and(HtmlSanitizer::exceedsMaxNestingDepth(str_repeat('<br>', 300)))->toBeFalse()
        ->and(HtmlSanitizer::exceedsMaxNestingDepth(str_repeat('<div/>', 300)))->toBeTrue()
        ->and(HtmlSanitizer::exceedsMaxNestingDepth('<!--'.str_repeat('<div>', 300).'-->'))->toBeFalse()
        ->and(HtmlSanitizer::exceedsMaxNestingDepth(str_repeat('<p>text', 500)))->toBeFalse()
        ->and(HtmlSanitizer::exceedsMaxNestingDepth(str_repeat('<li>item', 500)))->toBeFalse();
});

it('rejects HTML5 stack and tokenizer bypasses in exceedsMaxNestingDepth and excludes backticks from autolinks', function (): void {
    $sanitizer = new HtmlSanitizer;

    $mismatched = str_repeat('<div></span>', 10_000);
    $selfClosing = str_repeat('<div/>', 10_000);
    $bogusComment = '<! ">'.str_repeat('<div>', 10_000);
    $abruptComment = '<!-->'.str_repeat('<div>', 10_000);
    $abruptCommentDash = '<!--->'.str_repeat('<div>', 10_000);
    $bangComment = '<!-- --!>'.str_repeat('<div>', 10_000);
    $unquotedQuote = '<div a=b">'.str_repeat('<div>', 10_000);
    $leadingEqualsOpen = '<div =">'.str_repeat('<div>', 10_000);
    $slashEqualsOpen = '<div/=">'.str_repeat('<div>', 10_000);
    $closingEqualsOpen = '</div =">'.str_repeat('<div>', 10_000);
    $nulSplitTag = str_repeat("<\0div>", 257);

    foreach ([
        $mismatched,
        $selfClosing,
        $bogusComment,
        $abruptComment,
        $abruptCommentDash,
        $bangComment,
        $unquotedQuote,
        $leadingEqualsOpen,
        $slashEqualsOpen,
        $closingEqualsOpen,
        $nulSplitTag,
    ] as $payload) {
        $start = hrtime(true);
        expect(static fn () => $sanitizer->sanitize($payload))
            ->toThrow(InvalidArgumentException::class);
        expect((hrtime(true) - $start) / 1_000_000)->toBeLessThan(50.0);
    }

    expect($sanitizer->sanitize('<div ==">'.str_repeat('<div>', 10_000)))->toBe('');

    expect(HtmlSanitizer::exceedsMaxNestingDepth($nulSplitTag))->toBeTrue();

    expect($sanitizer->sanitizeMarkdownHtml('<b>'.$mismatched.'</b>'))
        ->not->toContain('<div>')
        ->toContain('&lt;div>');
    expect($sanitizer->sanitizeMarkdownHtml('<b>'.$selfClosing.'</b>'))
        ->not->toContain('<div/>')
        ->toContain('&lt;div/>');

    expect(HtmlSanitizer::exceedsMaxNestingDepth('<div>'.str_repeat('<table>', 1).str_repeat('</div>', 10_000).str_repeat('<div>', 256)))
        ->toBeTrue();

    $scopedStart = hrtime(true);
    expect(HtmlSanitizer::exceedsMaxNestingDepth('<div><table>'.str_repeat('<b>', 254).str_repeat('</div>', 200_000)))
        ->toBeFalse();
    expect((hrtime(true) - $scopedStart) / 1_000_000)->toBeLessThan(1000.0);

    expect(HtmlSanitizer::exceedsMaxNestingDepth('<div><table>'.str_repeat('<b>', 255).str_repeat('</div>', 200_000)))
        ->toBeTrue();

    $backtickAutolink = '<https://example.com`backtick> <script>alert(1)</script> `foo`';
    expect($sanitizer->sanitizeMarkdownHtml($backtickAutolink))
        ->not->toContain('https://example.com')
        ->not->toContain('<script')
        ->not->toContain('alert(1)');
    expect($sanitizer->stripHtmlForMarkdown($backtickAutolink))
        ->not->toContain('https://example.com')
        ->not->toContain('<script')
        ->not->toContain('alert(1)');
});

it('falls back to per-fragment sanitization when batch isolation fails on benign small markdown', function (): void {
    $sanitizer = new HtmlSanitizer;

    expect($sanitizer->sanitizeMarkdownHtml("<table>Hello\n\n<b>World</b>"))
        ->toBe("Hello\n\n<b>World</b>");
});
