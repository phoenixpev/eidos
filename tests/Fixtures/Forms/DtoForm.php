<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Forms;

use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Tests\Fixtures\Dtos\OnboardingDto;

final class DtoForm extends AbstractForm
{
    public static ?OnboardingDto $captured = null;

    public function id(): string
    {
        return 'dto-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/dto-form', 'POST')
            ->dto(OnboardingDto::class);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full Name')->required(),
            TextInput::make('email')->label('Email')->email()->required(),
            Select::make('plan')->options(['starter' => 'Starter', 'pro' => 'Pro'])->default('starter'),
            MultiSelect::make('interests')->options(['php' => 'PHP', 'vue' => 'Vue']),
        ];
    }

    public function handle(mixed $data): mixed
    {
        if ($data instanceof OnboardingDto) {
            self::$captured = $data;
        }

        return $data;
    }
}
