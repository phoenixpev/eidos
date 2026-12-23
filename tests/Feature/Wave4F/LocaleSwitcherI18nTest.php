<?php

declare(strict_types=1);

use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\I18n\DatabaseTranslationStore;
use Eidos\Forms\I18n\XliffCodec;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Support\Facades\Schema;

final class W4FLocaleForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-locale-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-locale-form', 'POST')
            ->availableLocales(['en', 'fr', 'ar']);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full name'),
            RadioGroup::make('contact_pref')->label('Contact preference')->options([
                'email' => 'Email',
                'phone' => 'Phone',
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function makeW4FLocaleToken(TestUser $user, ?string $tenantId = null): string
{
    $now = now()->getTimestamp();

    return ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FLocaleForm::class,
        formId: 'w4f-locale-form',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: $tenantId,
        ownerKey: 'user:'.$user->id,
        idempotencyKey: 'idem-w4f-locale',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now,
        expiresAt: $now + 3600,
    ));
}

beforeEach(function (): void {
    if (! Schema::hasTable('form_translations')) {
        $migration = require __DIR__.'/../../../database/migrations/create_form_translations_table.php.stub';
        $migration->up();
    }
    config()->set('form-builder.i18n.store', 'database');
});

it('round-trips XLIFF 1.2 documents cleanly including notes, state, and source hashes', function (): void {
    $codec = new XliffCodec;
    $hash = hash('sha256', 'Full name');
    $xml = $codec->encode('en', 'fr', 'w4f-locale-form', [
        [
            'id' => 'forms.w4f-locale-form.fields.full_name.label',
            'source' => 'Full name',
            'target' => 'Nom complet',
            'state' => 'translated',
            'sourceHash' => $hash,
            'note' => 'Shown on registration form',
        ],
    ]);

    $decoded = $codec->decode($xml);
    expect($decoded['sourceLocale'])->toBe('en');
    expect($decoded['targetLocale'])->toBe('fr');
    expect($decoded['original'])->toBe('w4f-locale-form');
    expect($decoded['units'])->toBe([
        [
            'id' => 'forms.w4f-locale-form.fields.full_name.label',
            'source' => 'Full name',
            'target' => 'Nom complet',
            'state' => 'translated',
            'sourceHash' => $hash,
            'note' => 'Shown on registration form',
        ],
    ]);
});

it('rejects UTF-16LE, UTF-16BE, UTF-32 BOMs, embedded NUL bytes, non-UTF-8 declarations, DOCTYPE, and ENTITY payloads', function (string $payload): void {
    $codec = new XliffCodec;
    expect(static fn () => $codec->decode($payload))->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => [''],
    'utf16le_bom' => ["\xFF\xFE".'<xliff version="1.2"/>'],
    'utf16be_bom' => ["\xFE\xFF".'<xliff version="1.2"/>'],
    'utf32be_bom' => ["\x00\x00\xFE\xFF".'<xliff version="1.2"/>'],
    'utf32le_bom' => ["\xFF\xFE\x00\x00".'<xliff version="1.2"/>'],
    'embedded_nul' => ["<?xml version=\"1.0\" encoding=\"UTF-8\"?>\x00<xliff version=\"1.2\"/>"],
    'non_utf8_decl' => ['<?xml version="1.0" encoding="ISO-8859-1"?><xliff version="1.2"/>'],
    'doctype' => ['<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE xliff [<!ELEMENT xliff ANY>]><xliff version="1.2"/>'],
    'entity_xxe' => ['<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><xliff version="1.2">&xxe;</xliff>'],
    'standalone_entity' => ['<?xml version="1.0" encoding="UTF-8"?><!ENTITY foo "bar"><xliff version="1.2"/>'],
    'wrong_root' => ['<?xml version="1.0" encoding="UTF-8"?><root/>'],
    'invalid_utf8_bytes' => ["\xC3\x28"],
]);

it('serves tenant-overridden locale overlays with RTL direction, ETag/304, structure mismatch 409, and unavailable locale 404', function (): void {
    $registry = app(FormBuilderRegistry::class);
    $registry->register(W4FLocaleForm::class);
    $registry->resolveTenantUsing(static fn ($request): ?string => $request?->header('X-Tenant-Id'));

    $store = new DatabaseTranslationStore;
    $store->put('w4f-locale-form', 'fr', [
        'forms.w4f-locale-form.fields.full_name.label' => 'Nom complet (global)',
    ], null);
    $store->put('w4f-locale-form', 'fr', [
        'forms.w4f-locale-form.fields.full_name.label' => 'Nom complet (tenant)',
    ], 'tenant-a');

    $user = TestUser::query()->create(['name' => 'I18n User', 'email' => 'i18n@test.local']);
    $tokenA = makeW4FLocaleToken($user, 'tenant-a');

    $res = $this->actingAs($user)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->getJson('/_form-builder/w4f-locale-form/i18n/fr');

    $res->assertOk()
        ->assertJsonPath('locale', 'fr')
        ->assertJsonPath('dir', 'ltr');

    $strings = $res->json('strings');
    expect($strings['fields.full_name']['label'] ?? null)->toBe('Nom complet (tenant)');

    $etag = $res->headers->get('ETag');
    $structureHash = $res->json('structureHash');
    expect($etag)->not->toBeNull();
    expect($structureHash)->toBeString();

    // Conditional ETag -> 304.
    $this->actingAs($user)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->withHeader('If-None-Match', (string) $etag)
        ->getJson('/_form-builder/w4f-locale-form/i18n/fr')
        ->assertStatus(304);

    // Mismatched structure hash -> 409 structure_mismatch.
    $this->flushHeaders();
    $this->actingAs($user)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->withHeader('X-Form-Structure-Hash', 'stale-hash')
        ->getJson('/_form-builder/w4f-locale-form/i18n/fr')
        ->assertStatus(409)
        ->assertJsonPath('code', 'structure_mismatch');

    // RTL locale returns dir=rtl.
    $this->flushHeaders();
    $this->actingAs($user)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->getJson('/_form-builder/w4f-locale-form/i18n/ar')
        ->assertOk()
        ->assertJsonPath('dir', 'rtl');

    // Unavailable locale -> 404 locale_not_available.
    $this->flushHeaders();
    $this->actingAs($user)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->getJson('/_form-builder/w4f-locale-form/i18n/de')
        ->assertStatus(404)
        ->assertJsonPath('code', 'locale_not_available');

    // When i18n.store is restricted to lang_files, DB tenant overlays are not loaded.
    config()->set('form-builder.i18n.store', 'lang_files');
    $this->flushHeaders();
    $langOnly = $this->actingAs($user)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $tokenA)
        ->getJson('/_form-builder/w4f-locale-form/i18n/fr')
        ->assertOk();
    expect($langOnly->json('strings')['fields.full_name']['label'] ?? null)->toBe('Full name');
});
