<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\CustomAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Tests\Fixtures\Providers\FakeUserProvider;
use Eidos\Forms\Tests\Fixtures\Support\CustomTestMiddleware;

final class AuthScopedForm extends AbstractForm
{
    public function id(): string
    {
        return 'auth-scoped';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/auth-scoped', 'POST');
    }

    public function middleware(): array
    {
        return [CustomTestMiddleware::class];
    }

    public function schema(): array
    {
        $isAdmin = static fn (array $context): bool => isset($context['user'])
            && method_exists($context['user'], 'isAdmin')
            && $context['user']->isAdmin();

        return [
            TextInput::make('title')->label('Title')->required(),
            TextInput::make('internal_code')->label('Internal Code')->canEdit($isAdmin),
            TextInput::make('secret_notes')->label('Secret Notes')->canSee($isAdmin),
            Select::make('admin_assignee')
                ->label('Admin Assignee')
                ->remoteOptions(FakeUserProvider::class)
                ->canSee($isAdmin),
            Select::make('readonly_assignee')
                ->label('Readonly Assignee')
                ->remoteOptions(FakeUserProvider::class)
                ->canEdit($isAdmin),
            FileUpload::make('admin_attachment')
                ->label('Admin Attachment')
                ->canSee($isAdmin),
            FileUpload::make('readonly_attachment')
                ->label('Readonly Attachment')
                ->canEdit($isAdmin),
            FileUpload::make('public_attachment')
                ->label('Public Attachment'),
            Section::make('Admin Only Section', 'admin_section')
                ->canSee($isAdmin)
                ->schema([
                    TextInput::make('audit_flag')->label('Audit Flag'),
                ]),
            Group::make('meta_group')->prefix('meta')->canEdit($isAdmin)->schema([
                TextInput::make('owner_note')->label('Owner Note'),
            ]),
        ];
    }

    public function actions(): ActionArea
    {
        $isAdmin = static fn (array $context): bool => isset($context['user'])
            && method_exists($context['user'], 'isAdmin')
            && $context['user']->isAdmin();

        return ActionArea::make()->actions([
            CustomAction::make('nuke', 'Delete All')->canSee($isAdmin),
            SubmitAction::make('Save'),
        ]);
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}
