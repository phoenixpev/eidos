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
