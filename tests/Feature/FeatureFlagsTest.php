<?php

declare(strict_types=1);

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\CustomAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Contracts\FeatureFlagResolverContract;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Support\FeatureFlagGate;
use Eidos\Forms\Support\PennantFeatureFlagResolver;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;

final class FeatureFlagScopedResolver implements FeatureFlagResolverContract
{
    /** @var array<string, array<string, bool>> */
    public static array $flagsByScope = [];

    /** @var list<array{feature: string, scope: mixed}> */
    public static array $calls = [];

    public function active(string $feature, mixed $scope = null): bool
    {
        self::$calls[] = ['feature' => $feature, 'scope' => $scope];

        $scopeKey = match (true) {
            $scope instanceof TestUser => 'user:'.$scope->id,
            is_string($scope) => 'tenant:'.$scope,
            is_int($scope) => 'tenant:'.$scope,
            default => 'global',
        };

        return (self::$flagsByScope[$scopeKey][$feature] ?? false) === true;
    }
}

final class FeatureFlagMatrixForm extends AbstractForm
{
    public function id(): string
    {
        return 'feature-flag-matrix';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/feature-flag-matrix', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
            TextInput::make('single_when')->label('Single When')->whenFeature('alpha'),
            TextInput::make('and_when')->label('And When')->whenFeature(['alpha', 'beta']),
            TextInput::make('single_unless')->label('Single Unless')->unlessFeature('disable_legacy'),
            TextInput::make('and_unless')->label('And Unless')->unlessFeature(['alpha', 'beta']),
            TextInput::make('readonly_gated')->label('Readonly Gated')->canEdit(false)->whenFeature('alpha'),
            Section::make('Pro Section', 'pro_section')
                ->whenFeature(['pro', 'region_eu'])
                ->schema([
                    TextInput::make('pro_secret')->label('Pro Secret'),
                ]),
            Section::make('Legacy Section', 'legacy_section')
                ->unlessFeature('hide_legacy')
                ->schema([
                    TextInput::make('legacy_note')->label('Legacy Note'),
                ]),
            Group::make('meta_group')
                ->prefix('meta')
                ->schema([
                    TextInput::make('public_note')->label('Public Meta'),
                    TextInput::make('flag_secret')->label('Flagged Meta')->whenFeature('meta_flag'),
                ]),
            BlockBuilder::make('blocks')
                ->blocks([
                    Block::make('hero', 'Hero')
                        ->whenFeature('hero_block')
                        ->schema([
                            TextInput::make('headline')->label('Headline'),
                        ]),
                    Block::make('legacy_block', 'Legacy Block')
                        ->unlessFeature('disable_legacy')
                        ->schema([
                            TextInput::make('legacy_body')->label('Legacy Body'),
                        ]),
                    Block::make('cta', 'CTA')
                        ->schema([
                            TextInput::make('heading')->label('Heading'),
                            TextInput::make('badge')->label('Badge')->whenFeature('cta_badge'),
                        ]),
                ]),
        ];
    }

    public function beforeFill(array $data): array
    {
        return [
            ...$data,
            'title' => 'Always Visible',
            'single_when' => 'SECRET-ALPHA',
            'and_when' => 'SECRET-ALPHA-BETA',
            'single_unless' => 'LEGACY-FIELD-VALUE',
            'and_unless' => 'UNLESS-BOTH-VALUE',
            'readonly_gated' => 'SECRET-READONLY-GATED',
            'pro_secret' => 'SECRET-PRO-SECTION',
            'legacy_note' => 'LEGACY-SECTION-VALUE',
            'meta' => [
                'public_note' => 'META-PUBLIC',
                'flag_secret' => 'SECRET-META-FLAG',
            ],
            'blocks' => [
                ['type' => 'hero', 'data' => ['headline' => 'SECRET-HERO-BLOCK']],
                ['type' => 'legacy_block', 'data' => ['legacy_body' => 'LEGACY-BLOCK-VALUE']],
                ['type' => 'cta', 'data' => ['heading' => 'Public CTA', 'badge' => 'SECRET-CTA-BADGE']],
            ],
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()->actions([
            SubmitAction::make(),
            CustomAction::make('alpha_action', 'Alpha Action')->whenFeature('alpha'),
            CustomAction::make('combo_action', 'Combo Action')->whenFeature(['alpha', 'beta']),
            CustomAction::make('legacy_action', 'Legacy Action')->unlessFeature('disable_legacy'),
        ]);
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class FeatureFlagTenantScopedForm extends AbstractForm
{
    public function id(): string
    {
        return 'feature-flag-tenant';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/feature-flag-tenant', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->default('Base'),
            TextInput::make('tenant_beta')->label('Tenant Beta')->whenFeature('tenant_beta'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function featureFlagRequest(?TestUser $user = null, ?string $tenantId = null): Request
{
    $request = Request::create('/feature-flags', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_ff_'.($user?->id ?? 'guest'));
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

/**
 * @param  list<array<string, mixed>>  $nodes
 * @return array<string, array<string, mixed>>
 */
function featureFlagIndexNodes(array $nodes): array
{
    $indexed = [];
    foreach ($nodes as $node) {
        $name = $node['name'] ?? null;
        if (is_string($name) && $name !== '') {
            $indexed[$name] = $node;
        }
        $children = $node['children'] ?? null;
        if (is_array($children)) {
            /** @var list<array<string, mixed>> $children */
            $indexed = [...$indexed, ...featureFlagIndexNodes($children)];
        }
    }

    return $indexed;
}

beforeEach(function (): void {
    FeatureFlagScopedResolver::$flagsByScope = [];
    FeatureFlagScopedResolver::$calls = [];
});

it('falls back to static config(form-builder.features.flags) in PennantFeatureFlagResolver and fails closed', function (): void {
    config()->set('form-builder.features.flags', [
        'enabled_flag' => true,
        'disabled_flag' => false,
        'int_truthy' => 1,
        'string_truthy' => 'true',
    ]);

    $resolver = new PennantFeatureFlagResolver($this->app);

    expect($resolver->active('enabled_flag'))->toBeTrue();
    expect($resolver->active('disabled_flag'))->toBeFalse();
    expect($resolver->active('unknown_flag'))->toBeFalse();
    expect($resolver->active('   '))->toBeFalse();
    expect($resolver->active('int_truthy'))->toBeFalse();
    expect($resolver->active('string_truthy'))->toBeFalse();

    $gate = new FeatureFlagGate($resolver);
    expect($gate->allows(null))->toBeTrue();
    expect($gate->allows([]))->toBeTrue();
    expect($gate->allows(['enabled_flag', '']))->toBeFalse();
    expect($gate->allows(['enabled_flag', 'unknown_flag']))->toBeFalse();
    expect($gate->allows(['enabled_flag', 'unknown_flag'], negated: true))->toBeTrue();
});

it('binds a custom FeatureFlagResolverContract with per-user and per-tenant scoping', function (): void {
    config()->set('form-builder.features.resolver', FeatureFlagScopedResolver::class);
    $this->app->forgetScopedInstances();

    $alice = TestUser::query()->create(['name' => 'Alice', 'email' => 'ff-alice@test.local']);
    $bob = TestUser::query()->create(['name' => 'Bob', 'email' => 'ff-bob@test.local']);

    FeatureFlagScopedResolver::$flagsByScope = [
        'user:'.$alice->id => ['alpha' => true],
        'user:'.$bob->id => ['alpha' => false],
        'tenant:tenant-one' => ['tenant_beta' => true],
        'tenant:tenant-two' => ['tenant_beta' => false],
    ];

    $serializer = app(SchemaSerializer::class);

    $aliceProps = $serializer->serialize(new FeatureFlagMatrixForm, featureFlagRequest($alice));
    $bobProps = $serializer->serialize(new FeatureFlagMatrixForm, featureFlagRequest($bob));

    expect(featureFlagIndexNodes($aliceProps['schema']))->toHaveKey('single_when');
    expect(featureFlagIndexNodes($bobProps['schema']))->not->toHaveKey('single_when');

    // Guest requests pass resolved tenant ID as the feature scope.
    FormBuilder::resolveTenantUsing(static function (?Request $request): ?string {
        $header = $request?->header('X-Tenant-ID');

        return is_string($header) ? $header : null;
    });

    $tenantOneProps = $serializer->serialize(new FeatureFlagTenantScopedForm, featureFlagRequest(null, 'tenant-one'));
    $tenantTwoProps = $serializer->serialize(new FeatureFlagTenantScopedForm, featureFlagRequest(null, 'tenant-two'));

    expect(featureFlagIndexNodes($tenantOneProps['schema']))->toHaveKey('tenant_beta');
    expect(featureFlagIndexNodes($tenantTwoProps['schema']))->not->toHaveKey('tenant_beta');
    expect(collect(FeatureFlagScopedResolver::$calls)->contains(
        static fn (array $call): bool => $call['feature'] === 'tenant_beta' && $call['scope'] === 'tenant-one',
    ))->toBeTrue();
});

it('rejects an invalid configured feature resolver class', function (): void {
    config()->set('form-builder.features.resolver', stdClass::class);
    $this->app->forgetScopedInstances();

    expect(static fn () => app(FeatureFlagResolverContract::class))
        ->toThrow(InvalidArgumentException::class, FeatureFlagResolverContract::class);
});

it('strips gated fields, sections, blocks, and actions and prevents initialValues/readOnlyValues leakage', function (): void {
    config()->set('form-builder.features.flags', [
        'alpha' => true,
        'beta' => false,
        'pro' => true,
        'region_eu' => false,
        'disable_legacy' => true,
        'hide_legacy' => true,
        'meta_flag' => false,
        'hero_block' => false,
        'cta_badge' => false,
    ]);

    $user = TestUser::query()->create(['name' => 'Gated', 'email' => 'ff-gated@test.local']);
    $props = app(SchemaSerializer::class)->serialize(new FeatureFlagMatrixForm, featureFlagRequest($user));
    $nodes = featureFlagIndexNodes($props['schema']);
    $actionNames = array_column($props['actions']['items'], 'name');
    $json = json_encode($props, JSON_THROW_ON_ERROR);

    // Fields (single string, array AND-semantics, unlessFeature).
    expect($nodes)->toHaveKeys(['title', 'single_when', 'and_unless', 'readonly_gated']);
    expect($nodes)
        ->not->toHaveKey('and_when')
        ->not->toHaveKey('single_unless');
    expect($props['initialValues'])
        ->not->toHaveKey('and_when')
        ->not->toHaveKey('single_unless');

    // Section containers (AND-semantics & unlessFeature).
    expect($nodes)
        ->not->toHaveKey('pro_section')
        ->not->toHaveKey('pro_secret')
        ->not->toHaveKey('legacy_section')
        ->not->toHaveKey('legacy_note');
    expect($props['initialValues'])
        ->not->toHaveKey('pro_secret')
        ->not->toHaveKey('legacy_note');

    // Prefixed Group child field.
    expect($nodes)->toHaveKey('public_note');
    expect($nodes)->not->toHaveKey('flag_secret');
    expect($props['initialValues']['meta'])->toBe(['public_note' => 'META-PUBLIC']);

    // BlockBuilder blocks (whenFeature & unlessFeature) and field inside active Block.
    $blockDefs = $nodes['blocks']['props']['blocks'];
    expect(array_column($blockDefs, 'type'))->toBe(['cta']);
    expect(array_column($blockDefs[0]['children'], 'name'))->toBe(['heading']);
    expect($props['initialValues']['blocks'])->toBe([
        ['type' => 'cta', 'data' => ['heading' => 'Public CTA']],
    ]);

    // Actions.
    expect($actionNames)->toContain('submit', 'alpha_action');
    expect($actionNames)->not->toContain('combo_action', 'legacy_action');

    // No gated value leaks anywhere in the serialized payload.
    foreach ([
        'SECRET-ALPHA-BETA',
        'LEGACY-FIELD-VALUE',
        'SECRET-PRO-SECTION',
        'LEGACY-SECTION-VALUE',
        'SECRET-META-FLAG',
        'SECRET-HERO-BLOCK',
        'LEGACY-BLOCK-VALUE',
        'SECRET-CTA-BADGE',
    ] as $forbiddenValue) {
        expect($json)->not->toContain($forbiddenValue);
    }
});

it('keeps AND-gated fields, sections, blocks, and actions visible when all flags are active and strips readOnlyValues when inactive', function (): void {
    // First confirm everything gated by alpha/beta/pro/region_eu/hero_block/cta_badge is visible when active and legacy is kept when not disabled.
    config()->set('form-builder.features.flags', [
        'alpha' => true,
        'beta' => true,
        'pro' => true,
        'region_eu' => true,
        'disable_legacy' => false,
        'hide_legacy' => false,
        'meta_flag' => true,
        'hero_block' => true,
        'cta_badge' => true,
    ]);

    $user = TestUser::query()->create(['name' => 'Full Access', 'email' => 'ff-full@test.local']);
    $enabledProps = app(SchemaSerializer::class)->serialize(new FeatureFlagMatrixForm, featureFlagRequest($user));
    $enabledNodes = featureFlagIndexNodes($enabledProps['schema']);

    expect($enabledNodes)->toHaveKeys(['and_when', 'single_unless', 'pro_section', 'pro_secret', 'legacy_section', 'legacy_note', 'flag_secret', 'readonly_gated']);
    expect($enabledNodes)->not->toHaveKey('and_unless');
    expect($enabledProps['initialValues'])->not->toHaveKey('and_unless');
    expect(array_column($enabledNodes['blocks']['props']['blocks'], 'type'))->toBe(['hero', 'legacy_block', 'cta']);
    expect(array_column($enabledProps['actions']['items'], 'name'))->toContain('submit', 'alpha_action', 'combo_action', 'legacy_action');
    expect($enabledProps['readOnlyValues'])->toHaveKey('readonly_gated', 'SECRET-READONLY-GATED');

    // Now disable alpha and ensure readonly_gated is stripped from readOnlyValues too.
    config()->set('form-builder.features.flags', ['alpha' => false]);
    $restrictedProps = app(SchemaSerializer::class)->serialize(new FeatureFlagMatrixForm, featureFlagRequest($user));

    expect(featureFlagIndexNodes($restrictedProps['schema']))->not->toHaveKey('readonly_gated');
    expect($restrictedProps['readOnlyValues'])->not->toHaveKey('readonly_gated');
    expect(json_encode($restrictedProps, JSON_THROW_ON_ERROR))->not->toContain('SECRET-READONLY-GATED');
});
