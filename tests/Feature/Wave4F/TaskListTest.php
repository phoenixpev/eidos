<?php

declare(strict_types=1);

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Enums\FormMode;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Exceptions\InvalidSchemaDefinitionException;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Section;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Layouts\Task;
use Eidos\Forms\Layouts\TaskGroup;
use Eidos\Forms\TaskList\TaskCompletion;
use Eidos\Forms\TaskList\TaskStatus;
use Eidos\Forms\TaskList\TaskStatusResolver;

final class W4FTaskListExplicitForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-task-list-explicit';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-task-list-explicit', 'POST')
            ->mode(FormMode::TaskList)
            ->taskListCompletion(TaskCompletion::Explicit);
    }

    public function schema(): array
    {
        return [
            TaskGroup::make('onboarding', 'Onboarding')->tasks([
                Task::make('identity', 'Identity')
                    ->hint('Provide your legal name.')
                    ->schema([
                        TextInput::make('full_name')->label('Full name')->required(),
                    ]),
                Task::make('extra', 'Extra Details')
                    ->visibleWhen(Condition::where('include_extra', Operator::Equals, true))
                    ->schema([
                        TextInput::make('extra_note')->label('Extra note')->required(),
                    ]),
                Task::make('bank', 'Bank Details')
                    ->dependsOnTasks(['identity', 'extra'])
                    ->pages([
                        Step::make('sort_page', 'Sort code')->schema([
                            TextInput::make('sort_code')->label('Sort code')->required(),
                        ]),
                    ]),
                Task::make('notes', 'Optional Notes')
                    ->optional()
                    ->schema([
                        TextInput::make('optional_note')->label('Optional note'),
                    ]),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FTaskListAutoForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-task-list-auto';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-task-list-auto', 'POST')
            ->mode(FormMode::TaskList)
            ->taskListCompletion(TaskCompletion::Auto);
    }

    public function schema(): array
    {
        return [
            Task::make('profile', 'Profile')->schema([
                TextInput::make('name')->label('Name')->required(),
            ]),
            Task::make('review', 'Review')
                ->dependsOnTasks(['profile'])
                ->availableWhen(Condition::where('ready', Operator::Equals, true))
                ->schema([
                    TextInput::make('confirmation')->label('Confirmation')->required(),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('resolves explicit task completion, dependency blocking, not_applicable bypass, and hash invalidation', function (): void {
    $form = new W4FTaskListExplicitForm;
    $resolver = new TaskStatusResolver;

    $initial = $resolver->resolve($form, ['include_extra' => false], []);
    expect($initial['identity']['status'])->toBe(TaskStatus::NotStarted->value);
    expect($initial['extra']['status'])->toBe(TaskStatus::NotApplicable->value);
    expect($initial['bank']['status'])->toBe(TaskStatus::CannotStartYet->value);
    expect($initial['notes']['status'])->toBe(TaskStatus::NotStarted->value);
    expect($resolver->incompleteRequired($form, ['include_extra' => false], []))->toBe(['identity', 'bank']);

    // Forged markedComplete without matching validatedHash must NOT mark identity completed.
    $forged = $resolver->resolve($form, ['include_extra' => false, 'full_name' => 'Ada'], [
        'identity' => ['status' => TaskStatus::Completed->value, 'markedComplete' => true, 'validatedHash' => str_repeat('0', 64)],
    ]);
    expect($forged['identity']['status'])->toBe(TaskStatus::InProgress->value);
    expect($forged['bank']['status'])->toBe(TaskStatus::CannotStartYet->value);

    // Valid hash unlocks dependent task even though hidden prerequisite `extra` is not_applicable.
    $validIdentityHash = TaskStatusResolver::hashTaskValues(
        ['full_name' => TextInput::make('full_name')->required()],
        ['full_name' => 'Ada'],
    );
    $unlocked = $resolver->resolve($form, ['include_extra' => false, 'full_name' => 'Ada'], [
        'identity' => ['status' => TaskStatus::Completed->value, 'markedComplete' => true, 'validatedHash' => $validIdentityHash, 'completedAt' => '2026-01-01T00:00:00Z'],
    ]);
    expect($unlocked['identity']['status'])->toBe(TaskStatus::Completed->value);
    expect($unlocked['identity']['validatedHash'])->toBe($validIdentityHash);
    expect($unlocked['extra']['status'])->toBe(TaskStatus::NotApplicable->value);
    expect($unlocked['bank']['status'])->toBe(TaskStatus::NotStarted->value);
    expect($resolver->incompleteRequired($form, ['include_extra' => false, 'full_name' => 'Ada'], [
        'identity' => ['markedComplete' => true, 'validatedHash' => $validIdentityHash],
    ]))->toBe(['bank']);

    // Changing a field invalidates the previously validated hash and re-blocks dependent task.
    $invalidated = $resolver->resolve($form, ['include_extra' => false, 'full_name' => 'Ada Lovelace'], [
        'identity' => ['markedComplete' => true, 'validatedHash' => $validIdentityHash],
    ]);
    expect($invalidated['identity']['status'])->toBe(TaskStatus::InProgress->value);
    expect($invalidated['bank']['status'])->toBe(TaskStatus::CannotStartYet->value);
});

it('auto-completes tasks when required fields are filled and respects availableWhen', function (): void {
    $form = new W4FTaskListAutoForm;
    $resolver = new TaskStatusResolver;

    $incomplete = $resolver->resolve($form, ['name' => ''], []);
    expect($incomplete['profile']['status'])->toBe(TaskStatus::NotStarted->value);
    expect($incomplete['review']['status'])->toBe(TaskStatus::CannotStartYet->value);

    // Dependency satisfied, but availableWhen is false -> still cannot_start_yet.
    $gated = $resolver->resolve($form, ['name' => 'Grace', 'ready' => false], []);
    expect($gated['profile']['status'])->toBe(TaskStatus::Completed->value);
    expect($gated['profile']['markedComplete'])->toBeTrue();
    expect($gated['review']['status'])->toBe(TaskStatus::CannotStartYet->value);

    $ready = $resolver->resolve($form, ['name' => 'Grace', 'ready' => true, 'confirmation' => 'ok'], []);
    expect($ready['review']['status'])->toBe(TaskStatus::Completed->value);
    expect($resolver->incompleteRequired($form, ['name' => ''], []))->toBe([]);
});

it('sanitizes untrusted client taskStates and builds schema payload cleanly', function (): void {
    $sanitized = TaskStatusResolver::sanitizeClaimedStates([
        'unknown' => ['status' => 'completed', 'markedComplete' => true],
        'identity' => [
            'status' => 'bogus_status',
            'markedComplete' => true,
            'validatedHash' => 'not-a-sha256',
            'completedAt' => str_repeat('x', 80),
        ],
        'bank' => [
            'status' => 'in_progress',
            'markedComplete' => false,
            'validatedHash' => str_repeat('a', 64),
            'completedAt' => '2026-01-01T12:00:00Z',
        ],
    ], ['identity', 'bank']);

    expect($sanitized)->not->toHaveKey('unknown');
    expect($sanitized['identity'])->toBe([
        'status' => TaskStatus::NotStarted->value,
        'markedComplete' => true,
        'validatedHash' => null,
        'completedAt' => null,
    ]);
    expect($sanitized['bank'])->toBe([
        'status' => TaskStatus::InProgress->value,
        'markedComplete' => false,
        'validatedHash' => str_repeat('a', 64),
        'completedAt' => '2026-01-01T12:00:00Z',
    ]);

    $payload = (new TaskStatusResolver)->buildSchemaPayload(new W4FTaskListExplicitForm, []);
    expect($payload['completion'])->toBe('explicit');
    expect($payload['groups'][0]['name'])->toBe('onboarding');
    expect($payload['groups'][0]['tasks'])->toBe(['identity', 'extra', 'bank', 'notes']);
    expect($payload['tasks']['bank']['pages'])->toBe(['sort_page']);
    expect($payload['tasks']['bank']['dependsOn'])->toBe(['identity', 'extra']);
    expect($payload['initialStates'])->toHaveKeys(['identity', 'extra', 'bank', 'notes']);
});

it('rejects Task and TaskGroup outside FormMode::TaskList', function (FormMode $mode): void {
    expect(static fn () => TaskStatusResolver::validateSchema([
        Task::make('t1', 'T1')->schema([TextInput::make('a')]),
    ], $mode))->toThrow(InvalidSchemaDefinitionException::class);

    expect(static fn () => TaskStatusResolver::validateSchema([
        TaskGroup::make('g1', 'G1')->tasks([Task::make('t1', 'T1')]),
    ], $mode))->toThrow(InvalidSchemaDefinitionException::class);

    expect(static fn () => TaskStatusResolver::validateSchema([
        Section::make('sec')->schema([Task::make('nested', 'Nested')]),
    ], $mode))->toThrow(InvalidSchemaDefinitionException::class);
})->with([
    'single_page' => [FormMode::SinglePage],
    'multi_step' => [FormMode::MultiStep],
    'modal' => [FormMode::Modal],
    'conversational' => [FormMode::Conversational],
]);

it('rejects self-dependency, unknown dependency, duplicate names, cycles, and non-Task children in TaskGroup', function (): void {
    expect(static fn () => Task::make('a')->dependsOnTasks(['a']))
        ->toThrow(InvalidSchemaDefinitionException::class);

    expect(static fn () => TaskGroup::make('g')->schema([TextInput::make('oops')]))
        ->toThrow(InvalidSchemaDefinitionException::class);

    expect(static fn () => TaskStatusResolver::validateSchema([
        Task::make('a')->dependsOnTasks(['missing']),
    ], FormMode::TaskList))->toThrow(InvalidSchemaDefinitionException::class);

    expect(static fn () => TaskStatusResolver::validateSchema([
        Task::make('dup'),
        Task::make('dup'),
    ], FormMode::TaskList))->toThrow(InvalidSchemaDefinitionException::class);

    expect(static fn () => TaskStatusResolver::validateSchema([
        Task::make('a')->dependsOnTasks(['b']),
        Task::make('b')->dependsOnTasks(['a']),
    ], FormMode::TaskList))->toThrow(InvalidSchemaDefinitionException::class);
});
