<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Events\DraftRestored;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Tests\Fixtures\Forms\EncryptedDraftForm;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function draftRequestFor(TestUser $user): Request
{
    $request = Request::create('/encrypted-draft', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_draft_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

it('persists encrypted fields as __fb_enc, excludes PasswordInput and excludeFromDrafts, dispatches DraftRestored on show, and isolates owners', function (): void {
    Event::fake([DraftRestored::class]);

    $alice = TestUser::query()->create(['name' => 'Alice', 'email' => 'alice-dr@test.local']);
    $bob = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob-dr@test.local']);

    $aliceToken = EncryptedDraftForm::make()->toInertiaProps(draftRequestFor($alice))['contextToken'];
    $bobToken = EncryptedDraftForm::make()->toInertiaProps(draftRequestFor($bob))['contextToken'];

    // Store new draft (201).
    $storeResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->postJson('/_form-builder/encrypted-draft/drafts', [
            'label' => 'My Encrypted Draft',
            'lastActiveStep' => 'security',
            'values' => [
                'full_name' => 'Alice Mercer',
                'tax_id' => 'TAX-98765',
                'password' => 'TopSecret123!',
                'secret_pin' => '9999',
                'secret' => ['ssn' => '123-45-6789'],
                'credentials' => [
                    ['service' => 'aws', 'api_key' => 'AKIA_SECRET', 'row_password' => 'RowPass!'],
                ],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('draft.label', 'My Encrypted Draft')
        ->assertJsonPath('draft.version', 2)
        ->assertJsonPath('draft.values.full_name', 'Alice Mercer')
        ->assertJsonPath('draft.values.tax_id', 'TAX-98765');

    expect($storeResp->json('draft'))->not->toHaveKeys(['ownerKey', 'tenantId', 'schemaHash', 'payload']);

    $draftId = (string) $storeResp->json('draft.id');

    // Inspect raw DB row directly: ciphertext markers present, plaintext/passwords absent!
    $rawRow = DB::table('form_drafts')->where('id', $draftId)->first();
    expect($rawRow)->not->toBeNull();
    $storedJson = (string) $rawRow->payload;
    expect($storedJson)->not->toContain('TAX-98765');
    expect($storedJson)->not->toContain('123-45-6789');
    expect($storedJson)->not->toContain('AKIA_SECRET');
    expect($storedJson)->not->toContain('TopSecret123!');
    expect($storedJson)->not->toContain('9999');
    expect($storedJson)->not->toContain('RowPass!');

    $decodedRaw = json_decode($storedJson, true, 512, JSON_THROW_ON_ERROR);
    expect(FieldEncryption::isEncrypted($decodedRaw['tax_id']))->toBeTrue();
    expect(FieldEncryption::isEncrypted($decodedRaw['secret']['ssn']))->toBeTrue();
    expect(FieldEncryption::isEncrypted($decodedRaw['credentials'][0]['api_key']))->toBeTrue();
    expect($decodedRaw)->not->toHaveKey('password');
    expect($decodedRaw)->not->toHaveKey('secret_pin');
    expect($decodedRaw['credentials'][0])->not->toHaveKey('row_password');

    // Updating existing draft returns 200.
    $updateResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->postJson('/_form-builder/encrypted-draft/drafts', [
            'draftId' => $draftId,
            'label' => 'Updated Draft Label',
            'values' => [
                'full_name' => 'Alice Mercer Jr.',
                'tax_id' => 'TAX-11111',
                'password' => 'StillExcluded',
            ],
        ])
        ->assertOk()
        ->assertJsonPath('draft.label', 'Updated Draft Label')
        ->assertJsonPath('draft.values.full_name', 'Alice Mercer Jr.');

    expect($updateResp->json('draft'))->not->toHaveKeys(['ownerKey', 'tenantId', 'schemaHash', 'payload']);

    // Owner restores decrypted values and triggers DraftRestored.
    $showResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftId}")
        ->assertOk()
        ->assertJsonPath('draft.values.full_name', 'Alice Mercer Jr.')
        ->assertJsonPath('draft.values.tax_id', 'TAX-11111');

    expect($showResp->json('draft'))->not->toHaveKeys(['ownerKey', 'tenantId', 'schemaHash', 'payload']);
    expect($showResp->json('draft.values'))->not->toHaveKey('password');
    Event::assertDispatched(DraftRestored::class, static fn (DraftRestored $e): bool => $e->draftId === $draftId && $e->formId === 'encrypted-draft');

    // Bob cannot view or delete Alice's draft (404 owner isolation).
    $this->actingAs($bob)
        ->withHeader('X-Form-Context-Token', $bobToken)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftId}")
        ->assertNotFound()
        ->assertJsonPath('error', 'draft_not_found');

    $this->actingAs($bob)
        ->withHeader('X-Form-Context-Token', $bobToken)
        ->deleteJson("/_form-builder/encrypted-draft/drafts/{$draftId}")
        ->assertNotFound();

    // Alice can list and delete her draft.
    $indexResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->getJson('/_form-builder/encrypted-draft/drafts')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    expect($indexResp->json('data.0'))->not->toHaveKeys(['ownerKey', 'tenantId', 'schemaHash', 'payload']);

    $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->deleteJson("/_form-builder/encrypted-draft/drafts/{$draftId}")
        ->assertNoContent();

    expect(DB::table('form_drafts')->where('id', $draftId)->exists())->toBeFalse();
});

it('runs migrateDraft(), applies aliasFrom(), drops unknown keys, and decrypts older v1 drafts on show', function (): void {
    $user = TestUser::query()->create(['name' => 'Mig User', 'email' => 'mig@test.local']);
    $token = EncryptedDraftForm::make()->toInertiaProps(draftRequestFor($user))['contextToken'];

    $driver = app(DraftManager::class)->driver('database');
    $draftKey = new DraftKey(formKey: 'encrypted-draft', ownerKey: 'user:'.$user->id);

    $oldDraft = $driver->save($draftKey, new DraftPayload(
        payload: [
            'legacy_name' => 'Old Alias Name',
            'old_tax' => '9988',
            'deleted_field' => 'should-be-dropped',
            'secret' => ['ssn' => FieldEncryption::encryptValue('555-55-5555', FieldEncryption::scopeContext($draftKey->scopeHash()))],
        ],
        version: 1,
        label: 'Legacy v1 Draft',
    ));

    $resp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$oldDraft->id}")
        ->assertOk();

    expect($resp->json('draft'))->not->toHaveKeys(['ownerKey', 'tenantId', 'schemaHash', 'payload']);
    expect($resp->json('draft.values'))->toBe([
        'full_name' => 'Old Alias Name',
        'tax_id' => 'MIGRATED-9988',
        'secret' => ['ssn' => '555-55-5555'],
    ]);
    expect($resp->json('draft.values'))->not->toHaveKey('deleted_field');
    expect($resp->json('draft.values'))->not->toHaveKey('old_tax');
});

it('supports database, cache, session, and null draft drivers cleanly', function (): void {
    $key = new DraftKey(formKey: 'driver-test', ownerKey: 'user:77', subjectId: 'proj-1');
    $manager = app(DraftManager::class);

    foreach (['database', 'cache', 'session'] as $driverName) {
        $driver = $manager->driver($driverName);
        $saved = $driver->save($key, new DraftPayload(
            payload: ['title' => "Saved in {$driverName}"],
            version: 1,
            label: "Label {$driverName}",
        ));

        expect($driver->find($key, $saved->id)?->payload)->toBe(['title' => "Saved in {$driverName}"]);
        expect($driver->list($key))->toHaveCount(1);

        $driver->delete($key, $saved->id);
        expect($driver->find($key, $saved->id))->toBeNull();
    }

    $nullDriver = $manager->driver('null');
    $nullRecord = $nullDriver->save($key, new DraftPayload(payload: ['x' => 1], version: 1));
    expect($nullDriver->find($key, $nullRecord->id))->toBeNull();
    expect($nullDriver->list($key)->isEmpty())->toBeTrue();
    expect($nullDriver->pruneExpired())->toBe(0);
});

it('purges draft on submit when purge_on_submit is enabled and prunes expired database drafts', function (): void {
    $user = TestUser::query()->create(['name' => 'Purge User', 'email' => 'purge@test.local']);
    $driver = app(DraftManager::class)->driver('database');
    $draftKey = new DraftKey(formKey: 'encrypted-draft', ownerKey: 'user:'.$user->id);

    $activeDraft = $driver->save($draftKey, new DraftPayload(
        payload: ['full_name' => 'Drafted Name'],
        version: 2,
    ));

    $driver->save($draftKey, new DraftPayload(
        payload: ['full_name' => 'Expired Name'],
        version: 2,
        expiresAt: CarbonImmutable::now('UTC')->subMinutes(5),
    ));

    expect($driver->pruneExpired())->toBe(1);

    $req = draftRequestFor($user);
    $token = EncryptedDraftForm::make()->withDraft($activeDraft->id)->toInertiaProps($req)['contextToken'];

    $submitReq = Request::create('/encrypted-draft', 'POST', ['full_name' => 'Final Name']);
    $submitReq->headers->set('X-Form-Context-Token', $token);
    $submitReq->setUserResolver(static fn (): TestUser => $user);

    EncryptedDraftForm::make()->withDraft($activeDraft->id)->submit($submitReq);

    expect($driver->find($draftKey, $activeDraft->id))->toBeNull();
});

it('strips client-supplied __fb_enc markers on POST /drafts and never acts as a decryption oracle on GET /drafts/{id}', function (): void {
    $alice = TestUser::query()->create(['name' => 'Oracle Probe', 'email' => 'oracle@test.local']);
    $aliceToken = EncryptedDraftForm::make()->toInertiaProps(draftRequestFor($alice))['contextToken'];
    $forgedMarker = [FieldEncryption::MARKER_KEY => $aliceToken];
    $encryptedSecretMarker = FieldEncryption::encryptValue('TOP-SECRET-VALUE');

    $storeResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->postJson('/_form-builder/encrypted-draft/drafts', [
            'label' => 'Oracle Attempt',
            'values' => [
                'full_name' => 'Oracle Probe',
                'tax_id' => $forgedMarker,
                'oracle_probe' => $forgedMarker,
                'oracle_direct' => $encryptedSecretMarker,
                'secret' => ['ssn' => $forgedMarker],
                'credentials' => [
                    ['service' => 'aws', 'api_key' => $forgedMarker],
                ],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('draft.values.full_name', 'Oracle Probe')
        ->assertJsonPath('draft.values.credentials.0.service', 'aws');

    $draftId = (string) $storeResp->json('draft.id');
    expect($storeResp->json('draft'))->not->toHaveKeys(['ownerKey', 'tenantId', 'schemaHash', 'payload']);
    expect($storeResp->json('draft.values'))->not->toHaveKeys(['tax_id', 'oracle_probe', 'oracle_direct']);
    expect($storeResp->json('draft.values.secret') ?? [])->not->toHaveKey('ssn');
    expect($storeResp->json('draft.values.credentials.0'))->not->toHaveKey('api_key');

    $rawRow = DB::table('form_drafts')->where('id', $draftId)->first();
    expect($rawRow)->not->toBeNull();
    $storedJson = (string) $rawRow->payload;
    expect($storedJson)->not->toContain(FieldEncryption::MARKER_KEY);
    expect($storedJson)->not->toContain($aliceToken);
    expect($storedJson)->not->toContain('TOP-SECRET-VALUE');

    $showResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftId}")
        ->assertOk()
        ->assertJsonPath('draft.values.full_name', 'Oracle Probe')
        ->assertJsonPath('draft.values.credentials.0.service', 'aws');

    expect($showResp->json('draft'))->not->toHaveKeys(['ownerKey', 'tenantId', 'schemaHash', 'payload']);
    expect($showResp->json('draft.values'))->not->toHaveKeys(['tax_id', 'oracle_probe', 'oracle_direct']);
    expect($showResp->json('draft.values.secret') ?? [])->not->toHaveKey('ssn');
    expect($showResp->json('draft.values.credentials.0'))->not->toHaveKey('api_key');

    $responseBody = (string) $showResp->getContent();
    expect($responseBody)->not->toContain(FieldEncryption::MARKER_KEY);
    expect($responseBody)->not->toContain($aliceToken);
    expect($responseBody)->not->toContain('TOP-SECRET-VALUE');
    expect($responseBody)->not->toContain('formClass');
    expect($responseBody)->not->toContain('idempotencyKey');
    expect($responseBody)->not->toContain('allowedUploads');
});

it('defeats bottom-up __fb_enc smuggling payloads on POST /drafts and GET /drafts/{id}', function (): void {
    $alice = TestUser::query()->create(['name' => 'Smuggle Draft', 'email' => 'smuggle-draft@test.local']);
    $aliceToken = EncryptedDraftForm::make()->toInertiaProps(draftRequestFor($alice))['contextToken'];
    $draftKey = new DraftKey(formKey: 'encrypted-draft', ownerKey: 'user:'.$alice->id);
    $validCipher = FieldEncryption::encryptValue('SMUGGLED-DRAFT-SECRET', FieldEncryption::scopeContext($draftKey->scopeHash()));

    $decoySmuggle = [
        FieldEncryption::MARKER_KEY => $validCipher[FieldEncryption::MARKER_KEY],
        'decoy' => [FieldEncryption::MARKER_KEY => 'x'],
    ];
    $extraKeySmuggle = [
        FieldEncryption::MARKER_KEY => $validCipher[FieldEncryption::MARKER_KEY],
        'extra' => 'y',
    ];

    $storeResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->postJson('/_form-builder/encrypted-draft/drafts', [
            'label' => 'Smuggle Attempt',
            'values' => [
                'full_name' => 'Smuggle Draft',
                'tax_id' => $decoySmuggle,
                'smuggle_extra' => $extraKeySmuggle,
                'secret' => ['ssn' => $extraKeySmuggle],
                'credentials' => [
                    ['service' => 'aws', 'api_key' => $decoySmuggle],
                ],
            ],
        ])
        ->assertCreated();

    $draftId = (string) $storeResp->json('draft.id');
    expect((string) $storeResp->getContent())->not->toContain('SMUGGLED-DRAFT-SECRET');
    expect((string) $storeResp->getContent())->not->toContain(FieldEncryption::MARKER_KEY);
    expect($storeResp->json('draft.values'))->not->toHaveKey('tax_id');
    expect($storeResp->json('draft.values.smuggle_extra'))->toBe(['extra' => 'y']);
    expect($storeResp->json('draft.values.secret.ssn'))->toBe(['extra' => 'y']);
    expect($storeResp->json('draft.values.credentials.0'))->not->toHaveKey('api_key');

    $rawRow = DB::table('form_drafts')->where('id', $draftId)->first();
    expect($rawRow)->not->toBeNull();
    expect((string) $rawRow->payload)->not->toContain('SMUGGLED-DRAFT-SECRET');
    expect((string) $rawRow->payload)->not->toContain($validCipher[FieldEncryption::MARKER_KEY]);

    $showResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$draftId}")
        ->assertOk();

    expect((string) $showResp->getContent())->not->toContain('SMUGGLED-DRAFT-SECRET');
    expect((string) $showResp->getContent())->not->toContain(FieldEncryption::MARKER_KEY);
    expect($showResp->json('draft.values'))->not->toHaveKeys(['tax_id', 'smuggle_extra']);
    expect($showResp->json('draft.values.secret.ssn'))->toBe(['extra' => 'y']);
    expect($showResp->json('draft.values.credentials.0'))->not->toHaveKey('api_key');
});

it('fails closed to null for cross-owner, cross-form, cross-subject, legacy 1-arg, and raw ContextSigner ciphertexts in DraftController::show() and loadDraftState()', function (string $case): void {
    $alice = TestUser::query()->create(['name' => 'Alice Scope', 'email' => "alice-scope-{$case}@test.local"]);
    $bob = TestUser::query()->create(['name' => 'Bob Scope', 'email' => "bob-scope-{$case}@test.local"]);
    $aliceReq = draftRequestFor($alice);
    $aliceToken = EncryptedDraftForm::make()->toInertiaProps($aliceReq)['contextToken'];

    $driver = app(DraftManager::class)->driver('database');
    $aliceKey = new DraftKey(formKey: 'encrypted-draft', ownerKey: 'user:'.$alice->id);
    $bobKey = new DraftKey(formKey: 'encrypted-draft', ownerKey: 'user:'.$bob->id);
    $otherFormKey = new DraftKey(formKey: 'other-form', ownerKey: 'user:'.$alice->id);
    $otherSubjectKey = new DraftKey(formKey: 'encrypted-draft', ownerKey: 'user:'.$alice->id, subjectId: 'subject-999');

    $ciphertext = match ($case) {
        'cross_owner' => FieldEncryption::encryptValue('SECRET-VAL', FieldEncryption::scopeContext($bobKey->scopeHash())),
        'cross_form' => FieldEncryption::encryptValue('SECRET-VAL', FieldEncryption::scopeContext($otherFormKey->scopeHash())),
        'cross_subject' => FieldEncryption::encryptValue('SECRET-VAL', FieldEncryption::scopeContext($otherSubjectKey->scopeHash())),
        'un_enveloped_legacy' => FieldEncryption::encryptValue('SECRET-VAL'),
        'raw_context_token' => [FieldEncryption::MARKER_KEY => $aliceToken],
    };

    $saved = $driver->save($aliceKey, new DraftPayload(
        payload: [
            'full_name' => 'Safe Name',
            'tax_id' => $ciphertext,
        ],
        version: 2,
        label: 'Tampered Cipher Draft',
    ));

    $showResp = $this->actingAs($alice)
        ->withHeader('X-Form-Context-Token', $aliceToken)
        ->getJson("/_form-builder/encrypted-draft/drafts/{$saved->id}")
        ->assertOk()
        ->assertJsonPath('draft.values.full_name', 'Safe Name')
        ->assertJsonPath('draft.values.tax_id', null);

    expect((string) $showResp->getContent())->not->toContain('SECRET-VAL');
    expect((string) $showResp->getContent())->not->toContain(FieldEncryption::MARKER_KEY);
    expect((string) $showResp->getContent())->not->toContain($aliceToken);

    // SchemaSerializer::loadDraftState() path via withDraft()
    $props = EncryptedDraftForm::make()->withDraft($saved->id)->toInertiaProps(draftRequestFor($alice));
    expect($props['initialValues']['full_name'])->toBe('Safe Name');
    expect($props['initialValues']['tax_id'])->toBeNull();
})->with([
    'cross_owner',
    'cross_form',
    'cross_subject',
    'un_enveloped_legacy',
    'raw_context_token',
]);
