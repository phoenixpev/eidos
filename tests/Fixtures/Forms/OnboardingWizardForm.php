<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Forms;

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Tests\Fixtures\Providers\FakeRegionProvider;

final class OnboardingWizardForm extends AbstractForm
{
    public int $handleCalls = 0;

    public function id(): string
    {
        return 'onboarding-wizard';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/onboarding', 'POST')
            ->mode(FormMode::MultiStep)
            ->validation(ValidationMode::PerStep, usePrecognition: true)
            ->drafts(enabled: true, driver: 'database', purgeOnSubmit: true)
            ->autosave(enabled: true, driver: 'database', purgeOnSubmit: true);
    }

    public function schema(): array
    {
        return [
            Step::make('account', 'Account')->schema([
                TextInput::make('email')->label('Email')->email()->required(),
                Select::make('account_type')->label('Type')->options([
                    'personal' => 'Personal',
                    'business' => 'Business',
                ])->default('personal'),
                Select::make('country_id')->label('Country')->options([
                    'US' => 'United States',
                    'GB' => 'United Kingdom',
                ])->default('US'),
                Select::make('region_id')
                    ->label('Region')
                    ->remoteOptions(FakeRegionProvider::class)
                    ->dependsOn('country_id')
                    ->visibleWhen(Condition::equals('account_type', 'business')),
            ]),
            Step::make('company', 'Company')
                ->visibleWhen(Condition::equals('account_type', 'business'))
                ->schema([
                    TextInput::make('company_name')->label('Company Name')->required(),
                ]),
            Step::make('items_step', 'Items')->schema([
                Repeater::make('items')
                    ->label('Items')
                    ->minItems(2)
                    ->schema([
                        TextInput::make('name')->label('Name')->required(),
                        NumberInput::make('qty')->label('Qty')->min(1)->required(),
                    ]),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        $this->handleCalls++;

        return ['submitted' => true, 'data' => $data];
    }
}
