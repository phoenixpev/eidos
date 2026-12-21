<?php

declare(strict_types=1);

use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Support\ImageProcessor;

/** @var list<string> $tempFiles */
$tempFiles = [];

afterEach(function () use (&$tempFiles): void {
    foreach ($tempFiles as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    $tempFiles = [];
});

/**
 * Create a minimal valid RGBA PNG file on disk without requiring `ext-gd`.
 */
function makeTempTestPng(int $width, int $height, array &$tracker): string
{
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data))
        .$type
        .$data
        .pack('N', crc32($type.$data));

    $ihdr = pack('N2C5', $width, $height, 8, 6, 0, 0, 0);
    $row = "\x00".str_repeat("\x10\x80\xff\x80", $width);
    $compressed = gzcompress(str_repeat($row, $height));
    if (! is_string($compressed)) {
        throw new RuntimeException('Failed to compress test PNG scanlines.');
    }

    $png = "\x89PNG\r\n\x1a\n"
        .$chunk('IHDR', $ihdr)
        .$chunk('IDAT', $compressed)
        .$chunk('IEND', '');

    $path = tempnam(sys_get_temp_dir(), 'fbtestpng_');
    if ($path === false) {
        throw new RuntimeException('Failed to allocate temporary test PNG file.');
    }

    file_put_contents($path, $png);
    $tracker[] = $path;

    return $path;
}

it('parses valid aspect ratios across string and numeric formats', function (string|float|int|null $input, ?float $expected): void {
    $processor = new ImageProcessor;
    $actual = $processor->parseAspectRatio($input);

    if ($expected === null) {
        expect($actual)->toBeNull();
    } else {
        expect($actual)->toBeFloat()->toEqualWithDelta($expected, 0.0001);
    }
})->with([
    'null' => [null, null],
    'empty string' => ['   ', null],
    '16:9' => ['16:9', 16.0 / 9.0],
    '4/3' => ['4/3', 4.0 / 3.0],
    '1:1' => ['1:1', 1.0],
    'spaced ratio' => [' 9 : 16 ', 9.0 / 16.0],
    'decimal string' => ['1.777', 1.777],
    'float' => [1.5, 1.5],
    'int' => [2, 2.0],
]);

it('rejects invalid, zero, negative, and non-finite aspect ratios', function (string|float|int $input): void {
    $processor = new ImageProcessor;

    expect(static fn () => $processor->parseAspectRatio($input))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'zero int' => [0],
    'zero float' => [0.0],
    'negative int' => [-2],
    'negative float' => [-1.5],
    'nan' => [NAN],
    'inf' => [INF],
    'negative inf' => [-INF],
    'zero numerator' => ['0:9'],
    'zero denominator' => ['16:0'],
    'negative ratio' => ['-16:9'],
    'triple ratio' => ['16:9:4'],
    'text' => ['wide'],
    'string inf' => ['INF'],
    'string nan' => ['NaN'],
]);

it('validates image dimensions and aspect ratio tolerances via getimagesize', function () use (&$tempFiles): void {
    $processor = new ImageProcessor;
    $exact169 = makeTempTestPng(160, 90, $tempFiles);
    $withinTolerance = makeTempTestPng(162, 90, $tempFiles); // 1.80 vs 1.7778 (~1.25% diff)

    $meta = $processor->validateDimensions(
        filePath: $exact169,
        minWidth: 160,
        minHeight: 90,
        aspectRatio: 16.0 / 9.0,
        tolerance: 0.02,
    );

    expect($meta['width'])->toBe(160)
        ->and($meta['height'])->toBe(90)
        ->and($meta['mime'])->toBe('image/png')
        ->and($meta['ratio'])->toEqualWithDelta(16.0 / 9.0, 0.0001);

    $tolerated = $processor->validateDimensions(
        filePath: $withinTolerance,
        aspectRatio: 16.0 / 9.0,
        tolerance: 0.02,
    );

    expect($tolerated['width'])->toBe(162)->and($tolerated['height'])->toBe(90);
});

it('rejects dimension mismatches, aspect ratio mismatches outside tolerance, and invalid files', function () use (&$tempFiles): void {
    $processor = new ImageProcessor;
    $square = makeTempTestPng(100, 100, $tempFiles);
    $notAnImage = tempnam(sys_get_temp_dir(), 'fbtesttxt_');
    if ($notAnImage === false) {
        throw new RuntimeException('Failed to allocate temp text file.');
    }
    file_put_contents($notAnImage, 'not an image');
    $tempFiles[] = $notAnImage;

    expect(static fn () => $processor->validateDimensions($square, minWidth: 200, minHeight: 150))
        ->toThrow(FormValidationException::class);

    expect(static fn () => $processor->validateDimensions($square, aspectRatio: 16.0 / 9.0, tolerance: 0.02))
        ->toThrow(FormValidationException::class);

    expect(static fn () => $processor->validateDimensions($square, aspectRatio: 1.0, tolerance: -0.01))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => $processor->validateDimensions($square, aspectRatio: NAN))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => $processor->validateDimensions($notAnImage))
        ->toThrow(FormValidationException::class);

    expect(static fn () => $processor->validateDimensions($notAnImage.'-missing'))
        ->toThrow(FormValidationException::class);
});

it('resizes, preserves alpha, and optionally converts to WebP or falls back gracefully without ext-gd', function () use (&$tempFiles): void {
    $processor = new ImageProcessor;
    $source = makeTempTestPng(320, 180, $tempFiles);

    $result = $processor->process(
        sourcePath: $source,
        maxWidth: 160,
        maxHeight: 160,
        convertToWebp: false,
        webpQuality: 150,
        stripExif: true,
    );

    if (! $processor->isGdAvailable()) {
        expect($result['transformed'])->toBeFalse()
            ->and($result['path'])->toBe($source)
            ->and($result['width'])->toBe(320)
            ->and($result['height'])->toBe(180)
            ->and($result['mime'])->toBe('image/png')
            ->and($result['convertedToWebp'])->toBeFalse();

        return;
    }

    $tempFiles[] = $result['path'];

    expect($result['transformed'])->toBeTrue()
        ->and($result['width'])->toBe(160)
        ->and($result['height'])->toBe(90)
        ->and($result['mime'])->toBe('image/png')
        ->and($result['exifStripped'])->toBeTrue()
        ->and($result['convertedToWebp'])->toBeFalse()
        ->and($result['extension'])->toBe('png')
        ->and($result['size'])->toBeGreaterThan(0);

    $decoded = imagecreatefromstring((string) file_get_contents($result['path']));
    expect($decoded)->toBeInstanceOf(GdImage::class);
    if ($decoded instanceof GdImage) {
        $colorIndex = imagecolorat($decoded, 0, 0);
        expect($colorIndex)->not->toBeFalse();
        if ($colorIndex !== false) {
            $rgba = imagecolorsforindex($decoded, $colorIndex);
            expect($rgba['alpha'])->toBeGreaterThan(0);
        }
    }

    if ($processor->isWebpSupported()) {
        $webpResult = $processor->process(
            sourcePath: $source,
            maxWidth: 160,
            convertToWebp: true,
            webpQuality: 0,
            stripExif: true,
        );
        $tempFiles[] = $webpResult['path'];

        expect($webpResult['transformed'])->toBeTrue()
            ->and($webpResult['convertedToWebp'])->toBeTrue()
            ->and($webpResult['mime'])->toBe('image/webp')
            ->and($webpResult['extension'])->toBe('webp')
            ->and($webpResult['width'])->toBe(160)
            ->and($webpResult['height'])->toBe(90);
    }
});

it('passes animated GIFs through untouched', function () use (&$tempFiles): void {
    $processor = new ImageProcessor;

    // Minimal 2-frame GIF89a with two Graphic Control Extension blocks (\x00\x21\xF9\x04).
    $gce = "\x21\xF9\x04\x04\x0A\x00\x00\x00";
    $frame = $gce."\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
    $animatedGif = "GIF89a\x02\x00\x02\x00\x80\x00\x00\xFF\x00\x00\x00\x00\xFF".$frame.$frame."\x3B";

    $path = tempnam(sys_get_temp_dir(), 'fbtestagif_');
    if ($path === false) {
        throw new RuntimeException('Failed to allocate temporary animated GIF file.');
    }
    file_put_contents($path, $animatedGif);
    $tempFiles[] = $path;

    $result = $processor->process(
        sourcePath: $path,
        maxWidth: 1,
        maxHeight: 1,
        convertToWebp: true,
        stripExif: true,
    );

    expect($result['transformed'])->toBeFalse()
        ->and($result['path'])->toBe($path)
        ->and($result['mime'])->toBe('image/gif')
        ->and($result['convertedToWebp'])->toBeFalse();
});

it('preserves static GIF transparency when resizing with ext-gd', function () use (&$tempFiles): void {
    $processor = new ImageProcessor;
    if (! $processor->isGdAvailable()) {
        expect(true)->toBeTrue();

        return;
    }

    $source = tempnam(sys_get_temp_dir(), 'fbtestsgif_');
    if ($source === false) {
        throw new RuntimeException('Failed to allocate temporary static GIF file.');
    }
    $tempFiles[] = $source;

    $im = imagecreate(40, 40);
    expect($im)->toBeInstanceOf(GdImage::class);
    $bg = imagecolorallocate($im, 0, 255, 0);
    $fg = imagecolorallocate($im, 255, 0, 0);
    imagecolortransparent($im, $bg);
    imagefilledrectangle($im, 15, 15, 25, 25, $fg);
    imagegif($im, $source);

    $result = $processor->process(
        sourcePath: $source,
        maxWidth: 20,
        maxHeight: 20,
        convertToWebp: false,
        stripExif: false,
    );
    $tempFiles[] = $result['path'];

    expect($result['transformed'])->toBeTrue()
        ->and($result['mime'])->toBe('image/gif')
        ->and($result['width'])->toBe(20)
        ->and($result['height'])->toBe(20);

    $resized = imagecreatefromgif($result['path']);
    expect($resized)->toBeInstanceOf(GdImage::class);
    if ($resized instanceof GdImage) {
        expect(imagecolortransparent($resized))->toBeGreaterThanOrEqual(0);
    }
});

it('rejects oversized image dimensions in both validateDimensions and process', function () use (&$tempFiles): void {
    $processor = new ImageProcessor;

    // Valid PNG header claiming 16,385x1 px (exceeds MAX_DIMENSION = 16,384) without allocating a huge buffer.
    $ihdrWide = pack('N2C5', 16_385, 1, 8, 2, 0, 0, 0);
    $widePng = "\x89PNG\r\n\x1a\n"
        .pack('N', strlen($ihdrWide)).'IHDR'.$ihdrWide.pack('N', crc32('IHDR'.$ihdrWide))
        .pack('N', 0).'IEND'.pack('N', crc32('IEND'));

    // Valid PNG header claiming 5,000x5,000 px (25 MP > MAX_PIXELS = 20 MP).
    $ihdrLarge = pack('N2C5', 5000, 5000, 8, 2, 0, 0, 0);
    $largePng = "\x89PNG\r\n\x1a\n"
        .pack('N', strlen($ihdrLarge)).'IHDR'.$ihdrLarge.pack('N', crc32('IHDR'.$ihdrLarge))
        .pack('N', 0).'IEND'.pack('N', crc32('IEND'));

    foreach (['wide' => $widePng, 'pixels' => $largePng] as $bytes) {
        $path = tempnam(sys_get_temp_dir(), 'fbtestbig_');
        if ($path === false) {
            throw new RuntimeException('Failed to allocate temporary oversized PNG file.');
        }
        file_put_contents($path, $bytes);
        $tempFiles[] = $path;

        expect(static fn () => $processor->validateDimensions($path))
            ->toThrow(FormValidationException::class);
        expect(static fn () => $processor->process($path, maxWidth: 100))
            ->toThrow(FormValidationException::class);
    }
});

it('fails safe by treating GIFs exceeding the 4 MiB scan limit as animated', function () use (&$tempFiles): void {
    $processor = new ImageProcessor;

    // Static GIF89a header + single GCE + image descriptor padded past the 4 MiB scan cap.
    $gce = "\x21\xF9\x04\x04\x0A\x00\x00\x00";
    $frame = $gce."\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
    $padding = str_repeat("\x00", 4_194_400);
    $largeGif = "GIF89a\x02\x00\x02\x00\x80\x00\x00\xFF\x00\x00\x00\x00\xFF".$frame.$padding."\x3B";

    $path = tempnam(sys_get_temp_dir(), 'fbtestlgif_');
    if ($path === false) {
        throw new RuntimeException('Failed to allocate temporary large GIF file.');
    }
    file_put_contents($path, $largeGif);
    $tempFiles[] = $path;

    $result = $processor->process(
        sourcePath: $path,
        maxWidth: 1,
        maxHeight: 1,
        convertToWebp: true,
        stripExif: true,
    );

    expect($result['transformed'])->toBeFalse()
        ->and($result['path'])->toBe($path)
        ->and($result['mime'])->toBe('image/gif')
        ->and($result['convertedToWebp'])->toBeFalse();
});
