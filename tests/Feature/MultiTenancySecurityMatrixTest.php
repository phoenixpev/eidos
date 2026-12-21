<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosavePayload;
use Eidos\Forms\Drivers\Autosave\CacheAutosaveDriver;
use Eidos\Forms\Drivers\Autosave\DatabaseAutosaveDriver;
use Eidos\Forms\Drivers\Draft\CacheDraftDriver;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Drivers\Draft\SessionDraftDriver;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Persistence\IdempotencyStore;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Eidos\Forms\Tests\Fixtures\Forms\EncryptedDraftForm;
use Eidos\Forms\Tests\Fixtures\Forms\UploadForm;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

final class MtSecHeaderResolver implements TenantResolverContract
{
    public function resolve(?Request $request = null): int|string|null
    {
        if ($request === null || ! $request->headers->has('X-Tenant-ID')) {
            return null;
        }

        $header = $request->header('X-Tenant-ID');

        return is_string($header) ? $header : null;
    }
}

final class MtSecNullCustomResolver implements TenantResolverContract
{
    public function resolve(?Request $request = null): int|string|null
    {
        return null;
    }
}

final class MtSecOptionProvider implements OptionProviderContract
{
    /** @var list<array{method: string, tenantId: int|string|null}> */
    public static array $calls = [];

    public function search(OptionQuery $query): OptionCollection
    {
        $tenant = $query->context?->tenantId;
        self::$calls[] = ['method' => 'search', 'tenantId' => $tenant];

        $items = match ($tenant) {
            'tenant-a' => [new OptionItem('a-1', 'SECRET-OPT-A')],
            'tenant-b' => [new OptionItem('b-1', 'SECRET-OPT-B')],
            default => [new OptionItem('global-1', 'SECRET-OPT-GLOBAL')],
        };

        return new OptionCollection(
            items: $items,
            currentPage: 1,
            perPage: 20,
            hasMore: false,
            total: count($items),
        );
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        self::$calls[] = ['method' => 'resolveSelected', 'tenantId' => $context->tenantId];

        return array_values(array_map(
            static fn (int|string $value): OptionItem => new OptionItem($value, "SECRET-SEL-{$context->tenantId}:{$value}"),
            $values,
        ));
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        self::$calls[] = ['method' => 'validateValues', 'tenantId' => $context->tenantId];

        $allowed = match ($context->tenantId) {
            'tenant-a' => ['a-1'],
            'tenant-b' => ['b-1'],
            default => ['global-1'],
        };

        foreach ($values as $value) {
            if (! in_array((string) $value, $allowed, true)) {
                return false;
            }
        }

        return true;
    }
}

final class MtSecOptionsForm extends AbstractForm
{
    public function id(): string
    {
        return 'mt-sec-options';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/_test-mt-sec/options-submit', 'POST');
    }

    public function schema(): array
    {
        return [
            Select::make('item_id')
                ->remoteOptions(MtSecOptionProvider::class)
                ->required(),
            TextInput::make('note')->label('Note'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class MtSecEncryptedSubmitForm extends AbstractForm
{
    protected int $version = 2;

    /** @var list<array{tenantId: int|string|null, data: mixed}> */
    public static array $handled = [];

    public function id(): string
    {
        return 'mt-sec-submit';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/_test-mt-sec/submit', 'POST')
            ->drafts(enabled: true, driver: 'database', ttlDays: 30, purgeOnSubmit: true)
            ->autosave(enabled: true, driver: 'database', ttlHours: 72, purgeOnSubmit: true)
            ->idempotency(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full Name')->required(),
            TextInput::make('tax_id')->label('Tax ID')->encrypted(),
            PasswordInput::make('password')->label('Password'),
            Group::make('secret_group')->prefix('secret')->schema([
                TextInput::make('ssn')->label('SSN')->encrypted(),
            ]),
            Repeater::make('credentials')->schema([
                TextInput::make('service')->label('Service'),
                TextInput::make('api_key')->label('API Key')->encrypted(),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        $tenantId = app(TenantContext::class)->resolve(request(), enforceStrict: false);
        self::$handled[] = ['tenantId' => $tenantId, 'data' => $data];

        return [
            'handled' => true,
            'seq' => count(self::$handled),
            'tenantId' => $tenantId,
            'full_name' => is_array($data) ? ($data['full_name'] ?? null) : null,
        ];
    }
}

function mtSecUser(string $prefix = 'mtsec'): TestUser
{
    return TestUser::query()->create([
        'name' => 'Matrix User',
        'email' => uniqid($prefix, true).'@test.local',
    ]);
}

/**
 * @param  array<string, mixed>  $payload
 */
function mtSecRequest(
    ?TestUser $user,
    ?string $tenantId = null,
    string $sessionId = 'mtsec00000000000000000000000000000000001',
    string $uri = '/encrypted-draft',
    string $method = 'GET',
    array $payload = [],
    string $ip = '203.0.113.10',
): Request {
    $request = Request::create($uri, $method, $payload, [], [], ['REMOTE_ADDR' => $ip]);
    $session = new Store('test', new ArraySessionHandler(120), $sessionId);
    $session->start();
    $request->setLaravelSession($session);

    if ($user !== null) {
        $request->setUserResolver(static fn (): TestUser => $user);
    }

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-ID', $tenantId);
    }

    return $request;
}

function mtSecIssueSubmitToken(TestUser $user, int|string|null $tenantId, string $idempotencyKey): string
{
    $now = Carbon::now()->getTimestamp();

    return ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: MtSecEncryptedSubmitForm::class,
        formId: 'mt-sec-submit',
        version: 2,
        subjectType: null,
        subjectId: null,
        tenantId: $tenantId,
        ownerKey: "user:{$user->id}",
        idempotencyKey: $idempotencyKey,
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now,
        expiresAt: $now + 3600,
        meta: [],
    ));
}

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    Cache::flush();
    MtSecOptionProvider::$calls = [];
    MtSecEncryptedSubmitForm::$handled = [];
    UploadForm::$shouldThrowInHandle = false;
    UploadForm::$lastHandledData = null;

    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
    config()->set('form-builder.tenancy.allow_stateless_signed_previews', false);
    FormBuilder::resolveTenantUsing(null);

    Route::middleware(['web'])->post('/_test-mt-sec/submit', static function (Request $request) {
        return response()->json(MtSecEncryptedSubmitForm::make()->submit($request));
    });
});

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
    config()->set('form-builder.tenancy.allow_stateless_signed_previews', false);
});

it('rejects cross-tenant token replay across all 7 endpoints without leaking data or mutating target tenant state', function (): void {
    config()->set('form-builder.tenancy.resolver', MtSecHeaderResolver::class);

    $user = mtSecUser('replay7');
    $ownerKey = "user:{$user->id}";

    // Issue Tenant A tokens for every form under test.
    $reqA = mtSecRequest($user, 'tenant-a');
    $schemaTokenA = FormBuilder::schemaToken(EncryptedDraftForm::class, null, $reqA);
    $draftTokenA = EncryptedDraftForm::make()->toInertiaProps($reqA)['contextToken'];
    $optionsTokenA = MtSecOptionsForm::make()->toInertiaProps(mtSecRequest($user, 'tenant-a', uri: '/mt-sec-options'))['contextToken'];
    $uploadTokenA = UploadForm::make()->toInertiaProps(mtSecRequest($user, 'tenant-a', uri: '/upload-form'))['contextToken'];
    $submitTokenA = MtSecEncryptedSubmitForm::make()->toInertiaProps(mtSecRequest($user, 'tenant-a', uri: '/_test-mt-sec/submit'))['contextToken'];

    // Seed real Tenant B state across drafts, autosaves, submit form, and temp uploads.
    $draftTokenB = EncryptedDraftForm::make()->toInertiaProps(mtSecRequest($user, 'tenant-b'))['contextToken'];
    $uploadTokenB = UploadForm::make()->toInertiaProps(mtSecRequest($user, 'tenant-b', uri: '/upload-form'))['contextToken'];
    $submitTokenB = MtSecEncryptedSubmitForm::make()->toInertiaProps(mtSecRequest($user, 'tenant-b', uri: '/_test-mt-sec/submit'))['contextToken'];

    $createdDraftB = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $draftTokenB)
        ->postJson('/_form-builder/encrypted-draft/drafts', [
            'label' => 'SECRET-DRAFT-B-LABEL',
            'values' => ['full_name' => 'SECRET-DRAFT-B-NAME', 'tax_id' => 'SECRET-DRAFT-B-TAX'],
        ])
        ->assertCreated();
    $draftIdB = (string) $createdDraftB->json('draft.id');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $draftTokenB)
        ->postJson('/_form-builder/encrypted-draft/autosave', [
            'values' => ['full_name' => 'SECRET-AUTO-B-NAME', 'tax_id' => 'SECRET-AUTO-B-TAX'],
        ])
        ->assertOk();

    $submitDraftB = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $submitTokenB)
        ->postJson('/_form-builder/mt-sec-submit/drafts', [
            'label' => 'SECRET-SUBMIT-DRAFT-B',
            'values' => ['full_name' => 'SECRET-SUBMIT-B'],
        ])
        ->assertCreated();
    $submitDraftIdB = (string) $submitDraftB->json('draft.id');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $submitTokenB)
        ->postJson('/_form-builder/mt-sec-submit/autosave', [
            'values' => ['full_name' => 'SECRET-SUBMIT-AUTO-B'],
        ])
        ->assertOk();

    $uploadRespB = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $uploadTokenB)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('secret-b.txt', 'SECRET-FILE-B'),
        ])
        ->assertCreated();
    $fileTokenB = (string) $uploadRespB->json('token');

    $segmentB = TenantContext::pathSegment('tenant-b');
    $draftCountBefore = DB::table('form_drafts')->count();
    $autosaveSnapshotBefore = DB::table('form_autosaves')->orderBy('id')->get()->toJson();
    $uploadFilesBefore = Storage::disk('local')->allFiles("form-builder/tmp/{$segmentB}");
    expect($uploadFilesBefore)->toHaveCount(2);

    MtSecOptionProvider::$calls = [];
    MtSecEncryptedSubmitForm::$handled = [];

    // 1. /schema (both schema_load token and form token)
    foreach ([$schemaTokenA, $draftTokenA] as $token) {
        $resp = $this->actingAs($user)
            ->withHeader('X-Tenant-ID', 'tenant-b')
            ->withHeader('X-Form-Context-Token', $token)
            ->getJson('/_form-builder/encrypted-draft/schema')
            ->assertForbidden()
            ->assertJsonPath('error', 'invalid_context_token');
        expect($resp->getContent())->not->toContain('SECRET-DRAFT-B')->not->toContain('SECRET-AUTO-B');
    }

    // 2. /validate (header token, JSON contextToken, and JSON _contextToken)
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $draftTokenA)
        ->postJson('/_form-builder/encrypted-draft/validate', ['full_name' => 'Attacker'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    foreach (['contextToken', '_contextToken'] as $bodyKey) {
        $this->actingAs($user)
            ->withHeader('X-Tenant-ID', 'tenant-b')
            ->postJson('/_form-builder/encrypted-draft/validate', [
                $bodyKey => $draftTokenA,
                'full_name' => 'Attacker',
            ])
            ->assertForbidden()
            ->assertJsonPath('error', 'invalid_context_token');
    }

    // 3. /options
    $optResp = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $optionsTokenA)
        ->postJson('/_form-builder/mt-sec-options/fields/item_id/options', ['selected' => ['b-1']])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');
    expect($optResp->getContent())->not->toContain('SECRET-OPT-B')->not->toContain('SECRET-SEL-tenant-b');
    expect(MtSecOptionProvider::$calls)->toBe([]);

    // 4. /drafts (index, store colliding on draftIdB, show, destroy)
    $indexResp = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $draftTokenA)
        ->getJson('/_form-builder/encrypted-draft/drafts')
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');
    expect($indexResp->getContent())->not->toContain('SECRET-DRAFT-B')->not->toContain($draftIdB);

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $draftTokenA)
        ->postJson('/_form-builder/encrypted-draft/drafts', [
            'draftId' => $draftIdB,
            'label' => 'OVERWRITE-ATTEMPT',
            'values' => ['full_name' => 'PWNED'],
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    $showResp = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $draftTokenA)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftIdB}")
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');
    expect($showResp->getContent())->not->toContain('SECRET-DRAFT-B');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $draftTokenA)
        ->deleteJson("/_form-builder/encrypted-draft/drafts/{$draftIdB}")
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // 5. /autosave (store and destroy)
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $draftTokenA)
        ->postJson('/_form-builder/encrypted-draft/autosave', [
            'values' => ['full_name' => 'OVERWRITE-AUTO'],
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $draftTokenA)
        ->deleteJson('/_form-builder/encrypted-draft/autosave')
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // 6. /uploads/temp (store and destroy)
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $uploadTokenA)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('evil.txt', 'ATTACKER-FILE'),
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $uploadTokenA)
        ->deleteJson("/_form-builder/upload-form/uploads/temp/{$fileTokenB}")
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    // 7. Submit endpoint (HTTP JSON route AND direct AbstractForm::submit())
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $submitTokenA)
        ->postJson('/_test-mt-sec/submit', ['full_name' => 'Attacker Submit'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    $directSubmitReq = mtSecRequest($user, 'tenant-b', uri: '/_test-mt-sec/submit', method: 'POST', payload: ['full_name' => 'Direct Attacker']);
    $directSubmitReq->headers->set('X-Form-Context-Token', $submitTokenA);
    expect(static fn () => MtSecEncryptedSubmitForm::make()->submit($directSubmitReq))
        ->toThrow(InvalidContextTokenException::class);

    // Assert zero mutation across every Tenant B store.
    expect(MtSecEncryptedSubmitForm::$handled)->toBe([]);
    expect(DB::table('form_drafts')->count())->toBe($draftCountBefore);
    expect(DB::table('form_autosaves')->orderBy('id')->get()->toJson())->toBe($autosaveSnapshotBefore);
    expect(Storage::disk('local')->allFiles("form-builder/tmp/{$segmentB}"))->toBe($uploadFilesBefore);
    expect(Storage::disk('local')->allFiles('form-builder/tmp/'.TenantContext::pathSegment('tenant-a')))->toBe([]);

    // Confirm Tenant B's own draft/autosave/upload remain intact and readable.
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $draftTokenB)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftIdB}")
        ->assertOk()
        ->assertJsonPath('draft.values.full_name', 'SECRET-DRAFT-B-NAME')
        ->assertJsonPath('draft.values.tax_id', 'SECRET-DRAFT-B-TAX');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $submitTokenB)
        ->getJson("/_form-builder/mt-sec-submit/drafts/{$submitDraftIdB}")
        ->assertOk()
        ->assertJsonPath('draft.values.full_name', 'SECRET-SUBMIT-B');

    expect(app(TempUploadStore::class)->find($fileTokenB, $ownerKey, 'upload-form', 'tenant-b')['originalName'])
        ->toBe('secret-b.txt');
});

it('rejects context tokens across mismatched tenant directions including case, null, and leading zeros', function (string|int|null $tokenTenant, ?string $requestTenant): void {
    config()->set('form-builder.tenancy.resolver', MtSecHeaderResolver::class);

    $user = mtSecUser('dir');
    $token = mtSecIssueSubmitToken($user, $tokenTenant, (string) Str::uuid());

    $request = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token);

    if ($requestTenant !== null) {
        $request = $request->withHeader('X-Tenant-ID', $requestTenant);
    } else {
        $request = $request->withoutHeader('X-Tenant-ID');
    }

    $request->postJson('/_test-mt-sec/submit', ['full_name' => 'Cross Direction'])
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_context_token');

    expect(MtSecEncryptedSubmitForm::$handled)->toBe([]);
})->with([
    'tenant-a token on tenant-b' => ['tenant-a', 'tenant-b'],
    'tenant-b token on tenant-a' => ['tenant-b', 'tenant-a'],
    'tenant-a token on null' => ['tenant-a', null],
    'null token on tenant-a' => [null, 'tenant-a'],
    'int 42 token on string 042' => [42, '042'],
    'lowercase token on uppercase tenant' => ['tenant-a', 'tenant-A'],
]);

it('enforces TempUploadController::preview() strict 404 without existence oracle and stateless 200 only when tenant is null', function (): void {
    config()->set('form-builder.tenancy.resolver', MtSecHeaderResolver::class);

    $user = mtSecUser('prev');
    $uploadTokenA = UploadForm::make()->toInertiaProps(mtSecRequest($user, 'tenant-a', uri: '/upload-form'))['contextToken'];
    $uploadTokenNull = UploadForm::make()->toInertiaProps(mtSecRequest($user, null, uri: '/upload-form'))['contextToken'];

    $respA = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $uploadTokenA)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('secret-preview-a.txt', 'TOP-SECRET-A-BYTES'),
        ])
        ->assertCreated();

    $fileTokenA = (string) $respA->json('token');
    $previewUrlA = (string) $respA->json('previewUrl');
    $segmentA = TenantContext::pathSegment('tenant-a');
    $segmentB = TenantContext::pathSegment('tenant-b');
    expect($segmentA)->not->toBeNull();
    expect($segmentB)->not->toBeNull();

    // Validly signed URL for a nonexistent UUID under tenant-a to verify identical 404 (no existence oracle).
    $nonexistentPreviewUrl = URL::temporarySignedRoute(
        'form-builder.uploads.preview',
        Carbon::now()->addMinutes(10),
        ['formKey' => 'upload-form', 'token' => 'tmp_00000000-0000-4000-8000-000000000000', 'ts' => $segmentA],
    );

    // Also upload a single-tenant (null) file (flat path, no `ts`).
    $respNull = $this->withoutHeader('X-Tenant-ID')
        ->actingAs($user)
        ->withHeader('X-Form-Context-Token', $uploadTokenNull)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('flat-null.txt', 'SINGLE-TENANT-BYTES'),
        ])
        ->assertCreated();
    $previewUrlNull = (string) $respNull->json('previewUrl');
    expect($previewUrlNull)->not->toContain('ts=');

    // Default mode (allow_stateless_signed_previews = false, strict = false):
    $okA = $this->withHeader('X-Tenant-ID', 'tenant-a')->get($previewUrlA)->assertOk();
    expect($okA->streamedContent())->toBe('TOP-SECRET-A-BYTES');

    $nonexistent404 = $this->withHeader('X-Tenant-ID', 'tenant-a')->get($nonexistentPreviewUrl)->assertNotFound();
    $mismatch404 = $this->withHeader('X-Tenant-ID', 'tenant-b')->get($previewUrlA)->assertNotFound();
    $null404 = $this->withoutHeader('X-Tenant-ID')->get($previewUrlA)->assertNotFound();

    // No existence oracle: mismatch and null responses match nonexistent-token 404 byte-for-byte.
    expect($mismatch404->getContent())->toBe($nonexistent404->getContent());
    expect($null404->getContent())->toBe($nonexistent404->getContent());
    expect($mismatch404->json('error'))->toBe('upload_not_found');

    // Leading-zero mismatch ('42' vs '042') also returns 404.
    $uploadToken42 = UploadForm::make()->toInertiaProps(mtSecRequest($user, '42', uri: '/upload-form'))['contextToken'];
    $resp42 = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', '42')
        ->withHeader('X-Form-Context-Token', $uploadToken42)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('t42.txt', 'FORTY-TWO'),
        ])
        ->assertCreated();
    $this->withHeader('X-Tenant-ID', '042')->get((string) $resp42->json('previewUrl'))->assertNotFound();

    // Tampered `ts` query parameter fails signature verification (403).
    $tamperedUrl = str_replace((string) $segmentA, (string) $segmentB, $previewUrlA);
    $this->withHeader('X-Tenant-ID', 'tenant-b')->get($tamperedUrl)->assertForbidden();

    // Validly re-signed URL with mismatched `ts=segmentB` pointing to Tenant A's token still returns 404.
    $resignedWrongSegmentUrl = URL::temporarySignedRoute(
        'form-builder.uploads.preview',
        Carbon::now()->addMinutes(10),
        ['formKey' => 'upload-form', 'token' => $fileTokenA, 'ts' => $segmentB],
    );
    $this->withHeader('X-Tenant-ID', 'tenant-b')->get($resignedWrongSegmentUrl)->assertNotFound();

    // Strict mode + allow_stateless_signed_previews = false: missing tenant returns 403 invalid_tenant_context.
    config()->set('form-builder.tenancy.strict', true);
    $this->withoutHeader('X-Tenant-ID')
        ->get($previewUrlA)
        ->assertForbidden()
        ->assertJsonPath('error', 'invalid_tenant_context');
    $this->withHeader('X-Tenant-ID', 'tenant-b')->get($previewUrlA)->assertNotFound();

    // Opt-in stateless mode (allow_stateless_signed_previews = true): works ONLY when resolved tenant is null.
    config()->set('form-builder.tenancy.allow_stateless_signed_previews', true);
    foreach ([false, true] as $strictFlag) {
        config()->set('form-builder.tenancy.strict', $strictFlag);

        $statelessOk = $this->withoutHeader('X-Tenant-ID')->get($previewUrlA)->assertOk();
        expect($statelessOk->streamedContent())->toBe('TOP-SECRET-A-BYTES');

        // Matching non-null tenant -> 200.
        $this->withHeader('X-Tenant-ID', 'tenant-a')->get($previewUrlA)->assertOk();

        // Non-null mismatch -> STILL 404 even when stateless previews are enabled!
        $this->withHeader('X-Tenant-ID', 'tenant-b')->get($previewUrlA)->assertNotFound();

        // Re-signed URL with wrong segment remains 404 even when resolved tenant is null.
        $this->withoutHeader('X-Tenant-ID')->get($resignedWrongSegmentUrl)->assertNotFound();

        // Invalid non-null tenant header -> 403 invalid_tenant_context.
        $this->withHeader('X-Tenant-ID', str_repeat('z', 65))
            ->get($previewUrlA)
            ->assertForbidden()
            ->assertJsonPath('error', 'invalid_tenant_context');
    }

    // Single-tenant upload preview (no `ts`) succeeds for null, fails 404 for non-null tenant even in stateless mode.
    config()->set('form-builder.tenancy.strict', false);
    $nullOk = $this->withoutHeader('X-Tenant-ID')->get($previewUrlNull)->assertOk();
    expect($nullOk->streamedContent())->toBe('SINGLE-TENANT-BYTES');
    $this->withHeader('X-Tenant-ID', 'tenant-b')->get($previewUrlNull)->assertNotFound();

    // Sidecar transplant attack: copy Tenant A's file + sidecar (still declaring tenantId='tenant-a') into segmentB.
    $uuid = substr($fileTokenA, 4);
    $store = app(TempUploadStore::class);
    $srcMetaPath = "form-builder/tmp/{$segmentA}/{$uuid}.meta.json";
    $srcMeta = json_decode((string) Storage::disk('local')->get($srcMetaPath), true, 512, JSON_THROW_ON_ERROR);
    $srcFilePath = (string) $srcMeta['storedPath'];
    $ext = pathinfo($srcFilePath, PATHINFO_EXTENSION);
    $dstFilePath = "form-builder/tmp/{$segmentB}/{$uuid}.{$ext}";
    $dstMetaPath = "form-builder/tmp/{$segmentB}/{$uuid}.meta.json";

    Storage::disk('local')->put($dstFilePath, (string) Storage::disk('local')->get($srcFilePath));
    $srcMeta['storedPath'] = $dstFilePath;
    Storage::disk('local')->put($dstMetaPath, json_encode($srcMeta, JSON_THROW_ON_ERROR));

    expect(static fn () => $store->findForPreview($fileTokenA, 'upload-form', null, $segmentB, true))
        ->toThrow(InvalidUploadTokenException::class);

    // Path traversal / malformed segments rejected cleanly.
    foreach (['../'.$segmentA, 't_short', 'tenant-a'] as $badSegment) {
        expect(static fn () => $store->findForPreview($fileTokenA, 'upload-form', null, $badSegment, true))
            ->toThrow(InvalidUploadTokenException::class);
    }
});

it('fails closed to null when encrypted draft or autosave field ciphertexts are copied across tenants', function (): void {
    config()->set('form-builder.tenancy.resolver', MtSecHeaderResolver::class);

    $user = mtSecUser('cipher');
    $tokenA = EncryptedDraftForm::make()->toInertiaProps(mtSecRequest($user, 'tenant-a'))['contextToken'];
    $tokenB = EncryptedDraftForm::make()->toInertiaProps(mtSecRequest($user, 'tenant-b'))['contextToken'];
    $tokenNull = EncryptedDraftForm::make()->toInertiaProps(mtSecRequest($user, null))['contextToken'];

    $secretPayloadA = [
        'full_name' => 'Alice A',
        'tax_id' => 'SECRET-TAX-A',
        'secret' => ['ssn' => 'SECRET-SSN-A'],
        'credentials' => [['service' => 'svc-a', 'api_key' => 'SECRET-KEY-A']],
    ];
    $secretPayloadB = [
        'full_name' => 'Bob B',
        'tax_id' => 'SECRET-TAX-B',
        'secret' => ['ssn' => 'SECRET-SSN-B'],
        'credentials' => [['service' => 'svc-b', 'api_key' => 'SECRET-KEY-B']],
    ];
    $secretPayloadNull = [
        'full_name' => 'Global User',
        'tax_id' => 'SECRET-TAX-NULL',
        'secret' => ['ssn' => 'SECRET-SSN-NULL'],
        'credentials' => [['service' => 'svc-null', 'api_key' => 'SECRET-KEY-NULL']],
    ];

    // Seed drafts & autosaves for tenant-a, tenant-b, and null.
    $draftIdA = (string) $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->postJson('/_form-builder/encrypted-draft/drafts', ['values' => $secretPayloadA])
        ->assertCreated()
        ->json('draft.id');

    $draftIdB = (string) $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->postJson('/_form-builder/encrypted-draft/drafts', ['values' => $secretPayloadB])
        ->assertCreated()
        ->json('draft.id');

    $draftIdNull = (string) $this->withoutHeader('X-Tenant-ID')
        ->actingAs($user)
        ->withHeader('X-Form-Context-Token', $tokenNull)
        ->postJson('/_form-builder/encrypted-draft/drafts', ['values' => $secretPayloadNull])
        ->assertCreated()
        ->json('draft.id');

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->postJson('/_form-builder/encrypted-draft/autosave', ['values' => $secretPayloadA])
        ->assertOk();

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->postJson('/_form-builder/encrypted-draft/autosave', ['values' => $secretPayloadB])
        ->assertOk();

    $this->withoutHeader('X-Tenant-ID')
        ->actingAs($user)
        ->withHeader('X-Form-Context-Token', $tokenNull)
        ->postJson('/_form-builder/encrypted-draft/autosave', ['values' => $secretPayloadNull])
        ->assertOk();

    // Verify encrypted markers are stored (not plaintext) and copy Tenant A's ciphertexts into Tenant B's draft & autosave rows.
    $rawDraftA = json_decode((string) DB::table('form_drafts')->where('id', $draftIdA)->value('payload'), true, 512, JSON_THROW_ON_ERROR);
    $rawDraftB = json_decode((string) DB::table('form_drafts')->where('id', $draftIdB)->value('payload'), true, 512, JSON_THROW_ON_ERROR);
    $rawDraftNull = json_decode((string) DB::table('form_drafts')->where('id', $draftIdNull)->value('payload'), true, 512, JSON_THROW_ON_ERROR);

    expect(FieldEncryption::isEncrypted($rawDraftA['tax_id']))->toBeTrue();
    expect(FieldEncryption::isEncrypted($rawDraftA['secret']['ssn']))->toBeTrue();
    expect(FieldEncryption::isEncrypted($rawDraftA['credentials'][0]['api_key']))->toBeTrue();

    $rawDraftB['tax_id'] = $rawDraftA['tax_id'];
    $rawDraftB['secret']['ssn'] = $rawDraftA['secret']['ssn'];
    $rawDraftB['credentials'][0]['api_key'] = $rawDraftA['credentials'][0]['api_key'];
    DB::table('form_drafts')->where('id', $draftIdB)->update([
        'payload' => json_encode($rawDraftB, JSON_THROW_ON_ERROR),
    ]);

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftIdB}")
        ->assertOk()
        ->assertJsonPath('draft.values.full_name', 'Bob B')
        ->assertJsonPath('draft.values.credentials.0.service', 'svc-b')
        ->assertJsonPath('draft.values.tax_id', null)
        ->assertJsonPath('draft.values.secret.ssn', null)
        ->assertJsonPath('draft.values.credentials.0.api_key', null);

    // Autosave cross-tenant ciphertext copy (top-level, grouped, and repeater fields).
    $scopeA = ScopeHash::make('tenant-a', 'encrypted-draft', "user:{$user->id}", null);
    $scopeB = ScopeHash::make('tenant-b', 'encrypted-draft', "user:{$user->id}", null);
    $scopeNull = ScopeHash::make(null, 'encrypted-draft', "user:{$user->id}", null);

    $rawAutoA = json_decode((string) DB::table('form_autosaves')->where('scope_hash', $scopeA)->value('payload'), true, 512, JSON_THROW_ON_ERROR);
    $rawAutoB = json_decode((string) DB::table('form_autosaves')->where('scope_hash', $scopeB)->value('payload'), true, 512, JSON_THROW_ON_ERROR);
    $rawAutoNull = json_decode((string) DB::table('form_autosaves')->where('scope_hash', $scopeNull)->value('payload'), true, 512, JSON_THROW_ON_ERROR);

    $rawAutoB['tax_id'] = $rawAutoA['tax_id'];
    $rawAutoB['secret']['ssn'] = $rawAutoA['secret']['ssn'];
    $rawAutoB['credentials'][0]['api_key'] = $rawAutoA['credentials'][0]['api_key'];
    DB::table('form_autosaves')->where('scope_hash', $scopeB)->update([
        'payload' => json_encode($rawAutoB, JSON_THROW_ON_ERROR),
    ]);

    $schemaTokenB = FormBuilder::schemaToken(EncryptedDraftForm::class, null, mtSecRequest($user, 'tenant-b'));
    $schemaRespB = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $schemaTokenB)
        ->getJson('/_form-builder/encrypted-draft/schema')
        ->assertOk()
        ->assertJsonPath('autosave.pendingRestore.values.full_name', 'Bob B')
        ->assertJsonPath('autosave.pendingRestore.values.credentials.0.service', 'svc-b')
        ->assertJsonPath('autosave.pendingRestore.values.tax_id', null)
        ->assertJsonPath('autosave.pendingRestore.values.secret.ssn', null)
        ->assertJsonPath('autosave.pendingRestore.values.credentials.0.api_key', null);
    expect($schemaRespB->getContent())->not->toContain('SECRET-TAX-A')->not->toContain('SECRET-SSN-A')->not->toContain('SECRET-KEY-A');

    // Cross-boundary single-tenant <-> tenant copy (both drafts and autosaves).
    $rawDraftB['tax_id'] = $rawDraftNull['tax_id'];
    DB::table('form_drafts')->where('id', $draftIdB)->update(['payload' => json_encode($rawDraftB, JSON_THROW_ON_ERROR)]);
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftIdB}")
        ->assertOk()
        ->assertJsonPath('draft.values.tax_id', null);

    $rawDraftNull['tax_id'] = $rawDraftA['tax_id'];
    DB::table('form_drafts')->where('id', $draftIdNull)->update(['payload' => json_encode($rawDraftNull, JSON_THROW_ON_ERROR)]);
    $this->withoutHeader('X-Tenant-ID')
        ->actingAs($user)
        ->withHeader('X-Form-Context-Token', $tokenNull)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftIdNull}")
        ->assertOk()
        ->assertJsonPath('draft.values.tax_id', null);

    $rawAutoNull['tax_id'] = $rawAutoA['tax_id'];
    DB::table('form_autosaves')->where('scope_hash', $scopeNull)->update(['payload' => json_encode($rawAutoNull, JSON_THROW_ON_ERROR)]);
    $schemaTokenNull = FormBuilder::schemaToken(EncryptedDraftForm::class, null, mtSecRequest($user, null));
    $this->withoutHeader('X-Tenant-ID')
        ->actingAs($user)
        ->withHeader('X-Form-Context-Token', $schemaTokenNull)
        ->getJson('/_form-builder/encrypted-draft/schema')
        ->assertOk()
        ->assertJsonPath('autosave.pendingRestore.values.full_name', 'Global User')
        ->assertJsonPath('autosave.pendingRestore.values.tax_id', null);

    // Submitting Tenant A's raw __fb_enc envelope in Tenant B's POST /drafts or /autosave strips the marker before storage.
    $injectedDraftId = (string) $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->postJson('/_form-builder/encrypted-draft/drafts', [
            'values' => ['full_name' => 'Injected', 'tax_id' => $rawDraftA['tax_id']],
        ])
        ->assertCreated()
        ->json('draft.id');
    $storedInjectedDraft = (string) DB::table('form_drafts')->where('id', $injectedDraftId)->value('payload');
    expect($storedInjectedDraft)->not->toContain($rawDraftA['tax_id'][FieldEncryption::MARKER_KEY]);

    // Direct FieldEncryption::scopeContext() fail-closed checks.
    $directCipherA = FieldEncryption::encryptValue('RAW-SECRET-A', FieldEncryption::scopeContext($scopeA));
    expect(FieldEncryption::decryptValue($directCipherA, FieldEncryption::scopeContext($scopeA)))->toBe('RAW-SECRET-A');
    expect(FieldEncryption::decryptValue($directCipherA, FieldEncryption::scopeContext($scopeB)))->toBeNull();
    expect(FieldEncryption::decryptValue($directCipherA, FieldEncryption::scopeContext($scopeNull)))->toBeNull();
    expect(FieldEncryption::decryptValue($directCipherA, null))->toBeNull();
});

it('isolates IdempotencyStore callbacks, replays, and cache keys per tenant for identical keys', function (): void {
    $store = app(IdempotencyStore::class);
    $key = 'shared-idem-key';
    $counts = ['a' => 0, 'b' => 0, 'null' => 0, '42' => 0, '042' => 0];

    // First call per tenant executes each callback independently.
    expect($store->remember($key, static function () use (&$counts): string {
        $counts['a']++;

        return 'resp-a';
    }, 60, 'tenant-a'))->toBe('resp-a');

    expect($store->remember($key, static function () use (&$counts): string {
        $counts['b']++;

        return 'resp-b';
    }, 60, 'tenant-b'))->toBe('resp-b');

    expect($store->remember($key, static function () use (&$counts): string {
        $counts['null']++;

        return 'resp-null';
    }, 60, null))->toBe('resp-null');

    expect($counts['a'])->toBe(1);
    expect($counts['b'])->toBe(1);
    expect($counts['null'])->toBe(1);

    // Replays stay strictly per-tenant without re-executing callbacks.
    expect($store->remember($key, static function () use (&$counts): string {
        $counts['a']++;

        return 'should-not-run-a';
    }, 60, 'tenant-a'))->toBe('resp-a');

    expect($store->remember($key, static function () use (&$counts): string {
        $counts['b']++;

        return 'should-not-run-b';
    }, 60, 'tenant-b'))->toBe('resp-b');

    expect($store->remember($key, static function () use (&$counts): string {
        $counts['null']++;

        return 'should-not-run-null';
    }, 60, null))->toBe('resp-null');

    // Whitespace / empty string normalize to single-tenant; trimmed tenant-a hits tenant-a; int 42 === '42' !== '042'.
    expect($store->remember($key, static fn (): string => 'never', 60, ''))->toBe('resp-null');
    expect($store->remember($key, static fn (): string => 'never', 60, '   '))->toBe('resp-null');
    expect($store->remember($key, static fn (): string => 'never', 60, '  tenant-a  '))->toBe('resp-a');

    expect($store->remember($key, static function () use (&$counts): string {
        $counts['42']++;

        return 'resp-42';
    }, 60, 42))->toBe('resp-42');
    expect($store->remember($key, static function () use (&$counts): string {
        $counts['42']++;

        return 'never-42';
    }, 60, '42'))->toBe('resp-42');
    expect($store->remember($key, static function () use (&$counts): string {
        $counts['042']++;

        return 'resp-042';
    }, 60, '042'))->toBe('resp-042');

    expect($counts)->toBe(['a' => 1, 'b' => 1, 'null' => 1, '42' => 1, '042' => 1]);

    // Verify exact hashed tenant cache key prefixes vs flat Phase 1 null key.
    expect(Cache::get("fb:idem:{$key}:result"))->toBe('resp-null');
    expect(Cache::get("fb:idem:80a707af7dc77ee1228f9127:{$key}:result"))->toBe('resp-a');
    expect(Cache::get("fb:idem:df6b6a5f230ea55af66fbc13:{$key}:result"))->toBe('resp-b');

    // Invalid tenant identifiers throw before running the callback.
    $invoked = false;
    foreach ([str_repeat('x', 65), "bad\x00tenant"] as $badTenant) {
        expect(static function () use ($store, $key, $badTenant, &$invoked): void {
            $store->remember($key, static function () use (&$invoked): string {
                $invoked = true;

                return 'boom';
            }, 60, $badTenant);
        })->toThrow(InvalidTenantContextException::class);
    }
    expect($invoked)->toBeFalse();

    // End-to-end AbstractForm::submit() with identical idempotencyKey UUID across Tenant A and Tenant B.
    config()->set('form-builder.tenancy.resolver', MtSecHeaderResolver::class);
    $user = mtSecUser('idem-submit');
    $sharedUuid = (string) Str::uuid();
    $submitTokenA = mtSecIssueSubmitToken($user, 'tenant-a', $sharedUuid);
    $submitTokenB = mtSecIssueSubmitToken($user, 'tenant-b', $sharedUuid);

    $submitA1 = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $submitTokenA)
        ->postJson('/_test-mt-sec/submit', ['full_name' => 'Alpha'])
        ->assertOk()
        ->assertJsonPath('tenantId', 'tenant-a')
        ->assertJsonPath('seq', 1);

    $submitB1 = $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $submitTokenB)
        ->postJson('/_test-mt-sec/submit', ['full_name' => 'Beta'])
        ->assertOk()
        ->assertJsonPath('tenantId', 'tenant-b')
        ->assertJsonPath('seq', 2);

    expect(MtSecEncryptedSubmitForm::$handled)->toHaveCount(2);

    // Replays return each tenant's own response without re-running handle().
    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $submitTokenA)
        ->postJson('/_test-mt-sec/submit', ['full_name' => 'Alpha Retry'])
        ->assertOk()
        ->assertJsonPath('tenantId', 'tenant-a')
        ->assertJsonPath('full_name', 'Alpha')
        ->assertJsonPath('seq', 1);

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $submitTokenB)
        ->postJson('/_test-mt-sec/submit', ['full_name' => 'Beta Retry'])
        ->assertOk()
        ->assertJsonPath('tenantId', 'tenant-b')
        ->assertJsonPath('full_name', 'Beta')
        ->assertJsonPath('seq', 2);

    expect(MtSecEncryptedSubmitForm::$handled)->toHaveCount(2);
    expect($submitA1->json('full_name'))->toBe('Alpha');
    expect($submitB1->json('full_name'))->toBe('Beta');
});

it('isolates rate limiter buckets across tenants sharing the exact same authenticated user ID and IP address', function (): void {
    config()->set('form-builder.tenancy.resolver', MtSecHeaderResolver::class);

    $limiter = app(RateLimiter::class);
    $user = mtSecUser('rl-matrix');
    $sharedIp = '203.0.113.10';

    // All 5 registered buckets produce distinct keys for tenant-a, tenant-b, and null (both auth and guest).
    foreach (['options', 'validate', 'autosave', 'drafts', 'uploads'] as $bucket) {
        $callback = $limiter->limiter("form-builder.{$bucket}");
        expect($callback)->not->toBeNull();

        $authReqA = mtSecRequest($user, 'tenant-a', uri: '/_form-builder/encrypted-draft/validate', ip: $sharedIp);
        $authReqB = mtSecRequest($user, 'tenant-b', uri: '/_form-builder/encrypted-draft/validate', ip: $sharedIp);
        $authReqNull = mtSecRequest($user, null, uri: '/_form-builder/encrypted-draft/validate', ip: $sharedIp);

        expect($callback($authReqA)->key)->toBe("tenant-a|{$user->id}|global");
        expect($callback($authReqB)->key)->toBe("tenant-b|{$user->id}|global");
        expect($callback($authReqNull)->key)->toBe("{$user->id}|global");

        $guestReqA = mtSecRequest(null, 'tenant-a', uri: '/_form-builder/encrypted-draft/validate', ip: $sharedIp);
        $guestReqB = mtSecRequest(null, 'tenant-b', uri: '/_form-builder/encrypted-draft/validate', ip: $sharedIp);
        $guestReqNull = mtSecRequest(null, null, uri: '/_form-builder/encrypted-draft/validate', ip: $sharedIp);

        expect($callback($guestReqA)->key)->toBe("tenant-a|{$sharedIp}|global");
        expect($callback($guestReqB)->key)->toBe("tenant-b|{$sharedIp}|global");
        expect($callback($guestReqNull)->key)->toBe("{$sharedIp}|global");
    }

    // Live HTTP exhaustion on `validate` (default 60/min) for Tenant A with identical user ID and IP address.
    $tokenA = EncryptedDraftForm::make()->toInertiaProps(mtSecRequest($user, 'tenant-a', ip: $sharedIp))['contextToken'];
    $tokenB = EncryptedDraftForm::make()->toInertiaProps(mtSecRequest($user, 'tenant-b', ip: $sharedIp))['contextToken'];
    $tokenNull = EncryptedDraftForm::make()->toInertiaProps(mtSecRequest($user, null, ip: $sharedIp))['contextToken'];

    for ($i = 0; $i < 60; $i++) {
        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => $sharedIp])
            ->withHeader('X-Tenant-ID', 'tenant-a')
            ->withHeader('X-Form-Context-Token', $tokenA)
            ->postJson('/_form-builder/encrypted-draft/validate', ['full_name' => 'Rate Check'])
            ->assertSuccessful();
    }

    // Request 61 for Tenant A is blocked with 429 rate_limited.
    $blockedA = $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => $sharedIp])
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->postJson('/_form-builder/encrypted-draft/validate', ['full_name' => 'Rate Check'])
        ->assertStatus(429)
        ->assertJsonPath('error', 'rate_limited');
    expect($blockedA->headers->has('Retry-After'))->toBeTrue();
    expect($blockedA->headers->get('X-RateLimit-Remaining'))->toBe('0');

    // Exact same authenticated user ID and IP address under Tenant B and null remain unaffected!
    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => $sharedIp])
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->postJson('/_form-builder/encrypted-draft/validate', ['full_name' => 'Tenant B OK'])
        ->assertSuccessful();

    $this->withoutHeader('X-Tenant-ID')
        ->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => $sharedIp])
        ->withHeader('X-Form-Context-Token', $tokenNull)
        ->postJson('/_form-builder/encrypted-draft/validate', ['full_name' => 'Null Tenant OK'])
        ->assertSuccessful();
});

it('isolates guest drafts and autosaves across tenants sharing the exact same session ID', function (): void {
    config()->set('form-builder.tenancy.resolver', MtSecHeaderResolver::class);

    // Laravel Store::isValidId() requires exactly 40 alphanumeric characters.
    $sharedSessionId = 'sharedGuestSessMatrix0000000000000000001';
    $guestReqA = mtSecRequest(null, 'tenant-a', sessionId: $sharedSessionId);
    $guestReqB = mtSecRequest(null, 'tenant-b', sessionId: $sharedSessionId);
    $guestReqNull = mtSecRequest(null, null, sessionId: $sharedSessionId);

    // Same session ID yields the exact same guest ownerKey; isolation MUST come from tenantId.
    expect($guestReqA->session()->getId())->toBe($sharedSessionId);
    expect($guestReqB->session()->getId())->toBe($sharedSessionId);
    expect($guestReqNull->session()->getId())->toBe($sharedSessionId);
    $ownerKeyA = ContextSigner::resolveOwnerKey($guestReqA);
    $ownerKeyB = ContextSigner::resolveOwnerKey($guestReqB);
    $ownerKeyNull = ContextSigner::resolveOwnerKey($guestReqNull);
    expect($ownerKeyA)->toStartWith('guest:')->toBe($ownerKeyB)->toBe($ownerKeyNull);

    $draftKeyA = new DraftKey('encrypted-draft', $ownerKeyA, null, 'tenant-a');
    $draftKeyB = new DraftKey('encrypted-draft', $ownerKeyB, null, 'tenant-b');
    $draftKeyNull = new DraftKey('encrypted-draft', $ownerKeyNull, null, null);
    expect($draftKeyA->scopeHash())->not->toBe($draftKeyB->scopeHash())->not->toBe($draftKeyNull->scopeHash());

    $autoKeyA = new AutosaveKey('encrypted-draft', $ownerKeyA, null, 'tenant-a');
    $autoKeyB = new AutosaveKey('encrypted-draft', $ownerKeyB, null, 'tenant-b');
    $autoKeyNull = new AutosaveKey('encrypted-draft', $ownerKeyNull, null, null);
    expect($autoKeyA->scopeHash())->not->toBe($autoKeyB->scopeHash())->not->toBe($autoKeyNull->scopeHash());

    $scopeA = TenantContext::browserStorageScope('tenant-a');
    $scopeB = TenantContext::browserStorageScope('tenant-b');
    expect($scopeA)->not->toBe($scopeB)->not->toContain('tenant-a');
    expect($scopeB)->not->toContain('tenant-b');
    expect(TenantContext::browserStorageScope(null))->toBeNull();

    // Share the exact same HTTP session ID across guest requests for Tenant A and Tenant B.
    // `withCredentials()` is required so Laravel's json() helpers transmit encrypted session cookies.
    $sessionCookie = (string) config('session.cookie', 'laravel_session');
    $this->withCredentials()->withCookie($sessionCookie, $sharedSessionId);
    $this->app['session']->driver()->setId($sharedSessionId);
    $this->app['session']->driver()->start();

    $tokenA = EncryptedDraftForm::make()->toInertiaProps($guestReqA)['contextToken'];
    $tokenB = EncryptedDraftForm::make()->toInertiaProps($guestReqB)['contextToken'];
    $schemaTokenA = FormBuilder::schemaToken(EncryptedDraftForm::class, null, $guestReqA);
    $schemaTokenB = FormBuilder::schemaToken(EncryptedDraftForm::class, null, $guestReqB);

    // Guest under Tenant A creates draft & autosave.
    $draftIdA = (string) $this->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->postJson('/_form-builder/encrypted-draft/drafts', [
            'label' => 'Guest A Draft',
            'values' => ['full_name' => 'SECRET-GUEST-A', 'tax_id' => 'TAX-GUEST-A'],
        ])
        ->assertCreated()
        ->json('draft.id');
    expect($this->app['session']->driver()->getId())->toBe($sharedSessionId);

    $this->withCookie($sessionCookie, $sharedSessionId)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->postJson('/_form-builder/encrypted-draft/autosave', [
            'values' => ['full_name' => 'AUTO-GUEST-A', 'tax_id' => 'TAX-AUTO-GUEST-A'],
        ])
        ->assertOk();

    // Guest under Tenant B (same session ID!) cannot list, restore, overwrite, or delete Tenant A's draft or autosave.
    $this->withCookie($sessionCookie, $sharedSessionId)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->getJson('/_form-builder/encrypted-draft/drafts')
        ->assertOk()
        ->assertJsonCount(0, 'data');
    expect($this->app['session']->driver()->getId())->toBe($sharedSessionId);

    $this->withCookie($sessionCookie, $sharedSessionId)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftIdA}")
        ->assertNotFound();

    $this->withCookie($sessionCookie, $sharedSessionId)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->deleteJson("/_form-builder/encrypted-draft/drafts/{$draftIdA}")
        ->assertNotFound();

    $draftIdB = (string) $this->withCookie($sessionCookie, $sharedSessionId)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->postJson('/_form-builder/encrypted-draft/drafts', [
            'draftId' => $draftIdA,
            'values' => ['full_name' => 'Guest B Collide'],
        ])
        ->assertCreated()
        ->json('draft.id');
    expect($draftIdB)->not->toBe($draftIdA);

    $this->withCookie($sessionCookie, $sharedSessionId)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $tokenB)
        ->deleteJson('/_form-builder/encrypted-draft/autosave')
        ->assertNoContent();

    $schemaB = $this->withCookie($sessionCookie, $sharedSessionId)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $schemaTokenB)
        ->getJson('/_form-builder/encrypted-draft/schema')
        ->assertOk()
        ->assertJsonPath('autosave.storageScope', $scopeB)
        ->assertJsonPath('autosave.pendingRestore', null)
        ->assertJsonCount(1, 'drafts.availableDrafts');
    expect($schemaB->getContent())->not->toContain('SECRET-GUEST-A')->not->toContain('AUTO-GUEST-A');

    // Guest under Tenant A still restores both its draft and autosave intact.
    $this->withCookie($sessionCookie, $sharedSessionId)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $schemaTokenA)
        ->getJson('/_form-builder/encrypted-draft/schema')
        ->assertOk()
        ->assertJsonPath('autosave.storageScope', $scopeA)
        ->assertJsonPath('autosave.pendingRestore.values.full_name', 'AUTO-GUEST-A')
        ->assertJsonPath('autosave.pendingRestore.values.tax_id', 'TAX-AUTO-GUEST-A')
        ->assertJsonCount(1, 'drafts.availableDrafts');

    $this->withCookie($sessionCookie, $sharedSessionId)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftIdA}")
        ->assertOk()
        ->assertJsonPath('draft.values.full_name', 'SECRET-GUEST-A')
        ->assertJsonPath('draft.values.tax_id', 'TAX-GUEST-A');

    // SessionDraftDriver on the exact same Store instance isolates tenant-a, tenant-b, and null.
    $sharedSession = new Store('guest-mt', new ArraySessionHandler(120), $sharedSessionId);
    $sharedSession->start();
    $sessionDriver = new SessionDraftDriver($sharedSession, 30);

    $sessDraftA = $sessionDriver->save($draftKeyA, new DraftPayload(['full_name' => 'Sess A'], 2));
    expect($sessionDriver->find($draftKeyB, $sessDraftA->id))->toBeNull();
    expect($sessionDriver->find($draftKeyNull, $sessDraftA->id))->toBeNull();
    expect($sessionDriver->list($draftKeyB))->toHaveCount(0);
    $sessionDriver->delete($draftKeyB, $sessDraftA->id);
    expect($sessionDriver->find($draftKeyA, $sessDraftA->id))->not->toBeNull();

    // CacheDraftDriver and CacheAutosaveDriver with identical guest ownerKey isolate tenants.
    /** @var CacheRepository $cacheRepo */
    $cacheRepo = Cache::store();
    $cacheDraftDriver = new CacheDraftDriver($cacheRepo, 30);
    $cacheDraftA = $cacheDraftDriver->save($draftKeyA, new DraftPayload(['full_name' => 'Cache A'], 2));
    expect($cacheDraftDriver->find($draftKeyB, $cacheDraftA->id))->toBeNull();
    expect($cacheDraftDriver->find($draftKeyNull, $cacheDraftA->id))->toBeNull();

    $cacheAutoDriver = new CacheAutosaveDriver($cacheRepo, 72);
    $cacheAutoDriver->save($autoKeyA, new AutosavePayload(['full_name' => 'Cache Auto A'], 2));
    expect($cacheAutoDriver->find($autoKeyB))->toBeNull();
    expect($cacheAutoDriver->find($autoKeyNull))->toBeNull();

    $dbAutoDriver = new DatabaseAutosaveDriver(DB::connection(), 'form_autosaves', 72);
    expect($dbAutoDriver->find($autoKeyA))->not->toBeNull();
    expect($dbAutoDriver->find($autoKeyB))->toBeNull();
});

it('locks Phase 1 single-tenant ScopeHash digests, flat upload paths, and flat keys for backwards compatibility', function (): void {
    // Hardcoded SHA-256 snapshot locks for ScopeHash::make().
    $nullNoSubjectHash = '304db893da932eaac936286ab5fbcfb32d8f3a59030ba3aaed94ee22063576fe';
    $nullWithSubjectHash = '01a76f2f1fea89ec1694aa0fb4fe18fa9eba6d95f0fdeea1de75582ae32bf81b';
    $tenantAHash = 'b1e7effeac69bd9879555f27b617a672de2612455fa4758d8b516786eda8e4cb';
    $tenantBHash = 'ce0788d2d361cbe88a0385bb0d502389e95939126a9bdf0838263d51d7b4c8ba';

    expect(ScopeHash::make(null, 'encrypted-draft', 'user:1', null))->toBe($nullNoSubjectHash);
    expect(ScopeHash::make('', 'encrypted-draft', 'user:1', ''))->toBe($nullNoSubjectHash);
    expect(ScopeHash::make(null, 'encrypted-draft', 'user:1', '42'))->toBe($nullWithSubjectHash);
    expect(ScopeHash::make('tenant-a', 'encrypted-draft', 'user:1', null))->toBe($tenantAHash);
    expect(ScopeHash::make('tenant-b', 'encrypted-draft', 'user:1', null))->toBe($tenantBHash);

    $nullDraftKey = new DraftKey('encrypted-draft', 'user:1', null, null);
    $nullAutoKey = new AutosaveKey('encrypted-draft', 'user:1', null, null);
    expect($nullDraftKey->scopeHash())->toBe($nullNoSubjectHash);
    expect($nullDraftKey->cacheKey())->toBe("fb:drafts:{$nullNoSubjectHash}");
    expect($nullAutoKey->scopeHash())->toBe($nullNoSubjectHash);
    expect($nullAutoKey->cacheKey())->toBe("fb:autosave:{$nullNoSubjectHash}");
    expect(FieldEncryption::scopeContext($nullDraftKey->scopeHash()))->toBe("field_enc:{$nullNoSubjectHash}");

    // Single-tenant tenancy helpers stay null.
    expect(TenantContext::pathSegment(null))->toBeNull();
    expect(TenantContext::browserStorageScope(null))->toBeNull();

    // Flat temp upload layout (no t_<hash>/ subdirectory, null tenantId in sidecar, no `ts=` query param).
    $store = app(TempUploadStore::class);
    $stored = $store->store(
        file: UploadedFile::fake()->createWithContent('phase1-flat.txt', 'PHASE1-BODY'),
        ownerKey: 'user:1',
        formId: 'upload-form',
        fieldPath: 'document',
        acceptedTypes: ['text/plain'],
        tenantId: null,
    );

    expect($stored['storedPath'])->toMatch('#^form-builder/tmp/[0-9a-f-]{36}\.txt$#');
    expect($stored['storedPath'])->not->toContain('/t_');
    expect((string) $stored['previewUrl'])->not->toContain('ts=');

    $uuid = substr($stored['token'], 4);
    $metaPath = "form-builder/tmp/{$uuid}.meta.json";
    expect(Storage::disk('local')->exists($metaPath))->toBeTrue();
    $meta = json_decode((string) Storage::disk('local')->get($metaPath), true, 512, JSON_THROW_ON_ERROR);
    expect($meta['tenantId'])->toBeNull();

    // Single-tenant preview works without tenant header, and rejects non-null tenant access.
    $this->get((string) $stored['previewUrl'])->assertOk();
    expect(static fn () => $store->find($stored['token'], 'user:1', 'upload-form', 'tenant-a'))
        ->toThrow(InvalidUploadTokenException::class);
    expect($store->delete($stored['token'], 'user:1', 'upload-form', 'tenant-a'))->toBeFalse();
    expect($store->find($stored['token'], 'user:1', 'upload-form', null)['originalName'])->toBe('phase1-flat.txt');

    // Flat Phase 1 IdempotencyStore cache key and RateLimiter bucket key.
    app(IdempotencyStore::class)->remember('phase1-idem', static fn (): string => 'phase1-ok', 60, null);
    expect(Cache::has('fb:idem:phase1-idem:result'))->toBeTrue();

    $callback = app(RateLimiter::class)->limiter('form-builder.options');
    expect($callback)->not->toBeNull();
    $user = mtSecUser('phase1-rl');
    expect($callback(mtSecRequest($user, null))->key)->toBe("{$user->id}|global");
});

it('accepts an exact 64-byte tenant identifier boundary', function (): void {
    config()->set('form-builder.tenancy.resolver', MtSecHeaderResolver::class);

    $maxTenant = str_repeat('a', 64);
    expect(TenantContext::normalize($maxTenant))->toBe($maxTenant);

    $user = mtSecUser('len64');
    $token = EncryptedDraftForm::make()->toInertiaProps(mtSecRequest($user, $maxTenant))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Tenant-ID', $maxTenant)
        ->withHeader('X-Form-Context-Token', $token)
        ->getJson('/_form-builder/encrypted-draft/drafts')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('returns clean 403 invalid_tenant_context across all endpoints for invalid tenant values', function (mixed $invalidTenant): void {
    config()->set('form-builder.tenancy.strict', false);

    $user = mtSecUser('invalid-tc');
    // Generate valid tokens while resolver is unset, then install adversarial resolver.
    FormBuilder::resolveTenantUsing(null);
    $schemaToken = FormBuilder::schemaToken(EncryptedDraftForm::class, null, mtSecRequest($user, null));
    $draftToken = EncryptedDraftForm::make()->toInertiaProps(mtSecRequest($user, null))['contextToken'];
    $optionsToken = MtSecOptionsForm::make()->toInertiaProps(mtSecRequest($user, null, uri: '/mt-sec-options'))['contextToken'];
    $uploadToken = UploadForm::make()->toInertiaProps(mtSecRequest($user, null, uri: '/upload-form'))['contextToken'];
    $submitToken = MtSecEncryptedSubmitForm::make()->toInertiaProps(mtSecRequest($user, null, uri: '/_test-mt-sec/submit'))['contextToken'];
    $previewUrl = URL::temporarySignedRoute(
        'form-builder.uploads.preview',
        Carbon::now()->addMinutes(10),
        ['formKey' => 'upload-form', 'token' => 'tmp_00000000-0000-4000-8000-000000000000'],
    );

    FormBuilder::resolveTenantUsing(static fn (?Request $req = null): mixed => $invalidTenant);
    MtSecOptionProvider::$calls = [];
    MtSecEncryptedSubmitForm::$handled = [];

    $responses = [
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $schemaToken)->getJson('/_form-builder/encrypted-draft/schema'),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $draftToken)->postJson('/_form-builder/encrypted-draft/validate', ['full_name' => 'x']),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $optionsToken)->postJson('/_form-builder/mt-sec-options/fields/item_id/options', []),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $draftToken)->getJson('/_form-builder/encrypted-draft/drafts'),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $draftToken)->postJson('/_form-builder/encrypted-draft/autosave', ['values' => ['full_name' => 'x']]),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $uploadToken)->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('x.txt', 'x'),
        ]),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $uploadToken)->deleteJson('/_form-builder/upload-form/uploads/temp/tmp_00000000-0000-4000-8000-000000000000'),
        $this->getJson($previewUrl),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $submitToken)->postJson('/_test-mt-sec/submit', ['full_name' => 'x']),
    ];

    foreach ($responses as $response) {
        $response->assertForbidden()
            ->assertJsonPath('error', 'invalid_tenant_context');
        expect($response->json('message'))->toBeString()->not->toBe('');
        expect($response->json('trace'))->toBeNull();
        expect($response->json('exception'))->toBeNull();
    }

    expect(MtSecOptionProvider::$calls)->toBe([]);
    expect(MtSecEncryptedSubmitForm::$handled)->toBe([]);
})->with([
    '65 ASCII bytes' => [str_repeat('a', 65)],
    '33 multibyte UTF-8 chars (66 bytes)' => [str_repeat('é', 33)],
    'embedded NUL byte' => ["tenant\x00a"],
    'embedded LF' => ["tenant\na"],
    'embedded CR' => ["tenant\ra"],
    'embedded tab' => ["tenant\ta"],
    'embedded VT' => ["tenant\x0Ba"],
    'embedded US (0x1F)' => ["tenant\x1Fa"],
    'embedded DEL (0x7F)' => ["tenant\x7Fa"],
    'leading LF before trim' => ["\ntenant-a"],
    'trailing CRLF before trim' => ["tenant-a\r\n"],
    'boolean non-scalar' => [true],
    'array non-scalar' => [['tenant-a']],
    'float non-scalar' => [12.5],
]);

it('returns clean 403 invalid_tenant_context across all endpoints when strict mode is enabled and tenant is missing', function (string $source): void {
    $user = mtSecUser('strict-miss');
    FormBuilder::resolveTenantUsing(null);
    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);

    $schemaToken = FormBuilder::schemaToken(EncryptedDraftForm::class, null, mtSecRequest($user, null));
    $draftToken = EncryptedDraftForm::make()->toInertiaProps(mtSecRequest($user, null))['contextToken'];
    $optionsToken = MtSecOptionsForm::make()->toInertiaProps(mtSecRequest($user, null, uri: '/mt-sec-options'))['contextToken'];
    $uploadToken = UploadForm::make()->toInertiaProps(mtSecRequest($user, null, uri: '/upload-form'))['contextToken'];
    $submitToken = MtSecEncryptedSubmitForm::make()->toInertiaProps(mtSecRequest($user, null, uri: '/_test-mt-sec/submit'))['contextToken'];
    $previewUrl = URL::temporarySignedRoute(
        'form-builder.uploads.preview',
        Carbon::now()->addMinutes(10),
        ['formKey' => 'upload-form', 'token' => 'tmp_00000000-0000-4000-8000-000000000000'],
    );

    config()->set('form-builder.tenancy.strict', true);
    config()->set('form-builder.tenancy.allow_stateless_signed_previews', false);

    match ($source) {
        'closure_null' => FormBuilder::resolveTenantUsing(static fn (?Request $req = null): ?string => null),
        'closure_empty' => FormBuilder::resolveTenantUsing(static fn (?Request $req = null): string => ''),
        'closure_spaces' => FormBuilder::resolveTenantUsing(static fn (?Request $req = null): string => '   '),
        'custom_class_null' => config()->set('form-builder.tenancy.resolver', MtSecNullCustomResolver::class),
    };

    $responses = [
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $schemaToken)->getJson('/_form-builder/encrypted-draft/schema'),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $draftToken)->postJson('/_form-builder/encrypted-draft/validate', ['full_name' => 'x']),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $optionsToken)->postJson('/_form-builder/mt-sec-options/fields/item_id/options', []),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $draftToken)->getJson('/_form-builder/encrypted-draft/drafts'),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $draftToken)->postJson('/_form-builder/encrypted-draft/autosave', ['values' => ['full_name' => 'x']]),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $uploadToken)->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('x.txt', 'x'),
        ]),
        $this->getJson($previewUrl),
        $this->actingAs($user)->withHeader('X-Form-Context-Token', $submitToken)->postJson('/_test-mt-sec/submit', ['full_name' => 'x']),
    ];

    foreach ($responses as $response) {
        $response->assertForbidden()
            ->assertJsonPath('error', 'invalid_tenant_context');
        expect($response->json('message'))->toBeString()->not->toBe('');
    }
})->with([
    'closure returns null' => ['closure_null'],
    'closure returns empty string' => ['closure_empty'],
    'closure returns whitespace' => ['closure_spaces'],
    'custom resolver class returns null' => ['custom_class_null'],
]);

it('allows single-tenant mode when strict is true and only the default NullTenantResolver is configured', function (): void {
    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', true);
    FormBuilder::resolveTenantUsing(null);

    $user = mtSecUser('strict-default');
    $draftToken = EncryptedDraftForm::make()->toInertiaProps(mtSecRequest($user, null))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $draftToken)
        ->getJson('/_form-builder/encrypted-draft/drafts')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});
