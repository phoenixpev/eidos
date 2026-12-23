<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use Eidos\Forms\Events\Reminders\DraftReminderSent;
use Eidos\Forms\Events\Reminders\DraftReminderSkipped;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Models\FormDraftReminder;
use Eidos\Forms\Notifications\Models\FormNotificationSuppression;
use Eidos\Forms\Notifications\SuppressionList;
use Eidos\Forms\Reminders\DraftReminderPlanner;
use Eidos\Forms\Reminders\DraftReminders;
use Eidos\Forms\Reminders\RemindersRequireDatabaseDraftsException;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Resume\Models\FormGuestResume;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class W4FReminderForm extends AbstractForm
{
    public static ?DraftReminders $reminders = null;

    public function id(): string
    {
        return 'w4f-reminder-form';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__w4f-reminder-form', 'POST')
            ->drafts(enabled: true, driver: 'database')
            ->draftReminders(
                self::$reminders ?? DraftReminders::make()
                    ->after('1 hour')
                    ->then('2 hours')
                    ->max(2)
                    ->quietHours('22:00', '08:00'),
            );
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

beforeEach(function (): void {
    if (! Schema::hasTable('form_draft_reminders')) {
        $migration = require __DIR__.'/../../../database/migrations/create_form_draft_reminders_table.php.stub';
        $migration->up();
    }

    W4FReminderForm::$reminders = null;
    FormBuilder::register(W4FReminderForm::class);
    config()->set('form-builder.reminders.enabled', true);
    config()->set('auth.providers.users.model', TestUser::class);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function w4fInsertDraft(string $ownerKey, CarbonImmutable $lastActivityAt, array $overrides = []): string
{
    $id = (string) Str::uuid();
    $now = $lastActivityAt->toDateTimeString();

    DB::table('form_drafts')->insert([
        'id' => $id,
        'tenant_id' => null,
        'form_key' => 'w4f-reminder-form',
        'owner_key' => $ownerKey,
        'payload' => json_encode(['title' => 'In progress'], JSON_THROW_ON_ERROR),
        'last_activity_at' => $now,
        'expires_at' => $lastActivityAt->addDays(7)->toDateTimeString(),
        'client_timezone' => 'UTC',
        'created_at' => $now,
        'updated_at' => $now,
        ...$overrides,
    ]);

    return $id;
}

it('rejects non-database draft drivers for reminders', function (string $driver): void {
    expect(static fn () => DraftReminders::assertSupportedDraftDriver($driver))
        ->toThrow(RemindersRequireDatabaseDraftsException::class);
})->with(['session', 'cache', 'null', '']);

it('sends due reminders once per (draft_id, sequence) and enforces unique ledger constraint', function (): void {
    Event::fake([DraftReminderSent::class, DraftReminderSkipped::class]);

    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    $user = TestUser::query()->create(['name' => 'Alice', 'email' => 'alice-rem@test.local']);
    $draftId = w4fInsertDraft('user:'.$user->id, $now->subMinutes(90));

    $planner = app(DraftReminderPlanner::class);
    $planner->fake(true);
    $planner->setUserResolver(static fn (): TestUser => $user);

    // Dry-run reports due send without mutating ledger.
    $dryStats = $planner->run(dryRun: true, now: $now);
    expect($dryStats['sent'])->toBe(1)
        ->and(FormDraftReminder::query()->count())->toBe(0)
        ->and($planner->recorded())->toBe([]);

    // First real run sends sequence 0 (dueAt = now - 30m <= now).
    $first = $planner->run(now: $now);
    expect($first['sent'])->toBe(1)
        ->and($planner->recorded())->toHaveCount(1)
        ->and($planner->recorded()[0]['sequence'])->toBe(0)
        ->and(FormDraftReminder::query()->where('draft_id', $draftId)->where('sequence', 0)->value('status'))->toBe(FormDraftReminder::STATUS_SENT);
    Event::assertDispatched(DraftReminderSent::class, 1);

    // Rerunning 15m later does NOT send sequence 1 yet (dueAt = now + 30m).
    $notDueYet = $planner->run(now: $now->addMinutes(15));
    expect($notDueYet['sent'])->toBe(0);

    // Once second cadence offset (2h from last_activity_at) has elapsed, sequence 1 fires.
    $dueSecond = $planner->run(now: $now->addMinutes(45));
    expect($dueSecond['sent'])->toBe(1)
        ->and($planner->recorded()[1]['sequence'])->toBe(1);

    // Max=2 stops further reminders.
    $afterMax = $planner->run(now: $now->addDays(2));
    expect($afterMax['sent'])->toBe(0);

    // Database unique constraint rejects duplicate (draft_id, sequence).
    expect(static function () use ($draftId, $now): void {
        FormDraftReminder::query()->create([
            'tenant_id' => null,
            'form_key' => 'w4f-reminder-form',
            'draft_id' => $draftId,
            'recipient_hash' => str_repeat('a', 64),
            'sequence' => 0,
            'status' => FormDraftReminder::STATUS_SENT,
            'due_at' => $now,
        ]);
    })->toThrow(UniqueConstraintViolationException::class);
});

it('suppresses recipients, enforces guest consent, stop rules, and quiet hours deferral/expiry', function (): void {
    Event::fake([DraftReminderSent::class, DraftReminderSkipped::class]);

    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    $suppressedUser = TestUser::query()->create(['name' => 'Sup', 'email' => 'suppressed@test.local']);
    $activeUser = TestUser::query()->create(['name' => 'Act', 'email' => 'active-stop@test.local']);
    $quietUser = TestUser::query()->create(['name' => 'Quiet', 'email' => 'quiet@test.local']);

    app(SuppressionList::class)->suppress(
        $suppressedUser->email,
        FormNotificationSuppression::REASON_UNSUBSCRIBE,
        'form:w4f-reminder-form',
    );

    $suppressedDraft = w4fInsertDraft('user:'.$suppressedUser->id, $now->subHours(3));
    $stoppedDraft = w4fInsertDraft('user:'.$activeUser->id, $now->subHours(3), [
        'payload' => json_encode(['title' => 'STOP'], JSON_THROW_ON_ERROR),
    ]);
    $quietDraft = w4fInsertDraft('user:'.$quietUser->id, $now->subHours(3), [
        'client_timezone' => 'Asia/Tokyo', // 12:00 UTC = 21:00 JST; let's use 14:00 UTC = 23:00 JST below.
    ]);

    // Guest draft without reminder consent.
    $guestResume = FormGuestResume::query()->create([
        'tenant_id' => null,
        'form_key' => 'w4f-reminder-form',
        'draft_id' => (string) Str::uuid(),
        'email' => 'guest-noconsent@test.local',
        'email_hash' => SuppressionList::hashEmail('guest-noconsent@test.local'),
        'return_url' => '/forms/demo',
        'reminder_consent_at' => null,
        'expires_at' => $now->addDays(3),
    ]);
    $guestDraft = w4fInsertDraft(GuestResumeService::OWNER_PREFIX.$guestResume->id, $now->subHours(3));
    DB::table('form_guest_resumes')->where('id', $guestResume->id)->update(['draft_id' => $guestDraft]);

    W4FReminderForm::$reminders = DraftReminders::make()
        ->after('1 hour')
        ->max(1)
        ->quietHours('22:00', '08:00')
        ->requireGuestConsent(true)
        ->stopWhen(static fn (DraftRecord $draft): bool => ($draft->payload['title'] ?? null) === 'STOP');

    $users = [
        'user:'.$suppressedUser->id => $suppressedUser,
        'user:'.$activeUser->id => $activeUser,
        'user:'.$quietUser->id => $quietUser,
    ];

    $planner = app(DraftReminderPlanner::class);
    $planner->fake(true);
    $planner->setUserResolver(static fn (string $ownerKey): ?TestUser => $users[$ownerKey] ?? null);

    // At 14:00 UTC, Asia/Tokyo is 23:00 (inside 22:00–08:00 quiet hours) -> deferred.
    $runAt = CarbonImmutable::parse('2026-12-21 14:00:00 UTC');
    $stats = $planner->run(now: $runAt);

    expect($stats['sent'])->toBe(0)
        ->and($stats['skipped'])->toBe(3)
        ->and($stats['deferred'])->toBe(1);

    expect(FormDraftReminder::query()->where('draft_id', $suppressedDraft)->value('skip_reason'))
        ->toBe(FormDraftReminder::SKIP_SUPPRESSED);
    expect(FormDraftReminder::query()->where('draft_id', $stoppedDraft)->value('skip_reason'))
        ->toBe(FormDraftReminder::SKIP_STOP_RULE);
    expect(FormDraftReminder::query()->where('draft_id', $guestDraft)->value('skip_reason'))
        ->toBe(FormDraftReminder::SKIP_NO_CONSENT);
    expect(FormDraftReminder::query()->where('draft_id', $quietDraft)->exists())->toBeFalse();

    // Advance past 24h overdue while still in Tokyo quiet hours -> quiet_hours_expired.
    $expiredStats = $planner->run(now: $runAt->addHours(24));
    expect($expiredStats['skipped'])->toBe(1)
        ->and(FormDraftReminder::query()->where('draft_id', $quietDraft)->value('skip_reason'))
        ->toBe(FormDraftReminder::SKIP_QUIET_HOURS_EXPIRED);
});

it('returns zeroed stats and writes no ledger rows when form-builder.reminders.enabled is false', function (): void {
    config()->set('form-builder.reminders.enabled', false);

    $now = CarbonImmutable::parse('2026-12-21 12:00:00 UTC');
    $user = TestUser::query()->create(['name' => 'Disabled Rem', 'email' => 'disabled-rem@test.local']);
    w4fInsertDraft('user:'.$user->id, $now->subHours(3));

    $planner = app(DraftReminderPlanner::class);
    $planner->fake(true);
    $planner->setUserResolver(static fn (): TestUser => $user);

    expect($planner->run(now: $now))->toBe([
        'sent' => 0,
        'skipped' => 0,
        'failed' => 0,
        'deferred' => 0,
        'tenants' => 0,
    ]);
    expect($planner->recorded())->toBe([])
        ->and(FormDraftReminder::query()->count())->toBe(0);
});
