<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Collaboration\DraftHandoffStore;
use Eidos\Forms\Collaboration\DraftReviewSerializer;
use Eidos\Forms\Collaboration\ReviewCommentStore;
use Eidos\Forms\Collaboration\ReviewLockEnforcer;
use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Support\NullTenantResolver;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Tests\Fixtures\Support\CustomTestMiddleware;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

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

final class HandoffBlockingTestMiddleware
{
    public static int $hits = 0;

    public static mixed $sawForm = null;

    public function handle(Request $request, Closure $next): Response
    {
        self::$hits++;
        self::$sawForm = $request->attributes->get(RunFormMiddleware::FORM_ATTRIBUTE);

        return new JsonResponse(['error' => 'blocked_by_middleware'], 403);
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

    // Missing both toOwnerKey and toRole on non-guest form fails closed with 422 and security headers.
    $missingRecipientResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->postJson("/_form-builder/handoff-enabled-test/drafts/{$draftId}/handoff", [
            'stage' => 'legal',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['toOwnerKey'])
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect((string) $missingRecipientResp->headers->get('Cache-Control'))->toContain('no-store');

    // Invalid stage outside configured stages is rejected with 422.
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->postJson("/_form-builder/handoff-enabled-test/drafts/{$draftId}/handoff", [
            'stage' => 'unconfigured_stage',
            'toRole' => 'legal',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['stage']);

    // Non-UUID draft ID returns 404 draft_not_found.
    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->postJson('/_form-builder/handoff-enabled-test/drafts/not-a-uuid/handoff', [
            'stage' => 'legal',
            'toRole' => 'legal',
        ])
        ->assertNotFound()
        ->assertJsonPath('error', 'draft_not_found');

    // Happy path: owner creates handoff (201 { id, url, stage, expiresAt }) with security headers.
    $handoffResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->postJson("/_form-builder/handoff-enabled-test/drafts/{$draftId}/handoff", [
            'stage' => 'legal',
            'toRole' => 'legal',
            'expiresInHours' => 24,
        ])
        ->assertCreated()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertJsonStructure(['id', 'url', 'stage', 'expiresAt'])
        ->assertJsonPath('stage', 'legal');
    expect((string) $handoffResp->headers->get('Cache-Control'))->toContain('no-store');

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

    // GET remains strictly read-only (does not claim even on normal GET or prefetch).
    $claimedAtAfterGet = DB::table('form_draft_handoffs')->where('id', $handoffId)->value('claimed_at');
    expect($claimedAtAfterGet)->toBeNull();

    // Atomic claim sets claimed_at and updated_at: first markClaimed() returns true, second returns false, wrong tenant returns false.
    $handoffStore = app(DraftHandoffStore::class);
    $beforeClaim = DB::table('form_draft_handoffs')->where('id', $handoffId)->value('updated_at');
    $this->travelTo(CarbonImmutable::now('UTC')->addSeconds(5));
    expect($handoffStore->markClaimed($handoffId, 'tenant-a'))->toBeTrue();
    $claimedRow = DB::table('form_draft_handoffs')->where('id', $handoffId)->first();
    expect($claimedRow->claimed_at)->not->toBeNull();
    expect((string) $claimedRow->updated_at)->not->toBe((string) $beforeClaim);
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

    // resolved -> comment is now allowed and clears resolved metadata.
    $this->patchJson("/_form-builder/reviews-enabled-test/reviews/{$crId}", ['status' => 'resolved'])
        ->assertOk()
        ->assertJsonPath('comment.status', 'resolved');
    $reopenedComment = $this->patchJson("/_form-builder/reviews-enabled-test/reviews/{$crId}", ['status' => 'comment'])
        ->assertOk()
        ->assertJsonPath('comment.status', 'comment')
        ->assertJsonPath('comment.resolvedAt', null);
    expect($reopenedComment->json('comment.resolvedAt'))->toBeNull();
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
        ->assertJsonValidationErrors(['status'])
        ->assertJsonPath('message', 'The requested review status transition is not allowed.');
})->with([
    'comment to approved' => ['comment', 'approved'],
    'comment to changes_requested' => ['comment', 'changes_requested'],
    'approved to comment' => ['approved', 'comment'],
    'changes_requested to comment' => ['changes_requested', 'comment'],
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
        'targetType' => 'record',
        'targetId' => (string) $project->id,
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
        'targetType' => null,
        'targetId' => null,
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

it('closes Gate 3C review contract, IDOR, filtering, updatedAt ordering, comparison redaction, and handoff stage/claim regressions', function (): void {
    $owner = TestUser::query()->create(['name' => 'Handoff Owner', 'email' => 'ho-3c@test.local', 'role' => 'user']);
    $reviewer = TestUser::query()->create(['name' => 'Handoff Reviewer', 'email' => 'hr-3c@test.local', 'role' => 'reviewer']);

    // 1. DraftHandoffController::show() executes form middleware and stays read-only on GET/prefetch;
    //    stage is restored on BOTH /validate (Precognition) and submit(), and prior-stage draft values
    //    restore into $originalState for canEdit(false) fields.
    $stageForm = new class extends AbstractForm
    {
        public static int $middlewareHits = 0;

        public function id(): string
        {
            return 'handoff-stage-regression';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/handoff-stage-regression', 'POST')
                ->drafts(enabled: true, driver: 'database', ttlDays: 30)
                ->handoff(enabled: true, stages: ['intake', 'legal'])
                ->reviews(
                    enabled: true,
                    canReview: static fn (array $ctx): bool => isset($ctx['user']) && ($ctx['user']->role ?? null) === 'reviewer'
                        && ($ctx['stage'] ?? null) === 'legal',
                );
        }

        public function middleware(): array
        {
            return [CustomTestMiddleware::class];
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')->label('Title')->required(),
                TextInput::make('legal_note')
                    ->label('Legal Note')
                    ->required()
                    ->canSee(static fn (array $ctx): bool => ($ctx['stage'] ?? null) === 'legal'),
                TextInput::make('intake_locked')
                    ->label('Intake Locked')
                    ->canEdit(static fn (array $ctx): bool => ($ctx['stage'] ?? null) !== 'legal'),
                TextInput::make('admin_secret')
                    ->label('Admin Secret')
                    ->canSee(static fn (array $ctx): bool => ($ctx['user']->role ?? null) === 'admin'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    $stageFormClass = $stageForm::class;
    FormBuilder::register($stageFormClass);

    $ownerToken = $stageForm->toInertiaProps(hrRequestFor($owner))['contextToken'];
    $draftId = (string) $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $ownerToken)
        ->postJson('/_form-builder/handoff-stage-regression/drafts', [
            'values' => [
                'title' => 'Stage Deal',
                'intake_locked' => 'Original Intake Value',
                'admin_secret' => 'Top Secret Value',
            ],
        ])
        ->assertCreated()
        ->json('draft.id');

    $handoffCreate = $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $ownerToken)
        ->postJson("/_form-builder/handoff-stage-regression/drafts/{$draftId}/handoff", [
            'stage' => 'legal',
            'toRole' => 'reviewer',
        ])
        ->assertCreated();
    $handoffId = (string) $handoffCreate->json('id');
    $handoffUrl = (string) $handoffCreate->json('url');

    // Prefetch GET keeps claimed_at null and runs form middleware (CustomTestMiddleware sets X-Form-Middleware-Ran).
    $showResp = $this->withoutHeader('X-Form-Context-Token')
        ->actingAs($reviewer)
        ->withHeader('Sec-Purpose', 'prefetch')
        ->getJson($handoffUrl)
        ->assertOk()
        ->assertHeader('X-Form-Middleware-Ran', '1');
    expect(DB::table('form_draft_handoffs')->where('id', $handoffId)->value('claimed_at'))->toBeNull();

    $recipientToken = (string) $showResp->json('contextToken');

    // Precognition /validate restores handoffStage so required legal_note is enforced!
    $this->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $recipientToken)
        ->postJson('/_form-builder/handoff-stage-regression/validate', [
            'title' => 'Stage Deal',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['legal_note']);

    // Review comment endpoint derives targetType/targetId from handoffDraftId AND propagates handoffStage into canReview($ctx)!
    $commentResp = $this->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $recipientToken)
        ->postJson('/_form-builder/handoff-stage-regression/reviews', [
            'fieldPath' => 'title',
            'body' => '',
            'status' => 'approved',
        ])
        ->assertCreated()
        ->assertJsonPath('comment.body', '')
        ->assertJsonPath('comment.status', 'approved')
        ->assertJsonPath('lockedFields', [])
        ->assertJsonPath('flaggedFields', []);
    expect($commentResp->json('reviews'))->toBe(['lockedFields' => [], 'flaggedFields' => []]);

    // Hidden field comment is filtered out of ReviewCommentController::index() AND SchemaSerializer!
    app(ReviewCommentStore::class)->create(
        'handoff-stage-regression',
        'draft',
        $draftId,
        'admin_secret',
        'user:999',
        'Admin',
        'Secret review note',
        'changes_requested',
    );
    $indexResp = $this->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $recipientToken)
        ->getJson('/_form-builder/handoff-stage-regression/reviews')
        ->assertOk();
    expect($indexResp->json('data'))->toHaveKey('title');
    expect($indexResp->json('data'))->not->toHaveKey('admin_secret');

    // Empty body on status='comment' is rejected with 422.
    $this->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $recipientToken)
        ->postJson('/_form-builder/handoff-stage-regression/reviews', [
            'fieldPath' => 'title',
            'body' => '   ',
            'status' => 'comment',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['body']);

    // Prototype segment names are rejected in both controller and store.
    foreach (['__proto__', 'items.constructor.x', 'prototype'] as $badPath) {
        $this->actingAs($reviewer)
            ->withHeader('X-Form-Context-Token', $recipientToken)
            ->postJson('/_form-builder/handoff-stage-regression/reviews', [
                'fieldPath' => $badPath,
                'body' => 'Bad path',
                'status' => 'comment',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fieldPath']);

        expect(static fn () => app(ReviewCommentStore::class)->create(
            'handoff-stage-regression',
            'draft',
            $draftId,
            $badPath,
            'user:1',
            'Tester',
            'Bad path',
        ))->toThrow(InvalidArgumentException::class);
    }

    // Submit with handoff token restores stage AND restores prior-stage draft value for canEdit(false) intake_locked,
    // AND marks the handoff claimed on submit!
    $submitReq = Request::create('/handoff-stage-regression', 'POST', [
        'title' => 'Stage Deal Final',
        'legal_note' => 'Approved by legal',
        'intake_locked' => 'TAMPERED BY LEGAL',
    ]);
    $submitReq->headers->set('X-Form-Context-Token', $recipientToken);
    $submitReq->headers->set('Accept', 'application/json');
    $submitReq->setUserResolver(static fn (): TestUser => $reviewer);

    $submitted = (new $stageFormClass)->submit($submitReq);
    // 'title' was approved while 'admin_secret' had changes_requested, so server-side lock restores draft 'Stage Deal'.
    expect($submitted['title'])->toBe('Stage Deal');
    expect($submitted['legal_note'])->toBe('Approved by legal');
    expect($submitted['intake_locked'])->toBe('Original Intake Value');
    expect(DB::table('form_draft_handoffs')->where('id', $handoffId)->value('claimed_at'))->not->toBeNull();

    // 2. Non-handoff active draft stamps activeDraftId in contextToken and enforces locks without ->withDraft().
    $activeDraftProps = ReviewsEnabledTestForm::make()->withDraft($draftId)->toInertiaProps(hrRequestFor($owner));
    $activeDraftToken = (string) $activeDraftProps['contextToken'];
    $store = app(ReviewCommentStore::class);
    $ownDraftResp = $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $activeDraftToken)
        ->postJson('/_form-builder/reviews-enabled-test/drafts', [
            'values' => ['title' => 'Locked Draft', 'status' => 'needs_fix'],
        ])
        ->assertCreated();
    $ownDraftId = (string) $ownDraftResp->json('draft.id');
    $ownProps = ReviewsEnabledTestForm::make()->withDraft($ownDraftId)->toInertiaProps(hrRequestFor($owner));
    $ownToken = (string) $ownProps['contextToken'];

    $store->create('reviews-enabled-test', 'draft', $ownDraftId, 'title', 'user:'.$reviewer->id, 'Reviewer', '', 'approved');
    $store->create('reviews-enabled-test', 'draft', $ownDraftId, 'status', 'user:'.$reviewer->id, 'Reviewer', '', 'changes_requested');

    $submitNoChain = Request::create('/reviews-enabled-test', 'POST', [
        'title' => 'TAMPERED',
        'status' => 'fixed',
    ]);
    $submitNoChain->headers->set('X-Form-Context-Token', $ownToken);
    $submitNoChain->headers->set('Accept', 'application/json');
    $submitNoChain->setUserResolver(static fn (): TestUser => $owner);

    $noChainResult = ReviewsEnabledTestForm::make()->submit($submitNoChain);
    expect($noChainResult['title'])->toBe('Locked Draft');
    expect($noChainResult['status'])->toBe('fixed');

    // 3. IDOR fix: targetType=record with null context->subjectId ALWAYS returns 403 even when canReview is true!
    $nullSubjectReviewerToken = ReviewsEnabledTestForm::make()->toInertiaProps(hrRequestFor($reviewer))['contextToken'];
    $project = Project::query()->create(['title' => 'Protected Project', 'status' => 'draft']);
    $this->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $nullSubjectReviewerToken)
        ->getJson("/_form-builder/reviews-enabled-test/reviews?targetType=record&targetId={$project->id}")
        ->assertForbidden()
        ->assertJsonPath('error', 'review_forbidden');
    $this->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $nullSubjectReviewerToken)
        ->postJson('/_form-builder/reviews-enabled-test/reviews', [
            'targetType' => 'record',
            'targetId' => (string) $project->id,
            'fieldPath' => 'title',
            'body' => 'IDOR attempt',
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'review_forbidden');

    // 4. ReviewLockEnforcer orders decisions by updatedAt so PATCH on an earlier comment wins.
    $this->travelTo(CarbonImmutable::parse('2026-12-21 10:00:00 UTC'));
    $first = $store->create('reviews-enabled-test', 'record', (string) $project->id, 'title', 'user:'.$reviewer->id, 'Reviewer', 'Early', 'changes_requested');
    $this->travelTo(CarbonImmutable::parse('2026-12-21 10:05:00 UTC'));
    $store->create('reviews-enabled-test', 'record', (string) $project->id, 'title', 'user:'.$reviewer->id, 'Reviewer', 'Later', 'approved');
    $this->travelTo(CarbonImmutable::parse('2026-12-21 10:10:00 UTC'));
    $store->updateStatus($first->id, 'reviews-enabled-test', 'resolved', 'user:'.$reviewer->id);

    $locks = ReviewLockEnforcer::resolveLocks(
        $store->listGrouped('reviews-enabled-test', 'record', (string) $project->id),
        true,
    );
    expect($locks['flaggedFields'])->toBe([]);

    // 5. listGrouped() respects safety cap $limit.
    expect($store->listGrouped('reviews-enabled-test', 'record', (string) $project->id, limit: 1)['title'])->toHaveCount(1);

    // 6. DraftHandoffStore persists and hydrates nullable subjectId.
    $withSubject = app(DraftHandoffStore::class)->create(
        draftId: $ownDraftId,
        formKey: 'reviews-enabled-test',
        fromOwnerKey: 'user:'.$owner->id,
        expiresAt: CarbonImmutable::now('UTC')->addHours(2),
        stage: 'legal',
        toRole: 'reviewer',
        subjectId: (string) $project->id,
    );
    expect($withSubject['record']->subjectId)->toBe((string) $project->id);
    expect(app(DraftHandoffStore::class)->findByToken($withSubject['token'], 'reviews-enabled-test')?->subjectId)
        ->toBe((string) $project->id);

    // 7. FormMode::Comparison strips PasswordInput, sensitive(), redacted(), and encrypted() paths.
    $secretCompareForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'comparison-secret-test';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/comparison-secret-test', 'POST')->mode(FormMode::Comparison);
        }

        public function schema(): array
        {
            return [
                TextInput::make('title'),
                PasswordInput::make('password'),
                TextInput::make('ssn')->sensitive(),
                TextInput::make('api_key')->redacted(),
                TextInput::make('tax_id')->encrypted(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    $cmpProps = $secretCompareForm->compare(
        ['title' => 'Old', 'password' => 'p1', 'ssn' => '111', 'api_key' => 'k1', 'tax_id' => 't1'],
        ['title' => 'New', 'password' => 'p2', 'ssn' => '222', 'api_key' => 'k2', 'tax_id' => 't2'],
    )->toInertiaProps(hrRequestFor($owner));
    expect($cmpProps['originalValues'])->toBe(['title' => 'Old']);
    expect($cmpProps['proposedValues'])->toBe(['title' => 'New']);
});

it('decouples anonymous handoffs from allowGuestLinks and executes form middleware before access checks and draft decryption', function (): void {
    $owner = TestUser::query()->create(['name' => 'Owner', 'email' => 'ho-decouple@test.local', 'role' => 'user']);

    // 1. allowGuestLinks(true) + handoff(true) (default allowAnonymous: false) still rejects recipient-less handoffs (422)
    //    and unauthenticated GET (403).
    $guestOnlyForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'handoff-guest-decoupled';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/handoff-guest-decoupled', 'POST')
                ->drafts(enabled: true, driver: 'database', ttlDays: 30)
                ->allowGuestLinks(true)
                ->handoff(enabled: true, stages: ['review']);
        }

        public function schema(): array
        {
            return [TextInput::make('title')->required()];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    FormBuilder::register($guestOnlyForm::class);

    $ownerToken = $guestOnlyForm->toInertiaProps(hrRequestFor($owner))['contextToken'];
    $draftId = (string) $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $ownerToken)
        ->postJson('/_form-builder/handoff-guest-decoupled/drafts', ['values' => ['title' => 'Needs Recipient']])
        ->assertCreated()
        ->json('draft.id');

    $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $ownerToken)
        ->postJson("/_form-builder/handoff-guest-decoupled/drafts/{$draftId}/handoff", ['stage' => 'review'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['toOwnerKey']);

    $createdRestricted = app(DraftHandoffStore::class)->create(
        draftId: $draftId,
        formKey: 'handoff-guest-decoupled',
        fromOwnerKey: 'user:'.$owner->id,
        expiresAt: CarbonImmutable::now('UTC')->addHours(2),
        stage: 'review',
    );
    $restrictedUrl = URL::temporarySignedRoute(
        'form-builder.handoff.show',
        CarbonImmutable::now('UTC')->addHours(2),
        ['formKey' => 'handoff-guest-decoupled', 'token' => $createdRestricted['token']],
    );

    $this->app['auth']->forgetGuards();
    $this->withoutHeader('X-Form-Context-Token')
        ->getJson($restrictedUrl)
        ->assertForbidden()
        ->assertJsonPath('error', 'handoff_forbidden');

    // 2. allowGuestLinks(false) + handoff(..., allowAnonymous: true) allows recipient-less creation (201) and unauthenticated GET (200).
    $anonHandoffForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'handoff-anon-allowed';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/handoff-anon-allowed', 'POST')
                ->drafts(enabled: true, driver: 'database', ttlDays: 30)
                ->allowGuestLinks(false)
                ->handoff(enabled: true, stages: ['review'], allowAnonymous: true);
        }

        public function schema(): array
        {
            return [TextInput::make('title')->required()];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    FormBuilder::register($anonHandoffForm::class);

    $anonOwnerToken = $anonHandoffForm->toInertiaProps(hrRequestFor($owner))['contextToken'];
    $anonDraftId = (string) $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $anonOwnerToken)
        ->postJson('/_form-builder/handoff-anon-allowed/drafts', ['values' => ['title' => 'Open Review']])
        ->assertCreated()
        ->json('draft.id');

    $anonCreate = $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $anonOwnerToken)
        ->postJson("/_form-builder/handoff-anon-allowed/drafts/{$anonDraftId}/handoff", ['stage' => 'review'])
        ->assertCreated();
    $anonUrl = (string) $anonCreate->json('url');

    $this->app['auth']->forgetGuards();
    $anonShow = $this->withoutHeader('X-Form-Context-Token')
        ->getJson($anonUrl)
        ->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertJsonPath('initialValues.title', 'Open Review');
    expect((string) $anonShow->headers->get('Cache-Control'))->toContain('no-store');

    // 3. Form middleware executes BEFORE resolveEffectiveSchema(), $request->user(), verifyAccess(), and draft decryption,
    //    receives RunFormMiddleware::FORM_ATTRIBUTE, and SECURITY_HEADERS are re-applied on its response.
    $blockingClass = HandoffBlockingTestMiddleware::class;

    $mwForm = new class($blockingClass) extends AbstractForm
    {
        public static int $canSeeHits = 0;

        public static int $decryptHits = 0;

        public function __construct(private readonly string $mwClass = '') {}

        public function id(): string
        {
            return 'handoff-mw-order-test';
        }

        public function configure(FormConfig $config): void
        {
            $config
                ->endpoint('/handoff-mw-order-test', 'POST')
                ->drafts(enabled: true, driver: 'database', ttlDays: 30)
                ->handoff(enabled: true, stages: ['review'], allowAnonymous: true);
        }

        public function middleware(): array
        {
            return $this->mwClass !== '' ? [$this->mwClass] : [];
        }

        public function schema(): array
        {
            return [
                TextInput::make('title')
                    ->canSee(static function (): bool {
                        self::$canSeeHits++;

                        return true;
                    }),
            ];
        }

        public function hydrateDraftPayload(array $payload, int $draftVersion, ?string $encryptionContext = null): array
        {
            self::$decryptHits++;

            return parent::hydrateDraftPayload($payload, $draftVersion, $encryptionContext);
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };
    $mwFormClass = $mwForm::class;
    $this->app->bind($mwFormClass, static fn () => new $mwFormClass($blockingClass));
    FormBuilder::register($mwFormClass);

    $mwUrl = URL::temporarySignedRoute(
        'form-builder.handoff.show',
        CarbonImmutable::now('UTC')->addHours(2),
        ['formKey' => 'handoff-mw-order-test', 'token' => 'ignored-before-middleware'],
    );

    HandoffBlockingTestMiddleware::$hits = 0;
    HandoffBlockingTestMiddleware::$sawForm = null;
    $mwForm::$canSeeHits = 0;
    $mwForm::$decryptHits = 0;

    $blockedResp = $this->withoutHeader('X-Form-Context-Token')
        ->getJson($mwUrl)
        ->assertForbidden()
        ->assertJsonPath('error', 'blocked_by_middleware')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect((string) $blockedResp->headers->get('Cache-Control'))->toContain('no-store');
    expect(HandoffBlockingTestMiddleware::$hits)->toBe(1);
    expect(HandoffBlockingTestMiddleware::$sawForm)->toBeInstanceOf($mwFormClass);
    expect($mwForm::$canSeeHits)->toBe(0);
    expect($mwForm::$decryptHits)->toBe(0);
});

it('returns static 422 when ReviewCommentStore::updateStatus() rejects a concurrent status transition race', function (): void {
    $reviewer = TestUser::query()->create(['name' => 'Race Reviewer', 'email' => 'race-rv@test.local', 'role' => 'reviewer']);
    $project = Project::query()->create(['title' => 'Race Project', 'status' => 'draft']);
    $token = ReviewsEnabledTestForm::make()->forRecord($project)->toInertiaProps(hrRequestFor($reviewer))['contextToken'];

    $commentId = (string) $this->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/reviews-enabled-test/reviews', [
            'targetType' => 'record',
            'targetId' => (string) $project->id,
            'fieldPath' => 'title',
            'body' => 'Approved initially',
            'status' => 'approved',
        ])
        ->assertCreated()
        ->json('comment.id');

    $realConnection = DB::connection();
    $flipped = false;
    $proxyConnection = new class($realConnection, $commentId, $flipped) extends SQLiteConnection
    {
        public function __construct(
            private readonly SQLiteConnection $base,
            private readonly string $commentId,
            private bool &$flipped,
        ) {
            parent::__construct($base->getPdo(), $base->getDatabaseName(), $base->getTablePrefix(), $base->getConfig());
        }

        public function query(): QueryBuilder
        {
            return new class($this, $this->getQueryGrammar(), $this->getPostProcessor(), $this->base, $this->commentId, $this->flipped) extends QueryBuilder
            {
                public function __construct(
                    ConnectionInterface $connection,
                    $grammar,
                    $processor,
                    private readonly SQLiteConnection $base,
                    private readonly string $commentId,
                    private bool &$flipped,
                ) {
                    parent::__construct($connection, $grammar, $processor);
                }

                public function lockForUpdate()
                {
                    if (! $this->flipped) {
                        $this->flipped = true;
                        $this->base->table('form_review_comments')
                            ->where('id', $this->commentId)
                            ->update(['status' => 'comment']);
                    }

                    return parent::lockForUpdate();
                }
            };
        }
    };
    $proxyResolver = new class($proxyConnection) implements ConnectionResolverInterface
    {
        public function __construct(private readonly SQLiteConnection $proxy) {}

        public function connection($name = null): ConnectionInterface
        {
            return $this->proxy;
        }

        public function getDefaultConnection(): string
        {
            return 'testing';
        }

        public function setDefaultConnection($name): void {}
    };

    $this->app->instance(
        ReviewCommentStore::class,
        new ReviewCommentStore($proxyResolver),
    );

    // Pre-check sees 'approved' (changes_requested is valid), then lockForUpdate flips DB to 'comment'
    // so updateStatus() throws InvalidArgumentException; controller returns static 422 without leaking details.
    $resp = $this->actingAs($reviewer)
        ->withHeader('X-Form-Context-Token', $token)
        ->patchJson("/_form-builder/reviews-enabled-test/reviews/{$commentId}", [
            'status' => 'changes_requested',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['status'])
        ->assertJsonPath('message', 'The requested review status transition is not allowed.');

    expect($resp->getContent())->not->toContain('from [comment]');
});
