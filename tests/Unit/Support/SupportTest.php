<?php

declare(strict_types=1);

use Eidos\Forms\Exceptions\InvalidContextTokenException;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\IdHelper;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\Redactor;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Tests\Fixtures\Forms\KitchenSinkForm;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

function makeBoundRequest(?TestUser $user = null, string $sessionId = 'sess_123'): Request
{
    $request = Request::create('/test', 'POST');
    $session = new Store('test', new ArraySessionHandler(120), $sessionId);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): ?TestUser => $user);

    return $request;
}

function makePayload(array $overrides = []): ContextTokenPayload
{
    $now = Carbon::now()->getTimestamp();

    return new ContextTokenPayload(
        v: $overrides['v'] ?? 1,
        purpose: $overrides['purpose'] ?? 'form',
        formClass: $overrides['formClass'] ?? KitchenSinkForm::class,
        formId: $overrides['formId'] ?? 'kitchen-sink',
        version: $overrides['version'] ?? 1,
        subjectType: $overrides['subjectType'] ?? null,
        subjectId: $overrides['subjectId'] ?? null,
        tenantId: $overrides['tenantId'] ?? null,
        ownerKey: $overrides['ownerKey'] ?? 'user:1',
        idempotencyKey: $overrides['idempotencyKey'] ?? '00000000-0000-4000-8000-000000000001',
        optimisticLockHash: $overrides['optimisticLockHash'] ?? null,
        allowedProviders: $overrides['allowedProviders'] ?? [],
        allowedUploads: $overrides['allowedUploads'] ?? [],
        issuedAt: $overrides['issuedAt'] ?? $now,
        expiresAt: $overrides['expiresAt'] ?? ($now + 3600),
        meta: $overrides['meta'] ?? [],
    );
}

it('verifies all 8 ContextSigner checks in order', function (): void {
    $user = new TestUser(['name' => 'Alice', 'email' => 'alice@test.local']);
    $user->id = 1;
    $request = makeBoundRequest($user);

    // Valid token roundtrip
    $validToken = ContextSigner::issue(makePayload());
    $verified = ContextSigner::verify($validToken, $request, 'kitchen-sink');
    expect($verified->formId)->toBe('kitchen-sink');
    expect($verified->ownerKey)->toBe('user:1');

    // Check 1: Empty & tampered token
    expect(static fn () => ContextSigner::verify('', $request, 'kitchen-sink'))
        ->toThrow(InvalidContextTokenException::class);
    expect(static fn () => ContextSigner::verify('not-a-valid-ciphertext', $request, 'kitchen-sink'))
        ->toThrow(InvalidContextTokenException::class);

    // Check 2: Unsupported version / non-array JSON
    $badVersion = Crypt::encryptString(json_encode([...makePayload()->toArray(), 'v' => 2], JSON_THROW_ON_ERROR));
    expect(static fn () => ContextSigner::verify($badVersion, $request, 'kitchen-sink'))
        ->toThrow(InvalidContextTokenException::class);

    $nonArrayJson = Crypt::encryptString('"just-a-string"');
    expect(static fn () => ContextSigner::verify($nonArrayJson, $request, 'kitchen-sink'))
        ->toThrow(InvalidContextTokenException::class);

    // Check 3: Expired token
    $expired = ContextSigner::issue(makePayload(['expiresAt' => Carbon::now()->getTimestamp() - 10]));
    expect(static fn () => ContextSigner::verify($expired, $request, 'kitchen-sink'))
        ->toThrow(InvalidContextTokenException::class);

    // Check 4: Cross-form replay
    expect(static fn () => ContextSigner::verify($validToken, $request, 'other-form'))
        ->toThrow(InvalidContextTokenException::class);

    // Check 5: Owner key mismatch (different user and guest)
    $otherUser = new TestUser(['name' => 'Bob', 'email' => 'bob@test.local']);
    $otherUser->id = 2;
    expect(static fn () => ContextSigner::verify($validToken, makeBoundRequest($otherUser), 'kitchen-sink'))
        ->toThrow(InvalidContextTokenException::class);
    expect(static fn () => ContextSigner::verify($validToken, makeBoundRequest(null, 'guest_xyz'), 'kitchen-sink'))
        ->toThrow(InvalidContextTokenException::class);

    // Check 6: Invalid form class
    $badClass = ContextSigner::issue(makePayload(['formClass' => stdClass::class]));
    expect(static fn () => ContextSigner::verify($badClass, $request, 'kitchen-sink'))
        ->toThrow(InvalidContextTokenException::class);

    // Check 7: Purpose enforcement
    $schemaToken = ContextSigner::issue(makePayload(['purpose' => 'schema_load']));
    expect(static fn () => ContextSigner::verify($schemaToken, $request, 'kitchen-sink', allowSchemaLoad: false))
        ->toThrow(InvalidContextTokenException::class);
    expect(ContextSigner::verify($schemaToken, $request, 'kitchen-sink', allowSchemaLoad: true)->purpose)
        ->toBe('schema_load');

    // Check 8: Tenant ID mismatch
    $tenantToken = ContextSigner::issue(makePayload(['tenantId' => 'tenant-a']));
    expect(static fn () => ContextSigner::verify($tenantToken, $request, 'kitchen-sink', expectedTenantId: null))
        ->toThrow(InvalidContextTokenException::class);
    expect(static fn () => ContextSigner::verify($tenantToken, $request, 'kitchen-sink', expectedTenantId: 'tenant-b'))
        ->toThrow(InvalidContextTokenException::class);
    expect(ContextSigner::verify($tenantToken, $request, 'kitchen-sink', expectedTenantId: 'tenant-a')->tenantId)
        ->toBe('tenant-a');
});

it('encrypts with __fb_enc marker without trusting client markers in encryptValue(), enforces declared paths and context binding, and detects/strips markers', function (): void {
    $once = FieldEncryption::encryptValue('123-45-6789');
    expect($once)->toHaveKey(FieldEncryption::MARKER_KEY);
    expect(FieldEncryption::isEncrypted($once))->toBeTrue();
    expect($once[FieldEncryption::MARKER_KEY])->not->toContain('123-45-6789');

    // Hardened contract: encryptValue() does NOT trust or skip marker-shaped arrays.
    $twice = FieldEncryption::encryptValue($once);
    expect($twice)->not->toBe($once);
    expect(FieldEncryption::isEncrypted($twice))->toBeTrue();
    expect(FieldEncryption::decryptValue($twice))->toBe($once);
    expect(FieldEncryption::decryptValue($once))->toBe('123-45-6789');

    // Context-bound encryption rejects missing or mismatched context, and rejects legacy envelopes when context is required.
    $ctxEncrypted = FieldEncryption::encryptValue('bound-secret', 'ctx-alpha');
    expect(FieldEncryption::decryptValue($ctxEncrypted, 'ctx-alpha'))->toBe('bound-secret');
    expect(FieldEncryption::decryptValue($ctxEncrypted, 'ctx-beta'))->toBeNull();
    expect(FieldEncryption::decryptValue($ctxEncrypted))->toBeNull();
    expect(FieldEncryption::decryptValue($once, 'ctx-alpha'))->toBeNull();

    // Plain strings and non-marker arrays pass through decryptValue untouched.
    expect(FieldEncryption::decryptValue('plain'))->toBe('plain');
    expect(FieldEncryption::decryptValue(['__fb_enc' => 'x', 'extra' => 'y']))->toBe(['__fb_enc' => 'x', 'extra' => 'y']);

    // containsMarker() and stripMarkers() detect and remove nested markers safely.
    $dirtyInput = [
        'name' => 'Alice',
        'forged' => $once,
        'nested' => ['marker' => $once, 'keep' => 'yes'],
        'list' => ['safe', $once, ['inner' => $once, 'label' => 'row']],
        'not_a_marker' => ['__fb_enc' => 'x', 'extra' => 'y'],
    ];
    expect(FieldEncryption::containsMarker($dirtyInput))->toBeTrue();
    expect(FieldEncryption::containsMarker(['__fb_enc' => 'x', 'extra' => 'y']))->toBeFalse();
    expect(FieldEncryption::containsMarker(['plain' => 'value']))->toBeFalse();
    expect(FieldEncryption::stripMarkers($once))->toBeNull();
    expect(FieldEncryption::stripMarkers(['__fb_enc' => 'x', 'extra' => 'y']))->toBe(['extra' => 'y']);
    expect(FieldEncryption::stripMarkers(['__fb_enc' => $once['__fb_enc'], 'decoy' => ['__fb_enc' => 'x']]))->toBeNull();
    expect(FieldEncryption::stripMarkers(['__fb_enc' => $once['__fb_enc'], 'extra' => 'y']))->toBe(['extra' => 'y']);
    expect(FieldEncryption::stripMarkers($dirtyInput))->toBe([
        'name' => 'Alice',
        'nested' => ['keep' => 'yes'],
        'list' => ['safe', ['label' => 'row']],
        'not_a_marker' => ['extra' => 'y'],
    ]);

    $payload = [
        'name' => 'Alice',
        'ssn' => '999-00-1111',
        'empty_secret' => null,
        'items' => [
            ['api_key' => 'sk_live_1'],
            ['api_key' => 'sk_live_2'],
        ],
    ];

    $declaredPaths = ['ssn', 'empty_secret', 'items.*.api_key'];
    $encrypted = FieldEncryption::encryptPayload($payload, $declaredPaths);
    expect($encrypted['name'])->toBe('Alice');
    expect($encrypted['empty_secret'])->toBeNull();
    expect(FieldEncryption::isEncrypted($encrypted['ssn']))->toBeTrue();
    expect(FieldEncryption::isEncrypted($encrypted['items'][0]['api_key']))->toBeTrue();
    expect(FieldEncryption::isEncrypted($encrypted['items'][1]['api_key']))->toBeTrue();

    // Hardened contract: encryptPayload() re-encrypts by default ($skipEncrypted = false).
    $reEncrypted = FieldEncryption::encryptPayload($encrypted, $declaredPaths);
    expect($reEncrypted['ssn'])->not->toBe($encrypted['ssn']);
    expect(FieldEncryption::isEncrypted($reEncrypted['ssn']))->toBeTrue();
    expect(FieldEncryption::decryptValue($reEncrypted['ssn']))->toBe($encrypted['ssn']);

    // Explicit skipEncrypted: true preserves already-encrypted server payloads.
    expect(FieldEncryption::encryptPayload($encrypted, $declaredPaths, skipEncrypted: true))->toBe($encrypted);

    // Without declared paths, decryptPayload() leaves markers untouched.
    expect(FieldEncryption::decryptPayload($encrypted))->toBe($encrypted);
    expect(FieldEncryption::decryptPayload($encrypted, $declaredPaths))->toBe($payload);

    // Arbitrary undeclared marker stays undecrypted even when other paths are declared.
    $withUndeclared = [...$encrypted, 'arbitrary' => FieldEncryption::encryptValue('do-not-decrypt')];
    $partiallyDecrypted = FieldEncryption::decryptPayload($withUndeclared, ['ssn']);
    expect($partiallyDecrypted['ssn'])->toBe('999-00-1111');
    expect($partiallyDecrypted['arbitrary'])->toBe($withUndeclared['arbitrary']);
    expect(FieldEncryption::isEncrypted($partiallyDecrypted['items'][0]['api_key']))->toBeTrue();

    // Context-bound payload round-trip and mismatch rejection.
    $ctxPayload = FieldEncryption::encryptPayload($payload, $declaredPaths, 'form:vault|user:1');
    expect(FieldEncryption::decryptPayload($ctxPayload, $declaredPaths, 'form:vault|user:1'))->toBe($payload);
    $wrongCtx = FieldEncryption::decryptPayload($ctxPayload, $declaredPaths, 'form:vault|user:2');
    expect($wrongCtx['ssn'])->toBeNull();
    expect($wrongCtx['items'][0]['api_key'])->toBeNull();
});

it('redacts exact and wildcard paths with [REDACTED]', function (): void {
    $redacted = Redactor::redact([
        'email' => 'alice@test.local',
        'password' => 'super-secret',
        'credentials' => [
            ['service' => 'github', 'token' => 'ghp_123'],
            ['service' => 'aws', 'token' => 'akia_456'],
        ],
    ], ['password', 'credentials.*.token']);

    expect($redacted)->toBe([
        'email' => 'alice@test.local',
        'password' => '[REDACTED]',
        'credentials' => [
            ['service' => 'github', 'token' => '[REDACTED]'],
            ['service' => 'aws', 'token' => '[REDACTED]'],
        ],
    ]);
});

it('computes deterministic ScopeHash distinguishing null vs non-null dimensions', function (): void {
    $a = ScopeHash::make(null, 'form-a', 'user:1', null);
    $b = ScopeHash::make(null, 'form-a', 'user:1', null);
    $c = ScopeHash::make(null, 'form-a', 'user:1', '42');
    $d = ScopeHash::make('t1', 'form-a', 'user:1', null);

    expect($a)->toBe($b);
    expect(strlen($a))->toBe(64);
    expect($a)->not->toBe($c);
    expect($a)->not->toBe($d);
});

it('resolves root, indexed, current-frame, and parent-frame paths cleanly via PathResolver', function (): void {
    $root = [
        'currency' => 'EUR',
        'billing' => ['city' => 'Berlin'],
        'items' => [
            ['qty' => 3, 'sub' => [['rate' => 5]]],
        ],
    ];
    $frames = [
        ['qty' => 3, 'sub' => [['rate' => 5]]],
        ['rate' => 5],
    ];

    expect(PathResolver::resolve($root, 'billing.city', $frames))->toBe('Berlin');
    expect(PathResolver::resolve($root, 'items.0.qty', $frames))->toBe(3);
    expect(PathResolver::resolve($root, '$.rate', $frames))->toBe(5);
    expect(PathResolver::resolve($root, '../qty', $frames))->toBe(3);
    expect(PathResolver::resolve($root, '../../currency', $frames))->toBe('EUR');
    expect(PathResolver::resolve($root, '../../../missing', $frames))->toBeNull();
    expect(PathResolver::resolve($root, '', $frames))->toBeNull();

    expect(PathResolver::resolveAbsolutePath('$.qty', ['items.0']))->toBe('items.0.qty');
    expect(PathResolver::resolveAbsolutePath('../currency', ['items.0']))->toBe('currency');
    expect(PathResolver::resolveAbsolutePath('../../x', ['items.0']))->toBeNull();

    $bag = [];
    PathResolver::set($bag, 'a.b.c', 'value');
    expect(PathResolver::exists($bag, 'a.b.c'))->toBeTrue();
    expect(PathResolver::get($bag, 'a.b.c'))->toBe('value');
    PathResolver::forget($bag, 'a.b.c');
    expect(PathResolver::exists($bag, 'a.b.c'))->toBeFalse();
});

it('generates deterministic SSR-safe DOM IDs matching slug parity rules including empty slugs', function (): void {
    expect(IdHelper::slug('Items.0.Unit Price!'))->toBe('items-0-unit-price');
    expect(IdHelper::slug('  Foo--Bar__Baz  '))->toBe('foo-bar__baz');
    expect(IdHelper::make('Onboarding Form', 'items.0.qty'))->toBe('fb-onboarding-form-items-0-qty');
    expect(IdHelper::hintId('my-form', 'email'))->toBe('fb-my-form-email-hint');
    expect(IdHelper::errorId('my-form', 'email'))->toBe('fb-my-form-email-error');
    expect(IdHelper::labelId('my-form', 'email'))->toBe('fb-my-form-email-label');

    // Empty / punctuation-only slug edge case falls back to safe non-trailing-dash IDs.
    expect(IdHelper::slug('!!!'))->toBe('');
    expect(IdHelper::make('my-form', '!!!'))->toBe('fb-my-form-field');
    expect(IdHelper::make('', ''))->toBe('fb-form-field');
});
