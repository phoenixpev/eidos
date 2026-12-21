<?php

declare(strict_types=1);

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionCollection;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\DateTimePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\HiddenInput;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\SegmentedControl;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TagInput;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\TimePicker;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\TableRepeater;
use Eidos\Forms\Testing\FakeDataGenerator;

final class FakeGenThrowingOptionProvider implements OptionProviderContract
{
    public function search(OptionQuery $query): OptionCollection
    {
        throw new RuntimeException('Remote directory unavailable.');
    }

    public function resolveSelected(array $values, OptionContext $context): array
    {
        return [];
    }

    public function validateValues(array $values, OptionContext $context): bool
    {
        return true;
    }
}

final class FakeGenKitchenSinkForm extends AbstractForm
{
    public function id(): string
    {
        return 'fake-gen-kitchen-sink';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/api/fake-gen-kitchen-sink', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->minLength(5)->maxLength(30)->required(),
            TextInput::make('email')->email()->required(),
            TextInput::make('website')->url()->required(),
            TextInput::make('phone')->tel()->required(),
            TextInput::make('code')->inputMask('AA-999')->required(),
            PasswordInput::make('password')->minLength(14)->maxLength(24)->rules(['confirmed'])->required(),
            TextInput::make('password_confirmation')->required(),
            Textarea::make('bio')->minLength(20)->maxLength(120)->required(),
            NumberInput::make('quantity')->integer()->min(10)->max(50)->step(5)->required(),
            CurrencyInput::make('budget')->min(100)->max(500)->precision(2)->required(),
            HiddenInput::make('source')->default('web'),
            Select::make('account_type')->options([
                OptionItem::make('disabled_opt', 'Disabled', disabled: true),
                OptionItem::make('personal', 'Personal'),
                OptionItem::make('business', 'Business'),
            ])->required(),
            TextInput::make('company_name')
                ->visibleWhen(Condition::equals('account_type', 'business'))
                ->required(),
            Select::make('broken_remote')->remoteOptions(FakeGenThrowingOptionProvider::class),
            MultiSelect::make('skills')->options(['php', 'vue', 'sql', 'css'])->minItems(2)->maxItems(3)->required(),
            Combobox::make('city')->options(['lon' => 'London', 'nyc' => 'New York'])->required(),
            Checkbox::make('accept_terms')->required(),
            CheckboxGroup::make('channels')->options(['email', 'sms', 'push'])->minItems(1)->maxItems(2)->required(),
            RadioGroup::make('plan')->options(['starter', 'growth'])->required(),
            Toggle::make('notifications')->required(),
            SegmentedControl::make('density')->options(['compact', 'spacious'])->required(),
            TagInput::make('tags')->suggestions(['alpha', 'beta', 'gamma', 'delta'])->allowCustom(false)->minTags(2)->maxTags(3)->required(),
            DatePicker::make('launch_date')
                ->minDate('2026-06-10')
                ->maxDate('2026-06-12')
                ->disabledDates(['2026-06-11'])
                ->required(),
            TimePicker::make('meeting_time')->minTime('09:00')->maxTime('17:00')->step(900)->required(),
            DateTimePicker::make('scheduled_at')->minDateTime('2026-06-15T09:00')->maxDateTime('2026-06-16T17:00')->step(600)->required(),
            TextInput::make('hidden_by_auth')->canSee(false),
            TextInput::make('readonly_field')->readonly(),
            TextInput::make('disabled_field')->disabled(),
            TextInput::make('computed_field')->formula('quantity * 2'),
            DateRangePicker::make('window')
                ->minDate('2026-06-01')
                ->maxDate('2026-06-30')
                ->maxSpanDays(3)
                ->required(),
            FileUpload::make('optional_doc'),
            FileUpload::make('required_doc')->required(),
            ImageUpload::make('required_image')->multiple()->required(),
            Group::make('billing_group')->prefix('billing')->schema([
                TextInput::make('street')->required(),
                TextInput::make('city')->required(),
            ]),
            Repeater::make('items')->minItems(2)->maxItems(3)->schema([
                TextInput::make('title')->required(),
                NumberInput::make('qty')->integer()->min(1)->max(5)->required(),
            ]),
            TableRepeater::make('matrix')->minItems(1)->maxItems(2)->schema([
                TextInput::make('label')->required(),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class FakeGenSubmittableForm extends AbstractForm
{
    public function id(): string
    {
        return 'fake-gen-submittable';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/api/fake-gen-submittable', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->minLength(3)->maxLength(40)->required(),
            TextInput::make('email')->email()->required(),
            PasswordInput::make('password')->minLength(12)->rules(['confirmed'])->required(),
            NumberInput::make('seats')->integer()->min(1)->max(10)->required(),
            Select::make('role')->options(['owner' => 'Owner', 'editor' => 'Editor'])->required(),
            Checkbox::make('terms')->rules(['accepted'])->required(),
            Group::make('meta')->prefix('profile')->schema([
                TextInput::make('title')->required(),
            ]),
            Repeater::make('members')->minItems(1)->maxItems(2)->schema([
                TextInput::make('member_email')->email()->required(),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('generates deterministic, constraint-aware values across all 21 fields, Group, Repeater, and TableRepeater', function (): void {
    $generator = new FakeDataGenerator($this->app);
    $form = FakeGenKitchenSinkForm::make();

    $first = $generator->generate($form, seed: 42);
    $second = $generator->generate($form, seed: 42);

    expect($first)->toBe($second);
    expect($first['full_name'])->toBeString();
    expect(strlen($first['full_name']))->toBeGreaterThanOrEqual(5)->toBeLessThanOrEqual(30);
    expect($first['email'])->toContain('@example.com');
    expect($first['website'])->toStartWith('https://example.com/');
    expect($first['phone'])->toStartWith('+1-555-01');
    expect($first['code'])->toMatch('/^[A-Z]{2}-\d{3}$/');

    expect($first['password'])->toBeString();
    expect(strlen($first['password']))->toBeGreaterThanOrEqual(14)->toBeLessThanOrEqual(24);
    expect($first['password_confirmation'])->toBe($first['password']);

    expect(strlen($first['bio']))->toBeGreaterThanOrEqual(20)->toBeLessThanOrEqual(120);
    expect($first['quantity'])->toBeInt()->toBeGreaterThanOrEqual(10)->toBeLessThanOrEqual(50);
    expect($first['quantity'] % 5)->toBe(0);
    expect($first['budget'])->toBeFloat()->toBeGreaterThanOrEqual(100.0)->toBeLessThanOrEqual(500.0);
    expect($first['source'])->toBe('web');

    expect($first['account_type'])->toBeIn(['personal', 'business']);
    expect($first['broken_remote'])->toBeNull();
    expect($first['skills'])->toBeArray();
    expect(count($first['skills']))->toBeGreaterThanOrEqual(2)->toBeLessThanOrEqual(3);
    expect($first['city'])->toBeIn(['lon', 'nyc']);
    expect($first['accept_terms'])->toBeTrue();
    expect(count($first['channels']))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(2);
    expect($first['plan'])->toBeIn(['starter', 'growth']);
    expect($first['notifications'])->toBeTrue();
    expect($first['density'])->toBeIn(['compact', 'spacious']);
    expect(count($first['tags']))->toBeGreaterThanOrEqual(2)->toBeLessThanOrEqual(3);
    foreach ($first['tags'] as $tag) {
        expect($tag)->toBeIn(['alpha', 'beta', 'gamma', 'delta']);
    }

    expect($first['launch_date'])->toBeIn(['2026-06-10', '2026-06-12']);
    expect($first['meeting_time'])->toMatch('/^\d{2}:\d{2}$/');
    expect($first['scheduled_at'])->toMatch('/^2026-06-1[56]T\d{2}:\d{2}$/');
    expect($first)->not->toHaveKey('hidden_by_auth');
    expect($first)->not->toHaveKey('readonly_field');
    expect($first)->not->toHaveKey('disabled_field');
    expect($first)->not->toHaveKey('computed_field');
    expect($first['window'])->toHaveKeys(['start', 'end']);
    expect($first['window']['start'] <= $first['window']['end'])->toBeTrue();

    expect($first['optional_doc'])->toBeNull();
    expect($first['required_doc'])->toMatchArray(['name' => 'sample.pdf', 'size' => 1024, 'mime' => 'application/pdf']);
    expect($first['required_doc']['token'])->toStartWith('tmp_');
    expect($first['required_image'])->toHaveCount(1);
    expect($first['required_image'][0]['mime'])->toBe('image/png');

    expect($first['billing'])->toHaveKeys(['street', 'city']);
    expect($first['items'])->toHaveCount(2);
    expect($first['matrix'])->toHaveCount(1);
});

it('respects overrides and multi-pass visibility conditions', function (): void {
    $generator = new FakeDataGenerator($this->app);
    $form = FakeGenKitchenSinkForm::make();

    $personal = $generator->generate($form, seed: 99, overrides: ['account_type' => 'personal']);
    expect($personal['account_type'])->toBe('personal');
    expect($personal)->not->toHaveKey('company_name');

    $business = $generator->generate($form, seed: 99, overrides: ['account_type' => 'business']);
    expect($business['account_type'])->toBe('business');
    expect($business)->toHaveKey('company_name');
});

it('submits AbstractForm::fakeData() cleanly through TestableForm', function (): void {
    FakeGenSubmittableForm::test()
        ->fill(FakeGenSubmittableForm::fakeData(seed: 123))
        ->submit()
        ->assertSuccessful();
});
