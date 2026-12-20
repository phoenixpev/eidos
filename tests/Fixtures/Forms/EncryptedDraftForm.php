<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Forms;

use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;

final class EncryptedDraftForm extends AbstractForm
{
    protected int $version = 2;

    public function id(): string
    {
        return 'encrypted-draft';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/encrypted-draft', 'POST')
            ->drafts(enabled: true, driver: 'database', ttlDays: 30, purgeOnSubmit: true)
            ->autosave(enabled: true, driver: 'database', ttlHours: 72, purgeOnSubmit: true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full Name')->aliasFrom('legacy_name')->required(),
            TextInput::make('tax_id')->label('Tax ID')->encrypted(),
            PasswordInput::make('password')->label('Password'),
            TextInput::make('secret_pin')->label('PIN')->excludeFromDrafts()->excludeFromAutosave(),
            Group::make('secret_group')->prefix('secret')->schema([
                TextInput::make('ssn')->label('SSN')->encrypted(),
            ]),
            Repeater::make('credentials')->schema([
                TextInput::make('service')->label('Service'),
                TextInput::make('api_key')->label('API Key')->encrypted(),
                PasswordInput::make('row_password')->label('Row Password'),
            ]),
        ];
    }

    public function migrateDraft(array $data, int $fromVersion): array
    {
        if ($fromVersion < 2 && isset($data['old_tax']) && ! isset($data['tax_id'])) {
            $data['tax_id'] = 'MIGRATED-'.$data['old_tax'];
            unset($data['old_tax']);
        }

        return $data;
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}
