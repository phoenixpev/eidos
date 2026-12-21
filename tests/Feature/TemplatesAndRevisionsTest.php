<?php

declare(strict_types=1);

use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Persistence\RevisionStore;
use Eidos\Forms\Persistence\TemplateStore;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
});

function trRequestFor(TestUser $user, string $uri = '/tr-test'): Request
{
    $request = Request::create($uri, 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_tr_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);

    app()->instance('request', $request);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

final class TemplatesDisabledTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'templates-disabled-form';
    }

    public function schema(): array
    {
        return [TextInput::make('title')];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class TemplatesEnabledTestForm extends AbstractForm
{
    public static bool $allowShared = true;

    public static int $maxPerOwner = 50;

    public function id(): string
    {
        return 'templates-enabled-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->templates(enabled: true, allowShared: self::$allowShared, maxPerOwner: self::$maxPerOwner);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->required(),
            TextInput::make('notes')->nullable(),
            TextInput::make('api_secret')->redacted(),
            TextInput::make('ssn')->encrypted(),
            TextInput::make('admin_only')->canSee(static fn (array $ctx): bool => ($ctx['user']?->role ?? null) === 'admin'),
            PasswordInput::make('password'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

final class RevisionsTestForm extends AbstractForm
{
    public static bool $enabled = true;

    public static bool $redactLegacyField = false;

    public static int $maxPerSubject = 3;

    public function id(): string
    {
        return 'revisions-test-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->revisions(enabled: self::$enabled, maxPerSubject: self::$maxPerSubject);
    }

    public function schema(): array
    {
        $legacy = TextInput::make('legacy_note');
        if (self::$redactLegacyField) {
            $legacy->redacted();
        }

        return [
            TextInput::make('title')->required(),
            TextInput::make('internal_code')->redacted(),
            TextInput::make('admin_field')->canSee(static fn (array $ctx): bool => ($ctx['user']?->role ?? null) === 'admin'),
            $legacy,
        ];
    }

    public function handle(mixed $data): mixed
    {
        return null;
    }
}

it('enforces templates_disabled 403, strips sensitive/excluded/unauthorized/unknown keys on save, enforces allowShared and owner-only delete, and returns strict 404 across tenants and owners', function (): void {
    TemplatesEnabledTestForm::$allowShared = true;
    TemplatesEnabledTestForm::$maxPerOwner = 50;

    $activeTenant = 'tenant-a';
    FormBuilder::resolveTenantUsing(static function () use (&$activeTenant): ?string {
        return $activeTenant;
    });

    $alice = TestUser::query()->create(['name' => 'Alice', 'email' => 'alice-tpl@test.local', 'role' => 'user']);
    $bob = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob-tpl@test.local', 'role' => 'user']);
    $admin = TestUser::query()->create(['name' => 'Admin', 'email' => 'admin-tpl@test.local', 'role' => 'admin']);

    // 1. Disabled form returns 403 templates_disabled.
    $disabledToken = TemplatesDisabledTestForm::make()->toInertiaProps(trRequestFor($alice))['contextToken'];
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $disabledToken)
        ->getJson('/_form-builder/templates-disabled-form/templates')
        ->assertForbidden()
        ->assertJsonPath('error', 'templates_disabled');

    $aliceTokenA = TemplatesEnabledTestForm::make()->toInertiaProps(trRequestFor($alice))['contextToken'];
    $bobTokenA = TemplatesEnabledTestForm::make()->toInertiaProps(trRequestFor($bob))['contextToken'];
    $adminTokenA = TemplatesEnabledTestForm::make()->toInertiaProps(trRequestFor($admin))['contextToken'];

    // 2. Store private template strips redacted, encrypted, password, encryption markers, unauthorized, and unknown keys.
    $createPrivate = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceTokenA)
        ->postJson('/_form-builder/templates-enabled-form/templates', [
            'name' => 'Alice Private Preset',
            'description' => 'Private config',
            'isShared' => false,
            'values' => [
                'title' => 'Standard Quote',
                'notes' => 'Keep me',
                'api_secret' => 'SECRET_API_KEY',
                'ssn' => '999-99-9999',
                'password' => 'Pass123!',
                'admin_only' => 'Restricted',
                'unknown_extra' => 'Drop me',
                FieldEncryption::MARKER_KEY => 'forged',
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('template.name', 'Alice Private Preset')
        ->assertJsonPath('template.isShared', false)
        ->assertJsonPath('template.isOwner', true);

    $privateId = (string) $createPrivate->json('template.id');
    $rawPrivate = DB::table('form_templates')->where('id', $privateId)->first();
    expect((string) $rawPrivate->payload)->not->toContain('SECRET_API_KEY');
    expect((string) $rawPrivate->payload)->not->toContain('999-99-9999');
    expect((string) $rawPrivate->payload)->not->toContain('Pass123!');
    expect((string) $rawPrivate->payload)->not->toContain('Restricted');
    expect((string) $rawPrivate->payload)->not->toContain('unknown_extra');
    expect((string) $rawPrivate->payload)->not->toContain(FieldEncryption::MARKER_KEY);

    // 3. Store shared template visible to Bob, but Bob CANNOT delete Alice's shared template (404).
    $createShared = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceTokenA)
        ->postJson('/_form-builder/templates-enabled-form/templates', [
            'name' => 'Shared Team Preset',
            'isShared' => true,
            'values' => ['title' => 'Shared Title'],
        ])
        ->assertCreated()
        ->assertJsonPath('template.isShared', true);
    $sharedId = (string) $createShared->json('template.id');

    // Bob sees shared template only in index.
    $bobIndex = $this->actingAs($bob)
        ->withHeader('X-Form-Context-Token', $bobTokenA)
        ->getJson('/_form-builder/templates-enabled-form/templates')
        ->assertOk()
        ->json('data');
    expect($bobIndex)->toHaveCount(1);
    expect($bobIndex[0]['id'])->toBe($sharedId);
    expect($bobIndex[0]['isOwner'])->toBeFalse();

    // Bob gets 404 on Alice's private template, invalid UUID, and deleting Alice's shared template.
    $this->actingAs($bob)
        ->withHeader('X-Form-Context-Token', $bobTokenA)
        ->getJson("/_form-builder/templates-enabled-form/templates/{$privateId}")
        ->assertNotFound()
        ->assertJsonPath('error', 'template_not_found');

    $this->actingAs($bob)
        ->withHeader('X-Form-Context-Token', $bobTokenA)
        ->getJson('/_form-builder/templates-enabled-form/templates/not-a-uuid')
        ->assertNotFound()
        ->assertJsonPath('error', 'template_not_found');

    $this->actingAs($bob)
        ->withHeader('X-Form-Context-Token', $bobTokenA)
        ->deleteJson("/_form-builder/templates-enabled-form/templates/{$sharedId}")
        ->assertNotFound()
        ->assertJsonPath('error', 'template_not_found');

    // Cross-tenant access returns strict 404 even for same user.
    $activeTenant = 'tenant-b';
    $aliceTokenB = TemplatesEnabledTestForm::make()->toInertiaProps(trRequestFor($alice))['contextToken'];
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceTokenB)
        ->getJson("/_form-builder/templates-enabled-form/templates/{$privateId}")
        ->assertNotFound()
        ->assertJsonPath('error', 'template_not_found');

    // Back in tenant-a: allowShared=false rejects isShared=true with 422, and maxPerOwner rejects overflow with 422.
    $activeTenant = 'tenant-a';
    TemplatesEnabledTestForm::$allowShared = false;
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceTokenA)
        ->postJson('/_form-builder/templates-enabled-form/templates', [
            'name' => 'Blocked Shared',
            'isShared' => true,
            'values' => ['title' => 'Nope'],
        ])
        ->assertStatus(422);

    TemplatesEnabledTestForm::$maxPerOwner = 2;
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceTokenA)
        ->postJson('/_form-builder/templates-enabled-form/templates', [
            'name' => 'Overflow Template',
            'isShared' => false,
            'values' => ['title' => 'Overflow'],
        ])
        ->assertStatus(422);

    // Owner deletes own private template cleanly (204).
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceTokenA)
        ->deleteJson("/_form-builder/templates-enabled-form/templates/{$privateId}")
        ->assertNoContent();

    // Admin can still read shared template cleanly without error.
    TemplatesEnabledTestForm::$allowShared = true;
    $this->actingAs($admin)
        ->withHeader('X-Form-Context-Token', $adminTokenA)
        ->getJson("/_form-builder/templates-enabled-form/templates/{$sharedId}")
        ->assertOk()
        ->assertJsonPath('template.values.title', 'Shared Title');
});

it('records monotonic deduplicated revisions, prunes max_per_subject, re-redacts newly redacted fields on read, prunes canSee(false), and enforces strict 404 isolation', function (): void {
    RevisionsTestForm::$enabled = true;
    RevisionsTestForm::$redactLegacyField = false;
    RevisionsTestForm::$maxPerSubject = 3;

    $activeTenant = 'tenant-rev-a';
    FormBuilder::resolveTenantUsing(static function () use (&$activeTenant): ?string {
        return $activeTenant;
    });

    $admin = TestUser::query()->create(['name' => 'Admin R', 'email' => 'admin-rev@test.local', 'role' => 'admin']);
    $viewer = TestUser::query()->create(['name' => 'Viewer R', 'email' => 'viewer-rev@test.local', 'role' => 'user']);
    $project1 = Project::query()->create(['title' => 'Rev Project 1', 'status' => 'draft', 'internal_code' => 'OLD-SECRET']);
    $project2 = Project::query()->create(['title' => 'Rev Project 2', 'status' => 'draft']);

    $store = app(RevisionStore::class);
    $form = RevisionsTestForm::make()->forRecord($project1);

    // Record 4 revisions; revision 1 with same idempotencyKey dedupes, revision 4 prunes oldest (maxPerSubject=3).
    $makePayload = static fn (string $idem, string $tenantId = 'tenant-rev-a'): ContextTokenPayload => new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: RevisionsTestForm::class,
        formId: $form->id(),
        version: 1,
        subjectType: Project::class,
        subjectId: $project1->id,
        tenantId: $tenantId,
        ownerKey: 'user:'.$admin->id,
        idempotencyKey: $idem,
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: time(),
        expiresAt: time() + 3600,
    );

    $rev1 = $store->record($form, $makePayload('idem-1'), ['title' => 'V1', 'internal_code' => 'S1', 'admin_field' => 'ADM1', 'legacy_note' => 'SENSITIVE_LEGACY_1'], ['title' => ['old' => 'Rev Project 1', 'new' => 'V1'], 'internal_code' => ['old' => 'OLD-SECRET', 'new' => 'S1'], 'admin_field' => ['old' => null, 'new' => 'ADM1'], 'legacy_note' => ['old' => null, 'new' => 'SENSITIVE_LEGACY_1']], 'submit', (string) $admin->id);
    $rev1Dup = $store->record($form, $makePayload('idem-1'), ['title' => 'V1-DUP'], ['title' => ['old' => 'X', 'new' => 'Y']], 'submit', (string) $admin->id);
    expect($rev1Dup->id)->toBe($rev1->id);

    $store->record($form, $makePayload('idem-2'), ['title' => 'V2', 'internal_code' => 'S2', 'admin_field' => 'ADM2', 'legacy_note' => 'SENSITIVE_LEGACY_2'], ['title' => ['old' => 'V1', 'new' => 'V2'], 'legacy_note' => ['old' => 'SENSITIVE_LEGACY_1', 'new' => 'SENSITIVE_LEGACY_2']], 'submit', (string) $admin->id);
    $store->record($form, $makePayload('idem-3'), ['title' => 'V3', 'internal_code' => 'S3', 'admin_field' => 'ADM3', 'legacy_note' => 'SENSITIVE_LEGACY_3'], ['title' => ['old' => 'V2', 'new' => 'V3'], 'legacy_note' => ['old' => 'SENSITIVE_LEGACY_2', 'new' => 'SENSITIVE_LEGACY_3']], 'submit', (string) $admin->id);
    $rev4 = $store->record($form, $makePayload('idem-4'), ['title' => 'V4', 'internal_code' => 'S4', 'admin_field' => 'ADM4', 'legacy_note' => 'SENSITIVE_LEGACY_4'], ['title' => ['old' => 'V3', 'new' => 'V4'], 'internal_code' => ['old' => 'S3', 'new' => 'S4'], 'admin_field' => ['old' => 'ADM3', 'new' => 'ADM4'], 'legacy_note' => ['old' => 'SENSITIVE_LEGACY_3', 'new' => 'SENSITIVE_LEGACY_4']], 'submit', (string) $admin->id);

    expect(DB::table('form_revisions')->where('subject_id', (string) $project1->id)->count())->toBe(3);
    expect(DB::table('form_revisions')->where('id', $rev1->id)->exists())->toBeFalse();
    expect($rev4->revision_number)->toBe(4);

    // Raw DB never contains redacted internal_code plaintext.
    $rawRev4 = DB::table('form_revisions')->where('id', $rev4->id)->first();
    expect((string) $rawRev4->payload)->not->toContain('S4');
    expect((string) $rawRev4->changes)->not->toContain('S4');

    // Now mark legacy_note as redacted AFTER recording -> read MUST re-redact it!
    RevisionsTestForm::$redactLegacyField = true;

    $viewerToken = RevisionsTestForm::make()->forRecord($project1)->toInertiaProps(trRequestFor($viewer))['contextToken'];
    $indexResp = $this->actingAs($viewer)
        ->withHeader('X-Form-Context-Token', $viewerToken)
        ->getJson('/_form-builder/revisions-test-form/revisions?page=1&perPage=2')
        ->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.perPage', 2)
        ->assertJsonPath('meta.hasMore', true);

    $latest = $indexResp->json('data.0');
    expect($latest['revisionNumber'])->toBe(4);
    expect($latest['changes']['internal_code'])->toBe(['old' => Redactor::MASK, 'new' => Redactor::MASK]);
    expect($latest['changes']['legacy_note'])->toBe(['old' => Redactor::MASK, 'new' => Redactor::MASK]);
    expect($latest['changes'])->not->toHaveKey('admin_field');

    // Detail endpoint prunes canSee(false) and re-redacts legacy_note in both values & changes.
    $showResp = $this->actingAs($viewer)
        ->withHeader('X-Form-Context-Token', $viewerToken)
        ->getJson("/_form-builder/revisions-test-form/revisions/{$rev4->id}")
        ->assertOk()
        ->json('revision');

    expect($showResp['values']['legacy_note'])->toBe(Redactor::MASK);
    expect($showResp['values']['internal_code'])->toBe(Redactor::MASK);
    expect($showResp['values'])->not->toHaveKey('admin_field');
    expect($showResp['changes']['legacy_note']['new'])->toBe(Redactor::MASK);
    expect($showResp['changes'])->not->toHaveKey('admin_field');

    // Different subject -> 404.
    $project2Token = RevisionsTestForm::make()->forRecord($project2)->toInertiaProps(trRequestFor($viewer))['contextToken'];
    $this->actingAs($viewer)
        ->withHeader('X-Form-Context-Token', $project2Token)
        ->getJson("/_form-builder/revisions-test-form/revisions/{$rev4->id}")
        ->assertNotFound()
        ->assertJsonPath('error', 'revision_not_found');

    // Invalid UUID -> 404.
    $this->actingAs($viewer)
        ->withHeader('X-Form-Context-Token', $viewerToken)
        ->getJson('/_form-builder/revisions-test-form/revisions/bad-uuid')
        ->assertNotFound()
        ->assertJsonPath('error', 'revision_not_found');

    // Different tenant -> 404.
    $activeTenant = 'tenant-rev-b';
    $tenantBToken = RevisionsTestForm::make()->forRecord($project1)->toInertiaProps(trRequestFor($admin))['contextToken'];
    $this->actingAs($admin)
        ->withHeader('X-Form-Context-Token', $tenantBToken)
        ->getJson("/_form-builder/revisions-test-form/revisions/{$rev4->id}")
        ->assertNotFound()
        ->assertJsonPath('error', 'revision_not_found');

    // Disabled revisions -> 403 revisions_disabled.
    RevisionsTestForm::$enabled = false;
    $this->actingAs($admin)
        ->withHeader('X-Form-Context-Token', $tenantBToken)
        ->getJson('/_form-builder/revisions-test-form/revisions')
        ->assertForbidden()
        ->assertJsonPath('error', 'revisions_disabled');

    // Verify ContextSigner still issues valid tokens in single-tenant mode.
    FormBuilder::resolveTenantUsing(null);
    expect(ContextSigner::resolveOwnerKey(trRequestFor($admin)))->toBe('user:'.$admin->id);
});

it('enforces atomic TemplateStore::createWithinLimit, scopes null subject_type revisions, filters BlockBuilder changes per block type, and masks composite redacted sub-keys', function (): void {
    $templates = app(TemplateStore::class);
    $first = $templates->createWithinLimit('t-lim', 'lim-form', 'user:1', 'T1', null, false, 1, ['title' => '1'], 1);
    $second = $templates->createWithinLimit('t-lim', 'lim-form', 'user:1', 'T2', null, false, 1, ['title' => '2'], 1);
    expect($first)->not->toBeNull();
    expect($second)->toBeNull();

    // Null subject_type with non-null subject_id MUST NOT match revisions with non-null subject_type.
    $store = app(RevisionStore::class);
    $typedForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'block-rev-form';
        }

        public function schema(): array
        {
            return [
                TextInput::make('title'),
                TextInput::make('secret_range')->redacted(),
                BlockBuilder::make('blocks')->blocks([
                    Block::make('public')->schema([
                        TextInput::make('heading'),
                        TextInput::make('note')->canSee(static fn (array $ctx): bool => ($ctx['user']?->role ?? null) === 'admin'),
                    ]),
                    Block::make('sibling')->schema([
                        TextInput::make('note'),
                    ]),
                    Block::make('restricted')
                        ->canSee(static fn (array $ctx): bool => ($ctx['user']?->role ?? null) === 'admin')
                        ->schema([
                            TextInput::make('secret'),
                        ]),
                ]),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return null;
        }
    };

    $typedPayload = new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: $typedForm::class,
        formId: $typedForm->id(),
        version: 1,
        subjectType: Project::class,
        subjectId: 42,
        tenantId: 't-scope',
        ownerKey: 'user:1',
        idempotencyKey: 'idem-typed-42',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: time(),
        expiresAt: time() + 3600,
    );

    $typedRow = $store->record($typedForm, $typedPayload, ['title' => 'Typed'], [
        'secret_range.start' => ['old' => '2025-01-01', 'new' => '2025-02-01'],
    ]);
    expect($store->findScoped((string) $typedRow->id, 't-scope', $typedForm->id(), null, 42, 'user:1'))->toBeNull();
    expect($store->findScoped((string) $typedRow->id, 't-scope', $typedForm->id(), Project::class, 42, 'user:1'))->not->toBeNull();

    // Composite redacted sub-key is masked during record() and sanitizeChangesForRead().
    $rawTyped = DB::table('form_revisions')->where('id', $typedRow->id)->first();
    expect((string) $rawTyped->changes)->not->toContain('2025-02-01');
    expect(RevisionStore::decodeChanges($rawTyped)['secret_range.start'])->toBe([
        'old' => Redactor::MASK,
        'new' => Redactor::MASK,
    ]);

    // BlockBuilder filtering on read drops disallowed blocks and strips unauthorized fields per block type.
    $viewer = TestUser::query()->create(['name' => 'Block Viewer', 'email' => 'bv@test.local', 'role' => 'user']);
    $serializer = app(SchemaSerializer::class);
    $sanitized = $store->sanitizeChangesForRead([
        'secret_range.end' => ['old' => '2025-03-01', 'new' => '2025-04-01'],
        'blocks' => [
            'old' => null,
            'new' => [
                ['type' => 'restricted', 'data' => ['secret' => 'TOP_SECRET']],
                ['type' => 'public', 'data' => ['heading' => 'Hi', 'note' => 'ADMIN_NOTE']],
                ['type' => 'sibling', 'data' => ['note' => 'VISIBLE_NOTE']],
            ],
        ],
    ], $typedForm, $serializer, trRequestFor($viewer));

    expect($sanitized['secret_range.end'])->toBe(['old' => Redactor::MASK, 'new' => Redactor::MASK]);
    expect($sanitized['blocks']['new'])->toBe([
        ['type' => 'public', 'data' => ['heading' => 'Hi']],
        ['type' => 'sibling', 'data' => ['note' => 'VISIBLE_NOTE']],
    ]);
});
