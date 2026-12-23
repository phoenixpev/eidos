<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;

final class HeadlessContactForm extends AbstractForm
{
    public function id(): string
    {
        return 'headless-contact-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/headless', 'POST')
            ->mode(FormMode::SinglePage)
            ->headless(
                enabled: true,
                guard: 'sanctum',
                abilities: [],
                guest: true,
            )
            // Guest headless forms require explicit bot detection (honeypot runs 100% offline).
            ->botDetection(BotDetectionStack::make()->use('honeypot'))
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        return [
            Alert::make('headless_notice')
                ->info()
                ->title('Headless JSON API & Honeypot Gate')
                ->body('Opted in via ->headless(guest: true) with local honeypot bot detection. Exposes schema, validate, submit, options, and status endpoints under /api/_form-builder/v1.'),

            Grid::make(['default' => 1, 'md' => 2], 'headless_grid')->gap(4)->schema([
                TextInput::make('full_name')
                    ->label('Full Name')
                    ->placeholder('Robin Chen')
                    ->required()
                    ->maxLength(120)
                    ->columnSpan(['default' => 12, 'md' => 6]),

                TextInput::make('email')
                    ->label('Email Address')
                    ->email()
                    ->placeholder('robin@example.test')
                    ->required()
                    ->sanitize(['trim', 'lowercase'])
                    ->columnSpan(['default' => 12, 'md' => 6]),

                Select::make('topic')
                    ->label('Topic')
                    ->options([
                        'api' => 'Headless JSON API',
                        'sdk' => 'Core JS SDK',
                        'pricing' => 'Licensing',
                        'security' => 'Security Review',
                    ])
                    ->default('api')
                    ->required()
                    ->columnSpanFull(),

                Textarea::make('message')
                    ->label('Message')
                    ->placeholder('Describe your headless integration requirements...')
                    ->rows(4)
                    ->required()
                    ->minLength(5)
                    ->maxLength(1500)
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
                SubmitAction::make('Submit via Form API')
                    ->afterSubmit(PostSubmitBehavior::ResetAndStay),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::resetAndStay(
            message: 'Headless contact submission accepted.',
        );
    }
}
