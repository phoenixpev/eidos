<?php

declare(strict_types=1);

use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Autosave\AutosavePayload;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Tests\Fixtures\Forms\AuthScopedForm;
use Eidos\Forms\Tests\Fixtures\Forms\NestedAuthRepeaterForm;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Storage;

function authRequestFor(TestUser $user): Request
{
    $request = Request::create('/auth-scoped', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_auth_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

it('strips canSee(false) nodes, actions, allowedProviders, and allowedUploads from serialized schema and context token', function (): void {
    $member = TestUser::query()->create(['name' => 'Member', 'email' => 'member@test.local', 'role' => 'user']);
    $admin = TestUser::query()->create(['name' => 'Admin', 'email' => 'admin@test.local', 'role' => 'admin']);

    $memberReq = authRequestFor($member);
    $memberProps = AuthScopedForm::make()->toInertiaProps($memberReq);
    $memberNames = array_column($memberProps['schema'], 'name');

    expect($memberNames)->not->toContain('secret_notes');
    expect($memberNames)->not->toContain('admin_assignee');
    expect($memberNames)->not->toContain('admin_attachment');
    expect($memberNames)->not->toContain('admin_section');
    expect(array_column($memberProps['actions']['items'], 'name'))->not->toContain('nuke');

    $memberPayload = ContextSigner::verify($memberProps['contextToken'], $memberReq, 'auth-scoped');
    expect($memberPayload->allowedProviders)->toBe([]);
    expect($memberPayload->allowedUploads)->toBe(['public_attachment']);

    // Admin sees everything and receives providers/uploads in context token.
    $adminReq = authRequestFor($admin);
    $adminProps = AuthScopedForm::make()->toInertiaProps($adminReq);
    $adminNames = array_column($adminProps['schema'], 'name');

    expect($adminNames)->toContain('secret_notes');
    expect($adminNames)->toContain('admin_assignee');
    expect($adminNames)->toContain('admin_attachment');
    expect($adminNames)->toContain('admin_section');
    expect(array_column($adminProps['actions']['items'], 'name'))->toContain('nuke');

    $adminPayload = ContextSigner::verify($adminProps['contextToken'], $adminReq, 'auth-scoped');
    expect($adminPayload->allowedProviders)->toHaveKeys(['admin_assignee', 'readonly_assignee']);
    expect($adminPayload->allowedUploads)->toContain('admin_attachment', 'readonly_attachment', 'public_attachment');
});

it('blocks unauthorized options and upload endpoints with 403 for both canSee(false) and canEdit(false)', function (): void {
    Storage::fake('local');
    $member = TestUser::query()->create(['name' => 'Member', 'email' => 'member2@test.local', 'role' => 'user']);
    $props = AuthScopedForm::make()->toInertiaProps(authRequestFor($member));
    $token = $props['contextToken'];

    $this->actingAs($member)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/auth-scoped/fields/admin_assignee/options')
        ->assertForbidden()
        ->assertJsonPath('error', 'forbidden_provider');

    $this->actingAs($member)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/auth-scoped/fields/readonly_assignee/options')
        ->assertForbidden()
        ->assertJsonPath('error', 'forbidden_provider');

    $this->actingAs($member)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/auth-scoped/uploads/temp', [
            'field' => 'admin_attachment',
            'file' => UploadedFile::fake()->create('note.txt', 10, 'text/plain'),
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'forbidden_upload_field');

    $this->actingAs($member)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/auth-scoped/uploads/temp', [
            'field' => 'readonly_attachment',
            'file' => UploadedFile::fake()->create('note.txt', 10, 'text/plain'),
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'forbidden_upload_field');

    // Authorized upload field succeeds.
    $this->actingAs($member)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/auth-scoped/uploads/temp', [
            'field' => 'public_attachment',
            'file' => UploadedFile::fake()->create('public.txt', 10, 'text/plain'),
        ])
        ->assertCreated();
});

it('strips tampered canSee(false) and canEdit(false) submit values and retains original model value', function (): void {
    $member = TestUser::query()->create(['name' => 'Member', 'email' => 'member3@test.local', 'role' => 'user']);
    $project = Project::query()->create([
        'title' => 'Original Title',
        'internal_code' => 'LOCKED-001',
    ])->refresh();

    $form = AuthScopedForm::make()->forRecord($project);
    $props = $form->toInertiaProps(authRequestFor($member));

    expect($props['readOnlyValues'])->toHaveKey('internal_code', 'LOCKED-001');

    $submitRequest = Request::create('/auth-scoped', 'POST', [
        'title' => 'Renamed Project',
        'internal_code' => 'TAMPERED-999',
        'secret_notes' => 'injected secret',
        'audit_flag' => 'bypassed',
        'meta' => ['owner_note' => 'tampered-meta'],
    ]);
    $submitRequest->headers->set('X-Form-Context-Token', $props['contextToken']);
    $submitRequest->headers->set('Accept', 'application/json');
    $submitRequest->setUserResolver(static fn (): TestUser => $member);

    $result = AuthScopedForm::make()->forRecord($project)->submit($submitRequest);

    expect($result['title'])->toBe('Renamed Project');
    expect($result['internal_code'])->toBe('LOCKED-001');
    expect($result)->not->toHaveKey('secret_notes');
    expect($result)->not->toHaveKey('audit_flag');
    expect($result)->not->toHaveKey('meta');

    expect($project->fresh()?->internal_code)->toBe('LOCKED-001');
    expect($project->fresh()?->title)->toBe('Renamed Project');
});

it('executes per-form middleware() on package HTTP routes including schema and validate endpoints', function (): void {
    $admin = TestUser::query()->create(['name' => 'Admin', 'email' => 'admin-mw@test.local', 'role' => 'admin']);
    $schemaToken = FormBuilder::schemaToken(AuthScopedForm::class, request: authRequestFor($admin));

    // Middleware blocks when header triggers rejection.
    $this->actingAs($admin)
        ->withHeaders([
            'X-Form-Context-Token' => $schemaToken,
            'X-Block-Form' => 'true',
        ])
        ->getJson('/_form-builder/auth-scoped/schema')
        ->assertForbidden()
        ->assertJsonPath('error', 'blocked_by_form_middleware');

    // Middleware runs and appends header on allowed request.
    $this->flushHeaders();
    $schemaResponse = $this->actingAs($admin)
        ->getJson('/_form-builder/auth-scoped/schema', [
            'X-Form-Context-Token' => $schemaToken,
        ])
        ->assertOk()
        ->assertHeader('X-Form-Middleware-Ran', '1');

    $formToken = (string) $schemaResponse->json('contextToken');

    $this->actingAs($admin)
        ->postJson('/_form-builder/auth-scoped/validate', ['title' => 'Ok'], [
            'X-Form-Context-Token' => $formToken,
            'X-Block-Form' => 'true',
            'Precognition' => 'true',
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'blocked_by_form_middleware');

    $this->actingAs($admin)
        ->postJson('/_form-builder/auth-scoped/validate', ['title' => 'Ok'], [
            'X-Form-Context-Token' => $formToken,
            'Precognition' => 'true',
        ])
        ->assertNoContent()
        ->assertHeader('X-Form-Middleware-Ran', '1');
});

it('rejects missing, tampered, and wrong-user context tokens with 403 invalid_context_token', function (): void {
    $alice = TestUser::query()->create(['name' => 'Alice', 'email' => 'alice-tok@test.local']);
    $bob = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob-tok@test.local']);
    $token = AuthScopedForm::make()->toInertiaProps(authRequestFor($alice))['contextToken'];

    $this->actingAs($alice)
        ->postJson('/_form-builder/auth-scoped/validate', ['title' => 'Hello'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    $this->actingAs($bob)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/auth-scoped/validate', ['title' => 'Hello'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // Schema load token cannot be used on validate endpoint.
    $schemaToken = FormBuilder::schemaToken(AuthScopedForm::class, request: authRequestFor($alice));
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $schemaToken)
        ->postJson('/_form-builder/auth-scoped/validate', ['title' => 'Hello'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');
});

it('strips canSee(false) fields nested inside Section/Grid/Group within a Repeater from initialValues and autosave.pendingRestore.values', function (): void {
    $member = TestUser::query()->create(['name' => 'Member Nested', 'email' => 'member-nested@test.local', 'role' => 'user']);
    $admin = TestUser::query()->create(['name' => 'Admin Nested', 'email' => 'admin-nested@test.local', 'role' => 'admin']);

    $memberOwner = 'user:'.$member->id;
    $adminOwner = 'user:'.$admin->id;

    $sensitiveRows = [
        'title' => 'Quarterly Plan',
        'items' => [
            [
                'label' => 'Item One',
                'secret_cost' => '99999',
                'meta' => [
                    'public_note' => 'visible note',
                    'secret_flag' => 'INTERNAL_ONLY',
                ],
            ],
        ],
    ];

    $draftManager = app(DraftManager::class)->driver('database');
    $memberDraft = $draftManager->save(
        new DraftKey(formKey: 'nested-auth-repeater', ownerKey: $memberOwner),
        new DraftPayload(payload: $sensitiveRows, version: 1),
    );
    $adminDraft = $draftManager->save(
        new DraftKey(formKey: 'nested-auth-repeater', ownerKey: $adminOwner),
        new DraftPayload(payload: $sensitiveRows, version: 1),
    );

    $autosaveManager = app(AutosaveManager::class)->driver('database');
    $autosaveManager->save(
        new AutosaveKey(formKey: 'nested-auth-repeater', ownerKey: $memberOwner),
        new AutosavePayload(payload: $sensitiveRows, version: 1),
    );
    $autosaveManager->save(
        new AutosaveKey(formKey: 'nested-auth-repeater', ownerKey: $adminOwner),
        new AutosavePayload(payload: $sensitiveRows, version: 1),
    );

    $memberProps = NestedAuthRepeaterForm::make()
        ->withDraft($memberDraft->id)
        ->toInertiaProps(authRequestFor($member));

    expect($memberProps['initialValues']['items'][0])->toBe([
        'label' => 'Item One',
        'meta' => ['public_note' => 'visible note'],
    ]);
    expect($memberProps['initialValues']['items'][0])->not->toHaveKey('secret_cost');
    expect($memberProps['initialValues']['items'][0]['meta'])->not->toHaveKey('secret_flag');

    expect($memberProps['autosave']['pendingRestore'])->not->toBeNull();
    expect($memberProps['autosave']['pendingRestore']['values']['items'][0])->toBe([
        'label' => 'Item One',
        'meta' => ['public_note' => 'visible note'],
    ]);
    expect($memberProps['autosave']['pendingRestore']['values']['items'][0])->not->toHaveKey('secret_cost');
    expect($memberProps['autosave']['pendingRestore']['values']['items'][0]['meta'])->not->toHaveKey('secret_flag');

    // Admin still receives the authorized nested fields in both places.
    $adminProps = NestedAuthRepeaterForm::make()
        ->withDraft($adminDraft->id)
        ->toInertiaProps(authRequestFor($admin));

    expect($adminProps['initialValues']['items'][0]['secret_cost'])->toBe('99999');
    expect($adminProps['initialValues']['items'][0]['meta']['secret_flag'])->toBe('INTERNAL_ONLY');
    expect($adminProps['autosave']['pendingRestore']['values']['items'][0]['secret_cost'])->toBe('99999');
    expect($adminProps['autosave']['pendingRestore']['values']['items'][0]['meta']['secret_flag'])->toBe('INTERNAL_ONLY');
});

it('rejects ?token= query string context tokens with 403 invalid_context_token and accepts header or POST body tokens', function (): void {
    $alice = TestUser::query()->create(['name' => 'Alice Qs', 'email' => 'alice-qs@test.local']);
    $schemaToken = FormBuilder::schemaToken(AuthScopedForm::class, request: authRequestFor($alice));
    $formToken = AuthScopedForm::make()->toInertiaProps(authRequestFor($alice))['contextToken'];

    // GET query string rejected.
    $this->actingAs($alice)
        ->getJson('/_form-builder/auth-scoped/schema?token='.urlencode($schemaToken))
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // POST query string rejected.
    $this->actingAs($alice)
        ->postJson('/_form-builder/auth-scoped/validate?token='.urlencode($formToken), ['title' => 'Hello'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // Header token succeeds.
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $formToken)
        ->postJson('/_form-builder/auth-scoped/validate', ['title' => 'Hello'])
        ->assertNoContent();

    // POST JSON body token succeeds.
    $this->actingAs($alice)
        ->postJson('/_form-builder/auth-scoped/validate', [
            'title' => 'Hello',
            'contextToken' => $formToken,
        ])
        ->assertNoContent();
});

it('rejects a create-mode context token when submitting an edit-mode form bound to a record', function (): void {
    $member = TestUser::query()->create(['name' => 'Member Bind', 'email' => 'member-bind@test.local', 'role' => 'user']);
    $project = Project::query()->create([
        'title' => 'Original Project',
        'internal_code' => 'LOCKED-100',
    ])->refresh();

    $createReq = authRequestFor($member);
    $createToken = AuthScopedForm::make()->toInertiaProps($createReq)['contextToken'];
    $payload = ContextSigner::verify($createToken, $createReq, 'auth-scoped');
    expect($payload->subjectType)->toBeNull();
    expect($payload->subjectId)->toBeNull();

    $submitRequest = Request::create('/auth-scoped', 'POST', ['title' => 'Tampered Title']);
    $submitRequest->headers->set('X-Form-Context-Token', $createToken);
    $submitRequest->headers->set('Accept', 'application/json');
    $submitRequest->setUserResolver(static fn (): TestUser => $member);

    expect(static fn () => AuthScopedForm::make()->forRecord($project)->submit($submitRequest))
        ->toThrow(InvalidContextTokenException::class);

    expect($project->fresh()?->title)->toBe('Original Project');
});

it('hashes guest session IDs with HMAC-SHA256 in ownerKey instead of exposing the raw session ID', function (): void {
    // Laravel Session\Store enforces 40-character alphanumeric session IDs.
    $rawSessionId = str_repeat('a1b2', 10);
    $guestReq = Request::create('/auth-scoped', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), $rawSessionId);
    $session->start();
    expect($session->getId())->toBe($rawSessionId);
    $guestReq->setLaravelSession($session);

    $props = AuthScopedForm::make()->toInertiaProps($guestReq);
    $payload = ContextSigner::verify($props['contextToken'], $guestReq, 'auth-scoped');

    $expectedOwnerKey = 'guest:'.hash_hmac('sha256', $rawSessionId, (string) config('app.key'));

    expect($payload->ownerKey)->not->toContain($rawSessionId);
    expect($payload->ownerKey)->toMatch('/^guest:[0-9a-f]{64}$/');
    expect($payload->ownerKey)->toBe($expectedOwnerKey);
});

it('rejects ?contextToken= and ?_contextToken= in query string on POST submit() and validate routes', function (string $param): void {
    $alice = TestUser::query()->create(['name' => 'Alice Query Ctx', 'email' => "alice-qctx-{$param}@test.local"]);
    $formToken = AuthScopedForm::make()->toInertiaProps(authRequestFor($alice))['contextToken'];

    $postReq = Request::create('/auth-scoped?'.$param.'='.urlencode($formToken), 'POST', ['title' => 'Attempt']);
    $postReq->headers->set('Accept', 'application/json');
    $postReq->setUserResolver(static fn (): TestUser => $alice);

    expect(static fn () => AuthScopedForm::make()->submit($postReq))
        ->toThrow(InvalidContextTokenException::class);

    $this->actingAs($alice)
        ->postJson('/_form-builder/auth-scoped/validate?'.$param.'='.urlencode($formToken), ['title' => 'Attempt'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');
})->with(['contextToken', '_contextToken']);

it('strips values injected by beforeFill() and afterFill() for canSee(false) fields on StayAndRehydrate', function (): void {
    $member = TestUser::query()->create(['name' => 'Member Stay', 'email' => 'member-stay@test.local', 'role' => 'user']);
    $project = Project::query()->create(['title' => 'Visible Project'])->refresh();

    $makeForm = static fn (): AbstractForm => new class extends AbstractForm
    {
        public function id(): string
        {
            return 'stay-auth-strip';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/stay-auth-strip', 'POST');
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->label('Title')->required(),
                TextInput::make('secret_before')->label('Secret Before')->canSee(false),
                TextInput::make('secret_after')->label('Secret After')->canSee(false),
            ];
        }

        public function beforeFill(array $data): array
        {
            return [...$data, 'secret_before' => 'LEAK-BEFORE'];
        }

        public function afterFill(array $data): array
        {
            return [...$data, 'secret_after' => 'LEAK-AFTER'];
        }

        public function handle(mixed $data): mixed
        {
            return FormSubmissionResult::stayAndRehydrate();
        }
    };

    $token = $makeForm()->forRecord($project)->toInertiaProps(authRequestFor($member))['contextToken'];

    $submitReq = Request::create('/stay-auth-strip', 'POST', ['title' => 'Visible Project']);
    $submitReq->headers->set('Accept', 'application/json');
    $submitReq->headers->set('X-Form-Context-Token', $token);
    $submitReq->setUserResolver(static fn (): TestUser => $member);

    $response = $makeForm()->forRecord($project)->submit($submitReq);
    expect($response)->toBeInstanceOf(JsonResponse::class);

    $payload = $response->getData(true);
    expect($payload['postSubmit'])->toBe('stay_and_rehydrate');
    expect($payload['initialValues']['title'])->toBe('Visible Project');
    expect($payload['initialValues'])->not->toHaveKey('secret_before');
    expect($payload['initialValues'])->not->toHaveKey('secret_after');
    expect((string) $response->getContent())->not->toContain('LEAK-BEFORE');
    expect((string) $response->getContent())->not->toContain('LEAK-AFTER');
});
