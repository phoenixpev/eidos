<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Forms;

use Eidos\Forms\Casts\CarbonImmutableCast;
use Eidos\Forms\Casts\EnumCast;
use Eidos\Forms\Casts\MoneyCast;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Tests\Fixtures\Enums\ProjectStatus;

final class EloquentProjectForm extends AbstractForm
{
    public static bool $throwOnHandle = false;

    public static int $handleCount = 0;

    public static mixed $lastData = null;

    public function id(): string
    {
        return 'eloquent-project';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/projects', 'PUT')
            ->optimisticLock(true, 'updated_at')
            ->idempotency(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            Select::make('status')
                ->label('Status')
                ->options(ProjectStatus::class)
                ->cast(new EnumCast(ProjectStatus::class)),
            NumberInput::make('budget_cents')
                ->label('Budget')
                ->nullable()
                ->cast(new MoneyCast(2)),
            DatePicker::make('launch_date')
                ->label('Launch Date')
                ->nullable()
                ->cast(new CarbonImmutableCast('Y-m-d')),
            DateRangePicker::make('window')
                ->label('Window')
                ->nullable()
                ->mapTo('start_date', 'end_date'),
            TextInput::make('ephemeral_note')
                ->label('Ephemeral Note')
                ->saveWhen(false),
            TextInput::make('conditional_code')
                ->label('Conditional Code')
                ->nullable()
                ->saveWhen(static fn (array $state): bool => ($state['status'] ?? null) === 'active'),
            Group::make('profile')
                ->prefix('profile')
                ->relationship('profile')
                ->schema([
                    TextInput::make('summary')->label('Summary'),
                    TextInput::make('website')->label('Website'),
                ]),
            Repeater::make('line_items')
                ->relationship('lineItems')
                ->orderColumn('sort_order')
                ->schema([
                    TextInput::make('description')->label('Description')->required(),
                    NumberInput::make('qty')->label('Qty')->required(),
                    NumberInput::make('unit_price_cents')->label('Unit Price'),
                ]),
            MultiSelect::make('tags')
                ->relationship('tags'),
            Repeater::make('members')
                ->relationship('members')
                ->orderColumn('position')
                ->pivotSchema([
                    Select::make('role')->options(['lead' => 'Lead', 'member' => 'Member']),
                ])
                ->schema([
                    NumberInput::make('id'),
                ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        self::$handleCount++;
        self::$lastData = $data;

        if (self::$throwOnHandle) {
            throw new \RuntimeException('Simulated failure in handle.');
        }

        return ['ok' => true, 'handleCount' => self::$handleCount];
    }
}
