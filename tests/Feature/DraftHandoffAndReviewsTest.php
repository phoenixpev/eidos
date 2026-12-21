<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Collaboration\DraftHandoffStore;
use Eidos\Forms\Collaboration\DraftReviewSerializer;
use Eidos\Forms\Collaboration\ReviewCommentStore;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

final class HandoffReviewHeaderTenantResolver implements TenantResolverContract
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

final class HandoffEnabledTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'handoff-enabled-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/handoff-enabled-test', 'POST')
            ->drafts(enabled: true, driver: 'database', ttlDays: 30)
            ->handoff(enabled: true, stages: ['intake', 'legal', 'final'])
            ->reviews(
                enabled: true,
                canReview: static fn (array $context): bool => isset($context['user'])
                    && in_array($context['user']->role ?? null, ['reviewer', 'admin'], true),
            );
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            TextInput::make('stage_only_note')
                ->label('Legal Stage Note')
                ->canSee(static fn (array $context): bool => ($context['stage'] ?? null) === 'legal'),
            TextInput::make('hidden_in_legal')
                ->label('Intake Secret')
                ->canSee(static fn (array $context): bool => ($context['stage'] ?? null) !== 'legal'),
            TextInput::make('intake_only_edit')
                ->label('Intake Only Edit')
                ->canEdit(static fn (array $context): bool => ($context['stage'] ?? null) !== 'legal'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class HandoffDisabledTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'handoff-disabled-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/handoff-disabled-test', 'POST')
            ->drafts(enabled: true, driver: 'database', ttlDays: 30)
            ->handoff(false);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ReviewsEnabledTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'reviews-enabled-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/reviews-enabled-test', 'POST')
            ->drafts(enabled: true, driver: 'database', ttlDays: 30)
            ->reviews(
                enabled: true,
                canReview: static fn (array $context): bool => isset($context['user'])
                    && in_array($context['user']->role ?? null, ['reviewer', 'admin'], true),
                lockApprovedOnChangesRequested: true,
            );
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            TextInput::make('status')->label('Status'),
            TextInput::make('internal_code')->label('Internal Code'),
            TextInput::make('conditional_code')->label('Conditional Code'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ReviewsOtherForm extends AbstractForm
{
    public function id(): string
    {
        return 'reviews-other-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/reviews-other-test', 'POST')
            ->drafts(enabled: true, driver: 'database', ttlDays: 30)
            ->reviews(
                enabled: true,
                canReview: static fn (): bool => true,
            );
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ReviewsNullResolverTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'reviews-null-resolver-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/reviews-null-resolver-test', 'POST')
            ->drafts(enabled: true, driver: 'database', ttlDays: 30)
            ->reviews(enabled: true, canReview: null);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ReviewsDisabledTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'reviews-disabled-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/reviews-disabled-test', 'POST')
            ->drafts(enabled: true, driver: 'database', ttlDays: 30)
            ->reviews(false);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ReviewsNoLockTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'reviews-no-lock-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/reviews-no-lock-test', 'POST')
            ->reviews(
                enabled: true,
                canReview: static fn (): bool => true,
                lockApprovedOnChangesRequested: false,
            );
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            TextInput::make('status')->label('Status'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ComparisonModeTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'comparison-mode-test';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/comparison-mode-test', 'POST')
            ->mode(FormMode::Comparison);
    }

    public function schema(): array
    {
        $isAdmin = static fn (array $context): bool => isset($context['user'])
            && method_exists($context['user'], 'isAdmin')
            && $context['user']->isAdmin();

        return [
            TextInput::make('title')->label('Title'),
            TextInput::make('status')->label('Status'),
            TextInput::make('secret_note')->label('Secret Note')->canSee($isAdmin),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

/**
 * @param  array<string, mixed>  $data
 */
function hrRequestFor(?TestUser $user, ?string $tenantId = null, string $uri = '/handoff-review', string $method = 'GET', array $data = []): Request
{
    $request = Request::create($uri, $method, $data);
    $suffix = $user !== null ? (string) $user->id : 'guest';
    $session = new Store('test', new ArraySessionHandler(120), 'sess_hr_'.$suffix);
    $session->start();
    $request->setLaravelSession($session);

    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-ID', $tenantId);
    }

    if ($user !== null) {
        $request->setUserResolver(static fn (): TestUser => $user);
    }

    return $request;
}

/**
 * @param  list<array<string, mixed>>  $nodes
 * @return array<string, array<string, mixed>>
 */
function hrIndexSchemaNodes(array $nodes): array
{
    $indexed = [];
    foreach ($nodes as $node) {
        if (isset($node['name']) && is_string($node['name'])) {
            $indexed[$node['name']] = $node;
        }
        if (isset($node['children']) && is_array($node['children'])) {
            $indexed = [...$indexed, ...hrIndexSchemaNodes($node['children'])];
        }
    }

    return $indexed;
}

beforeEach(function (): void {
    FormBuilder::register(HandoffEnabledTestForm::class);
    FormBuilder::register(HandoffDisabledTestForm::class);
    FormBuilder::register(ReviewsEnabledTestForm::class);
    FormBuilder::register(ReviewsOtherForm::class);
    FormBuilder::register(ReviewsNullResolverTestForm::class);
    FormBuilder::register(ReviewsDisabledTestForm::class);
    FormBuilder::register(ReviewsNoLockTestForm::class);
    FormBuilder::register(ComparisonModeTestForm::class);
});

afterEach(function (): void {
    FormBuilder::resolveTenantUsing(null);
    config()->set('form-builder.tenancy.resolver', NullTenantResolver::class);
    config()->set('form-builder.tenancy.strict', false);
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('creates a draft handoff storing only SHA-256 token_hash, validates stage, and rejects non-owner and disabled forms', function (): void {
    $alice = TestUser::query()->create(['name' => 'Alice', 'email' => 'alice-ho@test.local', 'role' => 'user']);
    $bob = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob-ho@test.local', 'role' => 'legal']);

    $aliceToken = HandoffEnabledTestForm::make()->toInertiaProps(hrRequestFor($alice))['contextToken'];
    $bobToken = HandoffEnabledTestForm::make()->toInertiaProps(hrRequestFor($bob))['contextToken'];

    $draftResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->postJson('/_form-builder/handoff-enabled-test/drafts', [
            'label' => 'Contract Draft',
            'values' => [
                'title' => 'MSA Renewal',
                'stage_only_note' => 'Review clause 4',
                'hidden_in_legal' => 'Intake-only margin',
                'intake_only_edit' => 'Locked after intake',
            ],
        ])
        ->assertCreated();

    $draftId = (string) $draftResp->json('draft.id');

    // SchemaSerializer advertises handoff config with activeDraftId endpoint.
    $propsWithDraft = HandoffEnabledTestForm::make()->withDraft($draftId)->toInertiaProps(hrRequestFor($alice));
    expect($propsWithDraft['handoff'])->toBe([
        'enabled' => true,
        'stage' => null,
        'endpoint' => '/_form-builder/handoff-enabled-test/drafts/'.$draftId.'/handoff',
    ]);

    $propsWithoutDraft = HandoffEnabledTestForm::make()->toInertiaProps(hrRequestFor($alice));
    expect($propsWithoutDraft['handoff'])->toBe([
        'enabled' => true,
        'stage' => null,
        'endpoint' => null,
    ]);

    // Invalid stage outside configured stages is rejected with 422.
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->postJson("/_form-builder/handoff-enabled-test/drafts/{$draftId}/handoff", [
            'stage' => 'unconfigured_stage',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['stage']);

    // Non-UUID draft ID returns 404 draft_not_found.
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->postJson('/_form-builder/handoff-enabled-test/drafts/not-a-uuid/handoff', [
            'stage' => 'legal',
        ])
        ->assertNotFound()
        ->assertJsonPath('error', 'draft_not_found');

    // Happy path: owner creates handoff (201 { id, url, stage, expiresAt }).
    $handoffResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->postJson("/_form-builder/handoff-enabled-test/drafts/{$draftId}/handoff", [
            'stage' => 'legal',
            'toRole' => 'legal',
            'expiresInHours' => 24,
        ])
        ->assertCreated()
        ->assertJsonStructure(['id', 'url', 'stage', 'expiresAt'])
        ->assertJsonPath('stage', 'legal');

    $handoffId = (string) $handoffResp->json('id');
    $handoffUrl = (string) $handoffResp->json('url');
    expect(array_keys($handoffResp->json()))->toEqualCanonicalizing(['id', 'url', 'stage', 'expiresAt']);

    $plainToken = basename((string) parse_url($handoffUrl, PHP_URL_PATH));
    expect($plainToken)->not->toBe('');

    $row = DB::table('form_draft_handoffs')->where('id', $handoffId)->first();
    expect($row)->not->toBeNull();
    expect((string) $row->token_hash)->toBe(hash('sha256', $plainToken));
    expect(json_encode((array) $row, JSON_THROW_ON_ERROR))->not->toContain($plainToken);
    expect($row->claimed_at)->toBeNull();

    // Non-owner cannot create a handoff for Alice's draft (404 owner isolation).
    $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($bob)
        ->withHeader('X-Form-Context-Token', $bobToken)
        ->postJson("/_form-builder/handoff-enabled-test/drafts/{$draftId}/handoff", [
            'stage' => 'legal',
        ])
        ->assertNotFound()
        ->assertJsonPath('error', 'draft_not_found');

    // Disabled handoff(false) rejects POST with 403 handoff_forbidden.
    $disabledToken = HandoffDisabledTestForm::make()->toInertiaProps(hrRequestFor($alice))['contextToken'];
    $disabledDraftId = (string) $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $disabledToken)
        ->postJson('/_form-builder/handoff-disabled-test/drafts', [
            'values' => ['title' => 'Disabled'],
        ])
        ->assertCreated()
        ->json('draft.id');

    $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $disabledToken)
        ->postJson("/_form-builder/handoff-disabled-test/drafts/{$disabledDraftId}/handoff", [
            'stage' => 'legal',
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'handoff_forbidden');

    // Disabled handoff(false) also rejects signed GET /handoff/... with 403 handoff_forbidden.
    $createdDisabled = app(DraftHandoffStore::class)->create(
        draftId: $disabledDraftId,
        formKey: 'handoff-disabled-test',
        fromOwnerKey: 'user:'.$alice->id,
        expiresAt: CarbonImmutable::now('UTC')->addHours(2),
    );
    $disabledSignedUrl = URL::temporarySignedRoute(
        'form-builder.handoff.show',
        CarbonImmutable::now('UTC')->addHours(2),
        ['formKey' => 'handoff-disabled-test', 'token' => $createdDisabled['token']],
    );

    $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($alice)
        ->getJson($disabledSignedUrl)
        ->assertForbidden()
        ->assertJsonPath('error', 'handoff_forbidden')
        ->assertHeader('Referrer-Policy', 'no-referrer');
});

it('verifies signature, tenant isolation, recipient restrictions, expiry, security headers, claim atomicity, and stage-scoped auth on GET handoff', function (): void {
    config()->set('form-builder.tenancy.resolver', HandoffReviewHeaderTenantResolver::class);

    $alice = TestUser::query()->create(['name' => 'Alice', 'email' => 'alice-hs@test.local', 'role' => 'user']);
    $bob = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob-hs@test.local', 'role' => 'legal']);
    $charlie = TestUser::query()->create(['name' => 'Charlie', 'email' => 'charlie-hs@test.local', 'role' => 'user']);

    $aliceTokenA = HandoffEnabledTestForm::make()->toInertiaProps(hrRequestFor($alice, 'tenant-a'))['contextToken'];

    $draftId = (string) $this->actingAs($alice)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $aliceTokenA)
        ->postJson('/_form-builder/handoff-enabled-test/drafts', [
            'values' => [
                'title' => 'Tenant A Contract',
                'stage_only_note' => 'Visible only in legal stage',
                'hidden_in_legal' => 'Must be stripped in legal stage',
                'intake_only_edit' => 'Frozen for legal reviewer',
            ],
        ])
        ->assertCreated()
        ->json('draft.id');

    $ownerBoundResp = $this->actingAs($alice)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $aliceTokenA)
        ->postJson("/_form-builder/handoff-enabled-test/drafts/{$draftId}/handoff", [
            'stage' => 'legal',
            'toOwnerKey' => 'user:'.$bob->id,
            'toRole' => 'legal',
            'expiresInHours' => 12,
        ])
        ->assertCreated();

    $handoffId = (string) $ownerBoundResp->json('id');
    $handoffUrl = (string) $ownerBoundResp->json('url');

    // 1. Tampered URL signature is rejected with 403.
    $this->withoutHeader('X-Form-Context-Token')
        ->withoutHeader('X-Tenant-ID')
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->getJson($handoffUrl.'0')
        ->assertForbidden();

    // 2. Unregistered formKey with valid signature returns 404 handoff_invalid.
    $unknownFormUrl = URL::temporarySignedRoute(
        'form-builder.handoff.show',
        CarbonImmutable::now('UTC')->addHour(),
        ['formKey' => 'nonexistent-form', 'token' => 'abc123'],
    );
    $this->withoutHeader('X-Form-Context-Token')
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->getJson($unknownFormUrl)
        ->assertNotFound()
        ->assertJsonPath('error', 'handoff_invalid')
        ->assertHeader('Referrer-Policy', 'no-referrer');

    // 3. Cross-tenant access is rejected with 404 handoff_invalid.
    $crossTenantResp = $this->withoutHeader('X-Form-Context-Token')
        ->withoutHeader('X-Tenant-ID')
        ->actingAs($bob)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->getJson($handoffUrl)
        ->assertNotFound()
        ->assertJsonPath('error', 'handoff_invalid')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect((string) $crossTenantResp->headers->get('Cache-Control'))->toContain('no-store');

    // 4. Null-tenant access is also rejected with 404 handoff_invalid.
    $this->withoutHeader('X-Tenant-ID')
        ->actingAs($bob)
        ->getJson($handoffUrl)
        ->assertNotFound()
        ->assertJsonPath('error', 'handoff_invalid');

    // 5. Wrong recipient (ownerKey / role mismatch) is rejected with 403 handoff_forbidden and does not claim.
    $forbiddenResp = $this->withoutHeader('X-Tenant-ID')
        ->actingAs($charlie)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->getJson($handoffUrl)
        ->assertForbidden()
        ->assertJsonPath('error', 'handoff_forbidden')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect((string) $forbiddenResp->headers->get('Cache-Control'))->toContain('no-store');
    expect(DB::table('form_draft_handoffs')->where('id', $handoffId)->value('claimed_at'))->toBeNull();

    // 6. Role-only mismatch for a user with different role is rejected with 403 handoff_forbidden.
    $roleOnlyResp = $this->withoutHeader('X-Tenant-ID')
        ->actingAs($alice)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $aliceTokenA)
        ->postJson("/_form-builder/handoff-enabled-test/drafts/{$draftId}/handoff", [
            'stage' => 'legal',
            'toRole' => 'legal',
            'expiresInHours' => 12,
        ])
        ->assertCreated();
    $roleOnlyUrl = (string) $roleOnlyResp->json('url');

    $this->withoutHeader('X-Form-Context-Token')
        ->withoutHeader('X-Tenant-ID')
        ->actingAs($charlie)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->getJson($roleOnlyUrl)
        ->assertForbidden()
        ->assertJsonPath('error', 'handoff_forbidden');

    // 7. Valid recipient opens handoff: security headers emitted, claimed_at set, stage-scoped canSee/canEdit enforced.
    $okResp = $this->withoutHeader('X-Form-Context-Token')
        ->withoutHeader('X-Tenant-ID')
        ->actingAs($bob)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->getJson($handoffUrl)
        ->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertJsonPath('handoff.enabled', true)
        ->assertJsonPath('handoff.stage', 'legal')
        ->assertJsonPath('drafts.activeDraftId', $draftId)
        ->assertJsonPath('initialValues.title', 'Tenant A Contract')
        ->assertJsonPath('initialValues.stage_only_note', 'Visible only in legal stage')
        ->assertJsonPath('readOnlyValues.intake_only_edit', 'Frozen for legal reviewer');

    expect((string) $okResp->headers->get('Cache-Control'))->toContain('no-store');
    expect($okResp->json('initialValues'))->not->toHaveKey('hidden_in_legal');

    $nodes = hrIndexSchemaNodes($okResp->json('schema'));
    expect($nodes)->toHaveKeys(['title', 'stage_only_note', 'intake_only_edit']);
    expect($nodes)->not->toHaveKey('hidden_in_legal');
    expect($nodes['intake_only_edit']['readonly'])->toBeTrue();

    $claimedAt = DB::table('form_draft_handoffs')->where('id', $handoffId)->value('claimed_at');
    expect($claimedAt)->not->toBeNull();

    // Atomic claim: second markClaimed() call returns false, wrong tenant returns false.
    $handoffStore = app(DraftHandoffStore::class);
    expect($handoffStore->markClaimed($handoffId, 'tenant-a'))->toBeFalse();
    expect($handoffStore->markClaimed($handoffId, 'tenant-b'))->toBeFalse();

    // Recipient contextToken carries handoffDraftId so Bob can read draft reviews even without reviewer role.
    $recipientToken = (string) $okResp->json('contextToken');
    $recipientReviewsResp = $this->withoutHeader('X-Tenant-ID')
        ->actingAs($bob)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $recipientToken)
        ->getJson("/_form-builder/handoff-enabled-test/reviews?targetType=draft&targetId={$draftId}")
        ->assertOk();
    expect(json_decode($recipientReviewsResp->getContent(), false, 512, JSON_THROW_ON_ERROR)->data)->toBeInstanceOf(stdClass::class);
    expect($recipientReviewsResp->getContent())->toBe('{"data":{}}');

    // 8. Expired DB handoff record with still-valid URL signature returns 404 handoff_invalid.
    $expiredCreated = $handoffStore->create(
        draftId: $draftId,
        formKey: 'handoff-enabled-test',
        fromOwnerKey: 'user:'.$alice->id,
        expiresAt: CarbonImmutable::now('UTC')->subMinute(),
        stage: 'legal',
        tenantId: 'tenant-a',
    );
    $expiredRowSignedUrl = URL::temporarySignedRoute(
        'form-builder.handoff.show',
        CarbonImmutable::now('UTC')->addHour(),
        ['formKey' => 'handoff-enabled-test', 'token' => $expiredCreated['token']],
    );

    $expiredResp = $this->withoutHeader('X-Form-Context-Token')
        ->withoutHeader('X-Tenant-ID')
        ->actingAs($bob)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->getJson($expiredRowSignedUrl)
        ->assertNotFound()
        ->assertJsonPath('error', 'handoff_invalid')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect((string) $expiredResp->headers->get('Cache-Control'))->toContain('no-store');
    expect($handoffStore->markClaimed($expiredCreated['record']->id, 'tenant-a'))->toBeFalse();

    // 9. Expired URL signature is rejected by signed middleware with 403.
    $this->travelTo(CarbonImmutable::now('UTC')->addHours(48));
    $this->withoutHeader('X-Tenant-ID')
        ->actingAs($bob)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->getJson($handoffUrl)
        ->assertForbidden();
});

it('rejects unauthenticated access on recipient-restricted handoff links', function (): void {
    $alice = TestUser::query()->create(['name' => 'Alice', 'email' => 'alice-unauth-ho@test.local', 'role' => 'user']);
    $draftId = (string) $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', HandoffEnabledTestForm::make()->toInertiaProps(hrRequestFor($alice))['contextToken'])
        ->postJson('/_form-builder/handoff-enabled-test/drafts', ['values' => ['title' => 'Private']])
        ->assertCreated()
        ->json('draft.id');

    $created = app(DraftHandoffStore::class)->create(
        draftId: $draftId,
        formKey: 'handoff-enabled-test',
        fromOwnerKey: 'user:'.$alice->id,
        expiresAt: CarbonImmutable::now('UTC')->addHours(2),
        toRole: 'legal',
    );
    $url = URL::temporarySignedRoute(
        'form-builder.handoff.show',
        CarbonImmutable::now('UTC')->addHours(2),
        ['formKey' => 'handoff-enabled-test', 'token' => $created['token']],
    );

    $this->app['auth']->forgetGuards();

    $this->withoutHeader('X-Form-Context-Token')
        ->getJson($url)
        ->assertForbidden()
        ->assertJsonPath('error', 'handoff_forbidden');
});

it('performs review comments CRUD with tenant, form, and target scoping', function (): void {
    config()->set('form-builder.tenancy.resolver', HandoffReviewHeaderTenantResolver::class);

    $owner = TestUser::query()->create(['name' => 'Owner', 'email' => 'owner-rv@test.local', 'role' => 'user']);
    $reviewer = TestUser::query()->create(['name' => 'Reviewer', 'email' => 'reviewer-rv@test.local', 'role' => 'reviewer']);
    $otherUser = TestUser::query()->create(['name' => 'Stranger', 'email' => 'stranger-rv@test.local', 'role' => 'user']);

    $ownerTokenA = ReviewsEnabledTestForm::make()->toInertiaProps(hrRequestFor($owner, 'tenant-a'))['contextToken'];
    $reviewerTokenA = ReviewsEnabledTestForm::make()->toInertiaProps(hrRequestFor($reviewer, 'tenant-a'))['contextToken'];
    $reviewerTokenB = ReviewsEnabledTestForm::make()->toInertiaProps(hrRequestFor($reviewer, 'tenant-b'))['contextToken'];
    $otherUserTokenA = ReviewsEnabledTestForm::make()->toInertiaProps(hrRequestFor($otherUser, 'tenant-a'))['contextToken'];
    $otherFormReviewerTokenA = ReviewsOtherForm::make()->toInertiaProps(hrRequestFor($reviewer, 'tenant-a'))['contextToken'];

    $draftId = (string) $this->actingAs($owner)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $ownerTokenA)
        ->postJson('/_form-builder/reviews-enabled-test/drafts', [
            'values' => ['title' => 'Proposal v1', 'status' => 'draft'],
        ])
        ->assertCreated()
        ->json('draft.id');

    // Empty GET serializes `data` as JSON object `{}` (stdClass).
    $emptyResp = $this->withoutHeader('X-Form-Context-Token')
        ->withoutHeader('X-Tenant-ID')
        ->actingAs($owner)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $ownerTokenA)
        ->getJson("/_form-builder/reviews-enabled-test/reviews?targetType=draft&targetId={$draftId}")
        ->assertOk();
    expect(json_decode($emptyResp->getContent(), false, 512, JSON_THROW_ON_ERROR)->data)->toBeInstanceOf(stdClass::class);
    expect($emptyResp->getContent())->toBe('{"data":{}}');

    // Missing draft target returns 404 draft_not_found.
    $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $reviewerTokenA)
        ->postJson('/_form-builder/reviews-enabled-test/reviews', [
            'targetType' => 'draft',
            'targetId' => '00000000-0000-4000-8000-000000000000',
            'fieldPath' => 'title',
            'body' => 'Missing draft',
        ])
        ->assertNotFound()
        ->assertJsonPath('error', 'draft_not_found');

    // Control characters in fieldPath are rejected with 422.
    $this->postJson('/_form-builder/reviews-enabled-test/reviews', [
        'targetType' => 'draft',
        'targetId' => $draftId,
        'fieldPath' => "title\nInjected",
        'body' => 'Bad path',
    ])->assertStatus(422);

    // Reviewer creates comment (201) with safe client projection (no authorKey/tenantId/resolvedBy leak).
    $createResp = $this->postJson('/_form-builder/reviews-enabled-test/reviews', [
        'targetType' => 'draft',
        'targetId' => $draftId,
        'fieldPath' => 'status',
        'body' => 'Please clarify the status.',
        'status' => 'changes_requested',
    ])
        ->assertCreated()
        ->assertJsonPath('comment.fieldPath', 'status')
        ->assertJsonPath('comment.authorName', 'Reviewer')
        ->assertJsonPath('comment.status', 'changes_requested')
        ->assertJsonPath('comment.body', 'Please clarify the status.')
        ->assertJsonPath('comment.resolvedAt', null);

    $commentId = (string) $createResp->json('comment.id');
    expect($createResp->json('comment'))->not->toHaveKeys(['authorKey', 'tenantId', 'resolvedBy', 'formKey']);

    // Owner can GET comments on own draft even when canReview is false.
    $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $ownerTokenA)
        ->getJson("/_form-builder/reviews-enabled-test/reviews?targetType=draft&targetId={$draftId}")
        ->assertOk()
        ->assertJsonCount(1, 'data.status')
        ->assertJsonPath('data.status.0.id', $commentId);

    // Unrelated non-reviewer cannot GET comments on someone else's draft (403 review_forbidden).
    $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($otherUser)
        ->withHeader('X-Form-Context-Token', $otherUserTokenA)
        ->getJson("/_form-builder/reviews-enabled-test/reviews?targetType=draft&targetId={$draftId}")
        ->assertForbidden()
        ->assertJsonPath('error', 'review_forbidden');

    // Cross-tenant GET sees draft_not_found and PATCH returns 404 review_not_found.
    $this->withoutHeader('X-Form-Context-Token')
        ->withoutHeader('X-Tenant-ID')
        ->actingAs($reviewer)
        ->withHeader('X-Tenant-ID', 'tenant-b')
        ->withHeader('X-Form-Context-Token', $reviewerTokenB)
        ->getJson("/_form-builder/reviews-enabled-test/reviews?targetType=draft&targetId={$draftId}")
        ->assertNotFound()
        ->assertJsonPath('error', 'draft_not_found');

    $this->patchJson("/_form-builder/reviews-enabled-test/reviews/{$commentId}", [
        'status' => 'approved',
    ])
        ->assertNotFound()
        ->assertJsonPath('error', 'review_not_found');

    // Form scoping: another form cannot PATCH or read the comment.
    $this->withoutHeader('X-Form-Context-Token')
        ->withoutHeader('X-Tenant-ID')
        ->actingAs($reviewer)
        ->withHeader('X-Tenant-ID', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $otherFormReviewerTokenA)
        ->patchJson("/_form-builder/reviews-other-test/reviews/{$commentId}", [
            'status' => 'approved',
        ])
        ->assertNotFound()
        ->assertJsonPath('error', 'review_not_found');

    // Record target scoping: token bound to project A cannot access project B.
    $projectA = Project::query()->create(['title' => 'Project A', 'status' => 'draft']);
    $projectB = Project::query()->create(['title' => 'Project B', 'status' => 'draft']);
    $recordTokenA = ReviewsEnabledTestForm::make()->forRecord($projectA)->toInertiaProps(hrRequestFor($reviewer, 'tenant-a'))['contextToken'];

    $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $recordTokenA)
        ->getJson("/_form-builder/reviews-enabled-test/reviews?targetType=record&targetId={$projectB->id}")
        ->assertForbidden()
        ->assertJsonPath('error', 'review_forbidden');

    $this->postJson('/_form-builder/reviews-enabled-test/reviews', [
        'targetType' => 'record',
        'targetId' => (string) $projectB->id,
        'fieldPath' => 'title',
        'body' => 'Wrong record',
    ])
        ->assertForbidden()
        ->assertJsonPath('error', 'review_forbidden');

    // Token bound to project A succeeds on project A.
    $this->postJson('/_form-builder/reviews-enabled-test/reviews', [
        'targetType' => 'record',
        'targetId' => (string) $projectA->id,
        'fieldPath' => 'title',
        'body' => 'Looks great on record A',
        'status' => 'approved',
    ])
        ->assertCreated()
        ->assertJsonPath('comment.status', 'approved');
});

it('fails closed with 403 review_forbidden when reviews are disabled, canReview returns false, or canReview resolver is null', function (): void {
    $user = TestUser::query()->create(['name' => 'NonReviewer', 'email' => 'nr@test.local', 'role' => 'user']);
    $reviewer = TestUser::query()->create(['name' => 'Reviewer', 'email' => 'rv-fc@test.local', 'role' => 'reviewer']);

    // 1. Disabled reviews(false) rejects GET, POST, PATCH.
    $disabledToken = ReviewsDisabledTestForm::make()->toInertiaProps(hrRequestFor($reviewer))['contextToken'];
    $this->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $disabledToken)
        ->getJson('/_form-builder/reviews-disabled-test/reviews?targetType=record&targetId=1')
        ->assertForbidden()
        ->assertJsonPath('error', 'review_forbidden');
    $this->postJson('/_form-builder/reviews-disabled-test/reviews', [
        'targetType' => 'record',
        'targetId' => '1',
        'fieldPath' => 'title',
        'body' => 'Blocked',
    ])
        ->assertForbidden()
        ->assertJsonPath('error', 'review_forbidden');
    $this->patchJson('/_form-builder/reviews-disabled-test/reviews/00000000-0000-4000-8000-000000000001', [
        'status' => 'resolved',
    ])
        ->assertForbidden()
        ->assertJsonPath('error', 'review_forbidden');

    // 2. Omitted canReview (null resolver) fails closed on SchemaSerializer, POST, and PATCH.
    $nullProps = ReviewsNullResolverTestForm::make()->toInertiaProps(hrRequestFor($reviewer));
    expect($nullProps['reviews']['enabled'])->toBeTrue();
    expect($nullProps['reviews']['canReview'])->toBeFalse();

    $nullToken = $nullProps['contextToken'];
    $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $nullToken)
        ->postJson('/_form-builder/reviews-null-resolver-test/reviews', [
            'targetType' => 'record',
            'targetId' => '1',
            'fieldPath' => 'title',
            'body' => 'Null resolver must deny',
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'review_forbidden');
    $this->patchJson('/_form-builder/reviews-null-resolver-test/reviews/00000000-0000-4000-8000-000000000001', [
        'status' => 'resolved',
    ])
        ->assertForbidden()
        ->assertJsonPath('error', 'review_forbidden');

    // 3. canReview returning false rejects POST and PATCH.
    $userToken = ReviewsEnabledTestForm::make()->toInertiaProps(hrRequestFor($user))['contextToken'];
    $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($user)
        ->withHeader('X-Form-Context-Token', $userToken)
        ->postJson('/_form-builder/reviews-enabled-test/reviews', [
            'targetType' => 'record',
            'targetId' => '1',
            'fieldPath' => 'title',
            'body' => 'Unauthorized write',
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'review_forbidden');
    $this->patchJson('/_form-builder/reviews-enabled-test/reviews/00000000-0000-4000-8000-000000000001', [
        'status' => 'approved',
    ])
        ->assertForbidden()
        ->assertJsonPath('error', 'review_forbidden');
});

it('enforces valid review comment status transitions and tracks resolved metadata', function (): void {
    $reviewer = TestUser::query()->create(['name' => 'Lead Reviewer', 'email' => 'lead-rv@test.local', 'role' => 'reviewer']);
    $project = Project::query()->create(['title' => 'Transition Project', 'status' => 'draft']);
    $token = ReviewsEnabledTestForm::make()->forRecord($project)->toInertiaProps(hrRequestFor($reviewer))['contextToken'];

    // comment -> resolved (sets resolved_by / resolved_at) -> approved (clears) -> changes_requested -> approved -> resolved
    $commentId = (string) $this->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/reviews-enabled-test/reviews', [
            'targetType' => 'record',
            'targetId' => (string) $project->id,
            'fieldPath' => 'title',
            'body' => 'Initial note',
            'status' => 'comment',
        ])
        ->assertCreated()
        ->json('comment.id');

    $resolved = $this->patchJson("/_form-builder/reviews-enabled-test/reviews/{$commentId}", ['status' => 'resolved'])
        ->assertOk()
        ->assertJsonPath('comment.status', 'resolved');
    expect($resolved->json('comment.resolvedAt'))->not->toBeNull();
    expect(DB::table('form_review_comments')->where('id', $commentId)->value('resolved_by'))->toBe('user:'.$reviewer->id);

    // Same status transition is idempotent.
    $this->patchJson("/_form-builder/reviews-enabled-test/reviews/{$commentId}", ['status' => 'resolved'])
        ->assertOk()
        ->assertJsonPath('comment.status', 'resolved');

    // resolved -> approved clears resolved metadata.
    $approved = $this->patchJson("/_form-builder/reviews-enabled-test/reviews/{$commentId}", ['status' => 'approved'])
        ->assertOk()
        ->assertJsonPath('comment.status', 'approved')
        ->assertJsonPath('comment.resolvedAt', null);
    expect($approved->json('comment.resolvedAt'))->toBeNull();
    expect(DB::table('form_review_comments')->where('id', $commentId)->value('resolved_by'))->toBeNull();

    // approved -> changes_requested -> approved -> resolved
    $this->patchJson("/_form-builder/reviews-enabled-test/reviews/{$commentId}", ['status' => 'changes_requested'])
        ->assertOk()
        ->assertJsonPath('comment.status', 'changes_requested');
    $this->patchJson("/_form-builder/reviews-enabled-test/reviews/{$commentId}", ['status' => 'approved'])
        ->assertOk()
        ->assertJsonPath('comment.status', 'approved');
    $this->patchJson("/_form-builder/reviews-enabled-test/reviews/{$commentId}", ['status' => 'resolved'])
        ->assertOk()
        ->assertJsonPath('comment.status', 'resolved');

    // changes_requested -> resolved
    $crId = (string) $this->postJson('/_form-builder/reviews-enabled-test/reviews', [
        'targetType' => 'record',
        'targetId' => (string) $project->id,
        'fieldPath' => 'status',
        'body' => 'Fix status',
        'status' => 'changes_requested',
    ])->assertCreated()->json('comment.id');

    $this->patchJson("/_form-builder/reviews-enabled-test/reviews/{$crId}", ['status' => 'resolved'])
        ->assertOk()
        ->assertJsonPath('comment.status', 'resolved');

    // resolved -> changes_requested
    $this->patchJson("/_form-builder/reviews-enabled-test/reviews/{$crId}", ['status' => 'changes_requested'])
        ->assertOk()
        ->assertJsonPath('comment.status', 'changes_requested')
        ->assertJsonPath('comment.resolvedAt', null);
});

it('rejects invalid review comment status transitions with 422', function (string $initialStatus, string $invalidNext): void {
    $reviewer = TestUser::query()->create(['name' => 'Strict Reviewer', 'email' => 'strict-rv@test.local', 'role' => 'reviewer']);
    $project = Project::query()->create(['title' => 'Strict Project', 'status' => 'draft']);
    $token = ReviewsEnabledTestForm::make()->forRecord($project)->toInertiaProps(hrRequestFor($reviewer))['contextToken'];

    $commentId = (string) $this->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/reviews-enabled-test/reviews', [
            'targetType' => 'record',
            'targetId' => (string) $project->id,
            'fieldPath' => 'title',
            'body' => 'Check transition',
            'status' => $initialStatus,
        ])
        ->assertCreated()
        ->json('comment.id');

    $this->patchJson("/_form-builder/reviews-enabled-test/reviews/{$commentId}", [
        'status' => $invalidNext,
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['status']);
})->with([
    'comment to approved' => ['comment', 'approved'],
    'comment to changes_requested' => ['comment', 'changes_requested'],
    'approved to comment' => ['approved', 'comment'],
    'changes_requested to comment' => ['changes_requested', 'comment'],
    'resolved to comment' => ['resolved', 'comment'],
]);

it('serializes lockedFields, flaggedFields, and stdClass {} for empty reviewComments via DraftReviewSerializer and SchemaSerializer', function (): void {
    $reviewer = TestUser::query()->create(['name' => 'Reviewer', 'email' => 'ser-rv@test.local', 'role' => 'reviewer']);
    $project = Project::query()->create(['title' => 'Review Serialized', 'status' => 'draft', 'internal_code' => 'A-1']);

    // Empty comments: SchemaSerializer converts reviewComments to stdClass `{}`.
    $emptyProps = ReviewsEnabledTestForm::make()->forRecord($project)->toInertiaProps(hrRequestFor($reviewer));
    expect($emptyProps['reviewComments'])->toBeInstanceOf(stdClass::class);
    expect(json_encode($emptyProps['reviewComments'], JSON_THROW_ON_ERROR))->toBe('{}');
    expect($emptyProps['reviews'])->toBe([
        'enabled' => true,
        'canReview' => true,
        'endpoint' => '/_form-builder/reviews-enabled-test/reviews',
        'lockApprovedOnChangesRequested' => true,
        'lockedFields' => [],
        'flaggedFields' => [],
    ]);

    // Disabled DraftReviewSerializer returns safe disabled config.
    $disabledSerialized = DraftReviewSerializer::serialize(
        groupedComments: [],
        enabled: false,
        canReview: true,
        endpoint: '/_form-builder/reviews-enabled-test/reviews',
        lockApprovedOnChangesRequested: true,
    );
    expect($disabledSerialized['reviews'])->toBe([
        'enabled' => false,
        'canReview' => false,
        'endpoint' => null,
        'lockApprovedOnChangesRequested' => true,
        'lockedFields' => [],
        'flaggedFields' => [],
    ]);
    expect($disabledSerialized['reviewComments'])->toBe([]);

    $store = app(ReviewCommentStore::class);
    $store->create('reviews-enabled-test', 'record', (string) $project->id, 'title', 'user:'.$reviewer->id, 'Reviewer', 'Looks good', 'approved');
    $store->create('reviews-enabled-test', 'record', (string) $project->id, 'internal_code', 'user:'.$reviewer->id, 'Reviewer', 'Approved too', 'approved');

    // Only approved fields (no changes_requested): nothing is locked yet.
    $approvedOnlyProps = ReviewsEnabledTestForm::make()->forRecord($project)->toInertiaProps(hrRequestFor($reviewer));
    expect($approvedOnlyProps['reviews']['lockedFields'])->toBe([]);
    expect($approvedOnlyProps['reviews']['flaggedFields'])->toBe([]);

    // Adding changes_requested locks approved fields (sorted) and flags requested field.
    $store->create('reviews-enabled-test', 'record', (string) $project->id, 'status', 'user:'.$reviewer->id, 'Reviewer', 'Update status', 'changes_requested');

    $lockedProps = ReviewsEnabledTestForm::make()->forRecord($project)->toInertiaProps(hrRequestFor($reviewer));
    expect($lockedProps['reviews']['lockedFields'])->toBe(['internal_code', 'title']);
    expect($lockedProps['reviews']['flaggedFields'])->toBe(['status']);
    expect(array_keys($lockedProps['reviewComments']))->toEqualCanonicalizing(['title', 'internal_code', 'status']);

    // Direct DraftReviewSerializer with lockApprovedOnChangesRequested: false keeps flaggedFields without locking approved fields.
    $grouped = $store->listGrouped('reviews-enabled-test', 'record', (string) $project->id);
    $noLockSerialized = DraftReviewSerializer::serialize(
        groupedComments: $grouped,
        enabled: true,
        canReview: true,
        endpoint: '/_form-builder/reviews-enabled-test/reviews',
        lockApprovedOnChangesRequested: false,
    );
    expect($noLockSerialized['reviews']['lockedFields'])->toBe([]);
    expect($noLockSerialized['reviews']['flaggedFields'])->toBe(['status']);
    expect($noLockSerialized['reviews']['lockApprovedOnChangesRequested'])->toBeFalse();
});

it('silently restores approved locked fields on record and draft submit while allowing unlocked fields to update', function (): void {
    $submitter = TestUser::query()->create(['name' => 'Submitter', 'email' => 'sub-lock@test.local', 'role' => 'user']);
    $reviewer = TestUser::query()->create(['name' => 'Reviewer', 'email' => 'rev-lock@test.local', 'role' => 'reviewer']);

    $project = Project::query()->create([
        'title' => 'Approved Title',
        'status' => 'needs_revision',
        'internal_code' => 'KEEP-CODE',
        'conditional_code' => 'ORIG-COND',
    ])->refresh();

    $store = app(ReviewCommentStore::class);
    $store->create('reviews-enabled-test', 'record', (string) $project->id, 'title', 'user:'.$reviewer->id, 'Reviewer', 'Approved', 'approved');
    $store->create('reviews-enabled-test', 'record', (string) $project->id, 'internal_code', 'user:'.$reviewer->id, 'Reviewer', 'Approved', 'approved');
    $store->create('reviews-enabled-test', 'record', (string) $project->id, 'status', 'user:'.$reviewer->id, 'Reviewer', 'Fix status', 'changes_requested');

    // Record-backed submission: tampered locked fields restore silently; unlocked field updates cleanly.
    $recordProps = ReviewsEnabledTestForm::make()->forRecord($project)->toInertiaProps(hrRequestFor($submitter));
    $submitReq = Request::create('/reviews-enabled-test', 'POST', [
        'title' => 'TAMPERED TITLE',
        'internal_code' => 'HACKED-CODE',
        'status' => 'revised',
        'conditional_code' => 'NEW-COND',
    ]);
    $submitReq->headers->set('X-Form-Context-Token', $recordProps['contextToken']);
    $submitReq->headers->set('Accept', 'application/json');
    $submitReq->setUserResolver(static fn (): TestUser => $submitter);

    $result = ReviewsEnabledTestForm::make()->forRecord($project)->submit($submitReq);
    expect($result['title'])->toBe('Approved Title');
    expect($result['internal_code'])->toBe('KEEP-CODE');
    expect($result['status'])->toBe('revised');
    expect($result['conditional_code'])->toBe('NEW-COND');

    $fresh = $project->fresh();
    expect($fresh?->title)->toBe('Approved Title');
    expect($fresh?->internal_code)->toBe('KEEP-CODE');
    expect($fresh?->status)->toBe('revised');
    expect($fresh?->conditional_code)->toBe('NEW-COND');

    // Draft-backed submission: locked approved field restores to saved draft value.
    $submitterToken = ReviewsEnabledTestForm::make()->toInertiaProps(hrRequestFor($submitter))['contextToken'];
    $draftId = (string) $this->actingAs($submitter)
        ->withHeader('X-Form-Context-Token', $submitterToken)
        ->postJson('/_form-builder/reviews-enabled-test/drafts', [
            'values' => [
                'title' => 'Draft Approved Title',
                'status' => 'needs_fix',
            ],
        ])
        ->assertCreated()
        ->json('draft.id');

    $store->create('reviews-enabled-test', 'draft', $draftId, 'title', 'user:'.$reviewer->id, 'Reviewer', 'Approved', 'approved');
    $store->create('reviews-enabled-test', 'draft', $draftId, 'status', 'user:'.$reviewer->id, 'Reviewer', 'Fix', 'changes_requested');

    $draftSubmitReq = Request::create('/reviews-enabled-test', 'POST', [
        'title' => 'TAMPERED DRAFT TITLE',
        'status' => 'fixed_in_draft',
    ]);
    $draftSubmitReq->headers->set('X-Form-Context-Token', $submitterToken);
    $draftSubmitReq->headers->set('Accept', 'application/json');
    $draftSubmitReq->setUserResolver(static fn (): TestUser => $submitter);

    $draftResult = ReviewsEnabledTestForm::make()->withDraft($draftId)->submit($draftSubmitReq);
    expect($draftResult['title'])->toBe('Draft Approved Title');
    expect($draftResult['status'])->toBe('fixed_in_draft');

    // When lockApprovedOnChangesRequested is false, approved fields are NOT locked on submit.
    $unlockedProject = Project::query()->create(['title' => 'Original Unlocked', 'status' => 'needs_fix'])->refresh();
    $store->create('reviews-no-lock-test', 'record', (string) $unlockedProject->id, 'title', 'user:'.$reviewer->id, 'Reviewer', 'Approved', 'approved');
    $store->create('reviews-no-lock-test', 'record', (string) $unlockedProject->id, 'status', 'user:'.$reviewer->id, 'Reviewer', 'Fix', 'changes_requested');

    $unlockedProps = ReviewsNoLockTestForm::make()->forRecord($unlockedProject)->toInertiaProps(hrRequestFor($submitter));
    $unlockedReq = Request::create('/reviews-no-lock-test', 'POST', [
        'title' => 'Updated Allowed',
        'status' => 'fixed',
    ]);
    $unlockedReq->headers->set('X-Form-Context-Token', $unlockedProps['contextToken']);
    $unlockedReq->headers->set('Accept', 'application/json');
    $unlockedReq->setUserResolver(static fn (): TestUser => $submitter);

    $unlockedResult = ReviewsNoLockTestForm::make()->forRecord($unlockedProject)->submit($unlockedReq);
    expect($unlockedResult['title'])->toBe('Updated Allowed');
    expect($unlockedProject->fresh()?->title)->toBe('Updated Allowed');
});

it('serializes FormMode::Comparison with originalValues and proposedValues and strips unauthorized fields', function (): void {
    $member = TestUser::query()->create(['name' => 'Member', 'email' => 'member-cmp@test.local', 'role' => 'user']);
    $admin = TestUser::query()->create(['name' => 'Admin', 'email' => 'admin-cmp@test.local', 'role' => 'admin']);

    $original = [
        'title' => 'Before Title',
        'status' => 'draft',
        'secret_note' => 'Confidential Original',
    ];
    $proposed = [
        'title' => 'After Title',
        'status' => 'published',
        'secret_note' => 'Confidential Proposed',
    ];

    $memberProps = ComparisonModeTestForm::make()
        ->compare($original, $proposed)
        ->toInertiaProps(hrRequestFor($member));

    expect($memberProps['mode'])->toBe('comparison');
    expect($memberProps['originalValues'])->toBe([
        'title' => 'Before Title',
        'status' => 'draft',
    ]);
    expect($memberProps['proposedValues'])->toBe([
        'title' => 'After Title',
        'status' => 'published',
    ]);
    expect($memberProps['originalValues'])->not->toHaveKey('secret_note');
    expect($memberProps['proposedValues'])->not->toHaveKey('secret_note');

    $adminProps = ComparisonModeTestForm::make()
        ->compare($original, $proposed)
        ->toInertiaProps(hrRequestFor($admin));

    expect($adminProps['mode'])->toBe('comparison');
    expect($adminProps['originalValues'])->toBe($original);
    expect($adminProps['proposedValues'])->toBe($proposed);

    // Empty comparison payloads encode as stdClass `{}`.
    $emptyProps = ComparisonModeTestForm::make()
        ->compare([], [])
        ->toInertiaProps(hrRequestFor($member));
    expect($emptyProps['originalValues'])->toBeInstanceOf(stdClass::class);
    expect($emptyProps['proposedValues'])->toBeInstanceOf(stdClass::class);
    expect(json_encode($emptyProps['originalValues'], JSON_THROW_ON_ERROR))->toBe('{}');
    expect(json_encode($emptyProps['proposedValues'], JSON_THROW_ON_ERROR))->toBe('{}');
});
