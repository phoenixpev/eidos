<?php

declare(strict_types=1);

use Eidos\Forms\Branding\BrandLogo;
use Eidos\Forms\Branding\ColorParser;

it('computes #777777 vs white contrast ratio as 4.48 and black vs white as 21.0', function (): void {
    expect(round(ColorParser::contrastRatio('#777777', '#ffffff'), 2))->toBe(4.48);
    expect(round(ColorParser::contrastRatio('#000000', '#ffffff'), 2))->toBe(21.0);
    expect(round(ColorParser::contrastRatio('#ffffff', '#ffffff'), 2))->toBe(1.0);
});

it('parses and normalizes hex, rgb(), hsl(), and oklch() formats', function (string $input): void {
    $normalized = ColorParser::normalize($input);
    expect($normalized)->toStartWith('oklch(')->toEndWith(')');
})->with([
    'hex3' => ['#09c'],
    'hex4' => ['#09cf'],
    'hex6' => ['#1e3a8a'],
    'hex8' => ['#1e3a8acc'],
    'rgb_comma' => ['rgb(30, 58, 138)'],
    'rgb_space_alpha' => ['rgb(30 58 138 / 50%)'],
    'hsl' => ['hsl(224deg 64% 33%)'],
    'oklch' => ['oklch(0.45 0.18 264)'],
    'oklch_pct_alpha' => ['oklch(45% 0.18 264 / 0.8)'],
]);

it('blocks CSS injection vectors and unsupported color formats', function (string $input): void {
    expect(static fn () => ColorParser::parse($input))->toThrow(InvalidArgumentException::class);
})->with([
    'semicolon' => ['#fff; background: red'],
    'braces' => ['#fff} body { display:none'],
    'crlf' => ["#fff\r\ncolor: red"],
    'comment' => ['#fff/*comment*/'],
    'url' => ['url(https://evil.test/x.png)'],
    'expression' => ['expression(alert(1))'],
    'var' => ['var(--secret)'],
    'calc' => ['calc(1 + 1)'],
    'env' => ['env(safe-area-inset-top)'],
    'attr' => ['attr(data-x)'],
    'named' => ['rebeccapurple'],
    'too_long' => [str_repeat('1', 65)],
    'empty' => [''],
]);

it('enforces BrandLogo 64KB SVG and 256KB PNG data-URI caps, host allowlist, and scheme restrictions', function (): void {
    $validSvg = 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"></svg>');
    $logo = BrandLogo::make($validSvg, 'Logo', 120);
    expect($logo->isSvgDataUri())->toBeTrue();
    expect($logo->height)->toBe(BrandLogo::DEFAULT_MAX_HEIGHT);
    expect($logo->toArray()['renderAs'])->toBe('img');

    // Exact 64KB SVG passes; 64KB + 1 byte fails.
    $svgPrefix = '<svg xmlns="http://www.w3.org/2000/svg">';
    $svgSuffix = '</svg>';
    $exactSvgPayload = $svgPrefix.str_repeat(' ', BrandLogo::MAX_SVG_DATA_URI_BYTES - strlen($svgPrefix) - strlen($svgSuffix)).$svgSuffix;
    expect(strlen($exactSvgPayload))->toBe(BrandLogo::MAX_SVG_DATA_URI_BYTES);
    BrandLogo::make('data:image/svg+xml;base64,'.base64_encode($exactSvgPayload), 'Exact SVG');

    $overSvgPayload = $exactSvgPayload.' ';
    expect(static fn () => BrandLogo::make('data:image/svg+xml;base64,'.base64_encode($overSvgPayload), 'Over SVG'))
        ->toThrow(InvalidArgumentException::class);

    // Exact 256KB PNG passes; 256KB + 1 byte fails.
    $pngSig = "\x89PNG\r\n\x1a\n";
    $exactPngPayload = $pngSig.str_repeat("\0", BrandLogo::MAX_PNG_DATA_URI_BYTES - strlen($pngSig));
    expect(strlen($exactPngPayload))->toBe(BrandLogo::MAX_PNG_DATA_URI_BYTES);
    BrandLogo::make('data:image/png;base64,'.base64_encode($exactPngPayload), 'Exact PNG');

    $overPngPayload = $exactPngPayload."\0";
    expect(static fn () => BrandLogo::make('data:image/png;base64,'.base64_encode($overPngPayload), 'Over PNG'))
        ->toThrow(InvalidArgumentException::class);

    // Disallow bad PNG signature, javascript:, http:, protocol-relative, userinfo, and unallowlisted hosts.
    expect(static fn () => BrandLogo::make('data:image/png;base64,'.base64_encode('NOTPNG'), 'Fake PNG'))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn () => BrandLogo::make('data:image/gif;base64,R0lGODlhAQABAAAAACw=', 'GIF'))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn () => BrandLogo::make('http://cdn.example.test/logo.png', 'HTTP'))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn () => BrandLogo::make('//cdn.example.test/logo.png', 'ProtoRel'))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn () => BrandLogo::make('https://user:pass@cdn.example.test/logo.png', 'Userinfo'))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn () => BrandLogo::make('https://evil.test/logo.png', 'Evil', 40, ['cdn.example.test']))
        ->toThrow(InvalidArgumentException::class);
    expect(BrandLogo::make('https://cdn.example.test/logo.png', 'Good', 40, ['cdn.example.test'])->url)
        ->toBe('https://cdn.example.test/logo.png');
    expect(BrandLogo::make('/images/logo.png', 'Relative')->url)->toBe('/images/logo.png');
});
