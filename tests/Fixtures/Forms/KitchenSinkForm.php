<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\CancelAction;
use Eidos\Forms\Actions\DiscardDraftAction;
use Eidos\Forms\Actions\ResetAction;
use Eidos\Forms\Actions\SaveDraftAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\Density;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\ThemePreset;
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
use Eidos\Forms\Layouts\Columns;
use Eidos\Forms\Layouts\Fieldset;
use Eidos\Forms\Layouts\Flex;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Layouts\Tab;
use Eidos\Forms\Layouts\TableRepeater;
use Eidos\Forms\Layouts\Tabs;
use Eidos\Forms\Tests\Fixtures\Enums\ProjectStatus;
use Eidos\Forms\Tests\Fixtures\Providers\FakeRegionProvider;
use Eidos\Forms\Tests\Fixtures\Support\EmptyPropsTestField;

final class KitchenSinkForm extends AbstractForm
{
    public function id(): string
    {
        return 'kitchen-sink';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/kitchen-sink', 'POST')
            ->mode(FormMode::SinglePage)
            ->theme(ThemePreset::Default)
            ->density(Density::Comfortable);
    }

    public function schema(): array
    {
        return [
            Heading::make('heading_main')->text('Kitchen Sink')->level(2),
            Paragraph::make('intro_para')->text('All Tier 1 components.')->muted(),
            Alert::make('notice')->variant('info')->title('Note')->body('Fields marked * are required.'),
            Divider::make('top_divider')->label('Core Inputs'),
            Section::make('Text and Numbers', 'text_section')->schema([
                Grid::make(12)->schema([
                    TextInput::make('full_name')->label('Full Name')->required()->columnSpan(['default' => 12, 'md' => 6]),
                    TextInput::make('legacy_code')->label('Legacy Code')->deprecated('Use modern_code instead.')->columnSpan(6),
                    PasswordInput::make('password')->label('Password'),
                    Textarea::make('bio')->label('Bio'),
                    NumberInput::make('age')->label('Age')->min(0)->max(150),
                    CurrencyInput::make('budget')->label('Budget')->currency('USD'),
                    HiddenInput::make('tracking_id')->default('trk_1'),
                    EmptyPropsTestField::make('bare_field')->label('Bare'),
                ]),
            ]),
            Columns::make(2)->schema([
                Fieldset::make('Choices', 'choice_fieldset')->schema([
                    Select::make('status')->label('Status')->options(ProjectStatus::class)->default('draft'),
                    MultiSelect::make('labels')->label('Labels')->options(['a' => 'Alpha', 'b' => 'Beta']),
                    Combobox::make('region_id')->label('Region')->remoteOptions(FakeRegionProvider::class)->dependsOn('country_id'),
                    Checkbox::make('accept_terms')->label('Accept terms'),
                    CheckboxGroup::make('channels')->label('Channels')->options(['email' => 'Email', 'sms' => 'SMS']),
                ]),
                Flex::make('choice_flex')->direction('col')->schema([
                    RadioGroup::make('tier')->label('Tier')->options(['free' => 'Free', 'pro' => 'Pro']),
                    Toggle::make('is_public')->label('Public'),
                    SegmentedControl::make('view_mode')->label('View')->options(['list' => 'List', 'grid' => 'Grid']),
                    TagInput::make('keywords')->label('Keywords')->suggestions(['php', 'vue']),
                ]),
            ]),
            Tabs::make('extra_tabs')->tabs([
                Tab::make('Dates', 'dates_tab')->schema([
                    DatePicker::make('launch_date')->label('Launch'),
                    TimePicker::make('start_time')->label('Start Time'),
                    DateTimePicker::make('published_at')->label('Published At'),
                    DateRangePicker::make('stay')->label('Stay')->mapTo('start_date', 'end_date'),
                ]),
                Tab::make('Uploads', 'uploads_tab')->schema([
                    FileUpload::make('document')->label('Document')->accept(['application/pdf']),
                    ImageUpload::make('avatar')->label('Avatar')->avatarMode()->minDimensions(100, 100),
                ]),
            ]),
            Group::make('billing_group')->prefix('billing')->schema([
                TextInput::make('line_1')->label('Address Line 1')->required(),
                TextInput::make('city')->label('City'),
            ]),
            Group::make('flat_group')->schema([
                TextInput::make('flat_note')->label('Flat Note'),
            ]),
            Repeater::make('items')->label('Items')->minItems(1)->schema([
                TextInput::make('title')->label('Item Title')->required(),
                NumberInput::make('qty')->label('Qty')->default(1),
                TextInput::make('discount_reason')
                    ->label('Discount Reason')
                    ->visibleWhen(Condition::gt('$.qty', 5)),
            ]),
            TableRepeater::make('allocations')->label('Allocations')->schema([
                TextInput::make('label')->label('Label'),
                NumberInput::make('percent')->label('Percent'),
            ]),
            Step::make('review_step', 'Review')->schema([
                Summary::make('final_summary')->title('Review your inputs'),
            ]),
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()
            ->position(ActionPosition::FooterSticky)
            ->align(ActionAlign::Between)
            ->actions([
                SaveDraftAction::make(),
                DiscardDraftAction::make(),
                ResetAction::make(),
                CancelAction::make(),
                SubmitAction::make('Complete'),
            ]);
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}
