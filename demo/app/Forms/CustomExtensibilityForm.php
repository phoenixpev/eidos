<?php

declare(strict_types=1);

namespace App\Forms;

use App\Fields\StarRatingField;
use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;

final class CustomExtensibilityForm extends AbstractForm
{
    public function id(): string
    {
        return 'custom-extensibility-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/extensibility', 'POST')
            ->mode(FormMode::SinglePage)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false)
            ->telemetry(true, 'database')
            ->spamProtection('honeypot')
            ->pdfExport(true);
    }

    public function schema(): array
    {
        return [
            Alert::make('extensibility_notice')
                ->info()
                ->title('Plugin Field, Feature Flag, Telemetry, Honeypot & PDF Export')
                ->body('StarRatingField is registered by DemoShowcasePlugin. Beta Notes is gated by whenFeature(\'beta_notes\') via form-builder.features.flags. Submissions run honeypot spam verification and record database telemetry.'),

            Grid::make(['default' => 1, 'md' => 2], 'extensibility_grid')->gap(4)->schema([
                TextInput::make('reviewer_label')
                    ->label('Submission Label')
                    ->placeholder('Q1 SDK Evaluation')
                    ->default('Q1 SDK Evaluation')
                    ->required()
                    ->maxLength(120)
                    ->columnSpan(['default' => 12, 'md' => 6]),

                StarRatingField::make('plugin_rating')
                    ->label('Custom Plugin Rating')
                    ->max(5)
                    ->default(4)
                    ->required()
                    ->hint('Custom field component alias: star-rating (registered by DemoShowcasePlugin).')
                    ->columnSpan(['default' => 12, 'md' => 6]),

                Select::make('feedback_category')
                    ->label('Category')
                    ->options([
                        'dx' => 'Developer Experience',
                        'plugins' => 'Plugin API',
                        'performance' => 'Performance',
                        'security' => 'Security',
                    ])
                    ->default('plugins')
                    ->columnSpan(['default' => 12, 'md' => 6]),

                Textarea::make('beta_notes')
                    ->label('Beta Notes (Feature-Flagged)')
                    ->placeholder('Visible only when feature flag beta_notes is enabled.')
                    ->rows(3)
                    ->maxLength(500)
                    ->whenFeature('beta_notes')
                    ->hint('Controlled by form-builder.features.flags.beta_notes.')
                    ->columnSpan(['default' => 12, 'md' => 6]),

                Textarea::make('summary')
                    ->label('Evaluation Summary')
                    ->placeholder('Share feedback on the plugin and extensibility APIs...')
                    ->rows(3)
                    ->maxLength(1000)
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
                SubmitAction::make('Submit Evaluation')->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'Extensibility evaluation passed honeypot checks and recorded telemetry.',
        );
    }
}
