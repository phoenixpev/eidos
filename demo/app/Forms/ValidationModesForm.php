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
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;

final class ValidationModesForm extends AbstractForm
{
    private ValidationMode $activeMode = ValidationMode::OnBlur;

    public function id(): string
    {
        return 'validation-modes-form';
    }

    public function withMode(ValidationMode $mode): static
    {
        $this->activeMode = $mode;

        return $this;
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/validation-modes', 'POST')
            ->mode(FormMode::SinglePage)
            ->validation($this->activeMode, usePrecognition: true, debounceMs: 300)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        return [
            Grid::make(['default' => 1, 'md' => 2], 'validation_grid')->gap(4)->schema([
                TextInput::make('username')
                    ->label('Username')
                    ->placeholder('alex_dev')
                    ->required()
                    ->bail()
                    ->rules(['alpha_dash', 'min:4', 'max:24'])
                    ->sanitize(['trim', 'lowercase'])
                    ->validationMessages([
                        'required' => 'Please pick a primary username.',
                        'min' => 'Primary username must be at least 4 characters.',
                    ])
                    ->hint('Uses bail(), trim, and lowercase sanitizers.')
                    ->columnSpan(['default' => 12, 'md' => 6]),

                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->placeholder('alex@eidos.dev')
                    ->required()
                    ->sanitize(['trim', 'lowercase', 'null_if_empty'])
                    ->validationMessages([
                        'required' => 'Primary email is required.',
                        'email' => 'Enter a valid primary email address.',
                    ])
                    ->columnSpan(['default' => 12, 'md' => 6]),

                TextInput::make('phone')
                    ->label('Phone (Masked)')
                    ->placeholder('(555) 123-4567')
                    ->inputMask('(###) ###-####', unmaskOnSubmit: true)
                    ->sanitize(['digits_only'])
                    ->rules(['nullable', 'digits:10'])
                    ->hint('Formatted in the input; submitted unmasked as 10 digits.')
                    ->columnSpan(['default' => 12, 'md' => 6]),

                TextInput::make('postal_code')
                    ->label('Code (AAA-###)')
                    ->placeholder('ABC-123')
                    ->inputMask('AAA-###', unmaskOnSubmit: true)
                    ->sanitize(['trim', 'uppercase'])
                    ->rules(['nullable', 'regex:/^[A-Z]{3}\d{3}$/'])
                    ->validationMessages([
                        'regex' => 'Code must contain 3 letters followed by 3 digits.',
                    ])
                    ->columnSpan(['default' => 12, 'md' => 6]),

                Textarea::make('bio')
                    ->label('Short Bio')
                    ->placeholder('Write at least 12 characters mentioning your role...')
                    ->rows(3)
                    ->forceAllRules()
                    ->sanitize(['trim', 'squish'])
                    ->rules(['nullable', 'min:12', 'max:240'])
                    ->hint('Uses forceAllRules() and squish sanitizer.')
                    ->columnSpanFull(),
            ]),
        ];
    }

    public function messages(): array
    {
        return [
            'phone.digits' => 'Phone number must contain exactly 10 digits after unmasking.',
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()
            ->position(ActionPosition::Footer)
            ->align(ActionAlign::End)
            ->actions([
                SubmitAction::make('Submit Primary Form')->afterSubmit(PostSubmitBehavior::StayAndRehydrate),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::stayAndRehydrate(
            message: 'Primary validation form submitted cleanly.',
        );
    }
}
