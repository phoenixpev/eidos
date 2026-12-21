<?php

declare(strict_types=1);

namespace App\Forms;

use App\OptionProviders\CityOptionsProvider;
use App\OptionProviders\CountryOptionsProvider;
use App\OptionProviders\RegionOptionsProvider;
use App\OptionProviders\TagOptionsProvider;
use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Enums\DependencyBehavior;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\OptionTemplate;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\SegmentedControl;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Layouts\Section;

final class ConditionsAndRemoteForm extends AbstractForm
{
    public function id(): string
    {
        return 'conditions-and-remote-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/conditions-and-remote', 'POST')
            ->mode(FormMode::SinglePage)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        return [
            Alert::make('remote_note')
                ->info()
                ->title('Network-Gated Cascading Options')
                ->body('Changing Country aborts stale Region fetches. Region stays disabled with zero requests until Country is filled, and switches its label to "State" when Country is US.'),

            Section::make('Conditional Account Fields', 'account_conditions')->schema([
                Grid::make(['default' => 1, 'md' => 2], 'account_grid')->gap(4)->schema([
                    SegmentedControl::make('account_type')
                        ->label('Account Type')
                        ->options([
                            'personal' => 'Personal',
                            'business' => 'Business',
                        ])
                        ->default('personal')
                        ->fullWidth()
                        ->columnSpan(['default' => 12, 'md' => 6]),

                    Toggle::make('show_location')
                        ->label('Configure Regional Office')
                        ->description('Hidden fields suspend all remote option fetches.')
                        ->default(true)
                        ->columnSpan(['default' => 12, 'md' => 6]),

                    TextInput::make('company_name')
                        ->label('Company Name')
                        ->placeholder('Acme Engineering Ltd')
                        ->visibleWhen(Condition::equals('account_type', 'business'))
                        ->requiredWhen(Condition::equals('account_type', 'business'))
                        ->clearWhenHidden(ClearWhenHidden::OnHidden)
                        ->hint('Cleared immediately when hidden (clearWhenHidden: on_hidden).')
                        ->columnSpan(['default' => 12, 'md' => 6]),

                    TextInput::make('vat_number')
                        ->label('VAT / Tax ID')
                        ->placeholder('GB123456789')
                        ->visibleWhen(Condition::equals('account_type', 'business'))
                        ->overrideWhen(
                            Condition::equals('country_id', 'US'),
                            ['label' => 'EIN / Federal Tax ID', 'placeholder' => '12-3456789'],
                        )
                        ->clearWhenHidden(ClearWhenHidden::OnSubmit)
                        ->hint('Retained in memory while toggling; stripped on submit (on_submit).')
                        ->columnSpan(['default' => 12, 'md' => 6]),
                ]),
            ]),

            Section::make('Cascading Location Lookup', 'location_section')
                ->visibleWhen(Condition::isTrue('show_location'))
                ->schema([
                    Grid::make(['default' => 1, 'md' => 3], 'geo_grid')->gap(4)->schema([
                        Select::make('country_id')
                            ->label('Country')
                            ->placeholder('Search countries...')
                            ->remoteOptions(CountryOptionsProvider::class)
                            ->searchable()
                            ->clearable()
                            ->paginated(true, 10)
                            ->optionTemplate(OptionTemplate::WithDescription)
                            ->columnSpan(['default' => 12, 'md' => 4]),

                        Select::make('region_id')
                            ->label('Region')
                            ->placeholder('Select a region')
                            ->remoteOptions(RegionOptionsProvider::class)
                            ->dependsOn('country_id')
                            ->fetchWhen(Condition::filled('country_id'))
                            ->onDependencyChange(DependencyBehavior::ClearAndRefetch)
                            ->overrideWhen(
                                Condition::equals('country_id', 'US'),
                                ['label' => 'State', 'placeholder' => 'Select a state'],
                            )
                            ->waitingPlaceholder('Select a country first')
                            ->searchable()
                            ->clearable()
                            ->paginated(true, 10)
                            ->optionTemplate(OptionTemplate::WithDescription)
                            ->columnSpan(['default' => 12, 'md' => 4]),

                        Select::make('city_id')
                            ->label('City')
                            ->placeholder('Select a city')
                            ->remoteOptions(CityOptionsProvider::class)
                            ->dependsOn('region_id')
                            ->fetchWhen(Condition::filled('region_id'))
                            ->onDependencyChange(DependencyBehavior::ClearAndRefetch)
                            ->waitingPlaceholder('Select a region first')
                            ->searchable()
                            ->clearable()
                            ->paginated(true, 10)
                            ->optionTemplate(OptionTemplate::WithDescription)
                            ->columnSpan(['default' => 12, 'md' => 4]),
                    ]),
                ]),

            Section::make('Pinned Remote MultiSelect', 'tags_section')->schema([
                MultiSelect::make('tag_ids')
                    ->label('Project Tags')
                    ->placeholder('Search tags (e.g. "vue" or "security")...')
                    ->remoteOptions(TagOptionsProvider::class)
                    ->searchable()
                    ->paginated(true, 5)
                    ->optionTemplate(OptionTemplate::BadgeRow)
                    ->default([1, 2])
                    ->hint('Selected tags remain pinned across searches and pagination.'),
            ]),

            Section::make('Non-Searchable Remote Select', 'primary_tag_section')->schema([
                Select::make('primary_tag_id')
                    ->label('Primary Tag')
                    ->placeholder('Select a primary tag')
                    ->remoteOptions(TagOptionsProvider::class)
                    ->searchable(false)
                    ->paginated(true, 4)
                    ->clearable()
                    ->optionTemplate(OptionTemplate::BadgeRow)
                    ->hint('Non-searchable paginated remote select (PopoverRoot with Tab-reachable Load more).'),
            ]),
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()
            ->position(ActionPosition::Footer)
            ->align(ActionAlign::End)
            ->actions([
                SubmitAction::make('Save Selection')->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'Conditional and remote selections validated against option providers.',
        );
    }
}
