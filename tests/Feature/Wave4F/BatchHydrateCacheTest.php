<?php

declare(strict_types=1);

use Eidos\Forms\Contracts\BatchResolvesSelected;
use Eidos\Forms\Contracts\CacheableOptionProvider;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\DataProviders\SelectedHydrator;
use Eidos\Forms\Enums\CacheVisibility;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;

final class W4FBatchOptionProvider implements BatchResolvesSelected, OptionProviderContract
{
    public static int $batchCalls = 0;

    public static int $singleCalls = 0;

    public function search(OptionQuery $query): OptionCollection
    {
        return new OptionCollection([OptionItem::make('a', 'Alpha')]);
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        self::$singleCalls++;

        return array_map(static fn (int|string $v): OptionItem => OptionItem::make($v, "Item {$v}"), $values);
    }

    public function resolveSelectedBatch(array $requests, OptionContext $context): array
    {
        self::$batchCalls++;
        $out = [];
        foreach ($requests as $key => $spec) {
            $out[$key] = array_map(
                static fn (int|string $v): OptionItem => OptionItem::make($v, "Batched {$v}"),
                $spec['values'],
            );
        }

        return $out;
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        return true;
    }
}

final class W4FPublicCacheableProvider implements CacheableOptionProvider, OptionProviderContract
{
    public static ?OptionContext $lastContext = null;

    public function cacheVisibility(): CacheVisibility
    {
        return CacheVisibility::Public;
    }

    public function maxAge(): int
    {
        return 7200; // Exceeds cap to verify public_max_age_cap clamping.
    }

    public function etag(OptionQuery $query): ?string
    {
        return 'v1-stamp';
    }

    public function search(OptionQuery $query): OptionCollection
    {
        self::$lastContext = $query->context;

        return new OptionCollection([OptionItem::make('gb', 'United Kingdom')]);
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        return [OptionItem::make('gb', 'United Kingdom')];
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        return true;
    }
}

final class W4FPrivateCacheableProvider implements CacheableOptionProvider, OptionProviderContract
{
    public function cacheVisibility(): CacheVisibility
    {
        return CacheVisibility::Private;
    }

    public function maxAge(): int
    {
        return 60;
    }

    public function etag(OptionQuery $query): ?string
    {
        return null;
    }

    public function search(OptionQuery $query): OptionCollection
    {
        return new OptionCollection([OptionItem::make('secret', 'Private Option')]);
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        return [];
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        return true;
    }
}

final class W4FBatchHydrateForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-batch-hydrate';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4f-batch-hydrate', 'POST');
    }

    public function schema(): array
    {
        return [
            Select::make('primary_item')->label('Primary')->remoteOptions(W4FBatchOptionProvider::class),
            Select::make('secondary_item')->label('Secondary')->remoteOptions(W4FBatchOptionProvider::class),
            Select::make('country')->label('Country')->remoteOptions(W4FPublicCacheableProvider::class),
            Select::make('private_choice')->label('Private')->remoteOptions(W4FPrivateCacheableProvider::class),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

beforeEach(function (): void {
    W4FBatchOptionProvider::$batchCalls = 0;
    W4FBatchOptionProvider::$singleCalls = 0;
    W4FPublicCacheableProvider::$lastContext = null;
});

it('batches resolveSelected calls by provider and dependency hash via BatchResolvesSelected', function (): void {
    $hydrator = new SelectedHydrator(app());
    $context = new OptionContext(formId: 'w4f-batch-hydrate', locale: 'en');

    $result = $hydrator->hydrate([
        'primary_item' => ['provider' => W4FBatchOptionProvider::class, 'values' => ['x'], 'dependencies' => []],
        'secondary_item' => ['provider' => W4FBatchOptionProvider::class, 'values' => ['y'], 'dependencies' => []],
    ], $context);

    expect(W4FBatchOptionProvider::$batchCalls)->toBe(1);
    expect(W4FBatchOptionProvider::$singleCalls)->toBe(0);
    expect($result['data']['primary_item'][0]->label)->toBe('Batched x');
    expect($result['data']['secondary_item'][0]->label)->toBe('Batched y');
    expect($result['errors'])->toBe([]);

    // Re-hydrating same key hits request cache.
    $hydrator->hydrate([
        'primary_item' => ['provider' => W4FBatchOptionProvider::class, 'values' => ['x'], 'dependencies' => []],
    ], $context);
    expect(W4FBatchOptionProvider::$batchCalls)->toBe(1);
});

it('enforces too_many_fields and too_many_values caps on options/hydrate endpoint', function (): void {
    config()->set('form-builder.batching.hydrate.enabled', true);
    config()->set('form-builder.batching.hydrate.max_fields', 1);
    config()->set('form-builder.batching.hydrate.max_values_per_field', 2);

    app(FormBuilderRegistry::class)->register(W4FBatchHydrateForm::class);
    $user = TestUser::query()->create(['name' => 'Hydrate User', 'email' => 'hydrate@test.local']);
    $now = now()->getTimestamp();

    $token = ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FBatchHydrateForm::class,
        formId: 'w4f-batch-hydrate',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: 'user:'.$user->id,
        idempotencyKey: 'idem-w4f-hydrate',
        optimisticLockHash: null,
        allowedProviders: [
            'primary_item' => W4FBatchOptionProvider::class,
            'secondary_item' => W4FBatchOptionProvider::class,
        ],
        allowedUploads: [],
        issuedAt: $now,
        expiresAt: $now + 3600,
    ));

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/w4f-batch-hydrate/options/hydrate', [
            'fields' => [
                'primary_item' => ['values' => ['a']],
                'secondary_item' => ['values' => ['b']],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'too_many_fields');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/w4f-batch-hydrate/options/hydrate', [
            'fields' => [
                'primary_item' => ['values' => ['a', 'b', 'c']],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'too_many_values');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/w4f-batch-hydrate/options/hydrate', [
            'fields' => [
                'primary_item' => ['values' => ['a', 'b']],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.primary_item.0.label', 'Batched a');
});

it('serves Public-only GET options with capped Cache-Control, weak ETag/304, and null user/tenant', function (): void {
    config()->set('form-builder.http_cache.options.get_transport', true);
    config()->set('form-builder.http_cache.options.public_max_age_cap', 3600);
    app(FormBuilderRegistry::class)->register(W4FBatchHydrateForm::class);

    // Private provider must NOT be served on GET transport.
    $this->getJson('/_form-builder/w4f-batch-hydrate/fields/private_choice/options')
        ->assertStatus(404);

    // Public provider serves capped max-age=3600, weak ETag, and passes null user/tenant.
    $res = $this->getJson('/_form-builder/w4f-batch-hydrate/fields/country/options');
    $res->assertOk()
        ->assertHeader('Cache-Control', 'max-age=3600, public');

    $etag = (string) $res->headers->get('ETag');
    expect($etag)->toStartWith('W/"');
    expect(W4FPublicCacheableProvider::$lastContext?->user)->toBeNull();
    expect(W4FPublicCacheableProvider::$lastContext?->tenantId)->toBeNull();

    // Matching If-None-Match -> 304 Not Modified.
    $this->withHeader('If-None-Match', $etag)
        ->get('/_form-builder/w4f-batch-hydrate/fields/country/options')
        ->assertStatus(304)
        ->assertHeader('ETag', $etag);

    // Field overrides cannot widen Private -> Public.
    $policy = app(SelectedHydrator::class)->resolveEffectiveCache(new W4FPrivateCacheableProvider, CacheVisibility::Public, 300);
    expect($policy['visibility'])->toBe(CacheVisibility::Private);
});
