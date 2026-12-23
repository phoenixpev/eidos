<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\ConfirmDialog;
use Eidos\Forms\Actions\NextStepAction;
use Eidos\Forms\Actions\PreviousStepAction;
use Eidos\Forms\Actions\SaveDraftAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Enums\WizardNavigation;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Display\Alert;
use Eidos\Forms\Fields\Display\Summary;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\SegmentedControl;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Layouts\Step;

final class OnboardingWizardForm extends AbstractForm
{
    private WizardNavigation $navigation = WizardNavigation::Linear;

    public function id(): string
    {
        return 'onboarding-wizard-form';
    }

    public function withNavigation(WizardNavigation $navigation): static
    {
        $this->navigation = $navigation;

        return $this;
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/wizard', 'POST')
            ->mode(FormMode::MultiStep)
            ->wizardNavigation($this->navigation)
            ->showProgress()
            ->dirtyGuard()
            ->validation(ValidationMode::PerStep, usePrecognition: true)
            ->drafts(enabled: true, driver: 'database')
            ->autosave(enabled: false)
            ->blankPrintable(true, public: false);
    }

    public function schema(): array
    {
        return [
            Step::make('account', 'Account')
                ->description('Basic identity and account type.')
                ->schema([
                    Grid::make(['default' => 1, 'md' => 2], 'step1_grid')->gap(4)->schema([
                        TextInput::make('full_name')
                            ->label('Full Name')
                            ->placeholder('Jane Doe')
                            ->required()
                            ->minLength(2)
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        TextInput::make('email')
                            ->label('Work Email')
                            ->email()
                            ->placeholder('jane@company.com')
                            ->required()
                            ->sanitize(['trim', 'lowercase'])
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        SegmentedControl::make('account_type')
                            ->label('Account Type')
                            ->options([
                                'personal' => 'Personal (skips Company step)',
                                'business' => 'Business',
                            ])
                            ->default('personal')
                            ->fullWidth()
                            ->columnSpanFull(),
                    ]),
                ]),

            Step::make('company', 'Company')
                ->description('Shown only for business accounts.')
                ->visibleWhen(Condition::equals('account_type', 'business'))
                ->schema([
                    Alert::make('biz_notice')
                        ->info()
                        ->title('Conditional Step')
                        ->body('Switch Account Type back to Personal to skip this step automatically.'),

                    Grid::make(['default' => 1, 'md' => 2], 'step2_grid')->gap(4)->schema([
                        TextInput::make('company_name')
                            ->label('Company Name')
                            ->placeholder('Acme Ltd')
                            ->required()
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        TextInput::make('vat_number')
                            ->label('VAT Number')
                            ->placeholder('GB123456789')
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        NumberInput::make('team_size')
                            ->label('Team Size')
                            ->integer()
                            ->min(1)
                            ->max(10000)
                            ->default(5)
                            ->columnSpan(['default' => 12, 'md' => 6]),
                    ]),
                ]),

            Step::make('preferences', 'Preferences')
                ->description('Optional notification and locale setup.')
                ->optional()
                ->skippable()
                ->schema([
                    Grid::make(['default' => 1, 'md' => 2], 'step3_grid')->gap(4)->schema([
                        Select::make('timezone')
                            ->label('Timezone')
                            ->options([
                                'UTC' => 'UTC',
                                'Europe/London' => 'Europe/London',
                                'America/New_York' => 'America/New_York',
                                'America/Los_Angeles' => 'America/Los_Angeles',
                                'Europe/Berlin' => 'Europe/Berlin',
                            ])
                            ->default('UTC')
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        Select::make('role')
                            ->label('Role')
                            ->options([
                                'developer' => 'Developer',
                                'manager' => 'Engineering Manager',
                                'founder' => 'Founder',
                            ])
                            ->default('developer')
                            ->columnSpan(['default' => 12, 'md' => 6]),

                        CheckboxGroup::make('notifications')
                            ->label('Notification Topics')
                            ->options([
                                'security' => 'Security Advisories',
                                'releases' => 'Release Updates',
                                'tips' => 'Weekly Tips',
                            ])
                            ->default(['security'])
                            ->columnSpanFull(),

                        Toggle::make('newsletter')
                            ->label('Subscribe to newsletter')
                            ->default(false)
                            ->columnSpanFull(),
                    ]),
                ]),

            Step::make('review', 'Review')
                ->description('Confirm your details before submitting.')
                ->schema([
                    Summary::make('onboarding_summary')
                        ->title('Onboarding Summary')
                        ->changeLinks(true)
                        ->excludeFields(['terms_accepted']),

                    Checkbox::make('terms_accepted')
                        ->label('I confirm these onboarding details are accurate.')
                        ->rules(['accepted'])
                        ->validationMessages(['accepted' => 'You must confirm before completing onboarding.']),
                ]),
        ];
    }

    public function actions(): ActionArea
    {
        return ActionArea::make()
            ->position(ActionPosition::FooterSticky)
            ->align(ActionAlign::Between)
            ->actions([
                PreviousStepAction::make('Back'),
                SaveDraftAction::make('Save Draft'),
                NextStepAction::make('Continue'),
                SubmitAction::make('Complete Onboarding')
                    ->confirm(ConfirmDialog::make(
                        title: 'Submit onboarding?',
                        description: 'Please confirm your details are ready to submit.',
                        confirmLabel: 'Submit',
                        cancelLabel: 'Review Again',
                    ))
                    ->afterSubmit(PostSubmitBehavior::ResetAndStay),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        return FormSubmissionResult::resetAndStay(
            message: 'Onboarding completed successfully.',
        );
    }
}
