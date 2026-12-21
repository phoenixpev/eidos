<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\MediaLibraryAdapterContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\Persistence\Media\DefaultStorageMediaAdapter;
use Eidos\Forms\Persistence\Media\MediaAdapterManager;
use Eidos\Forms\Persistence\Media\MediaReference;
use Eidos\Forms\Persistence\Media\MediaUploadMeta;
use Eidos\Forms\Persistence\Media\SpatieMediaLibraryAdapter;
use Eidos\Forms\Persistence\MediaPromotionCoordinator;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ImageProcessor;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** @var list<string> $imgMediaTempFiles */
$imgMediaTempFiles = [];

function imgMediaRequestFor(TestUser $user): Request
{
    $request = Request::create('/image-crop-media-form', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_img_media_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

/**
 * Build a minimal valid RGB PNG binary with optional ancillary tEXt marker without requiring ext-gd.
 */
function imgMediaMakePng(int $width, int $height, ?string $textMarker = null): string
{
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data))
        .$type
        .$data
        .pack('N', crc32($type.$data));

    $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $row = "\x00".str_repeat("\x10\x80\xff", $width);
    $compressed = gzcompress(str_repeat($row, $height));
    if (! is_string($compressed)) {
        throw new RuntimeException('Failed to compress test PNG scanlines.');
    }

    $textChunk = $textMarker !== null
        ? $chunk('tEXt', "Comment\x00".$textMarker)
        : '';

    return "\x89PNG\r\n\x1a\n"
        .$chunk('IHDR', $ihdr)
        .$textChunk
        .$chunk('IDAT', $compressed)
        .$chunk('IEND', '');
}

/**
 * @param  list<string>  $tracker
 */
function imgMediaCreateTempFile(string $prefix, string $contents, array &$tracker): string
{
    $path = tempnam(sys_get_temp_dir(), $prefix);
    if ($path === false) {
        throw new RuntimeException('Failed to allocate temporary test file.');
    }

    file_put_contents($path, $contents);
    $tracker[] = $path;

    return $path;
}

/**
 * Execute PHP code in a fresh subprocess so declaring Spatie\MediaLibrary\HasMedia never leaks into the Pest worker.
 *
 * @return array{exitCode: int, stdout: string, stderr: string}
 */
function imgMediaRunIsolatedPhp(string $body): array
{
    $autoload = var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true);
    $script = "<?php\ndeclare(strict_types=1);\n"
        ."namespace {\n    require {$autoload};\n}\n"
        .$body."\n";

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $pipes = [];
    $process = proc_open([PHP_BINARY], $descriptors, $pipes, dirname(__DIR__, 2));

    if (! is_resource($process)) {
        throw new RuntimeException('Failed to spawn isolated PHP process.');
    }

    fwrite($pipes[0], $script);
    fclose($pipes[0]);

    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);

    return [
        'exitCode' => $exitCode,
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
    ];
}

final class ImageCropMediaTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'image-crop-media-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/image-crop-media-form', 'POST');
    }

    public function schema(): array
    {
        return [
            ImageUpload::make('hero')
                ->label('Hero Banner')
                ->imageAspectRatio('16:9')
                ->cropper()
                ->disk('public')
                ->directory('images/hero'),
            ImageUpload::make('slash_ratio')
                ->label('Slash Ratio')
                ->imageAspectRatio(' 4/3 ', 0.05)
                ->cropper(false),
            ImageUpload::make('float_ratio')
                ->label('Float Ratio')
                ->imageAspectRatio(1.5, 0.03)
                ->cropper(),
            ImageUpload::make('whole_ratio')
                ->label('Whole Ratio')
                ->imageAspectRatio(2)
                ->cropper(),
            ImageUpload::make('strict_banner')
                ->label('Strict Banner')
                ->imageAspectRatio('4:3', 0.0)
                ->cropper(),
            ImageUpload::make('min_dim_banner')
                ->label('Min Dim Banner')
                ->minDimensions(640, 360)
                ->imageAspectRatio('16:9', 0.02)
                ->cropper(),
            ImageUpload::make('no_cropper_banner')
                ->label('No Cropper Banner')
                ->imageAspectRatio('16:9', 0.02)
                ->cropper(false),
            ImageUpload::make('processed_banner')
                ->label('Processed Banner')
                ->imageAspectRatio('16:9', 0.02)
                ->resize(320, 180)
                ->convertToWebp(true, 80)
                ->stripExif(true),
            ImageUpload::make('raw_banner')
                ->label('Raw Banner')
                ->imageAspectRatio('16:9', 0.02)
                ->stripExif(false),
            FileUpload::make('media_doc')
                ->label('Media Document')
                ->accept(['image/png', 'text/plain'])
                ->disk('public')
                ->directory('media/docs')
                ->mediaAdapter('mock_media')
                ->mediaCollection('attachments'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ImageCropMediaRecordingAdapter implements MediaLibraryAdapterContract
{
    /** @var list<array{token: string, path: string, id: string, collection: string|null, customProperties: array<string, mixed>}> */
    public array $stored = [];

    /** @var list<string> */
    public array $deletedIds = [];

    /** @var list<string> */
    public array $rolledBackIds = [];

    public ?int $throwOnCall = null;

    private int $calls = 0;

    public function __construct(
        private readonly string $adapterName = 'mock_media',
    ) {}

    public function name(): string
    {
        return $this->adapterName;
    }

    public function store(
        string $sourcePath,
        MediaUploadMeta $meta,
        ?Model $model = null,
        ?FormTransactionManager $transactions = null,
    ): MediaReference {
        $this->calls++;
        if ($this->throwOnCall !== null && $this->calls === $this->throwOnCall) {
            throw new RuntimeException("Simulated media adapter failure on item {$this->calls}.");
        }

        $disk = $meta->targetDisk ?? 'public';
        $dir = trim($meta->targetDirectory ?? 'custom/promoted', '/');
        $id = 'mock_'.$this->calls;
        $path = $dir.'/'.$id.'-'.$meta->originalName;

        $contents = $sourcePath !== '' && is_file($sourcePath)
            ? file_get_contents($sourcePath)
            : Storage::disk($meta->tempDisk)->get($meta->tempPath);
        if (! is_string($contents)) {
            throw new RuntimeException('Unable to read source upload bytes in mock adapter.');
        }

        Storage::disk($disk)->put($path, $contents);

        $reference = new MediaReference(
            adapter: $this->adapterName,
            path: $path,
            disk: $disk,
            id: $id,
            collection: $meta->collection,
            originalName: $meta->originalName,
            mime: $meta->mime,
            size: $meta->size,
            meta: ['customProperties' => $meta->customProperties],
        );

        $this->stored[] = [
            'token' => $meta->token,
            'path' => $path,
            'id' => $id,
            'collection' => $meta->collection,
            'customProperties' => $meta->customProperties,
        ];

        $transactions?->onRollback(function () use ($reference): void {
            $this->rolledBackIds[] = (string) $reference->id;
            $this->delete($reference);
        });

        return $reference;
    }

    public function delete(MediaReference $reference): bool
    {
        if ($reference->id !== null) {
            $this->deletedIds[] = $reference->id;
        }

        if ($reference->disk === null || $reference->disk === '' || $reference->path === '') {
            return false;
        }

        return Storage::disk($reference->disk)->delete($reference->path);
    }
}

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    app(FormBuilderRegistry::class)->register(ImageCropMediaTestForm::class);
});

afterEach(function () use (&$imgMediaTempFiles): void {
    foreach ($imgMediaTempFiles as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    $imgMediaTempFiles = [];
});

it('serializes ImageUpload aspect ratio, tolerance, cropper, and minDimensions props accurately', function (): void {
    $user = TestUser::query()->create(['name' => 'Prop User', 'email' => 'props@imgmedia.test']);
    $serialized = ImageCropMediaTestForm::make()->toInertiaProps(imgMediaRequestFor($user));
    $schema = collect($serialized['schema'])->keyBy('name');

    expect($schema['hero']['props']['aspectRatio'])->toEqualWithDelta(16.0 / 9.0, 0.0001)
        ->and($schema['hero']['props']['aspectRatioLabel'])->toBe('16:9')
        ->and($schema['hero']['props']['aspectRatioTolerance'])->toBe(0.02)
        ->and($schema['hero']['props']['cropper'])->toBeTrue();

    expect($schema['slash_ratio']['props']['aspectRatio'])->toEqualWithDelta(4.0 / 3.0, 0.0001)
        ->and($schema['slash_ratio']['props']['aspectRatioLabel'])->toBe('4/3')
        ->and($schema['slash_ratio']['props']['aspectRatioTolerance'])->toBe(0.05)
        ->and($schema['slash_ratio']['props']['cropper'])->toBeFalse();

    expect($schema['float_ratio']['props']['aspectRatio'])->toEqualWithDelta(1.5, 0.0001)
        ->and($schema['float_ratio']['props']['aspectRatioLabel'])->toBe('1.5')
        ->and($schema['float_ratio']['props']['aspectRatioTolerance'])->toBe(0.03)
        ->and($schema['float_ratio']['props']['cropper'])->toBeTrue();

    expect($schema['whole_ratio']['props']['aspectRatio'])->toEqualWithDelta(2.0, 0.0001)
        ->and($schema['whole_ratio']['props']['aspectRatioLabel'])->toBe('2');

    expect($schema['min_dim_banner']['props']['minDimensions'])->toBe([
        'width' => 640,
        'height' => 360,
    ]);

    expect($schema['media_doc']['props']['mediaAdapter'])->toBe('mock_media')
        ->and($schema['media_doc']['props']['mediaCollection'])->toBe('attachments');
});

it('validates ImageUpload fluent setters, clamping, reset, and rejects invalid aspect ratio tolerance', function (): void {
    $field = ImageUpload::make('banner')
        ->imageAspectRatio('16:9', 0.04)
        ->cropper(true)
        ->resize(0, -10)
        ->convertToWebp(true, 150)
        ->stripExif(false);

    expect($field->getAspectRatio())->toEqualWithDelta(16.0 / 9.0, 0.0001)
        ->and($field->getAspectRatioLabel())->toBe('16:9')
        ->and($field->getAspectRatioTolerance())->toBe(0.04)
        ->and($field->isCropperEnabled())->toBeTrue()
        ->and($field->getResizeMaxWidth())->toBe(1)
        ->and($field->getResizeMaxHeight())->toBe(1)
        ->and($field->shouldConvertToWebp())->toBeTrue()
        ->and($field->getWebpQuality())->toBe(100)
        ->and($field->shouldStripExif())->toBeFalse();

    $field->convertToWebp(true, -5)->imageAspectRatio(null, 0.01);
    expect($field->getWebpQuality())->toBe(1)
        ->and($field->getAspectRatio())->toBeNull()
        ->and($field->getAspectRatioLabel())->toBeNull()
        ->and($field->getAspectRatioTolerance())->toBe(0.01);

    expect(static fn () => ImageUpload::make('bad')->imageAspectRatio('16:9', -0.01))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => ImageUpload::make('bad_nan')->imageAspectRatio('16:9', NAN))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects square 500x500 PNG uploaded directly to 16:9 ImageUpload endpoint with 422', function (): void {
    $user = TestUser::query()->create(['name' => 'Square User', 'email' => 'square@imgmedia.test']);
    $token = (string) ImageCropMediaTestForm::make()->toInertiaProps(imgMediaRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/image-crop-media-form/uploads/temp', [
            'field' => 'hero',
            'file' => UploadedFile::fake()->createWithContent('square.png', imgMediaMakePng(500, 500)),
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.file.0', 'The image aspect ratio must be 16:9.');

    expect(Storage::disk('local')->allFiles('form-builder/tmp'))->toBe([]);
});

it('accepts exact 16:9 640x360 PNG and ratios within 0.02 tolerance with signed temp token, rejecting outside tolerance', function (): void {
    $user = TestUser::query()->create(['name' => 'Ratio User', 'email' => 'ratio@imgmedia.test']);
    $token = (string) ImageCropMediaTestForm::make()->toInertiaProps(imgMediaRequestFor($user))['contextToken'];

    // Exact 16:9 (640x360) succeeds with 201 Created and signed previewUrl.
    $exact = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/image-crop-media-form/uploads/temp', [
            'field' => 'hero',
            'file' => UploadedFile::fake()->createWithContent('exact.png', imgMediaMakePng(640, 360)),
        ])
        ->assertCreated()
        ->assertJsonPath('width', 640)
        ->assertJsonPath('height', 360)
        ->assertJsonPath('mime', 'image/png');

    $uploadToken = (string) $exact->json('token');
    $previewUrl = (string) $exact->json('previewUrl');

    expect($uploadToken)->toMatch('/^tmp_[0-9a-f-]{36}$/i')
        ->and($previewUrl)->toContain('signature=')
        ->and($previewUrl)->toContain('expires=');

    $this->get($previewUrl)
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Content-Disposition', 'inline; filename="exact.png"');

    $unsignedUrl = (string) strtok($previewUrl, '?');
    $this->get($unsignedUrl)->assertForbidden();

    // 648x360 => 1.80 vs 1.7778 (~1.25% diff, inside 0.02 tolerance) -> accepted.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/image-crop-media-form/uploads/temp', [
            'field' => 'hero',
            'file' => UploadedFile::fake()->createWithContent('tolerated.png', imgMediaMakePng(648, 360)),
        ])
        ->assertCreated()
        ->assertJsonPath('width', 648)
        ->assertJsonPath('height', 360);

    // 656x360 => 1.8222 vs 1.7778 (~2.50% diff, outside 0.02 tolerance) -> rejected.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/image-crop-media-form/uploads/temp', [
            'field' => 'hero',
            'file' => UploadedFile::fake()->createWithContent('outside.png', imgMediaMakePng(656, 360)),
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.file.0', 'The image aspect ratio must be 16:9.');
});

it('enforces minDimensions even when uploaded image matches exact aspect ratio', function (): void {
    $user = TestUser::query()->create(['name' => 'MinDim User', 'email' => 'mindim@imgmedia.test']);
    $token = (string) ImageCropMediaTestForm::make()->toInertiaProps(imgMediaRequestFor($user))['contextToken'];

    // 320x180 matches 16:9 exactly, but falls below minDimensions(640, 360).
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/image-crop-media-form/uploads/temp', [
            'field' => 'min_dim_banner',
            'file' => UploadedFile::fake()->createWithContent('small-16x9.png', imgMediaMakePng(320, 180)),
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.file.0', 'The image must be at least 640x360 pixels.');

    // Exact minimum dimensions (640x360) pass.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/image-crop-media-form/uploads/temp', [
            'field' => 'min_dim_banner',
            'file' => UploadedFile::fake()->createWithContent('valid-16x9.png', imgMediaMakePng(640, 360)),
        ])
        ->assertCreated()
        ->assertJsonPath('width', 640)
        ->assertJsonPath('height', 360);
});

it('enforces strict zero-tolerance 4:3 aspect ratio boundaries', function (): void {
    $user = TestUser::query()->create(['name' => 'Strict User', 'email' => 'strict@imgmedia.test']);
    $token = (string) ImageCropMediaTestForm::make()->toInertiaProps(imgMediaRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/image-crop-media-form/uploads/temp', [
            'field' => 'strict_banner',
            'file' => UploadedFile::fake()->createWithContent('off-by-one.png', imgMediaMakePng(401, 300)),
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.file.0', 'The image aspect ratio must be 4:3.');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/image-crop-media-form/uploads/temp', [
            'field' => 'strict_banner',
            'file' => UploadedFile::fake()->createWithContent('exact-4x3.png', imgMediaMakePng(400, 300)),
        ])
        ->assertCreated()
        ->assertJsonPath('width', 400)
        ->assertJsonPath('height', 300);
});

it('still enforces server-side aspect ratio validation when cropper is disabled', function (): void {
    $user = TestUser::query()->create(['name' => 'NoCrop User', 'email' => 'nocrop@imgmedia.test']);
    $serialized = ImageCropMediaTestForm::make()->toInertiaProps(imgMediaRequestFor($user));
    $schema = collect($serialized['schema'])->keyBy('name');
    $token = (string) $serialized['contextToken'];

    expect($schema['no_cropper_banner']['props']['cropper'])->toBeFalse()
        ->and($schema['no_cropper_banner']['props']['aspectRatio'])->toEqualWithDelta(16.0 / 9.0, 0.0001);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/image-crop-media-form/uploads/temp', [
            'field' => 'no_cropper_banner',
            'file' => UploadedFile::fake()->createWithContent('square.png', imgMediaMakePng(500, 500)),
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.file.0', 'The image aspect ratio must be 16:9.');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/image-crop-media-form/uploads/temp', [
            'field' => 'no_cropper_banner',
            'file' => UploadedFile::fake()->createWithContent('wide.png', imgMediaMakePng(640, 360)),
        ])
        ->assertCreated()
        ->assertJsonPath('width', 640)
        ->assertJsonPath('height', 360);
});

it('handles resize, convertToWebp, and stripExif metadata gracefully with or without ext-gd', function (): void {
    $user = TestUser::query()->create(['name' => 'Proc User', 'email' => 'proc@imgmedia.test']);
    $token = (string) ImageCropMediaTestForm::make()->toInertiaProps(imgMediaRequestFor($user))['contextToken'];

    $response = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/image-crop-media-form/uploads/temp', [
            'field' => 'processed_banner',
            'file' => UploadedFile::fake()->createWithContent(
                'hero-with-meta.png',
                imgMediaMakePng(640, 360, 'EXIF-TEST-MARKER-123'),
            ),
        ])
        ->assertCreated();

    $uploadToken = (string) $response->json('token');
    $uuid = substr($uploadToken, 4);
    $metaPath = 'form-builder/tmp/'.$uuid.'.meta.json';

    expect(Storage::disk('local')->exists($metaPath))->toBeTrue();

    /** @var array<string, mixed> $meta */
    $meta = json_decode((string) Storage::disk('local')->get($metaPath), true, 512, JSON_THROW_ON_ERROR);
    $storedPath = (string) $meta['storedPath'];
    $storedBytes = (string) Storage::disk('local')->get($storedPath);

    expect($meta['width'])->toBe($response->json('width'))
        ->and($meta['height'])->toBe($response->json('height'))
        ->and($meta['mime'])->toBe($response->json('mime'))
        ->and($meta['size'])->toBe($response->json('size'));

    $processor = app(ImageProcessor::class);
    if (! $processor->isGdAvailable()) {
        expect($response->json('width'))->toBe(640)
            ->and($response->json('height'))->toBe(360)
            ->and($response->json('mime'))->toBe('image/png')
            ->and($storedPath)->toEndWith('.png');

        return;
    }

    expect($response->json('width'))->toBe(320)
        ->and($response->json('height'))->toBe(180)
        ->and($storedBytes)->not->toContain('EXIF-TEST-MARKER-123');

    if ($processor->isWebpSupported()) {
        expect($response->json('mime'))->toBe('image/webp')
            ->and($storedPath)->toEndWith('.webp')
            ->and(substr($storedBytes, 0, 4))->toBe('RIFF')
            ->and(substr($storedBytes, 8, 4))->toBe('WEBP');
    } else {
        expect($response->json('mime'))->toBe('image/png')
            ->and($storedPath)->toEndWith('.png');
    }
});

it('preserves original PNG bytes when stripExif is false and no resize or WebP conversion is configured', function (): void {
    $user = TestUser::query()->create(['name' => 'Raw User', 'email' => 'raw@imgmedia.test']);
    $token = (string) ImageCropMediaTestForm::make()->toInertiaProps(imgMediaRequestFor($user))['contextToken'];

    $response = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/image-crop-media-form/uploads/temp', [
            'field' => 'raw_banner',
            'file' => UploadedFile::fake()->createWithContent(
                'raw-with-meta.png',
                imgMediaMakePng(640, 360, 'KEEP-MARKER-456'),
            ),
        ])
        ->assertCreated()
        ->assertJsonPath('width', 640)
        ->assertJsonPath('height', 360)
        ->assertJsonPath('mime', 'image/png');

    $uuid = substr((string) $response->json('token'), 4);
    /** @var array<string, mixed> $meta */
    $meta = json_decode((string) Storage::disk('local')->get('form-builder/tmp/'.$uuid.'.meta.json'), true, 512, JSON_THROW_ON_ERROR);
    $storedBytes = (string) Storage::disk('local')->get((string) $meta['storedPath']);

    expect($storedBytes)->toContain('KEEP-MARKER-456');
});

it('DefaultStorageMediaAdapter stores promoted files on target disk and directory and falls back to defaults and temp stream', function () use (&$imgMediaTempFiles): void {
    $adapter = new DefaultStorageMediaAdapter(defaultDisk: 'public', defaultDirectory: 'default-media');
    $payload = imgMediaMakePng(16, 16);
    $sourcePath = imgMediaCreateTempFile('fbdefault_', $payload, $imgMediaTempFiles);

    // Explicit target disk & directory using real local sourcePath stream.
    $meta = new MediaUploadMeta(
        token: 'tmp_00000000-0000-0000-0000-000000000010',
        ownerKey: 'user:1',
        formId: 'image-crop-media-form',
        fieldPath: 'hero',
        originalName: 'avatar.png',
        mime: 'image/png',
        size: strlen($payload),
        tempDisk: 'local',
        tempPath: 'form-builder/tmp/00000000-0000-0000-0000-000000000010.png',
        width: 16,
        height: 16,
        targetDisk: 'public',
        targetDirectory: 'media/avatars',
    );

    $reference = $adapter->store($sourcePath, $meta);

    expect($reference)->toBeInstanceOf(MediaReference::class)
        ->and($reference->adapter)->toBe('default')
        ->and($reference->disk)->toBe('public')
        ->and($reference->id)->toBeNull()
        ->and($reference->collection)->toBeNull()
        ->and($reference->url)->toBeNull()
        ->and($reference->originalName)->toBe('avatar.png')
        ->and($reference->mime)->toBe('image/png')
        ->and($reference->size)->toBe(strlen($payload))
        ->and($reference->meta)->toBe(['width' => 16, 'height' => 16])
        ->and($reference->storagePath())->toBe($reference->path)
        ->and($reference->path)->toStartWith('media/avatars/')
        ->and($reference->path)->toEndWith('.png')
        ->and(Storage::disk('public')->get($reference->path))->toBe($payload);

    // Fallback to constructor defaults and Storage temp stream when $sourcePath is empty.
    $tempPath = 'form-builder/tmp/stream-fallback.txt';
    Storage::disk('local')->put($tempPath, 'streamed content');

    $fallbackMeta = new MediaUploadMeta(
        token: 'tmp_00000000-0000-0000-0000-000000000011',
        ownerKey: 'user:1',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        originalName: 'notes.txt',
        mime: 'text/plain',
        size: strlen('streamed content'),
        tempDisk: 'local',
        tempPath: $tempPath,
    );

    $fallbackRef = $adapter->store('', $fallbackMeta);

    expect($fallbackRef->disk)->toBe('public')
        ->and($fallbackRef->path)->toStartWith('default-media/')
        ->and($fallbackRef->path)->toEndWith('.txt')
        ->and(Storage::disk('public')->get($fallbackRef->path))->toBe('streamed content');
});

it('DefaultStorageMediaAdapter blocks path traversal segments in targetDirectory without writing files', function (string $traversalDirectory) use (&$imgMediaTempFiles): void {
    $adapter = new DefaultStorageMediaAdapter(defaultDisk: 'public');
    $sourcePath = imgMediaCreateTempFile('fbtrav_', 'hello', $imgMediaTempFiles);

    $meta = new MediaUploadMeta(
        token: 'tmp_00000000-0000-0000-0000-000000000012',
        ownerKey: 'user:1',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        originalName: 'doc.txt',
        mime: 'text/plain',
        size: 5,
        tempDisk: 'local',
        tempPath: 'form-builder/tmp/doc.txt',
        targetDisk: 'public',
        targetDirectory: $traversalDirectory,
    );

    expect(static fn () => $adapter->store($sourcePath, $meta))
        ->toThrow(InvalidArgumentException::class, 'path traversal');

    expect(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'parent traversal' => ['../escape'],
    'nested traversal' => ['safe/../escape'],
    'backslash traversal' => ['safe\\..\\escape'],
]);

it('DefaultStorageMediaAdapter strips disallowed and malformed extensions while preserving safe fallback extensions', function (string $filename) use (&$imgMediaTempFiles): void {
    $adapter = new DefaultStorageMediaAdapter(defaultDisk: 'public');
    $sourcePath = imgMediaCreateTempFile('fbext_', 'untrusted', $imgMediaTempFiles);

    $meta = new MediaUploadMeta(
        token: 'tmp_00000000-0000-0000-0000-000000000013',
        ownerKey: 'user:1',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        originalName: $filename,
        mime: 'application/octet-stream',
        size: 9,
        tempDisk: 'local',
        tempPath: 'form-builder/tmp/'.$filename,
        targetDisk: 'public',
        targetDirectory: 'quarantine',
    );

    $reference = $adapter->store($sourcePath, $meta);

    expect($reference->path)->toStartWith('quarantine/')
        ->and(pathinfo($reference->path, PATHINFO_EXTENSION))->toBe('')
        ->and(Storage::disk('public')->exists($reference->path))->toBeTrue();

    // When tempPath extension is blocked but originalName carries a safe extension, fallback uses the safe one.
    $safeFallbackMeta = new MediaUploadMeta(
        token: 'tmp_00000000-0000-0000-0000-000000000014',
        ownerKey: 'user:1',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        originalName: 'safe.png',
        mime: 'image/png',
        size: 9,
        tempDisk: 'local',
        tempPath: 'form-builder/tmp/'.$filename,
        targetDisk: 'public',
        targetDirectory: 'quarantine',
    );

    $fallbackRef = $adapter->store($sourcePath, $safeFallbackMeta);
    expect(pathinfo($fallbackRef->path, PATHINFO_EXTENSION))->toBe('png');
})->with([
    'php' => ['shell.php'],
    'phtml' => ['script.phtml'],
    'svg' => ['vector.svg'],
    'html' => ['page.html'],
    'js' => ['payload.js'],
    'exe' => ['binary.exe'],
    'htaccess' => ['config.htaccess'],
    'special chars' => ['weird.foo-bar'],
    'overlong extension' => ['long.abcdefghijk'],
]);

it('DefaultStorageMediaAdapter deletes stored files cleanly and returns false for incomplete references', function () use (&$imgMediaTempFiles): void {
    $adapter = new DefaultStorageMediaAdapter(defaultDisk: 'public');
    $sourcePath = imgMediaCreateTempFile('fbdel_', 'delete-me', $imgMediaTempFiles);

    $reference = $adapter->store($sourcePath, new MediaUploadMeta(
        token: 'tmp_00000000-0000-0000-0000-000000000015',
        ownerKey: 'user:1',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        originalName: 'remove.txt',
        mime: 'text/plain',
        size: 9,
        tempDisk: 'local',
        tempPath: 'form-builder/tmp/remove.txt',
        targetDisk: 'public',
        targetDirectory: 'deletable',
    ));

    expect(Storage::disk('public')->exists($reference->path))->toBeTrue()
        ->and($adapter->delete($reference))->toBeTrue()
        ->and(Storage::disk('public')->exists($reference->path))->toBeFalse();

    expect($adapter->delete(new MediaReference(adapter: 'default', path: 'deletable/x.txt', disk: null)))->toBeFalse()
        ->and($adapter->delete(new MediaReference(adapter: 'default', path: 'deletable/x.txt', disk: '')))->toBeFalse()
        ->and($adapter->delete(new MediaReference(adapter: 'default', path: '', disk: 'public')))->toBeFalse();
});

it('DefaultStorageMediaAdapter rolls back promoted files when FormTransactionManager throws and keeps files on commit', function () use (&$imgMediaTempFiles): void {
    $adapter = new DefaultStorageMediaAdapter(defaultDisk: 'public');
    $transactions = app(FormTransactionManager::class);
    $sourcePath = imgMediaCreateTempFile('fbtx_', 'tx-bytes', $imgMediaTempFiles);

    $meta = new MediaUploadMeta(
        token: 'tmp_00000000-0000-0000-0000-000000000016',
        ownerKey: 'user:1',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        originalName: 'tx.txt',
        mime: 'text/plain',
        size: 8,
        tempDisk: 'local',
        tempPath: 'form-builder/tmp/tx.txt',
        targetDisk: 'public',
        targetDirectory: 'tx-media',
    );

    $rolledBackPath = null;
    expect(static function () use ($transactions, $adapter, $sourcePath, $meta, &$rolledBackPath): void {
        $transactions->run(static function () use ($transactions, $adapter, $sourcePath, $meta, &$rolledBackPath): void {
            $ref = $adapter->store($sourcePath, $meta, transactions: $transactions);
            $rolledBackPath = $ref->path;
            expect(Storage::disk('public')->exists($ref->path))->toBeTrue();

            throw new RuntimeException('Abort transaction after default adapter store.');
        });
    })->toThrow(RuntimeException::class, 'Abort transaction after default adapter store.');

    expect($rolledBackPath)->not->toBeNull()
        ->and(Storage::disk('public')->exists((string) $rolledBackPath))->toBeFalse()
        ->and(Storage::disk('public')->allFiles('tx-media'))->toBe([]);

    $committedRef = $transactions->run(
        static fn (): MediaReference => $adapter->store($sourcePath, $meta, transactions: $transactions),
    );

    expect($committedRef)->toBeInstanceOf(MediaReference::class)
        ->and(Storage::disk('public')->exists($committedRef->path))->toBeTrue();
});

it('MediaAdapterManager resolves default and spatie drivers and rejects non-adapter custom drivers in coordinator', function (): void {
    $manager = app(MediaAdapterManager::class);

    $defaultDriver = $manager->driver();
    expect($defaultDriver)->toBeInstanceOf(DefaultStorageMediaAdapter::class)
        ->and($defaultDriver->name())->toBe('default');

    $spatieDriver = $manager->driver('spatie');
    expect($spatieDriver)->toBeInstanceOf(SpatieMediaLibraryAdapter::class)
        ->and($spatieDriver->name())->toBe('spatie');

    $manager->extend('broken_driver', static fn (): stdClass => new stdClass);

    expect(static fn () => app(MediaPromotionCoordinator::class)->resolveAdapter('broken_driver'))
        ->toThrow(RuntimeException::class, MediaLibraryAdapterContract::class);
});

it('SpatieMediaLibraryAdapter throws FormBuilderException with media_adapter_unavailable when package is absent and never fatals', function (): void {
    expect(interface_exists('Spatie\\MediaLibrary\\HasMedia'))->toBeFalse();

    $adapter = app(MediaAdapterManager::class)->driver('spatie');
    $meta = new MediaUploadMeta(
        token: 'tmp_00000000-0000-0000-0000-000000000020',
        ownerKey: 'user:1',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        originalName: 'avatar.png',
        mime: 'image/png',
        size: 16,
        tempDisk: 'local',
        tempPath: 'form-builder/tmp/avatar.png',
        targetDisk: 'public',
        collection: 'avatars',
    );

    $caught = null;
    try {
        $adapter->store('', $meta);
    } catch (FormBuilderException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(FormBuilderException::class)
        ->and($caught?->errorCode)->toBe('media_adapter_unavailable')
        ->and($caught?->statusCode)->toBe(500)
        ->and($caught?->getMessage())->toBe('The requested media adapter is not available.')
        ->and($caught?->getMessage())->not->toContain('spatie/laravel-medialibrary');
});

it('SpatieMediaLibraryAdapter delete falls back safely to relative storage paths and ignores absolute or traversal paths when package is absent', function (): void {
    $adapter = new SpatieMediaLibraryAdapter(defaultCollection: 'avatars');

    Storage::disk('public')->put('spatie/fallback.png', 'bytes');

    expect($adapter->delete(new MediaReference(adapter: 'spatie', path: 'spatie/fallback.png', disk: 'public', id: '99')))->toBeTrue()
        ->and(Storage::disk('public')->exists('spatie/fallback.png'))->toBeFalse();

    expect($adapter->delete(new MediaReference(adapter: 'spatie', path: '/etc/passwd', disk: 'public')))->toBeFalse()
        ->and($adapter->delete(new MediaReference(adapter: 'spatie', path: '../escape.png', disk: 'public')))->toBeFalse()
        ->and($adapter->delete(new MediaReference(adapter: 'spatie', path: 'C:\\Windows\\win.ini', disk: 'public')))->toBeFalse()
        ->and($adapter->delete(new MediaReference(adapter: 'spatie', path: 'spatie/fallback.png', disk: null)))->toBeFalse();
});

it('SpatieMediaLibraryAdapter rejects null and non-HasMedia models and integrates with HasMedia stub in isolated process', function () use (&$imgMediaTempFiles): void {
    $sourceFile = imgMediaCreateTempFile('fbspatie_', imgMediaMakePng(16, 16), $imgMediaTempFiles);
    $exportedSource = var_export($sourceFile, true);

    $result = imgMediaRunIsolatedPhp(<<<PHP
namespace Spatie\MediaLibrary {
    interface HasMedia
    {
        public function addMedia(string \$file): object;
    }
}

namespace {
    use Eidos\Forms\Exceptions\FormBuilderException;
    use Eidos\Forms\Persistence\Media\MediaUploadMeta;
    use Eidos\Forms\Persistence\Media\SpatieMediaLibraryAdapter;
    use Eidos\Forms\Tests\Fixtures\Models\Project;
    use Illuminate\Database\Eloquent\Model;
    use Spatie\MediaLibrary\HasMedia;

    final class IsolatedSpatieMediaItem
    {
        public int|string \$id = 77;

        public string \$disk = 'public';

        public string \$mime_type = 'image/png';

        public int \$size = 42;

        public bool \$deleted = false;

        public function getKey(): int
        {
            return 77;
        }

        public function getPathRelativeToRoot(): string
        {
            return '77/reportfinal.png';
        }

        public function getUrl(): string
        {
            return 'https://cdn.example.test/media/77/reportfinal.png';
        }

        public function delete(): bool
        {
            \$this->deleted = true;

            return true;
        }
    }

    final class IsolatedSpatieMediaModel
    {
        public static ?IsolatedSpatieMediaItem \$record = null;

        public static function query(): object
        {
            return new class
            {
                public function find(mixed \$id): ?IsolatedSpatieMediaItem
                {
                    \$record = IsolatedSpatieMediaModel::\$record;
                    if (\$record !== null && (string) \$record->id === (string) \$id) {
                        return \$record;
                    }

                    return null;
                }
            };
        }
    }

    final class IsolatedSpatieFileAdder
    {
        public bool \$preservedOriginal = false;

        public ?string \$fileName = null;

        public ?string \$displayName = null;

        /** @var array<string, mixed> */
        public array \$customProperties = [];

        public ?string \$collection = null;

        public ?string \$disk = null;

        public function __construct(
            public string \$attachedPath,
            private IsolatedSpatieMediaItem \$item,
        ) {}

        public function preservingOriginal(): self
        {
            \$this->preservedOriginal = true;

            return \$this;
        }

        public function usingName(string \$name): self
        {
            \$this->displayName = \$name;

            return \$this;
        }

        public function usingFileName(string \$name): self
        {
            \$this->fileName = \$name;

            return \$this;
        }

        /** @param  array<string, mixed>  \$properties */
        public function withCustomProperties(array \$properties): self
        {
            \$this->customProperties = \$properties;

            return \$this;
        }

        public function toMediaCollection(string \$collection, string \$disk = ''): IsolatedSpatieMediaItem
        {
            \$this->collection = \$collection;
            \$this->disk = \$disk;

            return \$this->item;
        }
    }

    final class IsolatedHasMediaProject extends Model implements HasMedia
    {
        public ?IsolatedSpatieFileAdder \$lastAdder = null;

        public function __construct(private ?IsolatedSpatieMediaItem \$item = null)
        {
            parent::__construct();
        }

        public function addMedia(string \$file): object
        {
            if (\$this->item === null) {
                throw new \LogicException('IsolatedHasMediaProject requires a media item before calling addMedia().');
            }

            \$this->lastAdder = new IsolatedSpatieFileAdder(\$file, \$this->item);

            return \$this->lastAdder;
        }
    }

    \$meta = new MediaUploadMeta(
        token: 'tmp_00000000-0000-0000-0000-000000000077',
        ownerKey: 'user:1',
        formId: 'spatie-form',
        fieldPath: 'avatar',
        originalName: '../uploads/report;final.png',
        mime: 'image/png',
        size: 42,
        tempDisk: 'local',
        tempPath: 'form-builder/tmp/00000000-0000-0000-0000-000000000077.png',
        width: 16,
        height: 16,
        targetDisk: 'public',
        collection: 'avatars',
        customProperties: ['uploaded_by' => 'user:1'],
    );

    \$adapter = new SpatieMediaLibraryAdapter(
        defaultCollection: 'default',
        mediaModelClass: IsolatedSpatieMediaModel::class,
    );

    \$nullError = null;
    try {
        \$adapter->store({$exportedSource}, \$meta, null);
    } catch (FormBuilderException \$e) {
        \$nullError = ['code' => \$e->errorCode, 'status' => \$e->statusCode];
    }

    \$plainError = null;
    try {
        \$adapter->store({$exportedSource}, \$meta, new Project);
    } catch (FormBuilderException \$e) {
        \$plainError = ['code' => \$e->errorCode, 'status' => \$e->statusCode];
    }

    \$mediaItem = new IsolatedSpatieMediaItem;
    IsolatedSpatieMediaModel::\$record = \$mediaItem;
    \$unsavedHasMediaModel = new IsolatedHasMediaProject(\$mediaItem);
    \$unsavedError = null;
    try {
        \$adapter->store({$exportedSource}, \$meta, \$unsavedHasMediaModel);
    } catch (FormBuilderException \$e) {
        \$unsavedError = ['code' => \$e->errorCode, 'status' => \$e->statusCode];
    }

    \$hasMediaModel = new IsolatedHasMediaProject(\$mediaItem);
    \$hasMediaModel->exists = true;
    \$reference = \$adapter->store({$exportedSource}, \$meta, \$hasMediaModel);
    \$deleted = \$adapter->delete(\$reference);

    // Blocked extension and dotfile sanitization.
    \$blockedMeta = new MediaUploadMeta(
        token: 'tmp_00000000-0000-0000-0000-000000000078',
        ownerKey: 'user:1',
        formId: 'spatie-form',
        fieldPath: 'avatar',
        originalName: '.htaccess',
        mime: 'application/octet-stream',
        size: 10,
        tempDisk: 'local',
        tempPath: 'form-builder/tmp/evil.php',
        targetDisk: 'public',
        collection: 'avatars',
    );
    \$blockedModel = new IsolatedHasMediaProject(\$mediaItem);
    \$blockedModel->exists = true;
    \$adapter->store({$exportedSource}, \$blockedMeta, \$blockedModel);

    // Absolute fallback path must not be leaked when getPathRelativeToRoot() is absent.
    \$absMediaItem = new class
    {
        public int \$id = 88;
        public string \$disk = 'public';
        public string \$mime_type = 'image/png';
        public int \$size = 42;
        public function getKey(): int { return 88; }
        public function getPath(): string { return '/var/www/secret/file.png'; }
    };
    \$absModel = new class(\$absMediaItem) extends Model implements HasMedia
    {
        public function __construct(private ?object \$item = null) { parent::__construct(); }
        public function addMedia(string \$file): object
        {
            return new class(\$this->item)
            {
                public function __construct(private ?object \$item) {}
                public function toMediaCollection(string \$collection, string \$disk = ''): object
                {
                    if (\$this->item === null) {
                        throw new \LogicException('Missing media item.');
                    }

                    return \$this->item;
                }
            };
        }
    };
    \$absModel->exists = true;
    \$absReference = \$adapter->store({$exportedSource}, \$meta, \$absModel);

    echo json_encode([
        'nullError' => \$nullError,
        'plainError' => \$plainError,
        'unsavedError' => \$unsavedError,
        'preservedOriginal' => \$hasMediaModel->lastAdder?->preservedOriginal,
        'fileName' => \$hasMediaModel->lastAdder?->fileName,
        'displayName' => \$hasMediaModel->lastAdder?->displayName,
        'blockedFileName' => \$blockedModel->lastAdder?->fileName,
        'blockedDisplayName' => \$blockedModel->lastAdder?->displayName,
        'absFallbackPath' => \$absReference->path,
        'customProperties' => \$hasMediaModel->lastAdder?->customProperties,
        'collection' => \$hasMediaModel->lastAdder?->collection,
        'disk' => \$hasMediaModel->lastAdder?->disk,
        'attachedPath' => \$hasMediaModel->lastAdder?->attachedPath,
        'reference' => \$reference->toArray(),
        'deleted' => \$deleted,
        'itemDeleted' => \$mediaItem->deleted,
    ], JSON_THROW_ON_ERROR);
}
PHP);

    expect($result['exitCode'])->toBe(0, $result['stderr']."\n".$result['stdout'])
        ->and($result['stderr'])->toBe('')
        ->and(interface_exists('Spatie\\MediaLibrary\\HasMedia'))->toBeFalse();

    /** @var array<string, mixed> $payload */
    $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

    expect($payload['nullError'])->toBe(['code' => 'media_model_invalid', 'status' => 422])
        ->and($payload['plainError'])->toBe(['code' => 'media_model_invalid', 'status' => 422])
        ->and($payload['unsavedError'])->toBe(['code' => 'media_model_invalid', 'status' => 422])
        ->and($payload['preservedOriginal'])->toBeTrue()
        ->and($payload['fileName'])->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.png$/i')
        ->and($payload['displayName'])->toBe('reportfinal.png')
        ->and($payload['blockedFileName'])->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i')
        ->and($payload['blockedDisplayName'])->toBe('upload')
        ->and($payload['absFallbackPath'])->toBe('')
        ->and($payload['customProperties'])->toBe(['uploaded_by' => 'user:1'])
        ->and($payload['collection'])->toBe('avatars')
        ->and($payload['disk'])->toBe('public')
        ->and($payload['attachedPath'])->toBe($sourceFile)
        ->and($payload['reference'])->toBe([
            'adapter' => 'spatie',
            'id' => '77',
            'disk' => 'public',
            'path' => '77/reportfinal.png',
            'collection' => 'avatars',
            'url' => 'https://cdn.example.test/media/77/reportfinal.png',
            'originalName' => '../uploads/report;final.png',
            'mime' => 'image/png',
            'size' => 42,
            'meta' => ['width' => 16, 'height' => 16],
        ])
        ->and($payload['deleted'])->toBeTrue()
        ->and($payload['itemDeleted'])->toBeTrue();
});

it('MediaPromotionCoordinator::promoteMany rolls back promoted files and preserves temp tokens on mid-batch adapter failure', function (): void {
    $adapter = new ImageCropMediaRecordingAdapter;
    $adapter->throwOnCall = 2;

    app(MediaAdapterManager::class)->extend('mock_media', static fn (): MediaLibraryAdapterContract => $adapter);

    $uploads = app(TempUploadStore::class);
    $first = $uploads->store(
        file: UploadedFile::fake()->createWithContent('first.png', imgMediaMakePng(32, 18)),
        ownerKey: 'user:42',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        acceptedTypes: ['image/png'],
    );
    $second = $uploads->store(
        file: UploadedFile::fake()->createWithContent('second.png', imgMediaMakePng(32, 18)),
        ownerKey: 'user:42',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        acceptedTypes: ['image/png'],
    );

    $transactions = app(FormTransactionManager::class);
    $coordinator = app(MediaPromotionCoordinator::class);

    expect(static function () use ($transactions, $coordinator, $first, $second): void {
        $transactions->run(static fn (): array => $coordinator->promoteMany(
            tokens: [$first['token'], $second['token']],
            ownerKey: 'user:42',
            formId: 'image-crop-media-form',
            fieldPath: 'media_doc',
            disk: 'public',
            directory: 'custom/promoted',
            transactions: $transactions,
            adapter: 'mock_media',
            collection: 'attachments',
            customProperties: ['source' => 'mid-batch'],
        ));
    })->toThrow(RuntimeException::class, 'Simulated media adapter failure on item 2.');

    expect($adapter->stored)->toHaveCount(1)
        ->and($adapter->stored[0]['token'])->toBe($first['token'])
        ->and($adapter->stored[0]['collection'])->toBe('attachments')
        ->and($adapter->stored[0]['customProperties'])->toBe(['source' => 'mid-batch'])
        ->and($adapter->deletedIds)->toBe(['mock_1'])
        ->and($adapter->rolledBackIds)->toBe(['mock_1'])
        ->and(Storage::disk('public')->allFiles('custom/promoted'))->toBe([])
        ->and(Storage::disk('local')->allFiles('form-builder/tmp'))->toHaveCount(4);

    // Temp tokens and sidecars stay intact so the caller can retry safely.
    expect($uploads->find($first['token'], 'user:42', 'image-crop-media-form')['token'])->toBe($first['token'])
        ->and($uploads->find($second['token'], 'user:42', 'image-crop-media-form')['token'])->toBe($second['token']);
});

it('MediaPromotionCoordinator::promoteMany triggers LIFO FormTransactionManager rollback when downstream work throws and preserves temp tokens', function (): void {
    $adapter = new ImageCropMediaRecordingAdapter;
    app(MediaAdapterManager::class)->extend('mock_media', static fn (): MediaLibraryAdapterContract => $adapter);

    $uploads = app(TempUploadStore::class);
    $first = $uploads->store(
        file: UploadedFile::fake()->createWithContent('one.png', imgMediaMakePng(32, 18)),
        ownerKey: 'user:42',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        acceptedTypes: ['image/png'],
    );
    $second = $uploads->store(
        file: UploadedFile::fake()->createWithContent('two.png', imgMediaMakePng(32, 18)),
        ownerKey: 'user:42',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        acceptedTypes: ['image/png'],
    );

    $transactions = app(FormTransactionManager::class);
    $coordinator = app(MediaPromotionCoordinator::class);

    expect(static function () use ($transactions, $coordinator, $first, $second): void {
        $transactions->run(static function () use ($transactions, $coordinator, $first, $second): void {
            $refs = $coordinator->promoteMany(
                tokens: [$first['token'], $second['token']],
                ownerKey: 'user:42',
                formId: 'image-crop-media-form',
                fieldPath: 'media_doc',
                disk: 'public',
                directory: 'custom/promoted',
                transactions: $transactions,
                adapter: 'mock_media',
                collection: 'attachments',
            );

            expect($refs)->toHaveCount(2)
                ->and(Storage::disk('public')->allFiles('custom/promoted'))->toHaveCount(2);

            throw new RuntimeException('Downstream DB error after promotion.');
        });
    })->toThrow(RuntimeException::class, 'Downstream DB error after promotion.');

    expect($adapter->stored)->toHaveCount(2)
        ->and($adapter->rolledBackIds)->toBe(['mock_2', 'mock_1'])
        ->and($adapter->deletedIds)->toBe(['mock_2', 'mock_1'])
        ->and(Storage::disk('public')->allFiles('custom/promoted'))->toBe([])
        ->and(Storage::disk('local')->allFiles('form-builder/tmp'))->toHaveCount(4);

    expect($uploads->find($first['token'], 'user:42', 'image-crop-media-form')['token'])->toBe($first['token'])
        ->and($uploads->find($second['token'], 'user:42', 'image-crop-media-form')['token'])->toBe($second['token']);
});

it('MediaPromotionCoordinator::promoteMany removes temp files and sidecars only after outer transaction commits', function (): void {
    $adapter = new ImageCropMediaRecordingAdapter;
    app(MediaAdapterManager::class)->extend('mock_media', static fn (): MediaLibraryAdapterContract => $adapter);

    $firstBytes = imgMediaMakePng(32, 18, 'FIRST');
    $secondBytes = imgMediaMakePng(32, 18, 'SECOND');

    $uploads = app(TempUploadStore::class);
    $first = $uploads->store(
        file: UploadedFile::fake()->createWithContent('one.png', $firstBytes),
        ownerKey: 'user:42',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        acceptedTypes: ['image/png'],
    );
    $second = $uploads->store(
        file: UploadedFile::fake()->createWithContent('two.png', $secondBytes),
        ownerKey: 'user:42',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        acceptedTypes: ['image/png'],
    );

    $transactions = app(FormTransactionManager::class);
    $coordinator = app(MediaPromotionCoordinator::class);

    $references = $transactions->run(static function () use ($transactions, $coordinator, $first, $second): array {
        $promoted = $transactions->run(static function () use ($transactions, $coordinator, $first, $second): array {
            $refs = $coordinator->promoteMany(
                tokens: [$first['token'], $second['token']],
                ownerKey: 'user:42',
                formId: 'image-crop-media-form',
                fieldPath: 'media_doc',
                disk: 'public',
                directory: 'custom/promoted',
                transactions: $transactions,
                adapter: 'mock_media',
                collection: 'attachments',
            );

            // Temp files and sidecars must remain intact until commit.
            expect(Storage::disk('public')->allFiles('custom/promoted'))->toHaveCount(2)
                ->and(Storage::disk('local')->allFiles('form-builder/tmp'))->toHaveCount(4);

            return $refs;
        });

        // Still inside the outer transaction: afterCommit must NOT have fired yet.
        expect(Storage::disk('public')->allFiles('custom/promoted'))->toHaveCount(2)
            ->and(Storage::disk('local')->allFiles('form-builder/tmp'))->toHaveCount(4);

        return $promoted;
    });

    expect($references)->toHaveCount(2)
        ->and($adapter->rolledBackIds)->toBe([])
        ->and($adapter->deletedIds)->toBe([])
        ->and(Storage::disk('public')->allFiles('custom/promoted'))->toHaveCount(2)
        ->and(Storage::disk('public')->exists($references[0]->path))->toBeTrue()
        ->and(Storage::disk('public')->exists($references[1]->path))->toBeTrue()
        ->and(Storage::disk('local')->allFiles('form-builder/tmp'))->toBe([]);

    expect(static fn () => $uploads->find($first['token'], 'user:42', 'image-crop-media-form'))
        ->toThrow(InvalidUploadTokenException::class);

    expect(static fn () => $uploads->find($second['token'], 'user:42', 'image-crop-media-form'))
        ->toThrow(InvalidUploadTokenException::class);
});

it('MediaPromotionCoordinator::promote rejects mismatched fieldPath, owner, and tenant without invoking adapter store', function (): void {
    $adapter = new ImageCropMediaRecordingAdapter;
    app(MediaAdapterManager::class)->extend('mock_media', static fn (): MediaLibraryAdapterContract => $adapter);

    $uploads = app(TempUploadStore::class);
    $stored = $uploads->store(
        file: UploadedFile::fake()->createWithContent('scoped.png', imgMediaMakePng(32, 18)),
        ownerKey: 'user:42',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        acceptedTypes: ['image/png'],
        tenantId: 'tenant-alpha',
    );

    $transactions = app(FormTransactionManager::class);
    $coordinator = app(MediaPromotionCoordinator::class);

    expect(static fn () => $coordinator->promote(
        token: $stored['token'],
        ownerKey: 'user:42',
        formId: 'image-crop-media-form',
        fieldPath: 'wrong_field',
        disk: 'public',
        directory: 'custom/promoted',
        transactions: $transactions,
        tenantId: 'tenant-alpha',
        adapter: 'mock_media',
    ))->toThrow(InvalidUploadTokenException::class);

    expect(static fn () => $coordinator->promote(
        token: $stored['token'],
        ownerKey: 'user:99',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        disk: 'public',
        directory: 'custom/promoted',
        transactions: $transactions,
        tenantId: 'tenant-alpha',
        adapter: 'mock_media',
    ))->toThrow(InvalidUploadTokenException::class);

    expect(static fn () => $coordinator->promote(
        token: $stored['token'],
        ownerKey: 'user:42',
        formId: 'image-crop-media-form',
        fieldPath: 'media_doc',
        disk: 'public',
        directory: 'custom/promoted',
        transactions: $transactions,
        tenantId: 'tenant-beta',
        adapter: 'mock_media',
    ))->toThrow(InvalidUploadTokenException::class);

    expect($adapter->stored)->toBe([]);
});

it('invokes custom default media adapter registered on FormBuilderRegistry through AbstractForm::submit', function (): void {
    $customDefault = new ImageCropMediaRecordingAdapter('default');
    app(FormBuilderRegistry::class)->registerMediaAdapter(
        'default',
        static fn (): MediaLibraryAdapterContract => $customDefault,
    );

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'custom-default-media-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/custom-default-media-form', 'POST');
        }

        public function schema(): array
        {
            return [
                FileUpload::make('attachment')
                    ->accept(['image/png'])
                    ->disk('public')
                    ->directory('custom-default'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $user = TestUser::query()->create(['name' => 'Default Override User', 'email' => 'default-override@imgmedia.test']);
    $token = (string) $form->toInertiaProps(imgMediaRequestFor($user))['contextToken'];

    $stored = app(TempUploadStore::class)->store(
        file: UploadedFile::fake()->createWithContent('custom.png', imgMediaMakePng(16, 16)),
        ownerKey: 'user:'.$user->id,
        formId: 'custom-default-media-form',
        fieldPath: 'attachment',
        acceptedTypes: ['image/png'],
    );

    $submitReq = Request::create('/custom-default-media-form', 'POST', [
        'attachment' => $stored['token'],
    ]);
    $submitReq->headers->set('X-Form-Context-Token', $token);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    $result = $form->submit($submitReq);

    expect($customDefault->stored)->toHaveCount(1)
        ->and($customDefault->stored[0]['token'])->toBe($stored['token'])
        ->and($result['attachment'])->toBe($customDefault->stored[0]['path']);
});

it('defers model-bound media adapter promotion until after persistRecord on create forms and omits raw temp tokens from DB', function (): void {
    $observedModelExists = null;
    $observedModelId = null;

    $modelBoundAdapter = new class($observedModelExists, $observedModelId) implements MediaLibraryAdapterContract
    {
        public function __construct(
            private mixed &$existsRef,
            private mixed &$idRef,
        ) {}

        public function name(): string
        {
            return 'model_bound';
        }

        public function requiresPersistedModel(): bool
        {
            return true;
        }

        public function store(
            string $sourcePath,
            MediaUploadMeta $meta,
            ?Model $model = null,
            ?FormTransactionManager $transactions = null,
        ): MediaReference {
            $this->existsRef = $model?->exists;
            $this->idRef = $model?->getKey();

            if ($model === null || ! $model->exists) {
                throw new FormBuilderException('Model must exist.', 'media_model_invalid', 422);
            }

            return new MediaReference(
                adapter: $this->name(),
                path: 'bound/'.$model->getKey().'/'.$meta->originalName,
                disk: 'public',
                id: 'bound_1',
            );
        }

        public function delete(MediaReference $reference): bool
        {
            return true;
        }
    };

    app(FormBuilderRegistry::class)->registerMediaAdapter(
        'model_bound',
        static fn (): MediaLibraryAdapterContract => $modelBoundAdapter,
    );

    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'create-model-bound-media-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/create-model-bound-media-form', 'POST');
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->required(),
                FileUpload::make('attachment_path')
                    ->accept(['image/png'])
                    ->disk('public')
                    ->directory('bound')
                    ->mediaAdapter('model_bound'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $project = new Project;
    $form->forRecord($project);

    $user = TestUser::query()->create(['name' => 'Create Order User', 'email' => 'create-order@imgmedia.test']);
    $token = (string) $form->toInertiaProps(imgMediaRequestFor($user))['contextToken'];

    $stored = app(TempUploadStore::class)->store(
        file: UploadedFile::fake()->createWithContent('cover.png', imgMediaMakePng(16, 16)),
        ownerKey: 'user:'.$user->id,
        formId: 'create-model-bound-media-form',
        fieldPath: 'attachment_path',
        acceptedTypes: ['image/png'],
    );

    $submitReq = Request::create('/create-model-bound-media-form', 'POST', [
        'title' => 'Alpha',
        'attachment_path' => $stored['token'],
    ]);
    $submitReq->headers->set('X-Form-Context-Token', $token);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    $handled = $form->submit($submitReq);
    $savedProject = Project::query()->where('title', 'Alpha')->first();

    expect($savedProject)->not->toBeNull()
        ->and($observedModelExists)->toBeTrue()
        ->and($observedModelId)->toBe($savedProject?->getKey())
        ->and($savedProject?->attachment_path)->toBe('bound/'.$savedProject?->getKey().'/cover.png')
        ->and($handled['attachment_path'])->toBe('bound/'.$savedProject?->getKey().'/cover.png');
});

it('hydrates required DTO fields after deferred model-bound upload promotion and persists promoted path to DB', function (): void {
    $dtoClass = new class('', '')
    {
        public function __construct(
            public readonly string $title,
            public readonly string $attachment_path,
        ) {}
    };
    $dtoClassName = $dtoClass::class;

    app(FormBuilderRegistry::class)->registerMediaAdapter(
        'dto_bound',
        static fn (): MediaLibraryAdapterContract => new class implements MediaLibraryAdapterContract
        {
            public function name(): string
            {
                return 'dto_bound';
            }

            public function requiresPersistedModel(): bool
            {
                return true;
            }

            public function store(
                string $sourcePath,
                MediaUploadMeta $meta,
                ?Model $model = null,
                ?FormTransactionManager $transactions = null,
            ): MediaReference {
                return new MediaReference(
                    adapter: $this->name(),
                    path: 'dto-bound/'.$model?->getKey().'/'.$meta->originalName,
                    disk: 'public',
                );
            }

            public function delete(MediaReference $reference): bool
            {
                return true;
            }
        },
    );

    $form = new class($dtoClassName) extends AbstractForm
    {
        /** @param class-string $dtoClass */
        public function __construct(private readonly string $dtoClass) {}

        public function id(): string
        {
            return 'create-dto-bound-media-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/create-dto-bound-media-form', 'POST')
                ->dto($this->dtoClass);
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->required(),
                FileUpload::make('attachment_path')
                    ->accept(['image/png'])
                    ->disk('public')
                    ->directory('dto-bound')
                    ->mediaAdapter('dto_bound')
                    ->required(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $form->forRecord(new Project);
    $user = TestUser::query()->create(['name' => 'DTO User', 'email' => 'dto-bound@imgmedia.test']);
    $token = (string) $form->toInertiaProps(imgMediaRequestFor($user))['contextToken'];

    $stored = app(TempUploadStore::class)->store(
        file: UploadedFile::fake()->createWithContent('avatar.png', imgMediaMakePng(16, 16)),
        ownerKey: 'user:'.$user->id,
        formId: 'create-dto-bound-media-form',
        fieldPath: 'attachment_path',
        acceptedTypes: ['image/png'],
    );

    $submitReq = Request::create('/create-dto-bound-media-form', 'POST', [
        'title' => 'DTO Project',
        'attachment_path' => $stored['token'],
    ]);
    $submitReq->headers->set('X-Form-Context-Token', $token);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    $dto = $form->submit($submitReq);
    $savedProject = Project::query()->where('title', 'DTO Project')->first();

    expect($dto)->toBeInstanceOf($dtoClassName)
        ->and($savedProject)->not->toBeNull()
        ->and($savedProject?->attachment_path)->toBe('dto-bound/'.$savedProject?->getKey().'/avatar.png')
        ->and($dto->attachment_path)->toBe('dto-bound/'.$savedProject?->getKey().'/avatar.png');
});

it('rejects custom requiresPersistedModel adapter with 422 media_model_invalid when promoteDeferredUploads has no persisted record', function (): void {
    $storeCalls = 0;

    app(FormBuilderRegistry::class)->registerMediaAdapter(
        'strict_bound',
        static function () use (&$storeCalls): MediaLibraryAdapterContract {
            return new class($storeCalls) implements MediaLibraryAdapterContract
            {
                public function __construct(private int &$storeCalls) {}

                public function name(): string
                {
                    return 'strict_bound';
                }

                public function requiresPersistedModel(): bool
                {
                    return true;
                }

                public function store(
                    string $sourcePath,
                    MediaUploadMeta $meta,
                    ?Model $model = null,
                    ?FormTransactionManager $transactions = null,
                ): MediaReference {
                    $this->storeCalls++;

                    return new MediaReference(adapter: $this->name(), path: 'should-not-run.png', disk: 'public');
                }

                public function delete(MediaReference $reference): bool
                {
                    return true;
                }
            };
        },
    );

    $uploadField = FileUpload::make('attachment_path')
        ->accept(['image/png'])
        ->disk('public')
        ->mediaAdapter('strict_bound');

    $form = new class($uploadField) extends AbstractForm
    {
        public function __construct(private readonly FileUpload $uploadField) {}

        public function id(): string
        {
            return 'null-model-destination-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/null-model-destination-form', 'POST')
                ->destination('eloquent', ['model' => null]);
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->required(),
                $this->uploadField,
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $user = TestUser::query()->create(['name' => 'Null Dest User', 'email' => 'null-dest@imgmedia.test']);
    $request = imgMediaRequestFor($user);
    $token = (string) $form->toInertiaProps($request)['contextToken'];
    $payload = ContextSigner::verify($token, $request, $form->id());
    $method = new ReflectionMethod(AbstractForm::class, 'promoteDeferredUploads');
    $persistable = [];
    $deferred = [[
        'absolutePath' => 'attachment_path',
        'trackingPath' => 'attachment_path',
        'field' => $uploadField,
        'value' => 'tmp_00000000-0000-0000-0000-000000000099',
    ]];

    // Null record throws 422 media_model_invalid before touching the adapter.
    try {
        $method->invokeArgs($form, [
            app(),
            &$persistable,
            $payload,
            app(FormTransactionManager::class),
            $deferred,
        ]);
        $this->fail('Expected FormBuilderException media_model_invalid for null record.');
    } catch (FormBuilderException $exception) {
        expect($exception->errorCode)->toBe('media_model_invalid')
            ->and($exception->statusCode)->toBe(422);
    }

    // Unsaved record also throws 422 media_model_invalid before touching the adapter.
    $form->forRecord(new Project);
    try {
        $method->invokeArgs($form, [
            app(),
            &$persistable,
            $payload,
            app(FormTransactionManager::class),
            $deferred,
        ]);
        $this->fail('Expected FormBuilderException media_model_invalid for unsaved record.');
    } catch (FormBuilderException $exception) {
        expect($exception->errorCode)->toBe('media_model_invalid')
            ->and($exception->statusCode)->toBe(422);
    }

    expect($storeCalls)->toBe(0);
});

it('inherits outer connectionName for nested FormTransactionManager::run calls and resets auto-enabled ImageUpload cropper on null ratio', function (): void {
    $requestedConnections = [];
    $resolver = Mockery::mock(ConnectionResolverInterface::class);
    $resolver->shouldReceive('connection')
        ->andReturnUsing(static function (?string $name) use (&$requestedConnections) {
            $requestedConnections[] = $name;

            return DB::connection();
        });

    $tx = new FormTransactionManager($resolver);
    $tx->run(static function () use ($tx): void {
        $tx->run(static fn (): string => 'inner');
    }, 'secondary');

    expect($requestedConnections)->toBe(['secondary', 'secondary']);

    $autoCropField = ImageUpload::make('banner')
        ->imageAspectRatio('16:9')
        ->imageAspectRatio(null);
    expect($autoCropField->isCropperEnabled())->toBeFalse()
        ->and($autoCropField->getAspectRatio())->toBeNull();

    $explicitCropField = ImageUpload::make('avatar')
        ->cropper(true)
        ->imageAspectRatio('1:1')
        ->imageAspectRatio(null);
    expect($explicitCropField->isCropperEnabled())->toBeTrue();
});

it('falls back to configured image_aspect_tolerance when ImageUpload tolerance is null', function (): void {
    config()->set('form-builder.uploads.image_aspect_tolerance', 0.15);

    $nullToleranceForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'null-tolerance-form';
        }

        public function schema(): array
        {
            return [
                ImageUpload::make('banner')->imageAspectRatio('16:9'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    app(FormBuilderRegistry::class)->register($nullToleranceForm::class);
    $user = TestUser::query()->create(['name' => 'Tolerance User', 'email' => 'tolerance@imgmedia.test']);
    $token = (string) $nullToleranceForm->toInertiaProps(imgMediaRequestFor($user))['contextToken'];

    // 200x100 has ratio 2.0 vs 16:9 (~1.778) = ~12.5% diff (passes 0.15 config, fails default 0.02).
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/null-tolerance-form/uploads/temp', [
            'field' => 'banner',
            'file' => UploadedFile::fake()->createWithContent('wide.png', imgMediaMakePng(200, 100)),
        ])
        ->assertCreated();

    config()->set('form-builder.uploads.image_aspect_tolerance', 0.02);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/null-tolerance-form/uploads/temp', [
            'field' => 'banner',
            'file' => UploadedFile::fake()->createWithContent('wide-strict.png', imgMediaMakePng(200, 100)),
        ])
        ->assertUnprocessable();
});
