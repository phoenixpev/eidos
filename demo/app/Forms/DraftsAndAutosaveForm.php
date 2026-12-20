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
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;

class DraftsAndAutosaveForm extends AbstractForm
{
    protected int $version = 1;

    public function id(): string
    {
        return 'drafts-autosave-database-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/drafts-and-autosave', 'POST')
            ->mode(FormMode::SinglePage)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: true, driver: 'database', ttlDays: 7, purgeOnSubmit: true)
            ->autosave(enabled: true, driver: 'database', debounceMs: 800, ttlHours: 24, purgeOnSubmit: true);
    }

    public function schema(): array
    {
        return [
            Alert::make('security_notice')
                ->warning()
                ->title('Exclusion & Encryption Guarantees')
                ->body('API Secret (PasswordInput) is automatically excluded from drafts and autosave payloads. Recovery Note is encrypted using Crypt::encryptString inside stored JSON.'),

            Grid::make(['default' => 1, 'md' => 2], 'draft_grid')->gap(4)->schema([
                TextInput::make('title')
                    ->label('Document Title')
                    ->placeholder('Q1 Architecture Proposal')
                    ->required()
                    ->maxLength(160)
                    ->columnSpan(['default' => 12, 'md' => 6]),

                TextInput::make('owner_email')
                    ->label('Owner Email')
                    ->email()
                    ->default('alex@eidos.dev')
                    ->columnSpan(['default' => 12, 'md' => 6]),

                TextInput::make('recovery_note')
                    ->label('Recovery Note (Encrypted)')
                    ->placeholder('Stored encrypted inside drafts/autosaves...')
                    ->encrypted()
                    ->columnSpan(['default' => 12, 'md' => 6]),

                PasswordInput::make('api_secret')
                    ->label('API Secret (Never Persisted)')
                    ->placeholder('Excluded from draft & autosave payloads')
                    ->revealable()
                    ->columnSpan(['default' => 12, 'md' => 6]),

                Textarea::make('body')
                    ->label('Proposal Body')
                    ->placeholder('Edit text, wait for autosave, then reload to test the Restore/Discard banner...')
                    ->rows(4)
                    ->columnSpanFull(),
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
                SubmitAction::make('Publish Document')->afterSubmit(PostSubmitBehavior::ResetAndStay),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::resetAndStay(
            message: 'Document published and draft/autosave records purged.',
        );
    }
}
