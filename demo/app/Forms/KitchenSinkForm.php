<?php

declare(strict_types=1);

namespace App\Forms;

use App\OptionProviders\TagOptionsProvider;
use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\ResetAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\CacheVisibility;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\OptionTemplate;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\DateTimePicker;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\Display\Divider;
use Eidos\Forms\Fields\Display\Heading;
use Eidos\Forms\Fields\Display\Paragraph;
use Eidos\Forms\Fields\Display\Summary;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\HiddenInput;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\SegmentedControl;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TagInput;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\TimePicker;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Columns;
use Eidos\Forms\Layouts\Fieldset;
use Eidos\Forms\Layouts\Flex;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Layouts\Tab;
use Eidos\Forms\Layouts\Tabs;

/**
 * Showcases all 26 Tier 1 fields and display elements alongside core layout containers.
 */
final class KitchenSinkForm extends AbstractForm
{
    public function id(): string
    {
        return 'kitchen-sink-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/kitchen-sink', 'POST')
            ->mode(FormMode::SinglePage)
            ->validation(ValidationMode::OnBlur, usePrecognition: true, debounceMs: 300)
            ->drafts(enabled: false)
            ->autosave(enabled: false)
            ->blankPrintable(true, public: true);
    }

    public function schema(): array
    {
        return [
            Alert::make('intro_alert')
                ->info()
                ->title('All 26 Tier 1 Nodes')
                ->body('This page renders every Phase 1 text, numeric, choice, date/time, upload, and display element using semantic OKLCH tokens and SSR-safe IDs.'),

            Heading::make('catalog_heading')
                ->text('Field & Layout Showcase')
                ->description('Switch theme presets, density, and dark mode using the toolbar above.'),

            Paragraph::make('catalog_intro')
                ->text('Layouts use static Tailwind v4 lookup maps with zero dynamic template class interpolation.')
                ->muted(),

            Divider::make('top_divider')->label('Identity & Numbers'),

            Section::make('Text & Numeric Inputs', 'text_numeric')
                ->description('Core input primitives with prefixes, suffixes, copyable controls, and password redaction.')
                ->schema([
                    Grid::make(['default' => 1, 'md' => 2], 'text_grid')->gap(4)->schema([
                        TextInput::make('full_name')
                            ->label('Full Name')
                            ->placeholder('Alex Rivera')
                            ->default('Alex Rivera')
                            ->required()
                            ->maxLength(120)
                            ->copyable()
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        TextInput::make('email')
                            ->label('Email Address')
                            ->email()
                            ->placeholder('alex@eidos.dev')
                            ->default('alex@eidos.dev')
                            ->required()
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        PasswordInput::make('secret_passphrase')
                            ->label('Passphrase')
                            ->placeholder('At least 8 characters')
                            ->revealable()
                            ->showStrengthMeter()
                            ->hint('Excluded from drafts/autosaves and redacted from logs.')
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        NumberInput::make('seat_count')
                            ->label('Seat Count')
                            ->integer()
                            ->min(1)
                            ->max(500)
                            ->default(12)
                            ->columnSpan(['default' => 12, 'md' => 3]),

                        CurrencyInput::make('annual_budget')
                            ->label('Annual Budget')
                            ->currency('USD')
                            ->min(0)
                            ->max(1000000)
                            ->precision(2)
                            ->default(25000)
                            ->columnSpan(['default' => 12, 'md' => 3]),

                        Textarea::make('notes')
                            ->label('Notes')
                            ->placeholder('Optional summary notes...')
                            ->rows(3)
                            ->maxLength(500)
                            ->autoResize()
                            ->showCharacterCount()
                            ->columnSpanFull(),

                        HiddenInput::make('source')
                            ->default('kitchen-sink'),
                    ]),
                ]),

            Section::make('Choice Controls', 'choice_section')
                ->description('Nine Reka UI v2 choice primitives covering static and remote options.')
                ->schema([
                    Columns::make(2, 'choice_columns')->gap(4)->schema([
                        Select::make('role')
                            ->label('Primary Role')
                            ->placeholder('Select a role')
                            ->options([
                                'architect' => 'Architect',
                                'engineer' => 'Engineer',
                                'designer' => 'Designer',
                                'qa' => 'QA Lead',
                            ])
                            ->searchable()
                            ->clearable()
                            ->default('engineer'),

                        MultiSelect::make('tags')
                            ->label('Focus Tags')
                            ->placeholder('Pick tags...')
                            ->remoteOptions(TagOptionsProvider::class)
                            ->httpCache(CacheVisibility::Public, 300)
                            ->searchable()
                            ->paginated(true, 6)
                            ->optionTemplate(OptionTemplate::BadgeRow)
                            ->default([1, 2]),

                        Combobox::make('framework')
                            ->label('Preferred Stack')
                            ->placeholder('Search or pick...')
                            ->options([
                                'laravel-inertia' => 'Laravel + Inertia',
                                'laravel-livewire' => 'Laravel + Livewire',
                                'vue-spa' => 'Vue 3 SPA',
                                'nuxt' => 'Nuxt 4',
                            ])
                            ->allowCustom()
                            ->default('laravel-inertia'),

                        SegmentedControl::make('priority')
                            ->label('Priority')
                            ->options([
                                'low' => 'Low',
                                'medium' => 'Medium',
                                'high' => 'High',
                            ])
                            ->fullWidth()
                            ->default('medium'),
                    ]),

                    Fieldset::make('Preferences', 'preferences_fieldset')->schema([
                        RadioGroup::make('visibility')
                            ->label('Workspace Visibility')
                            ->options([
                                'private' => 'Private',
                                'team' => 'Team Only',
                                'public' => 'Public',
                            ])
                            ->card()
                            ->columns(3)
                            ->default('team'),

                        CheckboxGroup::make('channels')
                            ->label('Notification Channels')
                            ->options([
                                'email' => 'Email',
                                'slack' => 'Slack',
                                'webhook' => 'Webhook',
                            ])
                            ->columns(3)
                            ->showSelectAll()
                            ->default(['email']),

                        Flex::make('boolean_controls')->direction('row')->wrap()->gap(6)->schema([
                            Toggle::make('marketing_opt_in')
                                ->label('Product Updates')
                                ->onLabel('Enabled')
                                ->offLabel('Muted')
                                ->description('Receive quarterly release notes.')
                                ->default(true),

                            Checkbox::make('accept_terms')
                                ->label('Accept showcase terms')
                                ->description('Required only when testing form submission.')
                                ->default(true),
                        ]),

                        TagInput::make('keywords')
                            ->label('Keywords')
                            ->placeholder('Type a keyword and press Enter')
                            ->suggestions(['schema', 'precognition', 'reka-ui', 'tailwind'])
                            ->maxTags(8)
                            ->default(['schema', 'reka-ui']),
                    ]),
                ]),

            Tabs::make('schedule_and_files')->activeTab('schedule')->tabs([
                Tab::make('Date & Time', 'schedule')->schema([
                    Group::make('schedule_group')->prefix('schedule')->columns(2)->gap(4)->schema([
                        DatePicker::make('launch_date')
                            ->label('Launch Date')
                            ->default('2027-01-15'),

                        TimePicker::make('kickoff_time')
                            ->label('Kickoff Time')
                            ->use24Hour()
                            ->default('09:30'),

                        DateTimePicker::make('review_at')
                            ->label('Review Meeting')
                            ->use24Hour()
                            ->default('2027-01-20T14:00'),

                        DateRangePicker::make('delivery_window')
                            ->label('Delivery Window')
                            ->maxSpanDays(180)
                            ->default(['start' => '2027-01-15', 'end' => '2027-02-28']),
                    ]),
                ]),

                Tab::make('Uploads', 'uploads')->schema([
                    Columns::make(2, 'upload_columns')->gap(4)->schema([
                        FileUpload::make('brief_pdf')
                            ->label('Project Brief')
                            ->accept(['pdf', 'txt', 'png', 'jpg'])
                            ->maxFileSize(4096)
                            ->previewable()
                            ->hint('Uploaded asynchronously via /_form-builder/kitchen-sink-form/uploads/temp.'),

                        ImageUpload::make('avatar')
                            ->label('Owner Avatar')
                            ->avatarMode()
                            ->minDimensions(64, 64)
                            ->maxFileSize(2048)
                            ->previewable()
                            ->hint('Minimum 64×64px. SVG previews are served as attachments.'),
                    ]),
                ]),
            ]),

            Section::make('Additional Reference Notes', 'lazy_reference_section')
                ->description('Collapsible lazy section illustrating deferred node rendering.')
                ->collapsible()
                ->collapsed()
                ->lazy()
                ->schema([
                    Paragraph::make('lazy_reference_copy')
                        ->text('This section is marked lazy so its contents stay deferred until expanded.')
                        ->muted(),
                ]),

            Divider::make('bottom_divider')->label('Live Summary'),

            Summary::make('live_summary')
                ->title('Review Snapshot')
                ->excludeFields(['secret_passphrase', 'source'])
                ->emptyMessage('Fill in a few fields above to preview the live summary.'),
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()
            ->position(ActionPosition::FooterSticky)
            ->align(ActionAlign::Between)
            ->actions([
                ResetAction::make('Reset Fields')->preserveFields(['source']),
                SubmitAction::make('Validate & Save')->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'Kitchen sink submission passed validation cleanly.',
        );
    }
}
