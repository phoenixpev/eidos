<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\DiscardDraftAction;
use Eidos\Forms\Actions\SaveDraftAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Workflows\SubmissionWorkflow;

final class WorkflowReviewForm extends AbstractForm
{
    private FormMode $activeMode = FormMode::SinglePage;

    public function id(): string
    {
        return 'workflow-review-form';
    }

    public function withMode(FormMode $mode): static
    {
        $this->activeMode = $mode;

        return $this;
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/workflows', 'POST')
            ->mode($this->activeMode)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: true, driver: 'database', ttlDays: 7, purgeOnSubmit: false)
            ->handoff(enabled: true, stages: ['author', 'reviewer', 'approver'], allowAnonymous: false)
            ->reviews(
                enabled: true,
                canReview: static fn (array $ctx): bool => ($ctx['user'] ?? null) !== null,
                lockApprovedOnChangesRequested: true,
            )
            ->captureConsentSnapshot(true)
            ->storeSubmissions(enabled: true, referencePrefix: 'WR')
            ->workflow(SubmissionWorkflow::default())
            ->inboxLabel('Workflow Reviews')
            ->editWindowStatuses(['submitted', 'changes_requested'])
            ->submissionLookup(true)
            ->blankPrintable(true, public: false);
    }

    public function schema(): array
    {
        return [
            Alert::make('workflow_notice')
                ->info()
                ->title('Review, Comparison, Handoff & Consent Snapshot')
                ->body('Supports FormMode::Comparison diffs, field-anchored review comments with approval locks, staged draft handoff links, and append-only consent snapshots.'),

            Section::make('Proposal Details', 'proposal_details')
                ->description('Edit values, request changes on specific fields, save a draft for handoff, or accept the interpolated consent statement.')
                ->schema([
                    Grid::make(['default' => 1, 'md' => 2], 'proposal_grid')->gap(4)->schema([
                        TextInput::make('project_name')
                            ->label('Project Name')
                            ->placeholder('Q1 Platform Modernization')
                            ->default('Q1 Platform Modernization')
                            ->required()
                            ->maxLength(160)
                            ->inboxColumn(true, 'Project', 1)
                            ->searchableInInbox(true)
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        TextInput::make('department')
                            ->label('Department')
                            ->placeholder('Platform Engineering')
                            ->default('Platform Engineering')
                            ->maxLength(120)
                            ->inboxColumn(true, 'Department', 2)
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        CurrencyInput::make('budget_amount')
                            ->label('Proposed Budget')
                            ->currency('USD')
                            ->min(0)
                            ->max(10000000)
                            ->default(120000)
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        Select::make('priority')
                            ->label('Priority')
                            ->options([
                                'low' => 'Low',
                                'medium' => 'Medium',
                                'high' => 'High',
                            ])
                            ->default('high')
                            ->inboxColumn(true, 'Priority', 3)
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        Textarea::make('scope_summary')
                            ->label('Scope Summary')
                            ->rows(3)
                            ->maxLength(1000)
                            ->default('Roll out Phase 3 workflow collaboration, review locks, and consent snapshots across all internal intake forms.')
                            ->columnSpanFull(),

                        Checkbox::make('consent_terms')
                            ->label('Review Terms Consent')
                            ->description('Captures an immutable server-side consent snapshot with the interpolated project name.')
                            ->captureConsentSnapshot()
                            ->consentText('I agree to the review terms for {{ project_name }}.')
                            ->rules(['accepted'])
                            ->columnSpanFull(),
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
                DiscardDraftAction::make('Discard Draft'),
                SaveDraftAction::make('Save Draft'),
                SubmitAction::make('Submit Review')->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    /**
     * Deterministic three-way concurrent-edit payload for the Wave 4F inbox/conflict showcase.
     *
     * @return array{
     *     base: array<string, mixed>,
     *     mine: array<string, mixed>,
     *     theirs: array<string, mixed>,
     * }
     */
    public static function conflictDemoState(): array
    {
        return [
            'base' => [
                'project_name' => 'Q1 Platform Modernization',
                'department' => 'Platform Engineering',
                'budget_amount' => 95000,
                'priority' => 'medium',
                'scope_summary' => 'Roll out workflow collaboration to internal pilot forms.',
            ],
            'mine' => [
                'project_name' => 'Q1 Platform Modernization',
                'department' => 'Platform Engineering',
                'budget_amount' => 120000,
                'priority' => 'high',
                'scope_summary' => 'Roll out workflow collaboration and review locks across internal intake forms.',
            ],
            'theirs' => [
                'project_name' => 'Q1 Platform Modernization',
                'department' => 'Core Infrastructure',
                'budget_amount' => 110000,
                'priority' => 'high',
                'scope_summary' => 'Roll out workflow collaboration to internal pilot forms.',
            ],
        ];
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'Workflow review submitted and consent snapshot recorded.',
        );
    }
}
