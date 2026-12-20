<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Forms;

use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Tests\Fixtures\Providers\FakeRegionProvider;
use Eidos\Forms\Tests\Fixtures\Providers\FakeUserProvider;

final class RemoteOptionsForm extends AbstractForm
{
    public function id(): string
    {
        return 'remote-options';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/remote-options', 'POST');
    }

    public function schema(): array
    {
        return [
            Select::make('country_id')
                ->options(['US' => 'United States', 'GB' => 'United Kingdom', 'DE' => 'Germany'])
                ->required(),
            Select::make('region_id')
                ->remoteOptions(FakeRegionProvider::class)
                ->dependsOn('country_id')
                ->searchable()
                ->paginated(true, 2)
                ->required(),
            TextInput::make('unlisted_field')->label('Plain text'),
            Select::make('hidden_provider')
                ->remoteOptions(FakeUserProvider::class)
                ->canSee(false),
            Repeater::make('assignments')->schema([
                Select::make('assignee_id')
                    ->remoteOptions(FakeUserProvider::class)
                    ->searchable()
                    ->paginated(true, 2),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}
