<?php

declare(strict_types=1);

use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FilterPresets\FilterPresetDefinition;
use Eidos\Forms\FilterPresets\FilterPresetRepository;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Models\FormFilterPreset;
use Eidos\Forms\Models\FormFilterPresetDefault;
use Eidos\Forms\Privacy\Dsr\ErasurePlanItem;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\Resources\FilterPresetDefaultsPrivacyResource;
use Eidos\Forms\Privacy\Resources\FilterPresetsPrivacyResource;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

final class W4FFilterForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-filter-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-filter-form', 'POST')
            ->mode(FormMode::Filter)
            ->systemFilterPresets([
                FilterPresetDefinition::make('open')
                    ->label('Open items')
                    ->values(['status' => 'open'])
                    ->default(),
            ]);
    }

    public function schema(): array
    {
        return [
            Select::make('status')->label('Status')->options(['open' => 'Open', 'closed' => 'Closed'])->required(),
            TextInput::make('hidden_admin_filter')->label('Admin')->canSee(static fn (): bool => false),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function makeW4FFilterToken(TestUser $user, ?string $tenantId = null): string
{
    $now = now()->getTimestamp();

    return ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FFilterForm::class,
        formId: 'w4f-filter-form',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: $tenantId,
        ownerKey: 'user:'.$user->id,
        idempotencyKey: 'idem-w4f-filter',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now,
        expiresAt: $now + 3600,
        schemaHash: str_repeat('b', 64),
    ));
}

beforeEach(function (): void {
    if (! Schema::hasTable('form_filter_presets')) {
        $presetsMigration = require __DIR__.'/../../../database/migrations/create_form_filter_presets_table.php.stub';
        $presetsMigration->up();
    }
    if (! Schema::hasTable('form_filter_preset_defaults')) {
        $defaultsMigration = require __DIR__.'/../../../database/migrations/create_form_filter_preset_defaults_table.php.stub';
        $defaultsMigration->up();
    }
});

it('registers filter-presets/default route before parameterized /{preset} route', function (): void {
    $routes = Route::getRoutes()->getRoutes();
    $defaultPos = null;
    $updatePos = null;

    foreach ($routes as $index => $route) {
        if ($route->getName() === 'form-builder.filter-presets.default') {
            $defaultPos = $index;
        } elseif ($route->getName() === 'form-builder.filter-presets.update') {
            $updatePos = $index;
        }
    }

    expect($defaultPos)->not->toBeNull();
    expect($updatePos)->not->toBeNull();
    expect($defaultPos)->toBeLessThan($updatePos);
});

it('computes deterministic scope_hash, isolates tenants, strips unknown/canSee fields, and enforces owner authorization', function (): void {
    config()->set('form-builder.filter_presets.enabled', true);
    config()->set('form-builder.filter_presets.allow_shared', true);

    $registry = app(FormBuilderRegistry::class);
    $registry->register(W4FFilterForm::class);
    $registry->resolveTenantUsing(static fn ($request): ?string => $request?->header('X-Tenant-Id'));

    $owner = TestUser::query()->create(['name' => 'Owner', 'email' => 'preset-owner@test.local']);
    $other = TestUser::query()->create(['name' => 'Other', 'email' => 'preset-other@test.local']);

    $ownerToken = makeW4FFilterToken($owner, 'tenant-a');
    $otherToken = makeW4FFilterToken($other, 'tenant-a');

    // Create private preset — required rule stripped, unknown & canSee-false keys dropped.
    $created = $this->actingAs($owner)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $ownerToken)
        ->postJson('/_form-builder/w4f-filter-form/filter-presets', [
            'name' => 'My View',
            'visibility' => 'private',
            'values' => ['unknown' => 'drop', 'hidden_admin_filter' => 'drop'],
        ]);

    $created->assertCreated()
        ->assertJsonPath('preset.name', 'My View')
        ->assertJsonPath('preset.values', []);

    $presetId = (string) $created->json('preset.id');
    $model = FormFilterPreset::query()->findOrFail($presetId);
    $expectedScopeHash = ScopeHash::make(
        'tenant-a',
        'w4f-filter-form',
        json_encode([$owner->getMorphClass(), (string) $owner->id], JSON_THROW_ON_ERROR),
        'my-view',
    );
    expect($model->scope_hash)->toBe($expectedScopeHash);

    // Set default via PUT /filter-presets/default (not captured by /{preset}).
    $this->actingAs($owner)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $ownerToken)
        ->putJson('/_form-builder/w4f-filter-form/filter-presets/default', ['presetRef' => $presetId])
        ->assertNoContent();

    $this->actingAs($owner)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $ownerToken)
        ->getJson('/_form-builder/w4f-filter-form/filter-presets')
        ->assertOk()
        ->assertJsonPath('defaultRef', $presetId);

    // Another user in the same tenant cannot update or delete owner's private preset.
    $this->actingAs($other)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $otherToken)
        ->patchJson("/_form-builder/w4f-filter-form/filter-presets/{$presetId}", ['name' => 'Hijacked'])
        ->assertStatus(403);

    $this->actingAs($other)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $otherToken)
        ->deleteJson("/_form-builder/w4f-filter-form/filter-presets/{$presetId}")
        ->assertStatus(403);

    // Explicit null default means "no default" (does NOT fall back to system default).
    $this->actingAs($owner)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $ownerToken)
        ->putJson('/_form-builder/w4f-filter-form/filter-presets/default', ['presetRef' => null])
        ->assertNoContent();

    $this->actingAs($owner)
        ->withHeader('X-Tenant-Id', 'tenant-a')
        ->withHeader('X-Form-Context-Token', $ownerToken)
        ->getJson('/_form-builder/w4f-filter-form/filter-presets')
        ->assertOk()
        ->assertJsonPath('defaultRef', null);
});

it('locates, plans, and erases filter presets and defaults via privacy resources', function (): void {
    $user = TestUser::query()->create(['name' => 'DSR User', 'email' => 'preset-dsr@test.local']);
    $repo = app(FilterPresetRepository::class);

    $saved = $repo->save([
        'formKey' => 'w4f-filter-form',
        'ownerType' => $user->getMorphClass(),
        'ownerId' => (string) $user->id,
        'tenantId' => 'tenant-dsr',
        'name' => 'My DSR Preset',
        'values' => ['status' => 'open'],
        'isDefault' => true,
    ]);

    $subject = SubjectIdentity::make('tenant-dsr')->user($user);
    $index = app(SubjectIndex::class);

    $presetsResource = new FilterPresetsPrivacyResource;
    expect($presetsResource->name())->toBe('form_filter_presets');
    $presetRefs = $presetsResource->locate($subject, $index)->all();
    expect($presetRefs)->toHaveCount(1);
    expect($presetRefs[0]->recordId)->toBe($saved['id']);

    $plan = $presetsResource->plan($presetRefs[0], ErasureStrategy::Delete);
    expect($plan)->toBeInstanceOf(ErasurePlanItem::class);
    expect($plan->action)->toBe('delete');
    expect($presetsResource->erase($plan)->status)->toBe('deleted');
    expect(FormFilterPreset::query()->find($saved['id']))->toBeNull();

    $defaultsResource = new FilterPresetDefaultsPrivacyResource;
    expect($defaultsResource->name())->toBe('form_filter_preset_defaults');
    $defaultRefs = $defaultsResource->locate($subject, $index)->all();
    expect($defaultRefs)->toHaveCount(1);
    $defaultPlan = $defaultsResource->plan($defaultRefs[0], ErasureStrategy::Delete);
    expect($defaultsResource->erase($defaultPlan)->status)->toBe('deleted');
    expect(FormFilterPresetDefault::query()->count())->toBe(0);
});
