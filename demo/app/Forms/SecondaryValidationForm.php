<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;

/**
 * Mounted alongside ValidationModesForm with overlapping field names to prove errorBag isolation.
 */
final class SecondaryValidationForm extends AbstractForm
{
    public function id(): string
    {
        return 'secondary-validation-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/validation-modes/secondary', 'POST')
            ->mode(FormMode::SinglePage)
            ->validation(ValidationMode::OnBlur, usePrecognition: true, debounceMs: 300)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        return [
            TextInput::make('username')
                ->label('Secondary Username')
                ->placeholder('teammate')
                ->required()
                ->rules(['alpha_dash', 'min:4'])
                ->validationMessages([
                    'required' => 'Secondary username is required.',
                ]),

            TextInput::make('email')
                ->label('Secondary Email')
                ->email()
                ->placeholder('team@eidos.dev')
                ->required()
                ->validationMessages([
                    'required' => 'Secondary email is required.',
                    'email' => 'Enter a valid secondary email address.',
                ]),

            TextInput::make('note')
                ->label('Note')
                ->placeholder('Optional note for secondary form'),
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()
            ->position(ActionPosition::Footer)
            ->align(ActionAlign::End)
            ->actions([
                SubmitAction::make('Submit Secondary Form')->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'Secondary form submitted without touching primary form errors.',
        );
    }
}
