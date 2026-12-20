<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\CancelAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Enums\ActionAlign;
use Eidos\Forms\Enums\ActionPosition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\PostSubmitBehavior;
use Eidos\Forms\Enums\ValidationMode;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Layouts\Grid;

final class ModalProjectForm extends AbstractForm
{
    public function id(): string
    {
        return 'modal-project-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/demo/modals', 'POST')
            ->mode(FormMode::Modal)
            ->modal(size: 'lg', side: 'right')
            ->dirtyGuard()
            ->validation(ValidationMode::OnBlur, usePrecognition: true)
            ->drafts(enabled: false)
            ->autosave(enabled: false);
    }

    public function schema(): array
    {
        return [
            Grid::make(['default' => 1, 'md' => 2], 'modal_grid')->gap(4)->schema([
                TextInput::make('name')
                    ->label('Project Name')
                    ->placeholder('Apollo Refresh')
                    ->required()
                    ->maxLength(120)
                    ->columnSpan(['default' => 12, 'md' => 8]),

                Select::make('priority')
                    ->label('Priority')
                    ->options([
                        'low' => 'Low',
                        'medium' => 'Medium',
                        'high' => 'High',
                    ])
                    ->default('medium')
                    ->columnSpan(['default' => 12, 'md' => 4]),

                Textarea::make('description')
                    ->label('Summary')
                    ->placeholder('Brief scope summary...')
                    ->rows(3)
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
                CancelAction::make('Cancel'),
                SubmitAction::make('Save Project')
                    ->afterSubmit(
                        PostSubmitBehavior::CloseAndRefreshParent,
                        reloadOnly: ['refreshCounter', 'lastUpdatedAt'],
                    ),
            ]);
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        $request = request();
        $counter = (int) $request->session()->get('demo.modals.refresh_counter', 0) + 1;
        $request->session()->put('demo.modals.refresh_counter', $counter);
        $request->session()->put('demo.modals.last_updated_at', now()->toIso8601String());

        return FormSubmissionResult::closeAndRefreshParent(
            reloadOnly: ['refreshCounter', 'lastUpdatedAt'],
            message: 'Modal project saved and parent counter refreshed.',
        );
    }
}
