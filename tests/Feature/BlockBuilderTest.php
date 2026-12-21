<?php

declare(strict_types=1);

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\BlockContract;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Tests\Fixtures\Providers\FakeRegionProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

final class HeroFeatureBlock implements BlockContract
{
    public function getType(): string
    {
        return 'hero';
    }

    public function getLabel(): string
    {
        return 'Hero Banner';
    }

    public function getDescription(): ?string
    {
        return 'Top banner section';
    }

    public function getIcon(): ?string
    {
        return 'sparkles';
    }

    public function getMaxInstances(): ?int
    {
        return 1;
    }

    public function getVisibleCondition(): ?Condition
    {
        return null;
    }

    public function canBeSeen(array $context = []): bool
    {
        return true;
    }

    public function getSchema(): array
    {
        return [
            TextInput::make('heading')->required()->dehydrateUsing(static fn (mixed $value): mixed => is_string($value) ? strtoupper($value) : $value),
            Select::make('region')->remoteOptions(FakeRegionProvider::class)->nullable(),
            FileUpload::make('hero_image')->accept(['text/plain']),
        ];
    }
}

final class BlockBuilderUploadForm extends AbstractForm
{
    public function id(): string
    {
        return 'block-builder-upload';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/blocks-upload', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('country_id')->default('US'),
            BlockBuilder::make('content')
                ->minItems(1)
                ->maxItems(3)
                ->reorderable(true)
                ->collapsible(true)
                ->cloneable(true)
                ->blocks([
                    HeroFeatureBlock::class,
                    Block::make('text', 'Text Block')
                        ->schema([
                            TextInput::make('body')->required(),
                            TextInput::make('secret_note')->canSee(false),
                        ]),
                    Block::make('admin_only', 'Admin Only')
                        ->canSee(false)
                        ->schema([
                            TextInput::make('token')->encrypted(),
                        ]),
                    Block::make('promo', 'Promo')
                        ->visibleWhen(Condition::equals('country_id', 'US'))
                        ->schema([
                            TextInput::make('headline')->required(),
                        ]),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function blockBuilderMinimalPng(int $width = 16, int $height = 16): string
{
    $sig = "\x89PNG\r\n\x1a\n";
    $ihdrData = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $ihdr = pack('N', strlen($ihdrData)).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));
    $rawScanline = str_repeat("\x00".str_repeat("\xff\x00\x00", $width), $height);
    $idatData = function_exists('gzcompress') ? (string) gzcompress($rawScanline) : '';
    $idat = pack('N', strlen($idatData)).'IDAT'.$idatData.pack('N', crc32('IDAT'.$idatData));
    $iend = pack('N', 0).'IEND'.pack('N', crc32('IEND'));

    return $sig.$ihdr.$idat.$iend;
}

final class BlockMediaCollisionForm extends AbstractForm
{
    public function id(): string
    {
        return 'block-media-collision';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/blocks-media', 'POST');
    }

    public function schema(): array
    {
        return [
            BlockBuilder::make('content')->blocks([
                Block::make('pdf_doc', 'PDF Document')->schema([
                    FileUpload::make('media')->accept(['application/pdf'])->disk('public')->directory('block-pdfs')->nullable(),
                ]),
                Block::make('image_card', 'Image Card')->schema([
                    ImageUpload::make('media')->disk('public')->directory('block-images')->nullable(),
                ]),
                Block::make('secret_block', 'Secret Block')
                    ->canSee(false)
                    ->schema([
                        FileUpload::make('media')->accept(['text/plain'])->nullable(),
                    ]),
                Block::make('admin_block', 'Admin Block')
                    ->canSee(static fn (array $ctx): bool => ($ctx['user']?->role ?? '') === 'admin')
                    ->schema([
                        FileUpload::make('media')->accept(['text/plain'])->nullable(),
                    ]),
            ]),
            Repeater::make('items')->schema([
                FileUpload::make('file')->accept(['text/plain'])->nullable(),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class BlockPageRecord extends Model
{
    protected $table = 'block_pages';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'content' => 'array',
            'meta' => 'array',
        ];
    }
}

function blockBuilderRequestFor(TestUser $user, string $path = '/blocks', string $method = 'GET', array $data = [], array $headers = []): Request
{
    $request = Request::create($path, $method, $data);
    $session = new Store('test', new ArraySessionHandler(120), 'sess_bb_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);

    foreach ($headers as $key => $value) {
        $request->headers->set($key, $value);
    }

    app()->instance('request', $request);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

it('serializes BlockBuilder with canSee pruning, remote option & upload tracking paths, and strips unauthorized initial values', function (): void {
    Storage::fake('local');
    FormBuilder::register(BlockBuilderUploadForm::class);

    $user = TestUser::query()->create(['name' => 'Block User', 'email' => 'blocks@test.local']);

    // Use beforeFill to verify initialValues pruning through serialize().
    $prunedForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'block-prune-check';
        }

        public function beforeFill(array $data): array
        {
            return [
                'country_id' => 'US',
                'content' => [
                    ['type' => 'hero', 'data' => ['heading' => 'Hello', 'region' => 'CA']],
                    ['type' => 'admin_only', 'data' => ['token' => 'secret']],
                    ['type' => 'unknown', 'data' => ['foo' => 'bar']],
                    ['type' => 'text', 'data' => ['body' => 'Copy', 'secret_note' => 'strip-me']],
                ],
            ];
        }

        public function schema(): array
        {
            return BlockBuilderUploadForm::make()->schema();
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $props = $prunedForm->toInertiaProps(blockBuilderRequestFor($user));
    $builderNode = $props['schema'][1];

    expect($builderNode['component'])->toBe('block_builder');
    expect($builderNode['props']['typeKey'])->toBe('type');
    expect($builderNode['props']['dataKey'])->toBe('data');
    expect(array_column($builderNode['props']['blocks'], 'type'))->toBe(['hero', 'text', 'promo']);

    $heroRegionField = $builderNode['props']['blocks'][0]['children'][1];
    expect($heroRegionField['remote']['endpoint'])->toBe('/_form-builder/block-prune-check/fields/content.hero.data.region/options');

    $heroImageField = $builderNode['props']['blocks'][0]['children'][2];
    expect($heroImageField['props']['uploadFieldPath'])->toBe('content.hero.data.hero_image');

    expect($props['initialValues']['content'])->toHaveCount(2);
    expect($props['initialValues']['content'][0]['type'])->toBe('hero');
    expect($props['initialValues']['content'][1])->toBe([
        'type' => 'text',
        'data' => ['body' => 'Copy'],
    ]);

    // Verify TempUploadController accepts block-type-scoped upload path and rejects index-based paths.
    $uploadForm = BlockBuilderUploadForm::make();
    $uploadProps = $uploadForm->toInertiaProps(blockBuilderRequestFor($user));

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $uploadProps['contextToken'])
        ->postJson('/_form-builder/block-builder-upload/uploads/temp', [
            'field' => 'content.0.data.hero_image',
            'file' => UploadedFile::fake()->createWithContent('hero.txt', 'hero image data'),
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'forbidden_upload_field');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $uploadProps['contextToken'])
        ->postJson('/_form-builder/block-builder-upload/uploads/temp', [
            'field' => 'content.hero.data.hero_image',
            'file' => UploadedFile::fake()->createWithContent('hero.txt', 'hero image data'),
        ])
        ->assertCreated()
        ->assertJsonStructure(['token', 'name', 'size', 'mime']);
});

it('scopes BlockBuilder upload tracking paths per block type, blocks cross-block token promotion, and rejects canSee(false) uploads', function (): void {
    Storage::fake('local');
    Storage::fake('public');
    FormBuilder::register(BlockMediaCollisionForm::class);

    $admin = TestUser::query()->create(['name' => 'Admin', 'email' => 'bb-admin@test.local', 'role' => 'admin']);
    $form = BlockMediaCollisionForm::make();
    $props = $form->toInertiaProps(blockBuilderRequestFor($admin));

    $blocks = $props['schema'][0]['props']['blocks'];
    expect($blocks[0]['children'][0]['props']['uploadFieldPath'])->toBe('content.pdf_doc.data.media');
    expect($blocks[1]['children'][0]['props']['uploadFieldPath'])->toBe('content.image_card.data.media');

    $pdfBytes = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    $pngBytes = blockBuilderMinimalPng();

    // PDF block accepts PDF and rejects PNG (proves findUploadField resolves exact block type).
    $pdfUpload = $this->actingAs($admin)
        ->withHeader('X-Form-Context-Token', $props['contextToken'])
        ->postJson('/_form-builder/block-media-collision/uploads/temp', [
            'field' => 'content.pdf_doc.data.media',
            'file' => UploadedFile::fake()->createWithContent('doc.pdf', $pdfBytes),
        ])
        ->assertCreated();

    $pdfToken = (string) $pdfUpload->json('token');

    $this->actingAs($admin)
        ->withHeader('X-Form-Context-Token', $props['contextToken'])
        ->postJson('/_form-builder/block-media-collision/uploads/temp', [
            'field' => 'content.pdf_doc.data.media',
            'file' => UploadedFile::fake()->createWithContent('wrong.png', $pngBytes),
        ])
        ->assertUnprocessable();

    // Image block accepts PNG and rejects PDF.
    $this->actingAs($admin)
        ->withHeader('X-Form-Context-Token', $props['contextToken'])
        ->postJson('/_form-builder/block-media-collision/uploads/temp', [
            'field' => 'content.image_card.data.media',
            'file' => UploadedFile::fake()->createWithContent('pic.png', $pngBytes),
        ])
        ->assertCreated();

    $this->actingAs($admin)
        ->withHeader('X-Form-Context-Token', $props['contextToken'])
        ->postJson('/_form-builder/block-media-collision/uploads/temp', [
            'field' => 'content.image_card.data.media',
            'file' => UploadedFile::fake()->createWithContent('wrong.pdf', $pdfBytes),
        ])
        ->assertUnprocessable();

    // Consecutive numeric segments normalize cleanly (items.0.1.file -> items.file).
    $this->actingAs($admin)
        ->withHeader('X-Form-Context-Token', $props['contextToken'])
        ->postJson('/_form-builder/block-media-collision/uploads/temp', [
            'field' => 'items.0.1.file',
            'file' => UploadedFile::fake()->createWithContent('nested.txt', 'ok'),
        ])
        ->assertCreated();

    // Static canSee(false) block rejects uploads with 403.
    $this->actingAs($admin)
        ->withHeader('X-Form-Context-Token', $props['contextToken'])
        ->postJson('/_form-builder/block-media-collision/uploads/temp', [
            'field' => 'content.secret_block.data.media',
            'file' => UploadedFile::fake()->createWithContent('secret.txt', 'nope'),
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'forbidden_upload_field');

    // Dynamic canSee() revoked after token issuance is also rejected with 403 by findUploadField().
    $admin->role = 'user';
    $admin->save();
    $revokedUser = $admin->fresh() ?? $admin;

    $this->actingAs($revokedUser)
        ->withHeader('X-Form-Context-Token', $props['contextToken'])
        ->postJson('/_form-builder/block-media-collision/uploads/temp', [
            'field' => 'content.admin_block.data.media',
            'file' => UploadedFile::fake()->createWithContent('admin.txt', 'nope'),
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'forbidden_upload_field');

    // Cross-block token promotion is rejected: pdf_doc token cannot be promoted into image_card.
    $crossSubmit = blockBuilderRequestFor($revokedUser, '/blocks-media', 'POST', [
        'content' => [
            ['type' => 'image_card', 'data' => ['media' => $pdfToken]],
        ],
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $props['contextToken'],
    ]);

    expect(static fn () => BlockMediaCollisionForm::make()->submit($crossSubmit))
        ->toThrow(InvalidUploadTokenException::class);

    // Same token promotes cleanly when submitted under its owning pdf_doc block.
    $validSubmit = blockBuilderRequestFor($revokedUser, '/blocks-media', 'POST', [
        'content' => [
            ['type' => 'pdf_doc', 'data' => ['media' => $pdfToken]],
        ],
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $props['contextToken'],
    ]);

    $promoted = BlockMediaCollisionForm::make()->submit($validSubmit);
    expect($promoted['content'][0]['type'])->toBe('pdf_doc');
    expect($promoted['content'][0]['data']['media'])->toStartWith('block-pdfs/');
});

it('persists top-level and prefixed Group BlockBuilder attributes onto bound Eloquent models', function (): void {
    Schema::dropIfExists('block_pages');
    Schema::create('block_pages', static function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->json('content')->nullable();
        $table->json('meta')->nullable();
        $table->timestamps();
    });

    try {
        $user = TestUser::query()->create(['name' => 'Persist User', 'email' => 'bb-persist@test.local']);
        $page = BlockPageRecord::query()->create([
            'title' => 'Home',
            'content' => [],
            'meta' => [],
        ]);

        $makeForm = static fn (): AbstractForm => new class extends AbstractForm
        {
            public function id(): string
            {
                return 'block-page-form';
            }

            public function configure(FormConfig $config): void
            {
                $config->endpoint('/block-pages', 'POST');
            }

            public function schema(): array
            {
                return [
                    TextInput::make('title')->required(),
                    BlockBuilder::make('content')->blocks([
                        Block::make('text', 'Text')->schema([
                            TextInput::make('body')->required(),
                        ]),
                    ]),
                    Group::make('meta_group')->prefix('meta')->schema([
                        BlockBuilder::make('sections')->blocks([
                            Block::make('callout', 'Callout')->schema([
                                TextInput::make('heading')->required(),
                            ]),
                        ]),
                    ]),
                ];
            }

            public function handle(mixed $data): mixed
            {
                return $data;
            }
        };

        $form = $makeForm()->forRecord($page);
        $token = $form->toInertiaProps(blockBuilderRequestFor($user))['contextToken'];

        $request = blockBuilderRequestFor($user, '/block-pages', 'POST', [
            'title' => 'Updated Home',
            'content' => [
                ['type' => 'text', 'data' => ['body' => 'Top-level body']],
            ],
            'meta' => [
                'sections' => [
                    ['type' => 'callout', 'data' => ['heading' => 'Nested callout']],
                ],
            ],
        ], [
            'Accept' => 'application/json',
            'X-Form-Context-Token' => $token,
        ]);

        $form->submit($request);

        $fresh = $page->fresh();
        expect($fresh)->not->toBeNull();
        expect($fresh?->title)->toBe('Updated Home');
        expect($fresh?->content)->toBe([
            ['type' => 'text', 'data' => ['body' => 'Top-level body']],
        ]);
        expect($fresh?->meta)->toBe([
            'sections' => [
                ['type' => 'callout', 'data' => ['heading' => 'Nested callout']],
            ],
        ]);
    } finally {
        Schema::dropIfExists('block_pages');
    }
});

it('enforces minItems, maxItems, maxInstances, and rejects unknown or unauthorized block types with 422', function (): void {
    $user = TestUser::query()->create(['name' => 'Block Val', 'email' => 'block-val@test.local']);
    $form = BlockBuilderUploadForm::make();

    $validation = $form->validateRequest(blockBuilderRequestFor($user, '/blocks-upload', 'POST', [
        'country_id' => 'GB',
        'content' => [
            ['type' => 'hero', 'data' => ['heading' => 'One']],
            ['type' => 'hero', 'data' => ['heading' => 'Two']],
            ['type' => 'admin_only', 'data' => ['token' => 'hack']],
            ['type' => 'promo', 'data' => ['headline' => 'Hidden in GB']],
        ],
    ]), isSubmit: true);

    expect($validation['valid'])->toBeFalse();
    expect($validation['errors'])->toHaveKeys(['content', 'content.2.type', 'content.3.type']);

    $token = $form->toInertiaProps(blockBuilderRequestFor($user))['contextToken'];
    $invalidSubmit = blockBuilderRequestFor($user, '/blocks-upload', 'POST', [
        'country_id' => 'US',
        'content' => [
            ['type' => 'unknown_block', 'data' => []],
        ],
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $token,
    ]);

    try {
        $form->submit($invalidSubmit);
        $this->fail('Expected FormValidationException for unknown block type.');
    } catch (FormValidationException $exception) {
        expect($exception->errors())->toHaveKey('content.0.type');
    }

    // Security paths include wildcard content.*.data.<field>.
    expect($form->getEncryptedPaths())->toContain('content.*.data.token');
});

it('hydrates, extracts, and exports BlockBuilder items as JSON Schema oneOf + const objects', function (): void {
    $user = TestUser::query()->create(['name' => 'Block Schema', 'email' => 'block-schema@test.local']);
    $form = BlockBuilderUploadForm::make();

    $hydrated = $form->hydrateDraftPayload([
        'content' => [
            ['type' => 'text', 'data' => ['body' => 'Hello', 'extra' => 'drop']],
            ['type' => 'unknown', 'data' => ['bad' => 1]],
        ],
    ], fromVersion: 1);

    expect($hydrated['content'])->toBe([
        ['type' => 'text', 'data' => ['body' => 'Hello']],
    ]);

    $extracted = $form->extractPersistableData([
        'content' => [
            ['type' => 'hero', 'data' => ['heading' => 'welcome']],
        ],
    ], [
        'content' => [
            ['type' => 'hero', 'data' => ['heading' => 'welcome']],
        ],
    ]);

    expect($extracted['content'][0]['type'])->toBe('hero');
    expect($extracted['content'][0]['data']['heading'])->toBe('WELCOME');

    $jsonSchema = $form->toJsonSchema(blockBuilderRequestFor($user));
    $contentSchema = $jsonSchema['properties']['content'];

    expect($contentSchema['type'])->toBe('array');
    expect($contentSchema['minItems'])->toBe(1);
    expect($contentSchema['maxItems'])->toBe(3);
    expect($contentSchema['items']['oneOf'])->toHaveCount(3);
    expect($contentSchema['items']['oneOf'][0]['additionalProperties'])->toBeFalse();
    expect($contentSchema['items']['oneOf'][0]['properties']['type'])->toBe(['const' => 'hero']);
    expect($contentSchema['items']['oneOf'][0]['required'])->toBe(['type', 'data']);
});
