<?php

declare(strict_types=1);

use Eidos\Forms\Enums\FormLayout;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Exceptions\FormValidationException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TagInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormProfile;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Tab;
use Eidos\Forms\Layouts\TableRepeater;
use Eidos\Forms\Layouts\Tabs;
use Eidos\Forms\Support\SchemaPatcher;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Storage;

function extModesRequestFor(TestUser $user, string $path = '/ext-modes', string $method = 'GET', array $data = [], array $headers = []): Request
{
    $request = Request::create($path, $method, $data);
    $session = new Store('test', new ArraySessionHandler(120), 'sess_ext_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);

    foreach ($headers as $key => $value) {
        $request->headers->set($key, $value);
    }

    app()->instance('request', $request);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

final class PatchedUploadTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'patched-upload-test';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/patched-upload', 'POST')
            ->mergeSchema([
                FileUpload::make('extra_doc')->accept(['text/plain']),
            ]);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->required(),
        ];
    }

    protected function patchSchema(SchemaPatcher $patch): void
    {
        $patch->insertAfter('title', TextInput::make('patched_code')->required());
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('validates and serializes extended modes, FormLayout, FormProfile mirrors, and responsive containers', function (): void {
    $user = TestUser::query()->create(['name' => 'Mode User', 'email' => 'modes@test.local']);

    $profile = FormProfile::make()
        ->mode(FormMode::Conversational)
        ->splitPreview(ratio: '40/60', previewPosition: 'left', sticky: false)
        ->outlineSidebar(enabled: true, position: 'left')
        ->filter(debounceMs: 200, syncQuery: false, only: ['items', 'items', ' '], preserveScroll: false, autoSubmit: false)
        ->bulkEdit(recordIdsKey: '_ids', modesKey: '_modes')
        ->conversational(showQuestionNumbers: false, allowKeyboardEnter: false, groupByStep: true);

    $form = new class($profile) extends AbstractForm
    {
        public function __construct(private readonly FormProfile $customProfile) {}

        public function id(): string
        {
            return 'extended-modes-form';
        }

        public function profile(): ?FormProfile
        {
            return $this->customProfile;
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/extended-modes', 'POST');
        }

        public function schema(): array
        {
            return [
                Tabs::make('settings_tabs')
                    ->collapseToAccordionOn('md')
                    ->tabs([
                        Tab::make('General', 'general')->schema([
                            TextInput::make('title'),
                        ]),
                    ]),
                TableRepeater::make('rows')
                    ->stackOnMobile(true)
                    ->schema([
                        TextInput::make('label'),
                    ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    $serialized = $form->toInertiaProps(extModesRequestFor($user));

    expect($serialized['mode'])->toBe('conversational');
    expect($serialized['ui']['layout'])->toBe('split_preview');
    expect($serialized['ui']['splitPreview'])->toBe([
        'ratio' => '40/60',
        'previewPosition' => 'left',
        'sticky' => false,
    ]);
    expect($serialized['ui']['outlineSidebar'])->toBe([
        'enabled' => true,
        'position' => 'left',
    ]);
    expect($serialized['ui']['filter'])->toBe([
        'debounceMs' => 200,
        'syncQuery' => false,
        'only' => ['items'],
        'preserveScroll' => false,
        'autoSubmit' => false,
    ]);
    expect($serialized['ui']['bulkEdit'])->toBe([
        'recordIdsKey' => '_ids',
        'modesKey' => '_modes',
    ]);
    expect($serialized['ui']['conversational'])->toBe([
        'showQuestionNumbers' => false,
        'allowKeyboardEnter' => false,
        'groupByStep' => true,
    ]);

    expect($serialized['schema'][0]['props']['collapseToAccordionOn'])->toBe('md');
    expect($serialized['schema'][1]['props']['stackOnMobile'])->toBe('md');

    expect(fn () => FormConfig::fromDefaults('bad')->splitPreview('30/70'))->toThrow(InvalidArgumentException::class);
    expect(fn () => FormConfig::fromDefaults('bad')->splitPreview('50/50', 'top'))->toThrow(InvalidArgumentException::class);
    expect(fn () => FormConfig::fromDefaults('bad')->outlineSidebar(true, 'center'))->toThrow(InvalidArgumentException::class);
    expect(fn () => FormConfig::fromDefaults('bad')->bulkEdit('_same', '_same'))->toThrow(InvalidArgumentException::class);
    expect(fn () => FormConfig::fromDefaults('bad')->bulkEdit('__proto__', '_modes'))->toThrow(InvalidArgumentException::class);
    expect(fn () => Tabs::make('t')->collapseToAccordionOn('2xl'))->toThrow(InvalidArgumentException::class);
    expect(fn () => TableRepeater::make('r')->stackOnMobile('xs'))->toThrow(InvalidArgumentException::class);
    expect(TableRepeater::make('r')->stackOnMobile(false)->getStackOnMobile())->toBeNull();
    expect(FormProfile::make()->splitPreview('60/40')->layout(FormLayout::Standard)->getLayout())->toBe(FormLayout::Standard);
});

it('validates BulkEdit submissions strictly for active set/clear modes and rejects empty selections', function (): void {
    $user = TestUser::query()->create(['name' => 'Bulk User', 'email' => 'bulk@test.local']);

    $makeForm = static fn (): AbstractForm => new class extends AbstractForm
    {
        /** @var array<string, mixed>|null */
        public ?array $handledPayload = null;

        public function id(): string
        {
            return 'bulk-projects-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/bulk-projects', 'POST')
                ->mode(FormMode::BulkEdit);
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->required(),
                Select::make('status')->options(['draft' => 'Draft', 'active' => 'Active'])->required(),
                TextInput::make('summary')->nullable(),
                TagInput::make('tags')->nullable(),
                TextInput::make('locked')->canEdit(false),
            ];
        }

        public function handle(mixed $data): mixed
        {
            /** @var array<string, mixed> $data */
            $this->handledPayload = $data;

            return FormSubmissionResult::stayAndRehydrate(message: 'Bulk updated');
        }
    };

    $form = $makeForm();
    $token = $form->toInertiaProps(extModesRequestFor($user))['contextToken'];

    // Valid bulk edit: title left unchanged (required, must NOT trigger 422), status set, summary cleared to null, tags cleared to [].
    $request = extModesRequestFor($user, '/bulk-projects', 'POST', [
        '_record_ids' => [10, 20, 10],
        '_bulk_modes' => [
            'title' => 'unchanged',
            'status' => 'set',
            'summary' => 'clear',
            'tags' => 'clear',
        ],
        'title' => 'should-be-ignored',
        'status' => 'active',
        'summary' => 'ignored-summary',
        'tags' => ['ignored'],
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $token,
    ]);

    $response = $form->submit($request);
    expect($response)->toBeInstanceOf(JsonResponse::class);
    expect($response->getStatusCode())->toBe(200);
    expect($form->getBulkRecordIds())->toBe([10, 20]);
    expect($form->handledPayload)->toBe([
        'status' => 'active',
        'summary' => null,
        'tags' => [],
    ]);

    // Clearing a required field fails 422.
    $clearRequiredForm = $makeForm();
    $token2 = $clearRequiredForm->toInertiaProps(extModesRequestFor($user))['contextToken'];
    $clearRequiredRequest = extModesRequestFor($user, '/bulk-projects', 'POST', [
        '_record_ids' => [1],
        '_bulk_modes' => ['title' => 'clear'],
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $token2,
    ]);

    try {
        $clearRequiredForm->submit($clearRequiredRequest);
        $this->fail('Expected FormValidationException when clearing required bulk field.');
    } catch (FormValidationException $exception) {
        expect($exception->errors())->toHaveKey('title');
    }

    // Empty record IDs or all unchanged fails 422.
    $emptyForm = $makeForm();
    $token3 = $emptyForm->toInertiaProps(extModesRequestFor($user))['contextToken'];
    $emptyRequest = extModesRequestFor($user, '/bulk-projects', 'POST', [
        '_record_ids' => [],
        '_bulk_modes' => ['title' => 'unchanged', 'locked' => 'set'],
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $token3,
    ]);

    try {
        $emptyForm->submit($emptyRequest);
        $this->fail('Expected FormValidationException for empty BulkEdit submission.');
    } catch (FormValidationException $exception) {
        expect($exception->errors())->toHaveKeys(['_record_ids', '_bulk', '_bulk_modes.locked']);
    }

    // validateRequest() matches prepareBulkEditSubmission() mode checks, returns valid on all-unchanged, and intersects Precognition-Validate-Only.
    $allUnchanged = $makeForm()->validateRequest(extModesRequestFor($user, '/bulk-projects', 'POST', [
        '_bulk_modes' => ['title' => 'unchanged'],
        'title' => '',
    ]), isSubmit: false);
    expect($allUnchanged['valid'])->toBeTrue();
    expect($allUnchanged['errors'])->toBe([]);

    $invalidModes = $makeForm()->validateRequest(extModesRequestFor($user, '/bulk-projects', 'POST', [
        '_bulk_modes' => ['locked' => 'set', 'status' => 'bogus'],
    ]), isSubmit: false);
    expect($invalidModes['valid'])->toBeFalse();
    expect($invalidModes['errors'])->toHaveKeys(['_bulk_modes.locked', '_bulk_modes.status']);

    $intersectedActive = $makeForm()->validateRequest(extModesRequestFor($user, '/bulk-projects', 'POST', [
        '_bulk_modes' => ['title' => 'unchanged', 'status' => 'set'],
        'title' => '',
        'status' => '',
    ], [
        'Precognition-Validate-Only' => 'title,status',
    ]), isSubmit: false);
    expect($intersectedActive['valid'])->toBeFalse();
    expect($intersectedActive['errors'])->toHaveKey('status');
    expect($intersectedActive['errors'])->not->toHaveKey('title');

    $intersectedEmpty = $makeForm()->validateRequest(extModesRequestFor($user, '/bulk-projects', 'POST', [
        '_bulk_modes' => ['title' => 'unchanged', 'status' => 'set'],
        'title' => '',
        'status' => '',
    ], [
        'Precognition-Validate-Only' => 'title',
    ]), isSubmit: false);
    expect($intersectedEmpty['valid'])->toBeTrue();
    expect($intersectedEmpty['errors'])->toBe([]);

    // Canonical ID deduplication and trimming ([1, "1", " 1 "] -> [1], [" 42 ", "42", 42] -> ["42"]).
    $dedupeForm = $makeForm();
    $dedupeToken = $dedupeForm->toInertiaProps(extModesRequestFor($user))['contextToken'];
    $dedupeForm->submit(extModesRequestFor($user, '/bulk-projects', 'POST', [
        '_record_ids' => [1, '1', ' 1 '],
        '_bulk_modes' => ['status' => 'set'],
        'status' => 'active',
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $dedupeToken,
    ]));
    expect($dedupeForm->getBulkRecordIds())->toBe([1]);

    $dedupeStrForm = $makeForm();
    $dedupeStrToken = $dedupeStrForm->toInertiaProps(extModesRequestFor($user))['contextToken'];
    $dedupeStrForm->submit(extModesRequestFor($user, '/bulk-projects', 'POST', [
        '_record_ids' => [' 42 ', '42', 42],
        '_bulk_modes' => ['status' => 'set'],
        'status' => 'active',
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $dedupeStrToken,
    ]));
    expect($dedupeStrForm->getBulkRecordIds())->toBe(['42']);

    // Control characters and >128 byte string IDs are rejected.
    foreach (["1\n", "1\x00", str_repeat('a', 129)] as $badId) {
        $badIdForm = $makeForm();
        $badIdToken = $badIdForm->toInertiaProps(extModesRequestFor($user))['contextToken'];
        try {
            $badIdForm->submit(extModesRequestFor($user, '/bulk-projects', 'POST', [
                '_record_ids' => [$badId],
                '_bulk_modes' => ['status' => 'set'],
                'status' => 'active',
            ], [
                'Accept' => 'application/json',
                'X-Form-Context-Token' => $badIdToken,
            ]));
            $this->fail('Expected FormValidationException for invalid bulk record ID.');
        } catch (FormValidationException $exception) {
            expect($exception->errors())->toHaveKey('_record_ids');
        }
    }
});

it('handles X-Form-Inline-Field single-field updates and returns 403 for readonly, unauthorized, or unknown fields', function (): void {
    $user = TestUser::query()->create(['name' => 'Inline User', 'email' => 'inline@test.local']);
    $project = Project::query()->create([
        'title' => 'Original Title',
        'status' => 'draft',
        'internal_code' => 'KEEP-ME',
    ])->refresh();

    $makeForm = static fn (): AbstractForm => new class extends AbstractForm
    {
        /** @var array<string, mixed>|null */
        public ?array $handledPayload = null;

        public function id(): string
        {
            return 'inline-project-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/inline-project', 'PATCH');
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->required(),
                TextInput::make('status')->required(),
                TextInput::make('internal_code')->canEdit(false),
                TextInput::make('secret_field')->canSee(false),
                DateRangePicker::make('window')->mapTo('start_date', 'end_date')->nullable(),
                Group::make('meta')->prefix('meta')->schema([
                    TextInput::make('note')->readonly(),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            /** @var array<string, mixed> $data */
            $this->handledPayload = $data;

            return FormSubmissionResult::stayAndRehydrate(message: 'Saved');
        }
    };

    $form = $makeForm()->forRecord($project);
    $token = $form->toInertiaProps(extModesRequestFor($user))['contextToken'];

    $validPatch = extModesRequestFor($user, '/inline-project', 'PATCH', [
        'title' => 'Updated Inline',
        'status' => 'hijacked-status',
    ], [
        'Accept' => 'application/json',
        'X-Form-Context-Token' => $token,
        'X-Form-Inline-Field' => 'title',
    ]);

    $response = $form->submit($validPatch);
    expect($response)->toBeInstanceOf(JsonResponse::class);
    expect($response->getStatusCode())->toBe(200);
    expect($form->handledPayload)->toBe(['title' => 'Updated Inline']);
    expect($project->fresh()?->title)->toBe('Updated Inline');
    expect($project->fresh()?->status)->toBe('draft');
    expect($project->fresh()?->internal_code)->toBe('KEEP-ME');

    foreach (['internal_code', 'secret_field', 'meta.note', 'unknown_field'] as $forbiddenField) {
        $rejectForm = $makeForm()->forRecord($project->fresh() ?? $project);
        $rejectToken = $rejectForm->toInertiaProps(extModesRequestFor($user))['contextToken'];

        $forbiddenRequest = extModesRequestFor($user, '/inline-project', 'PATCH', [
            $forbiddenField => 'tampered',
        ], [
            'Accept' => 'application/json',
            'X-Form-Context-Token' => $rejectToken,
            'X-Form-Inline-Field' => $forbiddenField,
        ]);

        $forbiddenResponse = $rejectForm->submit($forbiddenRequest);
        expect($forbiddenResponse)->toBeInstanceOf(JsonResponse::class);
        expect($forbiddenResponse->getStatusCode())->toBe(403);
        expect($forbiddenResponse->getData(true)['error'])->toBe('forbidden_inline_field');
    }
});

it('flows patchSchema() and mergeSchema() through SchemaSerializer, FormValidator, TempUploadController, and JsonSchemaExporter', function (): void {
    Storage::fake('local');
    FormBuilder::register(PatchedUploadTestForm::class);

    $user = TestUser::query()->create(['name' => 'Patch User', 'email' => 'patch@test.local']);
    $form = PatchedUploadTestForm::make();
    $props = $form->toInertiaProps(extModesRequestFor($user));

    $names = array_column($props['schema'], 'name');
    expect($names)->toBe(['title', 'patched_code', 'extra_doc']);

    $jsonSchema = $form->toJsonSchema(extModesRequestFor($user));
    expect(array_keys($jsonSchema['properties']))->toContain('title', 'patched_code', 'extra_doc');
    expect($jsonSchema['required'])->toContain('title', 'patched_code');

    $validation = $form->validateRequest(extModesRequestFor($user, '/patched-upload', 'POST', [
        'title' => 'Hello',
    ]), isSubmit: true);
    expect($validation['valid'])->toBeFalse();
    expect($validation['errors'])->toHaveKey('patched_code');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $props['contextToken'])
        ->postJson('/_form-builder/patched-upload-test/uploads/temp', [
            'field' => 'extra_doc',
            'file' => UploadedFile::fake()->createWithContent('extra.txt', 'merged content'),
        ])
        ->assertCreated()
        ->assertJsonStructure(['token', 'name', 'size', 'mime']);
});
