<?php

declare(strict_types=1);

namespace App\Forms;

use App\OptionProviders\CityOptionsProvider;
use App\OptionProviders\CountryOptionsProvider;
use App\OptionProviders\RegionOptionsProvider;
use App\OptionProviders\TagOptionsProvider;
use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Casts\MoneyCast;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\DependencyBehavior;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\OptionTemplate;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;

class ViewAndFreeformForm extends AbstractForm
{
    public function id(): string
    {
        return 'view-project-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/view-and-freeform', 'POST')
            ->mode(FormMode::View)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        return [
            Section::make('Project Overview', 'overview')->schema([
                Grid::make(['default' => 1, 'md' => 2], 'overview_grid')->gap(4)->schema([
                    TextInput::make('name')
                        ->label('Project Name')
                        ->required()
                        ->maxLength(160)
                        ->columnSpan(['default' => 12, 'md' => 8]),

                    TextInput::make('code')
                        ->label('Code')
                        ->maxLength(40)
                        ->columnSpan(['default' => 12, 'md' => 4]),

                    Select::make('status')
                        ->label('Status')
                        ->options([
                            'draft' => 'Draft',
                            'active' => 'Active',
                            'paused' => 'Paused',
                            'completed' => 'Completed',
                        ])
                        ->required()
                        ->columnSpan(['default' => 12, 'md' => 4]),

                    Select::make('priority')
                        ->label('Priority')
                        ->options([
                            'low' => 'Low',
                            'medium' => 'Medium',
                            'high' => 'High',
                        ])
                        ->required()
                        ->columnSpan(['default' => 12, 'md' => 4]),

                    CurrencyInput::make('budget_cents')
                        ->label('Budget')
                        ->currency('GBP')
                        ->cast(new MoneyCast(2))
                        ->min(0)
                        ->columnSpan(['default' => 12, 'md' => 4]),

                    DateRangePicker::make('timeline')
                        ->label('Timeline')
                        ->mapTo('start_date', 'end_date')
                        ->columnSpan(['default' => 12, 'md' => 6]),

                    Toggle::make('is_featured')
                        ->label('Featured Project')
                        ->columnSpan(['default' => 12, 'md' => 6]),

                    Textarea::make('description')
                        ->label('Description')
                        ->rows(3)
                        ->columnSpanFull(),
                ]),
            ]),

            Section::make('Location & Tags', 'location_tags')->schema([
                Grid::make(['default' => 1, 'md' => 3], 'loc_grid')->gap(4)->schema([
                    Select::make('country_id')
                        ->label('Country')
                        ->remoteOptions(CountryOptionsProvider::class)
                        ->searchable()
                        ->columnSpan(['default' => 12, 'md' => 4]),

                    Select::make('region_id')
                        ->label('Region')
                        ->remoteOptions(RegionOptionsProvider::class)
                        ->dependsOn('country_id')
                        ->fetchWhen(Condition::filled('country_id'))
                        ->onDependencyChange(DependencyBehavior::ClearAndRefetch)
                        ->searchable()
                        ->columnSpan(['default' => 12, 'md' => 4]),

                    Select::make('city_id')
                        ->label('City')
                        ->remoteOptions(CityOptionsProvider::class)
                        ->dependsOn('region_id')
                        ->fetchWhen(Condition::filled('region_id'))
                        ->onDependencyChange(DependencyBehavior::ClearAndRefetch)
                        ->searchable()
                        ->columnSpan(['default' => 12, 'md' => 4]),

                    MultiSelect::make('tags')
                        ->label('Tags')
                        ->relationship('tags')
                        ->remoteOptions(TagOptionsProvider::class)
                        ->searchable()
                        ->optionTemplate(OptionTemplate::BadgeRow)
                        ->columnSpanFull(),
                ]),
            ]),

            Repeater::make('lineItems')
                ->label('Line Items')
                ->relationship('lineItems')
                ->orderColumn('sort_order')
                ->reorderable()
                ->itemLabel('Line Item')
                ->schema([
                    TextInput::make('title')
                        ->label('Title')
                        ->required(),

                    Select::make('category')
                        ->label('Category')
                        ->options([
                            'design' => 'Design',
                            'engineering' => 'Engineering',
                            'qa' => 'QA',
                        ]),

                    NumberInput::make('quantity')
                        ->label('Qty')
                        ->integer()
                        ->min(1)
                        ->default(1),

                    NumberInput::make('allocation_percent')
                        ->label('Share %')
                        ->integer()
                        ->min(0)
                        ->max(100),
                ]),
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()
            ->position(ActionPosition::Footer)
            ->align(ActionAlign::End)
            ->actions([
                SubmitAction::make('Update Project')->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'Project updated in SQLite and both view/freeform schemas refreshed.',
        );
    }
}
