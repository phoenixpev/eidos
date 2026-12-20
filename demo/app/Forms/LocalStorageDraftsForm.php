<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Grid;

final class LocalStorageDraftsForm extends DraftsAndAutosaveForm
{
    public function id(): string
    {
        return 'drafts-autosave-local-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/drafts-and-autosave', 'POST')
            ->mode(FormMode::SinglePage)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: true, driver: 'database', ttlDays: 7, purgeOnSubmit: true)
            ->autosave(enabled: true, driver: 'local_storage', debounceMs: 600, ttlHours: 24, purgeOnSubmit: true);
    }

    public function schema(): array
    {
        return [
            Alert::make('security_notice')
                ->warning()
                ->title('Browser Storage & Exclusion Notice')
                ->body('API Secret (PasswordInput) is excluded from drafts and browser autosave payloads. With local_storage autosave, Recovery Note is kept unencrypted in browser storage (server-side database drafts still encrypt it using Crypt::encryptString).'),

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
                    ->label('Recovery Note')
                    ->hint('Unencrypted in local_storage; encrypted in database drafts.')
                    ->placeholder('Unencrypted in browser autosave; encrypted in database drafts...')
                    ->encrypted()
                    ->columnSpan(['default' => 12, 'md' => 6]),

                PasswordInput::make('api_secret')
                    ->label('API Secret')
                    ->hint('Excluded from drafts and browser storage.')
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
}
