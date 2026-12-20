<?php

declare(strict_types=1);

use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Tests\Fixtures\Forms\AuthScopedForm;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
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
