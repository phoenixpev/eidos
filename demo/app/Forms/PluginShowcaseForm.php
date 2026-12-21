<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\ResetAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\ColorPicker;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\KeyValue;
use Eidos\Forms\Fields\MarkdownEditor;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Fields\OtpInput;
use Eidos\Forms\Fields\RankingField;
use Eidos\Forms\Fields\Rating;
use Eidos\Forms\Fields\RichText;
use Eidos\Forms\Fields\SignatureField;
use Eidos\Forms\Fields\Slider;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Layouts\Section;

final class PluginShowcaseForm extends AbstractForm
{
    public function id(): string
    {
        return 'plugin-showcase-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/plugins', 'POST')
            ->mode(FormMode::SinglePage)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        return [
            Alert::make('plugins_notice')
                ->info()
                ->title('All 10 Tier 2 Plugin Fields + 16:9 Image Cropper')
                ->body('Showcases Slider, Rating, ColorPicker, OtpInput, KeyValue, RankingField, MatrixField (with summaries and expandable detail rows), MarkdownEditor, SignatureField, RichText, and ImageUpload with 16:9 cropping.'),

            Section::make('Numeric, Visual & Security Controls', 'plugin_controls')
                ->schema([
                    Grid::make(['default' => 1, 'md' => 2], 'plugin_controls_grid')->gap(4)->schema([
                        Slider::make('confidence_level')
                            ->label('Confidence Level')
                            ->min(0)
                            ->max(100)
                            ->step(5)
                            ->showTooltip()
                            ->marks([
                                0 => '0%',
                                50 => '50%',
                                100 => '100%',
                            ])
                            ->default(75)
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        Rating::make('overall_rating')
                            ->label('Overall Rating')
                            ->max(5)
                            ->allowHalf()
                            ->icon('star')
                            ->clearable()
                            ->default(4.5)
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        ColorPicker::make('brand_color')
                            ->label('Brand Color')
                            ->format('hex')
                            ->swatches(['#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#6366f1'])
                            ->default('#3b82f6')
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        OtpInput::make('verification_code')
                            ->label('Verification Code (OTP)')
                            ->length(6)
                            ->maskInput(false)
                            ->hint('Excluded from drafts/autosave and redacted from logs by default.')
                            ->columnSpan(['default' => 12, 'md' => 6]),
                    ]),
                ]),

            Section::make('Structured Collections', 'plugin_collections')
                ->schema([
                    Grid::make(['default' => 1, 'md' => 2], 'plugin_collections_grid')->gap(4)->schema([
                        KeyValue::make('metadata_pairs')
                            ->label('Metadata Key/Value Pairs')
                            ->keyLabel('Key')
                            ->valueLabel('Value')
                            ->addButtonLabel('Add pair')
                            ->reorderable()
                            ->uniqueKeys()
                            ->maxRows(10)
                            ->default([
                                ['key' => 'tier', 'value' => 'tier-2'],
                                ['key' => 'framework', 'value' => 'laravel-12'],
                            ])
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        RankingField::make('feature_ranking')
                            ->label('Priority Ranking')
                            ->options([
                                'dx' => 'Developer Experience',
                                'a11y' => 'Accessibility',
                                'perf' => 'Performance',
                                'security' => 'Security',
                            ])
                            ->default(['security', 'dx', 'a11y', 'perf'])
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        MatrixField::make('quarterly_scorecard')
                            ->label('Quarterly Scorecard Matrix')
                            ->columns([
                                [
                                    'key' => 'category',
                                    'label' => 'Category',
                                    'type' => 'select',
                                    'required' => true,
                                    'options' => [
                                        'reliability' => 'Reliability',
                                        'usability' => 'Usability',
                                        'velocity' => 'Velocity',
                                    ],
                                ],
                                [
                                    'key' => 'hours',
                                    'label' => 'Hours',
                                    'type' => 'number',
                                    'min' => 0,
                                    'max' => 500,
                                    'summary' => 'sum',
                                ],
                                [
                                    'key' => 'score',
                                    'label' => 'Score (1–5)',
                                    'type' => 'number',
                                    'min' => 1,
                                    'max' => 5,
                                    'summary' => 'avg',
                                ],
                            ])
                            ->rows([
                                ['key' => 'q1_schema', 'label' => 'Schema Engine'],
                                ['key' => 'q1_ui', 'label' => 'Component Kit'],
                            ])
                            ->allowAddRows()
                            ->minRows(1)
                            ->maxRows(6)
                            ->expandableDetailSchema([
                                TextInput::make('notes')
                                    ->label('Row Notes')
                                    ->placeholder('Optional context for this milestone...')
                                    ->maxLength(240),
                                Toggle::make('verified')
                                    ->label('Reviewed')
                                    ->default(false),
                            ])
                            ->default([
                                [
                                    'key' => 'q1_schema',
                                    'label' => 'Schema Engine',
                                    'category' => 'reliability',
                                    'hours' => 42,
                                    'score' => 5,
                                    'notes' => 'Zero regressions',
                                    'verified' => true,
                                ],
                                [
                                    'key' => 'q1_ui',
                                    'label' => 'Component Kit',
                                    'category' => 'usability',
                                    'hours' => 36,
                                    'score' => 4,
                                    'notes' => 'Keyboard verified',
                                    'verified' => false,
                                ],
                            ])
                            ->columnSpanFull(),
                    ]),
                ]),

            Section::make('Rich Content, Signature & Media', 'plugin_content')
                ->schema([
                    MarkdownEditor::make('release_notes')
                        ->label('Release Notes (Markdown)')
                        ->previewMode('split')
                        ->rows(6)
                        ->maxLength(4000)
                        ->default("## Highlights\n\n- Tier 2 plugin fields active\n- Safe HTML sanitization enabled"),

                    RichText::make('formatted_brief')
                        ->label('Formatted Brief (Rich Text)')
                        ->allowImages(true)
                        ->maxImageWidth(1200)
                        ->minImageWidth(120)
                        ->default('<p>Safe <strong>HTML</strong> sanitization runs server-side before saving.</p>'),

                    Grid::make(['default' => 1, 'md' => 2], 'plugin_media_grid')->gap(4)->schema([
                        SignatureField::make('approval_signature')
                            ->label('Approval Signature')
                            ->outputFormat('png')
                            ->width(480)
                            ->height(160)
                            ->consentText('I confirm this showcase submission.')
                            ->requireTypedName(false)
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        ImageUpload::make('hero_image')
                            ->label('Hero Image (16:9 Cropper)')
                            ->imageAspectRatio('16:9')
                            ->cropper(true)
                            ->maxFileSize(4096)
                            ->previewable()
                            ->hint('Enforces 16:9 aspect ratio with interactive cropper.')
                            ->columnSpan(['default' => 12, 'md' => 6]),
                    ]),
                ]),
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()
            ->position(ActionPosition::Footer)
            ->align(ActionAlign::Between)
            ->actions([
                ResetAction::make('Reset Fields'),
                SubmitAction::make('Validate Plugin Fields')->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'All Tier 2 plugin fields passed server validation.',
        );
    }
}
