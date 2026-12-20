<?php

declare(strict_types=1);

namespace App\Forms;

use Closure;
use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Layouts\TableRepeater;

final class RepeatersForm extends AbstractForm
{
    public function id(): string
    {
        return 'repeaters-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/repeaters', 'POST')
            ->mode(FormMode::SinglePage)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        return [
            Alert::make('repeater_note')
                ->info()
                ->title('Relative Paths & Composite Rules')
                ->body('Deliverables use $.billable (row-relative) and ../requires_tax_breakdown (parent-relative) conditions. Team Allocations enforces a composite container rule requiring percentages to sum to 100%.'),

            Section::make('Parent Settings', 'parent_settings')->schema([
                Toggle::make('requires_tax_breakdown')
                    ->label('Require Tax Code on Deliverables')
                    ->description('Toggles Tax Code across every deliverable row via ../requires_tax_breakdown.')
                    ->default(false),
            ]),

            Repeater::make('deliverables')
                ->label('Deliverables')
                ->description('Supports reordering, collapsing, and cloning.')
                ->itemLabel('Deliverable')
                ->emptyState('No deliverables added yet. Click Add to create one.')
                ->minItems(1)
                ->maxItems(10)
                ->reorderable()
                ->collapsible()
                ->cloneable()
                ->schema([
                    TextInput::make('title')
                        ->label('Deliverable Title')
                        ->placeholder('API Integration')
                        ->required()
                        ->columnSpan(['default' => 12, 'md' => 5]),

                    Select::make('category')
                        ->label('Category')
                        ->options([
                            'design' => 'Design',
                            'engineering' => 'Engineering',
                            'qa' => 'QA',
                            'docs' => 'Documentation',
                        ])
                        ->default('engineering')
                        ->columnSpan(['default' => 12, 'md' => 3]),

                    Toggle::make('billable')
                        ->label('Billable')
                        ->default(true)
                        ->columnSpan(['default' => 12, 'md' => 4]),

                    CurrencyInput::make('hourly_rate')
                        ->label('Hourly Rate')
                        ->currency('USD')
                        ->min(0)
                        ->visibleWhen(Condition::isTrue('$.billable'))
                        ->requiredWhen(Condition::isTrue('$.billable'))
                        ->columnSpan(['default' => 12, 'md' => 6]),

                    TextInput::make('tax_code')
                        ->label('Tax Code')
                        ->placeholder('VAT-STD')
                        ->visibleWhen(Condition::isTrue('../requires_tax_breakdown'))
                        ->requiredWhen(Condition::isTrue('../requires_tax_breakdown'))
                        ->columnSpan(['default' => 12, 'md' => 6]),
                ]),

            TableRepeater::make('allocations')
                ->label('Team Allocations (Must Total 100%)')
                ->description('Compact tabular repeater with a container-level allocation sum rule.')
                ->itemLabel('Allocation')
                ->emptyState('Add at least one team member allocation totalling 100%.')
                ->minItems(1)
                ->maxItems(8)
                ->reorderable()
                ->cloneable()
                ->rules([
                    static function (string $attribute, mixed $value, Closure $fail): void {
                        if (! is_array($value)) {
                            return;
                        }

                        $total = 0.0;
                        foreach ($value as $row) {
                            if (is_array($row) && is_numeric($row['percent'] ?? null)) {
                                $total += (float) $row['percent'];
                            }
                        }

                        if (abs($total - 100.0) > 0.001) {
                            $fail("Total allocation must equal 100% (currently {$total}%).");
                        }
                    },
                ])
                ->schema([
                    TextInput::make('member_name')
                        ->label('Member')
                        ->placeholder('Alex Rivera')
                        ->required(),

                    Select::make('role')
                        ->label('Role')
                        ->options([
                            'lead' => 'Tech Lead',
                            'backend' => 'Backend',
                            'frontend' => 'Frontend',
                            'design' => 'Design',
                        ])
                        ->default('backend')
                        ->required(),

                    NumberInput::make('percent')
                        ->label('Allocation %')
                        ->integer()
                        ->min(1)
                        ->max(100)
                        ->required(),

                    Checkbox::make('billable')
                        ->label('Billable')
                        ->default(true),

                    TextInput::make('cost_center')
                        ->label('Cost Center')
                        ->placeholder('CC-100')
                        ->visibleWhen(Condition::isTrue('$.billable')),
                ]),
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()
            ->position(ActionPosition::Footer)
            ->align(ActionAlign::End)
            ->actions([
                SubmitAction::make('Validate Allocations')->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'Deliverables and 100% team allocations saved cleanly.',
        );
    }
}
