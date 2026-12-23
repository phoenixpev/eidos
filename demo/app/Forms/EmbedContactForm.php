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
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;

final class EmbedContactForm extends AbstractForm
{
    /** @var list<string> */
    public const array DEMO_ALLOWED_ORIGINS = [
        'http://127.0.0.1:8000',
        'http://localhost:8000',
        'http://127.0.0.1:8080',
        'http://localhost:8080',
        'http://127.0.0.1:8097',
        'http://localhost:8097',
        'http://127.0.0.1:5173',
        'http://localhost:5173',
        'http://127.0.0.1',
        'http://localhost',
    ];

    public function id(): string
    {
        return 'embed-contact-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/embed', 'POST')
            ->mode(FormMode::SinglePage)
            ->embeddable(true, [
                'modes' => ['iframe', 'custom_element'],
                'auth' => 'guest',
                'allowPrefill' => ['subject', 'email'],
                'allowedOrigins' => self::DEMO_ALLOWED_ORIGINS,
            ])
            ->blankPrintable(true, public: true)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        return [
            Alert::make('embed_notice')
                ->info()
                ->title('Origin-Locked Embed Form')
                ->body('Supports iframe and custom-element embedding with exact origin validation in frame-ancestors and postMessage handshakes.'),

            Grid::make(['default' => 1, 'md' => 2], 'embed_grid')->gap(4)->schema([
                TextInput::make('name')
                    ->label('Your Name')
                    ->placeholder('Sam Taylor')
                    ->required()
                    ->maxLength(120)
                    ->columnSpan(['default' => 12, 'md' => 6]),

                TextInput::make('email')
                    ->label('Email Address')
                    ->email()
                    ->placeholder('sam@example.test')
                    ->required()
                    ->sanitize(['trim', 'lowercase'])
                    ->columnSpan(['default' => 12, 'md' => 6]),

                Select::make('subject')
                    ->label('Topic')
                    ->options([
                        'sales' => 'Product Inquiry',
                        'support' => 'Technical Support',
                        'partnership' => 'Partnership',
                    ])
                    ->default('sales')
                    ->required()
                    ->columnSpanFull(),

                Textarea::make('message')
                    ->label('Message')
                    ->placeholder('How can our team help?')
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
                SubmitAction::make('Send Message')
                    ->afterSubmit(PostSubmitBehavior::ResetAndStay),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::resetAndStay(
            message: 'Embed contact message received.',
        );
    }
}
