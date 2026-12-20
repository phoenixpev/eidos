<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Forms;

use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Section;

final class NestedAuthRepeaterForm extends AbstractForm
{
    public function id(): string
    {
        return 'nested-auth-repeater';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/nested-auth-repeater', 'POST')
            ->drafts(enabled: true, driver: 'database')
            ->autosave(enabled: true, driver: 'database');
    }

    public function schema(): array
    {
        $isAdmin = static fn (array $context): bool => isset($context['user'])
            && method_exists($context['user'], 'isAdmin')
            && $context['user']->isAdmin();

        return [
            TextInput::make('title')->label('Title'),
            Repeater::make('items')->schema([
                Section::make('Row Details', 'row_details')->schema([
                    Grid::make(2)->schema([
                        TextInput::make('label')->label('Label'),
                        TextInput::make('secret_cost')->label('Secret Cost')->canSee($isAdmin),
                        Group::make('row_meta')->prefix('meta')->schema([
                            TextInput::make('public_note')->label('Public Note'),
                            TextInput::make('secret_flag')->label('Secret Flag')->canSee($isAdmin),
                        ]),
                    ]),
                ]),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}
