<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

final class ContextRefreshPreviewHeaderTenantResolver implements TenantResolverContract
{
    public function resolve(?Request $request = null): int|string|null
    {
        if ($request === null) {
            return null;
        }

        $header = $request->header('X-Tenant-ID');

        return is_string($header) && $header !== '' ? $header : null;
    }
}

final class ContextRefreshPreviewOptionProvider implements OptionProviderContract
{
    public function search(OptionQuery $query): OptionCollection
    {
        $items = [new OptionItem('opt-1', 'Option One')];

        return new OptionCollection(items: $items, currentPage: 1, perPage: 20, hasMore: false, total: 1);
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        return array_values(array_map(
            static fn (int|string $value): OptionItem => new OptionItem($value, "Label:{$value}"),
            $values,
        ));
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        foreach ($values as $value) {
            if ((string) $value !== 'opt-1') {
                return false;
            }
        }

        return true;
    }
}

final class ContextRefreshPreviewBlockMiddleware
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return new JsonResponse(['error' => 'blocked'], Response::HTTP_TOO_MANY_REQUESTS);
    }
}

abstract class ContextRefreshPreviewAbstractForm extends AbstractForm {}

final class ContextRefreshPreviewForm extends AbstractForm
{
    /** @var list<string> */
    public static array $middleware = [];

    public function id(): string
    {
        return 'crp-form';
    }

    public function middleware(): array
    {
        return self::$middleware;
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__crp-submit', 'POST')
            ->allowGuestLinks(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            Select::make('choice')->remoteOptions(ContextRefreshPreviewOptionProvider::class),
            FileUpload::make('avatar'),
            FileUpload::make('contract'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return FormSubmissionResult::stayAndRehydrate();
    }
}

final class ContextRefreshPreviewOtherForm extends AbstractForm
{
    public function id(): string
    {
        return 'crp-other-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__crp-other-submit', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function crpUser(string $prefix = 'crp'): TestUser
{
    return TestUser::query()->create([
        'name' => 'CRP User',
        'email' => uniqid($prefix, true).'@test.local',
    ]);
}

/**
 * @param  array<string, mixed>  $meta
 */
function crpPayload(
    TestUser|string $owner,
    string $purpose = 'form',
    ?int $issuedAt = null,
    ?int $expiresAt = null,
    ?string $tenantId = null,
    ?string $formId = 'crp-form',
    string $formClass = ContextRefreshPreviewForm::class,
    ?string $subjectType = null,
    int|string|null $subjectId = null,
    string $idempotencyKey = 'idem-crp-1',
    ?string $optimisticLockHash = 'lock-hash-abc',
    array $meta = [],
    array $allowedUploads = ['attachment'],
): ContextTokenPayload {
    $now = Carbon::now()->getTimestamp();

    return new ContextTokenPayload(
        v: 1,
        purpose: $purpose,
        formClass: $formClass,
        formId: $formId ?? 'crp-form',
        version: 1,
        subjectType: $subjectType,
        subjectId: $subjectId,
        tenantId: $tenantId,
        ownerKey: $owner instanceof TestUser ? 'user:'.$owner->id : $owner,
        idempotencyKey: $idempotencyKey,
        optimisticLockHash: $optimisticLockHash,
        allowedProviders: ['choice' => ContextRefreshPreviewOptionProvider::class],
        allowedUploads: $allowedUploads,
        issuedAt: $issuedAt ?? $now,
        expiresAt: $expiresAt ?? ($now + 3600),
        meta: $meta,
    );
}

beforeEach(function (): void {
    Cache::flush();
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-21 12:00:00 UTC'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 12:00:00 UTC'));

    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
    config()->set('form-builder.security.context_ttl_minutes', 240);
    config()->set('form-builder.security.refresh_grace_minutes', 60);
    ContextRefreshPreviewForm::$middleware = [];

    FormBuilder::resolveTenantUsing(null);
    FormBuilder::register(ContextRefreshPreviewForm::class);
    FormBuilder::register(ContextRefreshPreviewOtherForm::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    FormBuilder::resolveTenantUsing(null);
    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
});

it('round-trips all 14 optional §3.3 ContextTokenPayload claims while keeping v0.3.0 tokens valid and omitting unset extras', function (): void {
    $now = Carbon::now()->getTimestamp();

    // v0.3.0 token array without any of the 14 optional §3.3 claims.
    $legacyArray = [
        'v' => 1,
        'purpose' => 'form',
        'formClass' => ContextRefreshPreviewForm::class,
        'formId' => 'crp-form',
        'version' => 1,
        'subjectType' => null,
        'subjectId' => null,
        'tenantId' => null,
        'ownerKey' => 'user:1',
        'idempotencyKey' => 'idem-legacy',
        'optimisticLockHash' => null,
        'allowedProviders' => ['choice' => ContextRefreshPreviewOptionProvider::class],
        'allowedUploads' => [],
        'issuedAt' => $now,
        'expiresAt' => $now + 3600,
        'meta' => [],
        'allowedLookups' => [],
        'allowedCreateForms' => [],
    ];

    $legacyPayload = ContextTokenPayload::fromArray($legacyArray);
    $legacyExported = $legacyPayload->toArray();

    $optionalKeys = [
        'tokenId',
        'schemaHash',
        'tz',
        'submissionId',
        'editGrant',
        'offlineUntil',
        'offlineMulti',
        'authHash',
        'invitationId',
        'locked',
        'seed',
        'attemptId',
        'vars',
        'varsHash',
    ];
    expect($optionalKeys)->toHaveCount(14);

    foreach ($optionalKeys as $key) {
        expect($legacyExported)->not->toHaveKey($key);
    }

    // All 14 optional §3.3 claims round-trip cleanly.
    $fullPayload = new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: ContextRefreshPreviewForm::class,
        formId: 'crp-form',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: 'tenant-a',
        ownerKey: 'user:1',
        idempotencyKey: 'idem-full',
        optimisticLockHash: 'lock-1',
        allowedProviders: ['choice' => ContextRefreshPreviewOptionProvider::class],
        allowedUploads: ['doc'],
        issuedAt: $now,
        expiresAt: $now + 3600,
        meta: ['source' => 'unit'],
        allowedLookups: [],
        allowedCreateForms: [],
        tokenId: 'tok_01',
        schemaHash: str_repeat('a', 64),
        tz: 'America/New_York',
        submissionId: 'sub_01',
        editGrant: 2,
        offlineUntil: $now + 86400,
        offlineMulti: true,
        authHash: str_repeat('b', 64),
        invitationId: 'inv_01',
        locked: true,
        seed: 'seed-xyz',
        attemptId: 'att_01',
        vars: ['tier' => 'pro', 'discount' => 10],
        varsHash: str_repeat('c', 64),
    );

    $exported = $fullPayload->toArray();
    foreach ($optionalKeys as $key) {
        expect($exported)->toHaveKey($key);
    }

    $roundTripped = ContextTokenPayload::fromArray($exported);
    expect($roundTripped->toArray())->toBe($exported);
});

it('refreshes a form context token within refresh_grace_minutes and preserves bindings and response headers', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    $user = crpUser('refresh-ok');
    $project = Project::query()->create(['title' => 'Alpha Project']);

    $original = crpPayload(
        owner: $user,
        issuedAt: $now->subHours(4)->getTimestamp(),
        expiresAt: $now->subMinutes(30)->getTimestamp(), // Expired 30m ago, within 60m grace
        subjectType: Project::class,
        subjectId: $project->id,
        idempotencyKey: 'idem-preserve-99',
        optimisticLockHash: 'lock-preserve-88',
        meta: ['invite' => 'inv_77', 'custom' => ['nested' => true]],
        allowedUploads: ['avatar', 'stale_upload'],
    );
    $expiredToken = ContextSigner::issue($original);

    $expectedHashes = app(SchemaSerializer::class)->computeHashes(
        ContextRefreshPreviewForm::make()->forRecord($project),
        Request::create('/__crp-submit', 'GET'),
    );

    $response = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $expiredToken)
        ->postJson('/_form-builder/crp-form/context/refresh');

    $response->assertOk()
        ->assertHeader('X-Form-Server-Time', $now->toIso8601ZuluString())
        ->assertJsonStructure(['contextToken', 'expiresAt', 'schemaHash'])
        ->assertJsonPath('expiresAt', $now->addMinutes(240)->getTimestamp())
        ->assertJsonPath('schemaHash', $expectedHashes['schemaHash']);

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');

    $newToken = (string) $response->json('contextToken');
    expect($newToken)->not->toBe($expiredToken);

    $decoded = ContextSigner::verify(
        $newToken,
        tap(Request::create('/__crp-submit', 'POST'), static fn (Request $req) => $req->setUserResolver(static fn (): TestUser => $user)),
        'crp-form',
    );

    expect($decoded->idempotencyKey)->toBe('idem-preserve-99');
    expect($decoded->optimisticLockHash)->toBe('lock-preserve-88');
    expect($decoded->subjectType)->toBe(Project::class);
    expect($decoded->subjectId)->toBe($project->id);
    expect($decoded->allowedProviders)->toBe(['choice' => ContextRefreshPreviewOptionProvider::class]);
    expect($decoded->allowedUploads)->toBe(['avatar', 'contract']);
    expect($decoded->meta)->toBe(['invite' => 'inv_77', 'custom' => ['nested' => true]]);
    expect($decoded->schemaHash)->toBe($expectedHashes['schemaHash']);
    expect($decoded->expiresAt)->toBe($now->addMinutes(240)->getTimestamp());
});

it('rejects expired-beyond-grace, missing, tampered, preview, and mismatched tokens on context/refresh', function (): void {
    config()->set('form-builder.tenancy.resolver', ContextRefreshPreviewHeaderTenantResolver::class);

    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    $userA = crpUser('refresh-a');
    $userB = crpUser('refresh-b');

    // Missing token -> 403 invalid_context_token
    $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value)
        ->assertJsonPath('code', FormErrorCode::InvalidContextToken->value);

    // Tampered token -> 403 invalid_context_token
    $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', 'not-a-valid-encrypted-token')
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value)
        ->assertJsonPath('code', FormErrorCode::InvalidContextToken->value);

    // Expired beyond 60m grace (61m ago) -> 403 context_token_expired on refresh, invalid_context_token on regular verify()
    $beyondGrace = ContextSigner::issue(crpPayload(
        owner: $userA,
        issuedAt: $now->subHours(5)->getTimestamp(),
        expiresAt: $now->subMinutes(61)->getTimestamp(),
        tenantId: 'tenant-a',
    ));
    $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $beyondGrace)
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::ContextTokenExpired->value)
        ->assertJsonPath('code', FormErrorCode::ContextTokenExpired->value);

    $verifyReq = Request::create('/__crp-submit', 'POST');
    $verifyReq->setUserResolver(static fn (): TestUser => $userA);
    try {
        ContextSigner::verify($beyondGrace, $verifyReq, 'crp-form', expectedTenantId: 'tenant-a');
        $this->fail('Expected InvalidContextTokenException for expired token.');
    } catch (InvalidContextTokenException $exception) {
        expect($exception->errorCode)->toBe(FormErrorCode::InvalidContextToken->value);
        expect($exception->statusCode)->toBe(403);
    }

    // Preview token -> 403 preview_token_read_only
    $previewToken = ContextSigner::issue(crpPayload(
        owner: $userA,
        purpose: 'preview',
        tenantId: 'tenant-a',
    ));
    $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $previewToken)
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::PreviewTokenReadOnly->value)
        ->assertJsonPath('code', FormErrorCode::PreviewTokenReadOnly->value);

    // Expired or mismatched preview tokens -> 403 invalid_context_token (never preview_token_read_only)
    $expiredPreviewToken = ContextSigner::issue(crpPayload(
        owner: $userA,
        purpose: 'preview',
        issuedAt: $now->subHours(2)->getTimestamp(),
        expiresAt: $now->subMinute()->getTimestamp(),
        tenantId: 'tenant-a',
    ));
    $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $expiredPreviewToken)
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value)
        ->assertJsonPath('code', FormErrorCode::InvalidContextToken->value);

    $this->actingAs($userB)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $previewToken)
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value);

    $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $previewToken)
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value);

    // Oversized raw token (> 16,384 bytes) -> 403 invalid_context_token with response headers
    $oversizedRes = $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', str_repeat('a', 16_385))
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertHeader('X-Form-Server-Time', $now->toIso8601ZuluString())
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value);
    expect((string) $oversizedRes->headers->get('Cache-Control'))->toContain('no-store');

    // Unregistered abstract form class -> 403 invalid_context_token with response headers
    $abstractToken = ContextSigner::issue(crpPayload(
        owner: $userA,
        tenantId: 'tenant-a',
        formId: 'crp-unregistered-abstract',
        formClass: ContextRefreshPreviewAbstractForm::class,
    ));
    $abstractRes = $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $abstractToken)
        ->postJson('/_form-builder/crp-unregistered-abstract/context/refresh')
        ->assertForbidden()
        ->assertHeader('X-Form-Server-Time', $now->toIso8601ZuluString())
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value);
    expect((string) $abstractRes->headers->get('Cache-Control'))->toContain('no-store');

    // Middleware short-circuit response still carries X-Form-Server-Time and Cache-Control: no-store
    ContextRefreshPreviewForm::$middleware = [ContextRefreshPreviewBlockMiddleware::class];
    $validFormToken = ContextSigner::issue(crpPayload(owner: $userA, tenantId: 'tenant-a'));
    $blockedRes = $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $validFormToken)
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertStatus(Response::HTTP_TOO_MANY_REQUESTS)
        ->assertHeader('X-Form-Server-Time', $now->toIso8601ZuluString())
        ->assertJsonPath('error', 'blocked');
    expect((string) $blockedRes->headers->get('Cache-Control'))->toContain('no-store');
    ContextRefreshPreviewForm::$middleware = [];

    // Mismatched tenant -> 403 invalid_context_token
    $validTenantAToken = ContextSigner::issue(crpPayload(owner: $userA, tenantId: 'tenant-a'));
    $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $validTenantAToken)
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value);

    // Mismatched owner -> 403 invalid_context_token
    $this->actingAs($userB)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $validTenantAToken)
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value);

    // Mismatched form key -> 403 invalid_context_token
    $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $validTenantAToken)
        ->postJson('/_form-builder/crp-other-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value);

    // Forged token with tampered JSON version inside valid encryption -> 403 invalid_context_token
    $badVersion = Crypt::encryptString(json_encode(['v' => 99], JSON_THROW_ON_ERROR));
    $this->actingAs($userA)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $badVersion)
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value);
});

it('caps guest token refresh at guestExpiresAt and returns 410 guest_link_consumed for consumed single-use links', function (): void {
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    $guestExpiresAt = $now->addMinutes(15)->getTimestamp();

    $sessionCookie = (string) config('session.cookie', 'laravel_session');
    $sessionId = 'guestRefreshSess000000000000000000000001';
    $this->withCredentials()->withCookie($sessionCookie, $sessionId);
    $this->app['session']->driver()->setId($sessionId);
    $this->app['session']->driver()->start();

    $signedUrl = FormBuilder::signedGuestUrl(
        ContextRefreshPreviewForm::class,
        $now->addMinutes(15),
        context: ['invite' => 'inv_guest_1'],
        singleUse: true,
    );

    $guestShow = $this->getJson($signedUrl);
    $guestShow->assertOk();
    $guestContextToken = (string) $guestShow->json('contextToken');
    expect($guestContextToken)->not->toBe('');

    // Refresh before consumption succeeds and refuses to extend past guestExpiresAt (15m < 240m TTL).
    $refreshed = $this->withHeader('X-Form-Context-Token', $guestContextToken)
        ->postJson('/_form-builder/crp-form/context/refresh');

    $refreshed->assertOk()
        ->assertHeader('X-Form-Server-Time', $now->toIso8601ZuluString())
        ->assertJsonPath('expiresAt', $guestExpiresAt);
    expect((string) $refreshed->headers->get('Cache-Control'))->toContain('no-store');

    // A different guest session cannot refresh another session's guest context token.
    $this->withCookie($sessionCookie, 'guestRefreshOtherSess0000000000000000002')
        ->withHeader('X-Form-Context-Token', $guestContextToken)
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value);

    // Restore original guest session cookie.
    $this->withCookie($sessionCookie, $sessionId);

    // Extract linkId from guest token and mark it consumed.
    $decoded = json_decode(Crypt::decryptString($guestContextToken), true, 512, JSON_THROW_ON_ERROR);
    $linkId = ContextSigner::extractGuestLinkId((string) $decoded['ownerKey']);
    expect($linkId)->not->toBeNull();
    expect(ContextSigner::consumeGuestLink('crp-form', (string) $linkId, $guestExpiresAt))->toBeTrue();

    // Refresh after single-use consumption -> 410 guest_link_consumed.
    $this->withHeader('X-Form-Context-Token', $guestContextToken)
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertStatus(410)
        ->assertJsonPath('error', FormErrorCode::GuestLinkConsumed->value)
        ->assertJsonPath('code', FormErrorCode::GuestLinkConsumed->value);

    // Create a non-consumed guest link expiring at +15m, then advance to +16m (still inside 60m grace window).
    $nonConsumedGuest = FormBuilder::signedGuestUrl(
        ContextRefreshPreviewForm::class,
        $now->addMinutes(15),
        singleUse: false,
    );
    $showRes = $this->getJson($nonConsumedGuest)->assertOk();
    $nonConsumedToken = (string) $showRes->json('contextToken');

    Carbon::setTestNow($now->addMinutes(16));
    CarbonImmutable::setTestNow($now->addMinutes(16));

    $this->withHeader('X-Form-Context-Token', $nonConsumedToken)
        ->postJson('/_form-builder/crp-form/context/refresh')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value);
});

it('enforces the VerifyFormContextToken preview positive allowlist and rejects invalid preview tokens', function (): void {
    // Register a submit route and a dev.preview-as route behind VerifyFormContextToken.
    Route::post('/_form-builder/{formKey}/__crp-submit', static fn () => response()->json(['ok' => true]))
        ->middleware([VerifyFormContextToken::class])
        ->name('form-builder.__crp-submit');

    Route::get('/_form-builder/{formKey}/__crp-preview-as', static fn () => response()->json(['previewAs' => true]))
        ->middleware([VerifyFormContextToken::class])
        ->name('form-builder.dev.preview-as');

    $user = crpUser('preview-acl');
    $otherUser = crpUser('preview-other');
    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');

    $previewToken = ContextSigner::issue(crpPayload(owner: $user, purpose: 'preview'));

    // Allowed routes: schema, validate, options, dev.preview-as.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $previewToken)
        ->getJson('/_form-builder/crp-form/schema')
        ->assertOk();

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $previewToken)
        ->postJson('/_form-builder/crp-form/validate', ['title' => 'Preview Title'])
        ->assertNoContent();

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $previewToken)
        ->postJson('/_form-builder/crp-form/fields/choice/options', [])
        ->assertOk();

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $previewToken)
        ->getJson('/_form-builder/crp-form/__crp-preview-as')
        ->assertOk()
        ->assertJsonPath('previewAs', true);

    // Denied routes (positive allowlist): submit, drafts, autosave, uploads, partial, reviews.
    $deniedRequests = [
        ['POST', '/_form-builder/crp-form/__crp-submit', ['title' => 'No']],
        ['GET', '/_form-builder/crp-form/drafts', []],
        ['POST', '/_form-builder/crp-form/drafts', ['values' => ['title' => 'No']]],
        ['POST', '/_form-builder/crp-form/autosave', ['values' => ['title' => 'No']]],
        ['DELETE', '/_form-builder/crp-form/autosave', []],
        ['POST', '/_form-builder/crp-form/uploads/temp', []],
        ['POST', '/_form-builder/crp-form/partial', ['values' => ['title' => 'No']]],
        ['GET', '/_form-builder/crp-form/reviews', []],
        ['POST', '/_form-builder/crp-form/reviews', ['body' => 'No']],
    ];

    foreach ($deniedRequests as [$method, $uri, $payload]) {
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $previewToken)
            ->json($method, $uri, $payload)
            ->assertForbidden()
            ->assertJsonStructure(['error', 'code', 'message'])
            ->assertJsonPath('error', FormErrorCode::PreviewTokenReadOnly->value)
            ->assertJsonPath('code', FormErrorCode::PreviewTokenReadOnly->value);
    }

    // Direct AbstractForm::submit() also rejects preview tokens.
    $submitReq = Request::create('/__crp-submit', 'POST', ['title' => 'Nope']);
    $submitReq->setUserResolver(static fn (): TestUser => $user);
    $submitReq->headers->set('X-Form-Context-Token', $previewToken);
    expect(static fn () => ContextRefreshPreviewForm::make()->submit($submitReq))
        ->toThrow(InvalidContextTokenException::class);

    // Invalid preview tokens (expired, tampered, wrong owner, wrong form) -> 403 invalid_context_token.
    $expiredPreview = ContextSigner::issue(crpPayload(
        owner: $user,
        purpose: 'preview',
        issuedAt: $now->subHours(2)->getTimestamp(),
        expiresAt: $now->subMinute()->getTimestamp(),
    ));

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $expiredPreview)
        ->getJson('/_form-builder/crp-form/schema')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value)
        ->assertJsonPath('code', FormErrorCode::InvalidContextToken->value);

    $this->actingAs($otherUser)
        ->withHeader('X-Form-Context-Token', $previewToken)
        ->getJson('/_form-builder/crp-form/schema')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value)
        ->assertJsonPath('code', FormErrorCode::InvalidContextToken->value);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $previewToken)
        ->getJson('/_form-builder/crp-other-form/schema')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value)
        ->assertJsonPath('code', FormErrorCode::InvalidContextToken->value);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $previewToken.'tampered')
        ->getJson('/_form-builder/crp-form/schema')
        ->assertForbidden()
        ->assertJsonPath('error', FormErrorCode::InvalidContextToken->value)
        ->assertJsonPath('code', FormErrorCode::InvalidContextToken->value);
});

it('preserves all 14 optional §3.3 claims across AbstractForm::rotateContextToken()', function (): void {
    $now = Carbon::now()->getTimestamp();
    $user = crpUser('rotate-14');

    $original = new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: ContextRefreshPreviewForm::class,
        formId: 'crp-form',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: 'tenant-a',
        ownerKey: 'user:'.$user->id,
        idempotencyKey: 'idem-rotate-orig',
        optimisticLockHash: null,
        allowedProviders: ['choice' => ContextRefreshPreviewOptionProvider::class],
        allowedUploads: ['avatar', 'contract'],
        issuedAt: $now,
        expiresAt: $now + 3600,
        meta: ['source' => 'rotate'],
        allowedLookups: [],
        allowedCreateForms: [],
        tokenId: 'tok_rotate_01',
        schemaHash: str_repeat('a', 64),
        tz: 'UTC',
        submissionId: 'sub_rotate_01',
        editGrant: 3,
        offlineUntil: $now + 86400,
        offlineMulti: true,
        authHash: str_repeat('b', 64),
        invitationId: 'inv_rotate_01',
        locked: true,
        seed: 'seed-rotate',
        attemptId: 'att_rotate_01',
        vars: ['tier' => 'enterprise'],
        varsHash: str_repeat('c', 64),
    );
    $initialToken = ContextSigner::issue($original);

    $submitReq = Request::create('/__crp-submit', 'POST', ['title' => 'Rotated']);
    $submitReq->headers->set('Accept', 'application/json');
    $submitReq->headers->set('X-Form-Context-Token', $initialToken);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    config()->set('form-builder.tenancy.resolver', ContextRefreshPreviewHeaderTenantResolver::class);
    $submitReq->headers->set('X-Tenant-ID', 'tenant-a');

    $response = ContextRefreshPreviewForm::make()->submit($submitReq);
    expect($response)->toBeInstanceOf(JsonResponse::class);
    $rotatedToken = $response->getData(true)['contextToken'];
    expect($rotatedToken)->toBeString()->not->toBe($initialToken);

    $rotated = ContextTokenPayload::fromArray(json_decode(Crypt::decryptString($rotatedToken), true, 512, JSON_THROW_ON_ERROR));
    expect($rotated->tokenId)->toBe('tok_rotate_01');
    expect($rotated->schemaHash)->toBe(str_repeat('a', 64));
    expect($rotated->tz)->toBe('UTC');
    expect($rotated->submissionId)->toBe('sub_rotate_01');
    expect($rotated->editGrant)->toBe(3);
    expect($rotated->offlineUntil)->toBe($now + 86400);
    expect($rotated->offlineMulti)->toBeTrue();
    expect($rotated->authHash)->toBe(str_repeat('b', 64));
    expect($rotated->invitationId)->toBe('inv_rotate_01');
    expect($rotated->locked)->toBeTrue();
    expect($rotated->seed)->toBe('seed-rotate');
    expect($rotated->attemptId)->toBe('att_rotate_01');
    expect($rotated->vars)->toBe(['tier' => 'enterprise']);
    expect($rotated->varsHash)->toBe(str_repeat('c', 64));
});
