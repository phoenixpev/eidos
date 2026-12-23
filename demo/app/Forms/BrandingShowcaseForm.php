<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Branding\BrandLogo;
use Eidos\Forms\Branding\FormBranding;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\SegmentedControl;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;

final class BrandingShowcaseForm extends AbstractForm
{
    public const string DEFAULT_PRESET = 'indigo';

    private string $preset = self::DEFAULT_PRESET;

    public function id(): string
    {
        return 'branding-showcase-form';
    }

    public function withPreset(string $preset): static
    {
        $this->preset = array_key_exists($preset, self::presetCatalog())
            ? $preset
            : self::DEFAULT_PRESET;

        return $this;
    }

    public function activePreset(): string
    {
        return $this->preset;
    }

    /**
     * @return array<string, array{label: string, description: string, primary: string, primaryForeground: string, surface: string, ring: string, border: string}>
     */
    public static function presetCatalog(): array
    {
        return [
            'indigo' => [
                'label' => 'Indigo Workspace',
                'description' => 'Balanced OKLCH indigo palette passing WCAG 2.2 AA.',
                'primary' => '#3730a3',
                'primaryForeground' => '#ffffff',
                'surface' => '#ffffff',
                'ring' => '#4338ca',
                'border' => '#64748b',
            ],
            'emerald' => [
                'label' => 'Emerald Civic',
                'description' => 'High-legibility civic green with crisp neutral borders.',
                'primary' => '#047857',
                'primaryForeground' => '#ffffff',
                'surface' => '#ffffff',
                'ring' => '#047857',
                'border' => '#52525b',
            ],
            'high-contrast' => [
                'label' => 'High Contrast',
                'description' => 'Maximum foreground contrast for accessibility-critical workflows.',
                'primary' => '#111827',
                'primaryForeground' => '#ffffff',
                'surface' => '#ffffff',
                'ring' => '#111827',
                'border' => '#1f2937',
            ],
            'autofix' => [
                'label' => 'Auto-Fix Demo',
                'description' => 'Starts with low-contrast foreground colors so BrandingValidator auto-corrects to AA.',
                'primary' => '#facc15',
                'primaryForeground' => '#ffffff',
                'surface' => '#ffffff',
                'ring' => '#fde047',
                'border' => '#e2e8f0',
            ],
        ];
    }

    public static function buildBranding(string $preset): FormBranding
    {
        $catalog = self::presetCatalog();
        $selected = $catalog[$preset] ?? $catalog[self::DEFAULT_PRESET];

        // Compact inline SVG mark rendered strictly via <img> (never inline <svg>).
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 32 32">'
            .'<rect width="32" height="32" rx="8" fill="'.$selected['primary'].'"/>'
            .'<path d="M9 16h14M9 11h10M9 21h8" stroke="'.$selected['primaryForeground'].'" stroke-width="2.5" stroke-linecap="round"/>'
            .'</svg>';

        $logoDataUri = 'data:image/svg+xml;base64,'.base64_encode($svg);

        return FormBranding::make()
            ->logo(BrandLogo::make($logoDataUri, $selected['label'].' logo', 32))
            ->color('primary', $selected['primary'])
            ->color('primary-foreground', $selected['primaryForeground'])
            ->color('surface', $selected['surface'])
            ->color('surface-foreground', '#0f172a')
            ->color('border', $selected['border'])
            ->color('ring', $selected['ring'])
            ->darkColor('surface', '#0f172a')
            ->darkColor('surface-foreground', '#f8fafc')
            ->radius('input', '0.5rem')
            ->radius('button', '0.5rem')
            ->radius('card', '0.75rem')
            ->radius('modal', '0.75rem')
            ->font('system-ui');
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/branding', 'POST')
            ->mode(FormMode::SinglePage)
            ->branding(self::buildBranding($this->preset))
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        return [
            Alert::make('branding_notice')
                ->info()
                ->title('Runtime OKLCH Branding & Contrast Guard')
                ->body('Colors are strictly parsed and re-serialized to oklch(). Logos render exclusively via <img> data URIs or allowlisted HTTPS URLs.'),

            Grid::make(['default' => 1, 'md' => 2], 'branding_grid')->gap(4)->schema([
                TextInput::make('organization_name')
                    ->label('Organization Name')
                    ->placeholder('Northstar Labs')
                    ->default('Northstar Labs')
                    ->required()
                    ->maxLength(120)
                    ->columnSpan(['default' => 12, 'md' => 6]),

                TextInput::make('primary_contact')
                    ->label('Primary Contact Email')
                    ->email()
                    ->placeholder('design@northstar.test')
                    ->required()
                    ->columnSpan(['default' => 12, 'md' => 6]),

                SegmentedControl::make('brand_tier')
                    ->label('Workspace Tier')
                    ->options([
                        'starter' => 'Starter',
                        'growth' => 'Growth',
                        'enterprise' => 'Enterprise',
                    ])
                    ->default('growth')
                    ->fullWidth()
                    ->columnSpanFull(),

                Textarea::make('launch_notes')
                    ->label('Theme Notes')
                    ->placeholder('Optional guidance for brand contrast and typography...')
                    ->rows(3)
                    ->maxLength(800)
                    ->columnSpanFull(),
            ]),
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()
            ->position(ActionPosition::Footer)
            ->align(ActionAlign::End)
            ->actions([
                SubmitAction::make('Save Brand Request')
                    ->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'Brand configuration request validated cleanly.',
        );
    }
}
