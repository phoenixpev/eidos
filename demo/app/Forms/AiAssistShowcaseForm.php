<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;

final class AiAssistShowcaseForm extends AbstractForm
{
    public function id(): string
    {
        return 'ai-assist-showcase-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/ai-assist', 'POST')
            ->mode(FormMode::SinglePage)
            ->ai(enabled: true)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    /**
     * Deterministic local responses passed to FakeAiDriver (zero external network calls).
     *
     * @return array<string, mixed>
     */
    public static function fakeResponses(): array
    {
        return [
            'classify' => [
                'model' => 'fake',
                'suggestions' => [
                    ['value' => 'billing', 'confidence' => 0.91],
                    ['value' => 'account_access', 'confidence' => 0.64],
                ],
            ],
            'extract' => [
                'model' => 'fake',
                'values' => [
                    'ticket_subject' => [
                        'value' => 'Duplicate invoice charge for October renewal',
                        'confidence' => 0.94,
                    ],
                    'ticket_body' => [
                        'value' => 'Our billing portal shows two pending charges on invoice INV-2026-1042.',
                        'confidence' => 0.88,
                    ],
                ],
            ],
            'scaffold' => [
                'model' => 'fake',
                'blueprint' => [
                    'formKey' => 'support-triage-form',
                    'fields' => ['ticket_subject', 'ticket_body', 'category'],
                ],
            ],
        ];
    }

    public function schema(): array
    {
        return [
            Alert::make('ai_notice')
                ->info()
                ->title('Offline FakeAiDriver & Fail-Closed PII Policy')
                ->body('Runs strictly locally with FakeAiDriver (zero external network calls). Sensitive and GovernmentId fields are always excluded from AI requests under pii_policy.default = block.'),

            Grid::make(['default' => 1, 'md' => 2], 'ai_grid')->gap(4)->schema([
                TextInput::make('ticket_subject')
                    ->label('Ticket Subject')
                    ->placeholder('Duplicate invoice charge for October')
                    ->default('Duplicate invoice charge for October')
                    ->required()
                    ->maxLength(160)
                    ->columnSpanFull(),

                Textarea::make('ticket_body')
                    ->label('Ticket Details')
                    ->placeholder('Describe the issue...')
                    ->default('We noticed two charges for the October subscription invoice and need a refund review.')
                    ->rows(4)
                    ->required()
                    ->maxLength(2000)
                    ->columnSpanFull(),

                Select::make('category')
                    ->label('Suggested Category')
                    ->options([
                        'billing' => 'Billing & Invoices',
                        'account_access' => 'Account Access',
                        'technical' => 'Technical Support',
                        'feature' => 'Feature Request',
                    ])
                    ->aiSuggestFrom(
                        ['ticket_subject', 'ticket_body'],
                        minConfidence: 0.5,
                        maxSuggestions: 3,
                    )
                    ->hint('Uses FakeAiDriver suggestions; user confirmation is always required.')
                    ->columnSpan(['default' => 12, 'md' => 6]),

                TextInput::make('national_id')
                    ->label('National ID (PII-Blocked)')
                    ->pii(PiiCategory::GovernmentId)
                    ->sensitive()
                    ->hint('Always excluded from AI payloads by pii_policy.default = block.')
                    ->columnSpan(['default' => 12, 'md' => 6]),

                FileUpload::make('intake_document')
                    ->label('Supporting Document (Mock Extraction)')
                    ->accept(['pdf', 'png', 'jpg', 'webp'])
                    ->maxFileSize(2048)
                    ->aiExtract(
                        into: [
                            'ticket_subject' => 'Ticket Subject',
                            'ticket_body' => 'Ticket Details',
                        ],
                        consentRequired: true,
                        disclosureText: 'Demo extraction runs strictly offline via FakeAiDriver with zero external network calls.',
                        providerName: 'fake',
                    )
                    ->hint('Requires explicit consent and review before any extracted value is applied.')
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
                SubmitAction::make('Submit AI-Assisted Ticket')
                    ->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'AI-assisted ticket validated cleanly.',
        );
    }
}
