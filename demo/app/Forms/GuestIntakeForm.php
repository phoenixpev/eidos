<?php

declare(strict_types=1);

namespace App\Forms;

use DateTimeImmutable;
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

final class GuestIntakeForm extends AbstractForm
{
    public function id(): string
    {
        return 'guest-intake-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/workflows/guest', 'POST')
            ->mode(FormMode::SinglePage)
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false)
            ->allowGuestLinks(true)
            ->maxSubmissions(50)
            ->availableBetween(
                new DateTimeImmutable('2025-01-01T00:00:00Z'),
                new DateTimeImmutable('2030-12-31T23:59:59Z'),
            )
            ->closedView(
                'Intake Closed',
                'This guest intake form is no longer accepting submissions.',
            )
            ->partialCapture(true, 14, ['applicant_name', 'applicant_email'])
            ->exposeToMcp(true, 'Public intake draft form');
    }

    public function schema(): array
    {
        return [
            Alert::make('guest_intake_notice')
                ->info()
                ->title('Signed Guest Link, Availability Quota & Partial Capture')
                ->body('Allows signed temporary guest links, enforces a 50-submission global quota window, captures applicant_name and applicant_email as partial submissions, and opts into MCP draft exposure.'),

            Grid::make(['default' => 1, 'md' => 2], 'guest_intake_grid')->gap(4)->schema([
                TextInput::make('applicant_name')
                    ->label('Applicant Name')
                    ->placeholder('Taylor Morgan')
                    ->required()
                    ->maxLength(120)
                    ->columnSpan(['default' => 12, 'md' => 6]),

                TextInput::make('applicant_email')
                    ->label('Applicant Email')
                    ->email()
                    ->placeholder('taylor@example.test')
                    ->required()
                    ->maxLength(160)
                    ->columnSpan(['default' => 12, 'md' => 6]),

                Select::make('inquiry_type')
                    ->label('Inquiry Type')
                    ->options([
                        'partnership' => 'Partnership',
                        'vendor' => 'Vendor Onboarding',
                        'research' => 'Research Collaboration',
                        'other' => 'Other',
                    ])
                    ->default('partnership')
                    ->columnSpanFull(),

                Textarea::make('request_details')
                    ->label('Request Details')
                    ->placeholder('Summarize the intake request...')
                    ->rows(3)
                    ->maxLength(1000)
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
                SubmitAction::make('Submit Guest Intake')->afterSubmit(PostSubmitBehavior::ResetAndStay),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::resetAndStay(
            message: 'Guest intake request received cleanly.',
        );
    }
}
