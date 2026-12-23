<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\SegmentedControl;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;

final class DevToolingShowcaseForm extends AbstractForm
{
    public function id(): string
    {
        return 'dev-tooling-showcase-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/dev-tooling', 'POST')
            ->mode(FormMode::SinglePage)
            ->contextVariables([
                'region' => 'eu-west-1',
                'tier' => 'standard',
            ])
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        return [
            Alert::make('dev_tooling_notice')
                ->info()
                ->title('Snapshots, Dependency Graph & Preview-as-Subject')
                ->body('Includes formula edges, conditional visibility/required edges, and an authenticated-only internal note field to illustrate Tarjan SCC graph analysis and persona previews.'),

            Grid::make(['default' => 1, 'md' => 2], 'dev_grid')->gap(4)->schema([
                SegmentedControl::make('account_type')
                    ->label('Account Type')
                    ->options([
                        'personal' => 'Personal',
                        'business' => 'Business',
                    ])
                    ->default('business')
                    ->fullWidth()
                    ->columnSpanFull(),

                TextInput::make('company_name')
                    ->label('Company Name')
                    ->placeholder('Acme Corp')
                    ->visibleWhen(Condition::equals('account_type', 'business'))
                    ->requiredWhen(Condition::equals('account_type', 'business'))
                    ->columnSpanFull(),

                NumberInput::make('quantity')
                    ->label('Seat Quantity')
                    ->integer()
                    ->min(1)
                    ->max(100)
                    ->default(3)
                    ->required()
                    ->columnSpan(['default' => 12, 'md' => 4]),

                CurrencyInput::make('unit_price')
                    ->label('Unit Price')
                    ->currency('USD')
                    ->min(0)
                    ->max(10000)
                    ->default(150)
                    ->required()
                    ->columnSpan(['default' => 12, 'md' => 4]),

                NumberInput::make('subtotal')
                    ->label('Computed Subtotal')
                    ->formula('quantity * unit_price')
                    ->hint('Formula dependency: quantity * unit_price.')
                    ->columnSpan(['default' => 12, 'md' => 4]),

                TextInput::make('discount_code')
                    ->label('Volume Discount Code')
                    ->placeholder('TEAM20')
                    ->visibleWhen(Condition::gt('subtotal', 250))
                    ->hint('Appears automatically when computed subtotal exceeds 250.')
                    ->columnSpanFull(),

                Textarea::make('internal_notes')
                    ->label('Internal Reviewer Notes')
                    ->placeholder('Visible only to authenticated reviewers/admins.')
                    ->rows(3)
                    ->canSee(static fn (array $ctx): bool => ($ctx['user'] ?? null) !== null)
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
                SubmitAction::make('Validate Dev Form')
                    ->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'Dev tooling showcase form validated cleanly.',
        );
    }
}
