<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Forms;

use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;

final class OptionalTextForm extends AbstractForm
{
    public function id(): string
    {
        return 'optional-text';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/optional-text', 'POST')
            ->validation(ValidationMode::OnBlur, usePrecognition: true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            TextInput::make('nickname')->label('Nickname'),
            Textarea::make('bio')->label('Bio'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}
