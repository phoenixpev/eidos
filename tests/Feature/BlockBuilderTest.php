<?php

declare(strict_types=1);

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\BlockContract;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Tests\Fixtures\Providers\FakeRegionProvider;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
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

    expect($props['initialValues']['content'])->toHaveCount(2);
    expect($props['initialValues']['content'][0]['type'])->toBe('hero');
    expect($props['initialValues']['content'][1])->toBe([
        'type' => 'text',
        'data' => ['body' => 'Copy'],
    ]);

    // Verify TempUploadController accepts BlockBuilder upload path after \.\d+\. normalization.
    $uploadForm = BlockBuilderUploadForm::make();
    $uploadProps = $uploadForm->toInertiaProps(blockBuilderRequestFor($user));

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $uploadProps['contextToken'])
        ->postJson('/_form-builder/block-builder-upload/uploads/temp', [
            'field' => 'content.0.data.hero_image',
            'file' => UploadedFile::fake()->createWithContent('hero.txt', 'hero image data'),
        ])
        ->assertCreated()
        ->assertJsonStructure(['token', 'name', 'size', 'mime']);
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
