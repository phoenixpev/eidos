<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Offline\OfflineSubmissionService;
use Eidos\Forms\Persistence\StoredResponse;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class W4FOfflineEnabledForm extends AbstractForm
{
    public static bool $offlineEnabled = true;

    public function id(): string
    {
        return 'w4f-offline-form';
    }

    public function version(): int
    {
        return 2;
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__w4f-offline-form', 'POST')
            ->offline(self::$offlineEnabled);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
        ];
    }

    public function migrateDraft(array $values, int $fromVersion): array
    {
        if ($fromVersion === 1 && isset($values['old_title'])) {
            $values['title'] = $values['old_title'];
            unset($values['old_title']);
        }

        return $values;
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function w4fOfflineToken(
    TestUser $user,
    array $overrides = [],
): string {
    $now = CarbonImmutable::now('UTC')->getTimestamp();

    $payload = new ContextTokenPayload(
        v: 1,
        purpose: $overrides['purpose'] ?? 'form',
        formClass: W4FOfflineEnabledForm::class,
        formId: 'w4f-offline-form',
        version: $overrides['version'] ?? 2,
        subjectType: null,
        subjectId: null,
        tenantId: $overrides['tenantId'] ?? null,
        ownerKey: $overrides['ownerKey'] ?? 'user:'.$user->id,
        idempotencyKey: $overrides['idempotencyKey'] ?? 'idem-offline-srv-1',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: ['doc'],
        issuedAt: $overrides['issuedAt'] ?? ($now - 7200),
        expiresAt: $overrides['expiresAt'] ?? ($now - 3600),
        meta: [],
        tokenId: array_key_exists('tokenId', $overrides) ? $overrides['tokenId'] : 'tok_off_1',
        offlineUntil: array_key_exists('offlineUntil', $overrides) ? $overrides['offlineUntil'] : ($now + 3600),
        offlineMulti: $overrides['offlineMulti'] ?? false,
        locked: $overrides['locked'] ?? false,
    );

    return ContextSigner::issue($payload);
}

function w4fMakeRoutedRequest(string $routeName, string $token, TestUser $user, bool $withReplayHeader = true): Request
{
    $request = Request::create('/_form-builder/w4f-offline-form/uploads/temp', 'POST');
    $request->headers->set('X-Form-Context-Token', $token);
    if ($withReplayHeader) {
        $request->headers->set(OfflineSubmissionService::REPLAY_HEADER, '1');
    }

    $route = new Route(['POST'], '/_form-builder/{formKey}/uploads/temp', static fn () => new JsonResponse(['ok' => true]));
    $route->name($routeName);
    $route->bind($request);
    $request->setRouteResolver(static fn (): Route => $route);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

beforeEach(function (): void {
    Cache::flush();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 12:00:00 UTC'));
    config()->set('form-builder.integrations.offline.enabled', true);
    config()->set('form-builder.integrations.offline.require_auth', true);
    W4FOfflineEnabledForm::$offlineEnabled = true;
    FormBuilder::register(W4FOfflineEnabledForm::class);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('allows expired offline-replay upload tokens within grace window and rejects expired, disabled, preview, and non-upload routes', function (): void {
    $user = TestUser::query()->create(['name' => 'Offline User', 'email' => 'offline-u1@test.local']);
    $other = TestUser::query()->create(['name' => 'Other User', 'email' => 'offline-u2@test.local']);
    $middleware = new VerifyFormContextToken;
    $okNext = static fn (Request $req): JsonResponse => new JsonResponse([
        'ok' => true,
        'offlineReplay' => $req->attributes->get(VerifyBotDetection::OFFLINE_REPLAY_ATTRIBUTE) === true,
    ]);

    // Valid expired token inside offlineUntil grace window on uploads.store -> 200 with offlineReplay=true.
    $validToken = w4fOfflineToken($user);
    $validRes = $middleware->handle(w4fMakeRoutedRequest('form-builder.uploads.store', $validToken, $user), $okNext);
    expect($validRes->getStatusCode())->toBe(200)
        ->and(json_decode((string) $validRes->getContent(), true)['offlineReplay'])->toBeTrue();

    // Missing replay header -> 403 invalid_context_token.
    $noHeaderRes = $middleware->handle(w4fMakeRoutedRequest('form-builder.uploads.store', $validToken, $user, false), $okNext);
    expect($noHeaderRes->getStatusCode())->toBe(403)
        ->and(json_decode((string) $noHeaderRes->getContent(), true)['code'])->toBe(FormErrorCode::InvalidContextToken->value);

    // Non-upload route rejected -> 403 invalid_context_token.
    $nonUploadRes = $middleware->handle(w4fMakeRoutedRequest('form-builder.drafts.store', $validToken, $user), $okNext);
    expect($nonUploadRes->getStatusCode())->toBe(403)
        ->and(json_decode((string) $nonUploadRes->getContent(), true)['code'])->toBe(FormErrorCode::InvalidContextToken->value);

    // Expired offline grace window (offlineUntil <= now) -> 409 offline_window_expired.
    $expiredGraceToken = w4fOfflineToken($user, ['offlineUntil' => CarbonImmutable::now('UTC')->subSecond()->getTimestamp()]);
    $expiredRes = $middleware->handle(w4fMakeRoutedRequest('form-builder.uploads.store', $expiredGraceToken, $user), $okNext);
    expect($expiredRes->getStatusCode())->toBe(409)
        ->and(json_decode((string) $expiredRes->getContent(), true)['code'])->toBe(FormErrorCode::OfflineWindowExpired->value);

    // Global kill switch disabled -> 403 invalid_context_token.
    config()->set('form-builder.integrations.offline.enabled', false);
    $globalDisabledRes = $middleware->handle(w4fMakeRoutedRequest('form-builder.uploads.store', $validToken, $user), $okNext);
    expect($globalDisabledRes->getStatusCode())->toBe(403)
        ->and(json_decode((string) $globalDisabledRes->getContent(), true)['code'])->toBe(FormErrorCode::InvalidContextToken->value);
    config()->set('form-builder.integrations.offline.enabled', true);

    // Form offline disabled -> 403 offline_not_enabled.
    W4FOfflineEnabledForm::$offlineEnabled = false;
    $formDisabledRes = $middleware->handle(w4fMakeRoutedRequest('form-builder.uploads.store', $validToken, $user), $okNext);
    expect($formDisabledRes->getStatusCode())->toBe(403)
        ->and(json_decode((string) $formDisabledRes->getContent(), true)['code'])->toBe(FormErrorCode::OfflineNotEnabled->value);
    W4FOfflineEnabledForm::$offlineEnabled = true;

    // Preview token (expired) -> 403 invalid_context_token.
    $expiredPreview = w4fOfflineToken($user, ['purpose' => 'preview']);
    $expiredPreviewRes = $middleware->handle(w4fMakeRoutedRequest('form-builder.uploads.store', $expiredPreview, $user), $okNext);
    expect($expiredPreviewRes->getStatusCode())->toBe(403)
        ->and(json_decode((string) $expiredPreviewRes->getContent(), true)['code'])->toBe(FormErrorCode::InvalidContextToken->value);

    // Preview token (active) -> 403 preview_token_read_only.
    $activePreview = w4fOfflineToken($user, [
        'purpose' => 'preview',
        'expiresAt' => CarbonImmutable::now('UTC')->addHour()->getTimestamp(),
    ]);
    $activePreviewRes = $middleware->handle(w4fMakeRoutedRequest('form-builder.uploads.store', $activePreview, $user), $okNext);
    expect($activePreviewRes->getStatusCode())->toBe(403)
        ->and(json_decode((string) $activePreviewRes->getContent(), true)['code'])->toBe(FormErrorCode::PreviewTokenReadOnly->value);

    // Owner mismatch -> 403 offline_owner_mismatch.
    $ownerRes = $middleware->handle(w4fMakeRoutedRequest('form-builder.uploads.store', $validToken, $other), $okNext);
    expect($ownerRes->getStatusCode())->toBe(403)
        ->and(json_decode((string) $ownerRes->getContent(), true)['code'])->toBe(FormErrorCode::OfflineOwnerMismatch->value);
});

it('enforces client:{ULID} multi-submit keys, multi_submit_limit with safe retries, and token-version migrations', function (): void {
    $user = TestUser::query()->create(['name' => 'Multi User', 'email' => 'offline-multi@test.local']);
    $service = app(OfflineSubmissionService::class);

    $singleToken = w4fOfflineToken($user, ['offlineMulti' => false, 'tokenId' => 'tok_single_1']);
    $singlePayload = $service->verifyGraceToken(w4fMakeRoutedRequest('form-builder.uploads.store', $singleToken, $user), 'w4f-offline-form');

    // client:{ULID} rejected when offlineMulti is false.
    $key1 = 'client:'.strtoupper((string) Str::ulid());
    try {
        $service->claimIdempotency($singlePayload, $key1, ['title' => 'One'], maxQueued: 2);
        $this->fail('Expected rejection for client key when offlineMulti=false.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(422)
            ->and($exception->errorCode)->toBe(FormErrorCode::ValidationFailed->value);
    }

    // Multi-submit enabled token accepts client:{ULID} up to maxQueued=2, rejects 3rd distinct key, retries 2nd cleanly.
    $multiToken = w4fOfflineToken($user, ['offlineMulti' => true, 'tokenId' => 'tok_multi_1']);
    $multiPayload = $service->verifyGraceToken(w4fMakeRoutedRequest('form-builder.uploads.store', $multiToken, $user), 'w4f-offline-form');

    // Malformed client key rejected.
    expect(static fn () => $service->claimIdempotency($multiPayload, 'client:not-a-ulid', ['title' => 'Bad'], 2))
        ->toThrow(FormBuilderException::class);

    $claim1 = $service->claimIdempotency($multiPayload, $key1, ['title' => 'First'], maxQueued: 2);
    $service->complete($claim1['key'], new StoredResponse(200, ['reference' => 'R1']), 'sub-1');

    $key2 = 'client:'.strtoupper((string) Str::ulid());
    $claim2 = $service->claimIdempotency($multiPayload, $key2, ['title' => 'Second'], maxQueued: 2);
    $service->complete($claim2['key'], new StoredResponse(200, ['reference' => 'R2']), 'sub-2');

    // Retrying already-accepted 2nd key returns Completed replay (NOT multi_submit_limit).
    $retry2 = $service->claimIdempotency($multiPayload, $key2, ['title' => 'Second'], maxQueued: 2);
    expect($retry2['claim']->isCompleted())->toBeTrue();

    // 3rd distinct key exceeds maxQueued=2 -> 422 multi_submit_limit.
    $key3 = 'client:'.strtoupper((string) Str::ulid());
    try {
        $service->claimIdempotency($multiPayload, $key3, ['title' => 'Third'], maxQueued: 2);
        $this->fail('Expected 422 multi_submit_limit.');
    } catch (FormBuilderException $exception) {
        expect($exception->statusCode)->toBe(422)
            ->and($exception->errorCode)->toBe(FormErrorCode::MultiSubmitLimit->value);
    }

    // Token-version migration uses signed payload->version (1 -> 2), not client body.
    $v1Payload = $service->verifyGraceToken(
        w4fMakeRoutedRequest('form-builder.uploads.store', w4fOfflineToken($user, ['version' => 1]), $user),
        'w4f-offline-form',
    );
    expect($service->migrateValuesFromTokenVersion(W4FOfflineEnabledForm::make(), $v1Payload, ['old_title' => 'Migrated']))
        ->toBe(['title' => 'Migrated']);

    // Fingerprint is deterministic across key orders.
    expect(OfflineSubmissionService::computeFingerprint(['a' => 1, 'b' => 2]))
        ->toBe(OfflineSubmissionService::computeFingerprint(['b' => 2, 'a' => 1]));
});
