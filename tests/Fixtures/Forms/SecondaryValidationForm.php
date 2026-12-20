<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Forms;

use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;

final class SecondaryValidationForm extends AbstractForm
{
    public function id(): string
    {
        return 'secondary-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/secondary-submit', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->label('Secondary Email')->email()->required(),
            TextInput::make('nickname')->label('Nickname')->required()->minLength(3),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return ['secondary' => true, 'data' => $data];
    }
}
