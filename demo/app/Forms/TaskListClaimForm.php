<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\PrintBlankAction;
use Eidos\Forms\Actions\SaveDraftAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\Display\Summary;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Layouts\Task;
use Eidos\Forms\Layouts\TaskGroup;
use Eidos\Forms\TaskList\TaskCompletion;

final class TaskListClaimForm extends AbstractForm
{
    public function id(): string
    {
        return 'task-list-claim-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/task-list', 'POST')
            ->mode(FormMode::TaskList)
            ->taskListCompletion(TaskCompletion::Explicit)
            ->checkAnswersPerTask(true)
            ->blankPrintable(true, public: false)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: true, driver: 'database')
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        return [
            TaskGroup::make('claimant_group', '1. Prepare Claim')->tasks([
                Task::make('claimant_details', 'Your details')
                    ->hint('Provide contact details and select standard or urgent claim handling.')
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 2], 'claimant_grid')->gap(4)->schema([
                            TextInput::make('full_name')
                                ->label('Full Name')
                                ->placeholder('Morgan Ellis')
                                ->required()
                                ->minLength(2)
                                ->columnSpan(['default' => 12, 'md' => 6]),

                            TextInput::make('email')
                                ->label('Email Address')
                                ->email()
                                ->placeholder('morgan@example.test')
                                ->required()
                                ->sanitize(['trim', 'lowercase'])
                                ->columnSpan(['default' => 12, 'md' => 6]),

                            RadioGroup::make('claim_type')
                                ->label('Claim Priority')
                                ->options([
                                    'standard' => 'Standard Claim',
                                    'urgent' => 'Urgent Claim (unlocks supporting evidence task)',
                                ])
                                ->default('standard')
                                ->columnSpanFull(),
                        ]),
                    ]),

                Task::make('incident_summary', 'Incident summary')
                    ->hint('Describe what happened and the total amount being claimed.')
                    ->dependsOnTasks(['claimant_details'])
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 2], 'incident_grid')->gap(4)->schema([
                            DatePicker::make('incident_date')
                                ->label('Incident Date')
                                ->required()
                                ->columnSpan(['default' => 12, 'md' => 6]),

                            CurrencyInput::make('amount_claimed')
                                ->label('Amount Claimed')
                                ->currency('USD')
                                ->min(1)
                                ->max(50000)
                                ->required()
                                ->columnSpan(['default' => 12, 'md' => 6]),

                            Textarea::make('description')
                                ->label('Incident Description')
                                ->placeholder('Briefly summarize the incident and impact...')
                                ->rows(4)
                                ->required()
                                ->minLength(10)
                                ->maxLength(1500)
                                ->columnSpanFull(),
                        ]),
                    ]),
            ]),

            TaskGroup::make('supporting_group', '2. Evidence & Review')->tasks([
                Task::make('supporting_evidence', 'Supporting evidence')
                    ->hint('Optional supporting reference for urgent claims.')
                    ->optional()
                    ->skippable()
                    ->dependsOnTasks(['incident_summary'])
                    ->availableWhen(Condition::equals('claim_type', 'urgent'))
                    ->schema([
                        Alert::make('evidence_notice')
                            ->info()
                            ->title('Urgent Claim Evidence')
                            ->body('Include an internal reference number and any triage notes to expedite review.'),

                        Grid::make(['default' => 1, 'md' => 2], 'evidence_grid')->gap(4)->schema([
                            TextInput::make('evidence_reference')
                                ->label('Evidence Reference')
                                ->placeholder('EVD-2026-0042')
                                ->maxLength(80)
                                ->columnSpan(['default' => 12, 'md' => 6]),

                            Textarea::make('evidence_notes')
                                ->label('Supporting Notes')
                                ->rows(3)
                                ->maxLength(1000)
                                ->columnSpanFull(),
                        ]),
                    ]),

                Task::make('declaration', 'Declaration & submit')
                    ->hint('Review your answers across completed tasks and confirm before submitting.')
                    ->dependsOnTasks(['incident_summary'])
                    ->schema([
                        Summary::make('claim_summary')
                            ->title('Claim Check Your Answers')
                            ->changeLinks(true)
                            ->excludeFields(['confirm_accurate']),

                        Checkbox::make('confirm_accurate')
                            ->label('I declare that these claim details are accurate.')
                            ->rules(['accepted'])
                            ->validationMessages([
                                'accepted' => 'You must confirm the declaration before submitting your claim.',
                            ]),
                    ]),
            ]),
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()
            ->position(ActionPosition::FooterSticky)
            ->align(ActionAlign::Between)
            ->actions([
                PrintBlankAction::make('Print Blank Copy'),
                SaveDraftAction::make('Save Draft'),
                SubmitAction::make('Submit Claim')
                    ->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'Task list claim submitted successfully.',
        );
    }
}
