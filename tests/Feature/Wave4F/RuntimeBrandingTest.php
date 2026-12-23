<?php

declare(strict_types=1);

use Eidos\Forms\Branding\BrandingResolver;
use Eidos\Forms\Branding\BrandLogo;
use Eidos\Forms\Branding\FormBranding;
use Eidos\Forms\Events\Ux\BrandingContrastAdjusted;
use Eidos\Forms\Events\Ux\BrandingRejected;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Illuminate\Support\Facades\Event;

final class W4FBrandedForm extends AbstractForm
{
    public function __construct(
        private readonly ?FormBranding $branding = null,
    ) {}

    public function id(): string
    {
        return 'w4f-branded-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4f-branded-form', 'POST')->branding($this->branding);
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

it('merges global, tenant, and form branding and omits contrastReport outside debug inspector', function (): void {
    config()->set('form-builder.branding.enabled', true);
    config()->set('form-builder.branding.contrast.enforcement', 'auto_fix');
    config()->set('form-builder.dev.inspector_enabled', false);
    config()->set('form-builder.branding.defaults', FormBranding::make()
        ->color('primary', '#1e3a8a')
        ->radius('input', '0.5rem')
        ->font('Inter'));

    app()->bind(BrandingResolver::RESOLVER_BINDING, static fn (): Closure => static fn (int|string|null $tenantId): ?FormBranding => $tenantId === 'tenant-a'
        ? FormBranding::make()->color('primary', '#0f766e')->logo(BrandLogo::make('/logo-a.png', 'Tenant A', 36))
        : null);

    $form = new W4FBrandedForm(FormBranding::make()->radius('button', '8px'));
    $resolved = app(BrandingResolver::class)->resolve($form, 'tenant-a');

    expect($resolved)->not->toBeNull();
    expect($resolved['logo'])->toBe([
        'url' => '/logo-a.png',
        'alt' => 'Tenant A',
        'height' => 36,
        'renderAs' => 'img',
    ]);
    expect($resolved['cssVars'])->toHaveKeys(['--color-fb-primary', '--radius-fb-input', '--radius-fb-button']);
    expect($resolved['cssVars']['--radius-fb-button'])->toBe('8px');
    expect($resolved['fontFamily'])->toBe('Inter');
    expect($resolved['contrastReport'])->toBeNull();
});

it('auto-fixes low-contrast branding tokens and rejects failing branding in reject mode', function (): void {
    Event::fake([BrandingContrastAdjusted::class, BrandingRejected::class]);
    config()->set('form-builder.branding.enabled', true);

    $lowContrast = FormBranding::make()
        ->color('surface', '#ffffff')
        ->color('surface-foreground', '#777777'); // 4.48:1 < 4.5:1
    $form = new W4FBrandedForm($lowContrast);

    config()->set('form-builder.branding.contrast.enforcement', 'auto_fix');
    $fixed = app(BrandingResolver::class)->resolve($form, 'tenant-1');
    expect($fixed)->not->toBeNull();
    Event::assertDispatched(BrandingContrastAdjusted::class, static function (BrandingContrastAdjusted $event): bool {
        return $event->formKey === 'w4f-branded-form'
            && in_array('surface-foreground', $event->tokens, true);
    });

    config()->set('form-builder.branding.contrast.enforcement', 'reject');
    $rejected = app(BrandingResolver::class)->resolve($form, 'tenant-1');
    expect($rejected)->toBeNull();
    Event::assertDispatched(BrandingRejected::class, static function (BrandingRejected $event): bool {
        return $event->formKey === 'w4f-branded-form' && $event->failures !== [];
    });
});

it('returns null when branding is globally disabled and blocks non-allowlisted fonts, tokens, and radii', function (): void {
    config()->set('form-builder.branding.enabled', false);
    $form = new W4FBrandedForm(FormBranding::make()->color('primary', '#111111'));
    expect(app(BrandingResolver::class)->resolve($form, null))->toBeNull();

    expect(static fn () => FormBranding::make()->font('Comic Sans MS'))->toThrow(InvalidArgumentException::class);
    expect(static fn () => FormBranding::make()->font('Inter; background:url(x)'))->toThrow(InvalidArgumentException::class);
    expect(static fn () => FormBranding::make()->color('unknown-token', '#111111'))->toThrow(InvalidArgumentException::class);
    expect(static fn () => FormBranding::make()->radius('input', '10rem'))->toThrow(InvalidArgumentException::class);
    expect(static fn () => FormBranding::make()->radius('input', '64px'))->toThrow(InvalidArgumentException::class);
});

it('maps surface-foreground to --color-fb-foreground in light, dark, and resolved CSS vars (A11Y-2)', function (): void {
    config()->set('form-builder.branding.enabled', true);
    config()->set('form-builder.branding.contrast.enforcement', 'auto_fix');

    $branding = FormBranding::make()
        ->color('surface', '#ffffff')
        ->color('surface-foreground', '#111827')
        ->darkColor('surface', '#09090b')
        ->darkColor('surface-foreground', '#f9fafb');

    $lightVars = $branding->toCssVars();
    $darkVars = $branding->toDarkCssVars();

    expect($lightVars)->toHaveKey('--color-fb-foreground')
        ->and($lightVars)->not->toHaveKey('--color-fb-surface-foreground')
        ->and($darkVars)->toHaveKey('--color-fb-foreground')
        ->and($darkVars)->not->toHaveKey('--color-fb-surface-foreground');

    $resolved = app(BrandingResolver::class)->resolve(new W4FBrandedForm($branding), null);
    expect($resolved)->not->toBeNull()
        ->and($resolved['cssVars'])->toHaveKey('--color-fb-foreground')
        ->and($resolved['cssVars'])->not->toHaveKey('--color-fb-surface-foreground')
        ->and($resolved['cssVarsDark'])->toHaveKey('--color-fb-foreground')
        ->and($resolved['cssVarsDark'])->not->toHaveKey('--color-fb-surface-foreground');
});
