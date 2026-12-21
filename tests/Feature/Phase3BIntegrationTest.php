<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\MediaLibraryAdapterContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Export\JsonSchemaExporter;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\KeyValue;
use Eidos\Forms\Fields\MarkdownEditor;
use Eidos\Forms\Fields\RichText;
use Eidos\Forms\Fields\SignatureField;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\Persistence\Media\MediaAdapterManager;
use Eidos\Forms\Persistence\Media\MediaReference;
use Eidos\Forms\Persistence\Media\MediaUploadMeta;
use Eidos\Forms\Persistence\Media\SpatieMediaLibraryAdapter;
use Eidos\Forms\Persistence\MediaPromotionCoordinator;
use Eidos\Forms\Support\FormLinter;
use Eidos\Forms\Support\HtmlSanitizer;
use Eidos\Forms\Support\ImageProcessor;
use Eidos\Forms\Testing\FakeDataGenerator;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Tests\Fixtures\Providers\FakeUserProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

function phase3bRequestFor(TestUser $user): Request
{
    $request = Request::create('/phase3b-form', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_3b_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

function phase3bPngBytes(int $width, int $height): string
{
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data))
        .$type
        .$data
        .pack('N', crc32($type.$data));

    $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $row = "\x00".str_repeat("\x10\x80\xff", $width);
    $compressed = (string) gzcompress(str_repeat($row, $height));

    return "\x89PNG\r\n\x1a\n"
        .$chunk('IHDR', $ihdr)
        .$chunk('IDAT', $compressed)
        .$chunk('IEND', '');
}

final class Phase3BTestForm extends AbstractForm
{
    public static bool $throwInHandle = false;

    /** @var array<string, mixed>|null */
    public static ?array $lastHandled = null;

    public function id(): string
    {
        return 'phase3b-test-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/phase3b-test-form', 'POST');
    }

    public function schema(): array
    {
        return [
            RichText::make('body')
                ->label('Body')
                ->mentions(FakeUserProvider::class, '@', 1, 150),
            Repeater::make('comments')
                ->schema([
                    RichText::make('note')
                        ->label('Note')
                        ->mentions(FakeUserProvider::class),
                ]),
            MarkdownEditor::make('markdown')
                ->label('Markdown')
                ->maxLength(500),
            SignatureField::make('signature')
                ->label('Signature')
                ->outputFormat('svg'),
            KeyValue::make('metadata')
                ->label('Metadata')
                ->storeAsMap()
                ->uniqueKeys(),
            FileUpload::make('doc')
                ->label('Doc')
                ->accept(['text/plain'])
                ->mediaAdapter('fake_custom')
                ->mediaCollection('documents')
                ->disk('public')
                ->directory('custom/docs'),
            FileUpload::make('gallery')
                ->label('Gallery')
                ->multiple()
                ->accept(['text/plain'])
                ->mediaAdapter('fake_custom')
                ->mediaCollection('gallery')
                ->disk('public')
                ->directory('custom/gallery'),
            ImageUpload::make('hero')
                ->label('Hero')
                ->imageAspectRatio('16:9', 0.02)
                ->cropper()
                ->resize(320, 320)
                ->convertToWebp(true, 80)
                ->stripExif(true)
                ->disk('public')
                ->directory('images/hero'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        if (self::$throwInHandle) {
            throw new RuntimeException('Simulated rollback in Phase3BTestForm.');
        }

        self::$lastHandled = is_array($data) ? $data : null;

        return $data;
    }
}

final class Phase3BLintWarningForm extends AbstractForm
{
    public function id(): string
    {
        return 'phase3b-lint-warning-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/phase3b-lint-warning-form', 'POST');
    }

    public function schema(): array
    {
        return [
            RichText::make('bad_widths')->minImageWidth(800)->maxImageWidth(200),
            RichText::make('bad_mention')->mentions('App\\Missing\\MentionProvider'),
            KeyValue::make('dup_map')->storeAsMap()->uniqueKeys(false),
            SignatureField::make('tiny_sig')->width(80)->height(40)->penColor('not-a-color'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    Phase3BTestForm::$throwInHandle = false;
    Phase3BTestForm::$lastHandled = null;
    app(FormBuilderRegistry::class)->register(Phase3BTestForm::class);
});

it('registers 3B singletons, scoped managers, config keys, and translations', function (): void {
    expect(app(HtmlSanitizer::class))->toBe(app(HtmlSanitizer::class))
        ->and(app(ImageProcessor::class))->toBe(app(ImageProcessor::class))
        ->and(app(MediaAdapterManager::class))->toBe(app(MediaAdapterManager::class))
        ->and(app(MediaPromotionCoordinator::class))->toBe(app(MediaPromotionCoordinator::class));

    expect(config('form-builder.uploads.media_adapter'))->toBe('default')
        ->and(config('form-builder.uploads.image_aspect_tolerance'))->toBe(0.02)
        ->and(config('form-builder.uploads.spatie_collection'))->toBe('default');

    expect(trans('form-builder::form-builder.errors.image_aspect_ratio', ['ratio' => '16:9']))
        ->toBe('The image aspect ratio must be 16:9.')
        ->and(trans('form-builder::form-builder.errors.invalid_signature'))
        ->not->toBe('form-builder::form-builder.errors.invalid_signature')
        ->and(trans('form-builder::form-builder.errors.media_adapter_unavailable'))
        ->not->toBe('form-builder::form-builder.errors.media_adapter_unavailable');

    $spatie = new SpatieMediaLibraryAdapter;
    expect(static fn () => $spatie->store('', new MediaUploadMeta(
        token: 'tmp_00000000-0000-0000-0000-000000000001',
        ownerKey: 'user:1',
        formId: 'test',
        fieldPath: 'doc',
        originalName: 'a.txt',
        mime: 'text/plain',
        size: 1,
        tempDisk: 'local',
        tempPath: 'tmp/a.txt',
    )))->toThrow(FormBuilderException::class);
});

it('executes FormTransactionManager onRollback callbacks LIFO on rollback, merges nested frames, and clears on commit', function (): void {
    $manager = app(FormTransactionManager::class);
    $log = [];

    $manager->run(function () use ($manager, &$log): void {
        $manager->onRollback(static function () use (&$log): void {
            $log[] = 'outer';
        });
    });
    expect($log)->toBe([]);

    expect(static function () use ($manager, &$log): void {
        $manager->run(function () use ($manager, &$log): void {
            $manager->onRollback(static function () use (&$log): void {
                $log[] = 'outer-rb';
            });

            $manager->run(function () use ($manager, &$log): void {
                $manager->onRollback(static function () use (&$log): void {
                    $log[] = 'inner-rb';
                });
            });

            throw new RuntimeException('boom');
        });
    })->toThrow(RuntimeException::class, 'boom');

    expect($log)->toBe(['inner-rb', 'outer-rb']);

    // Subsequent successful transaction must not re-fire earlier rollback callbacks.
    $log = [];
    $manager->run(static fn (): string => 'ok');
    expect($log)->toBe([]);
});

it('serializes FileUpload media props and ImageUpload cropper/aspectRatio props and validates/processes uploads', function (): void {
    $user = TestUser::query()->create(['name' => 'Img User', 'email' => 'img3b@test.local']);
    $serialized = Phase3BTestForm::make()->toInertiaProps(phase3bRequestFor($user));
    $schema = collect($serialized['schema'])->keyBy('name');

    expect($schema['doc']['props']['mediaCollection'])->toBe('documents')
        ->and($schema['doc']['props']['mediaAdapter'])->toBe('fake_custom')
        ->and($schema['hero']['props']['aspectRatio'])->toEqualWithDelta(16.0 / 9.0, 0.0001)
        ->and($schema['hero']['props']['aspectRatioLabel'])->toBe('16:9')
        ->and($schema['hero']['props']['aspectRatioTolerance'])->toBe(0.02)
        ->and($schema['hero']['props']['cropper'])->toBeTrue();

    $token = (string) $serialized['contextToken'];

    // Square image fails 16:9 check with 422.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/phase3b-test-form/uploads/temp', [
            'field' => 'hero',
            'file' => UploadedFile::fake()->createWithContent('square.png', phase3bPngBytes(200, 200)),
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['file']]);

    // 640x360 matches 16:9 and is resized to max 320x320 (320x180); converts to WebP when supported.
    $ok = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/phase3b-test-form/uploads/temp', [
            'field' => 'hero',
            'file' => UploadedFile::fake()->createWithContent('wide.png', phase3bPngBytes(640, 360)),
        ])
        ->assertCreated();

    $processor = app(ImageProcessor::class);
    if ($processor->isGdAvailable()) {
        $ok->assertJsonPath('width', 320)
            ->assertJsonPath('height', 180);

        if ($processor->isWebpSupported()) {
            $ok->assertJsonPath('mime', 'image/webp');
        }
    }
});

it('delegates FileUpload promotion to MediaPromotionCoordinator and rolls back on failure', function (): void {
    /** @var list<MediaReference> $stored */
    $stored = [];
    /** @var list<MediaReference> $deleted */
    $deleted = [];

    app(MediaAdapterManager::class)->extend('fake_custom', static function () use (&$stored, &$deleted): MediaLibraryAdapterContract {
        return new class($stored, $deleted) implements MediaLibraryAdapterContract
        {
            /** @var list<MediaReference> */
            private array $stored;

            /** @var list<MediaReference> */
            private array $deleted;

            /**
             * @param  list<MediaReference>  $stored
             * @param  list<MediaReference>  $deleted
             */
            public function __construct(array &$stored, array &$deleted)
            {
                $this->stored = &$stored;
                $this->deleted = &$deleted;
            }

            public function name(): string
            {
                return 'fake_custom';
            }

            public function store(
                string $sourcePath,
                MediaUploadMeta $meta,
                ?Model $model = null,
                ?FormTransactionManager $transactions = null,
            ): MediaReference {
                $ref = new MediaReference(
                    adapter: 'fake_custom',
                    path: 'custom/'.$meta->collection.'/'.$meta->originalName,
                    disk: $meta->targetDisk,
                    id: 'media_'.(count($this->stored) + 1),
                    collection: $meta->collection,
                    originalName: $meta->originalName,
                    mime: $meta->mime,
                    size: $meta->size,
                );
                $this->stored[] = $ref;

                $deletedList = &$this->deleted;
                $transactions?->onRollback(static function () use (&$deletedList, $ref): void {
                    $deletedList[] = $ref;
                });

                return $ref;
            }

            public function delete(MediaReference $reference): bool
            {
                $this->deleted[] = $reference;

                return true;
            }
        };
    });

    $user = TestUser::query()->create(['name' => 'Media User', 'email' => 'media3b@test.local']);
    $token = (string) Phase3BTestForm::make()->toInertiaProps(phase3bRequestFor($user))['contextToken'];

    $docUpload = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/phase3b-test-form/uploads/temp', [
            'field' => 'doc',
            'file' => UploadedFile::fake()->createWithContent('spec.txt', 'hello world'),
        ])
        ->assertCreated();

    $g1 = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/phase3b-test-form/uploads/temp', [
            'field' => 'gallery',
            'file' => UploadedFile::fake()->createWithContent('one.txt', 'one'),
        ])
        ->assertCreated();

    $g2 = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/phase3b-test-form/uploads/temp', [
            'field' => 'gallery',
            'file' => UploadedFile::fake()->createWithContent('two.txt', 'two'),
        ])
        ->assertCreated();

    // Failing submit triggers coordinator rollback callbacks while keeping temp files intact.
    Phase3BTestForm::$throwInHandle = true;
    $failReq = Request::create('/phase3b-test-form', 'POST', [
        'doc' => $docUpload->json('token'),
        'gallery' => ['existing/kept.txt', $g1->json('token'), $g2->json('token')],
    ]);
    $failReq->headers->set('X-Form-Context-Token', $token);
    $failReq->setUserResolver(static fn (): TestUser => $user);

    expect(static fn () => Phase3BTestForm::make()->submit($failReq))
        ->toThrow(RuntimeException::class);

    expect($stored)->toHaveCount(3)
        ->and($deleted)->toHaveCount(3);

    // Retry succeeds and preserves existing path order in multiple upload field.
    Phase3BTestForm::$throwInHandle = false;
    $retryReq = Request::create('/phase3b-test-form', 'POST', [
        'doc' => $docUpload->json('token'),
        'gallery' => ['existing/kept.txt', $g1->json('token'), $g2->json('token')],
    ]);
    $retryReq->headers->set('X-Form-Context-Token', $token);
    $retryReq->setUserResolver(static fn (): TestUser => $user);

    $result = Phase3BTestForm::make()->submit($retryReq);
    expect($result['doc'])->toBe('custom/documents/spec.txt')
        ->and($result['gallery'])->toBe([
            'existing/kept.txt',
            'custom/gallery/one.txt',
            'custom/gallery/two.txt',
        ]);
});

it('serves RichText @Mentions queries via OptionsController for top-level and repeater fields', function (): void {
    $user = TestUser::query()->create(['name' => 'Mention User', 'email' => 'mention3b@test.local']);
    $serialized = Phase3BTestForm::make()->toInertiaProps(phase3bRequestFor($user));
    $schema = collect($serialized['schema'])->keyBy('name');

    $bodyEndpoint = (string) $schema['body']['props']['mentions']['endpoint'];
    expect($bodyEndpoint)->toBe('/_form-builder/phase3b-test-form/fields/body.__mentions/options');

    $token = (string) $serialized['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson($bodyEndpoint, ['search' => 'Alice'])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.value', 'u_1')
        ->assertJsonPath('data.0.label', 'Alice Mercer');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/phase3b-test-form/fields/comments.0.note.__mentions/options', ['search' => 'Carol'])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.value', 'u_3');
});

it('executes Tier 2 sanitizers, validators, and dehydrators cleanly on submit', function (): void {
    $user = TestUser::query()->create(['name' => 'Tier2 User', 'email' => 'tier2@test.local']);
    $token = (string) Phase3BTestForm::make()->toInertiaProps(phase3bRequestFor($user))['contextToken'];

    $badSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 50"><script>alert(1)</script><path d="M0 0 L10 10"/></svg>';
    $badReq = Request::create('/phase3b-test-form', 'POST', [
        'signature' => [
            'format' => 'svg',
            'dataUrl' => 'data:image/svg+xml;base64,'.base64_encode($badSvg),
            'strokesCount' => 1,
            'signedAt' => '2026-06-15T12:00:00Z',
        ],
    ]);
    $badReq->headers->set('X-Form-Context-Token', $token);
    $badReq->setUserResolver(static fn (): TestUser => $user);

    expect(static fn () => Phase3BTestForm::make()->submit($badReq))
        ->toThrow(ValidationException::class);

    $validSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 50" width="100" height="50"><path d="M0 0 L10 10" stroke="#000"/></svg>';
    $okReq = Request::create('/phase3b-test-form', 'POST', [
        'body' => '<p onclick="evil()">Hello</p><script>alert(1)</script>',
        'markdown' => 'Safe `<script>keep()</script>` <div class="x">Clean</div><script>evil()</script>',
        'signature' => [
            'format' => 'svg',
            'dataUrl' => 'data:image/svg+xml;base64,'.base64_encode($validSvg),
            'strokesCount' => 2,
            'signedAt' => '2026-06-15T12:00:00Z',
        ],
        'metadata' => [
            ['key' => 'env', 'value' => 'staging'],
            ['key' => 'owner', 'value' => 'alice'],
        ],
    ]);
    $okReq->headers->set('X-Form-Context-Token', $token);
    $okReq->setUserResolver(static fn (): TestUser => $user);

    $result = Phase3BTestForm::make()->submit($okReq);

    expect($result['body'])->toBe('<p>Hello</p>')
        ->and($result['markdown'])->toBe('Safe `<script>keep()</script>` Clean')
        ->and($result['metadata'])->toBe(['env' => 'staging', 'owner' => 'alice'])
        ->and($result['signature']['dataUrl'])->toStartWith('data:image/svg+xml;base64,');
});

it('dispatches ProvidesJsonSchema, ProvidesFakeData, and ProvidesLintChecks contracts', function (): void {
    $form = Phase3BTestForm::make();

    $jsonSchema = app(JsonSchemaExporter::class)->exportJsonSchema($form);
    expect($jsonSchema['properties']['body']['contentMediaType'])->toBe('text/html')
        ->and($jsonSchema['properties']['markdown']['contentMediaType'])->toBe('text/markdown')
        ->and($jsonSchema['properties']['signature']['type'])->toBe(['object', 'null'])
        ->and($jsonSchema['properties']['metadata']['type'])->toBe(['array', 'null']);

    $fake = app(FakeDataGenerator::class)->generate($form, seed: 42);
    expect($fake['body'])->toContain('<p>')
        ->and($fake['markdown'])->toContain('# Sample Heading')
        ->and($fake['signature']['format'])->toBe('svg')
        ->and($fake['metadata'])->toBe([['key' => 'sample_key', 'value' => 'sample_value']]);

    $lint = app(FormLinter::class)->lint(Phase3BLintWarningForm::make(), 'phase3b-lint-warning-form');
    $rules = array_column($lint['diagnostics'], 'rule');

    expect($rules)
        ->toContain('richtext_invalid_image_width_bounds')
        ->toContain('richtext_unknown_mention_provider')
        ->toContain('key_value_map_non_unique_keys')
        ->toContain('signature_invalid_pen_color')
        ->toContain('signature_small_dimensions');
});
