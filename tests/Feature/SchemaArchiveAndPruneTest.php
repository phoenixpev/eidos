<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Events\SchemaVersionArchived;
use Eidos\Forms\Exceptions\ImmutableSchemaVersionException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Models\FormSchemaVersion;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Schema\History\ArchivedSchema;
use Eidos\Forms\Schema\History\SchemaArchive;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class E01ArchiveDynamicForm extends AbstractForm
{
    public static string $titleLabel = 'Full Name';

    public static bool $restrictWithClosure = false;

    public static bool $closureReturnValue = true;

    public function id(): string
    {
        return 'e01-archive-dynamic';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e01-archive-dynamic', 'POST')
            ->storeSubmissions(true, referencePrefix: 'ARC');
    }

    public function schema(): array
    {
        $title = TextInput::make('full_name')
            ->label(self::$titleLabel)
            ->required();

        if (self::$restrictWithClosure) {
            $returnValue = self::$closureReturnValue;
            $title->canSee(static fn (): bool => $returnValue);
        } else {
            $title->canSee(static fn (): bool => true);
        }

        return [$title];
    }

    public function handle(mixed $data): mixed
    {
        return FormSubmissionResult::showReceipt(receipt: ['title' => 'Archived']);
    }
}

final class E01LargeSchemaForm extends AbstractForm
{
    public function id(): string
    {
        return 'e01-large-schema';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/e01-large-schema', 'POST')
            ->storeSubmissions(true);
    }

    public function schema(): array
    {
        $fields = [];
        $hint = str_repeat('Detailed static schema hint text for gzip threshold testing. ', 8);

        for ($i = 0; $i < 180; $i++) {
            $fields[] = TextInput::make("field_{$i}")
                ->label("Field Number {$i}")
                ->hint($hint);
        }

        return $fields;
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E01ArchiveCmdFormA extends AbstractForm
{
    public function id(): string
    {
        return 'e01-archive-cmd-a';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/test/e01-archive-cmd-a', 'POST');
    }

    public function schema(): array
    {
        return [TextInput::make('alpha')->label('Alpha')];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E01ArchiveCmdFormB extends AbstractForm
{
    public function id(): string
    {
        return 'e01-archive-cmd-b';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/test/e01-archive-cmd-b', 'POST');
    }

    public function schema(): array
    {
        return [TextInput::make('beta')->label('Beta')];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

beforeEach(function (): void {
    E01ArchiveDynamicForm::$titleLabel = 'Full Name';
    E01ArchiveDynamicForm::$restrictWithClosure = false;
    E01ArchiveDynamicForm::$closureReturnValue = true;
    Cache::flush();
});

afterEach(function (): void {
    E01ArchiveDynamicForm::$titleLabel = 'Full Name';
    E01ArchiveDynamicForm::$restrictWithClosure = false;
    E01ArchiveDynamicForm::$closureReturnValue = true;
});

it('archives schema on first submit, skips inserts on warm cache, hashes label changes, and ignores canSee closure changes', function (): void {
    /** @var list<SchemaVersionArchived> $archivedEvents */
    $archivedEvents = [];
    Event::listen(SchemaVersionArchived::class, static function (SchemaVersionArchived $event) use (&$archivedEvents): void {
        $archivedEvents[] = $event;
    });

    // First submit inserts 1 schema version row and fires SchemaVersionArchived once.
    $firstTest = E01ArchiveDynamicForm::test()
        ->fill(['full_name' => 'Ada Lovelace'])
        ->submit()
        ->assertSuccessful()
        ->assertSubmissionStored()
        ->assertSchemaArchived();

    $firstSubmission = $firstTest->submission();
    expect(DB::table('form_schema_versions')->count())->toBe(1)
        ->and($archivedEvents)->toHaveCount(1)
        ->and($archivedEvents[0]->schemaHash)->toBe($firstSubmission->schema_hash)
        ->and($archivedEvents[0]->formKey)->toBe('e01-archive-dynamic')
        ->and($archivedEvents[0]->formVersion)->toBe(1)
        ->and($archivedEvents[0]->toArray())->toBe([
            'schema_hash' => $firstSubmission->schema_hash,
            'form_key' => 'e01-archive-dynamic',
            'form_version' => 1,
        ]);

    // Warm-cache second submit performs 0 inserts and does not re-fire SchemaVersionArchived.
    DB::flushQueryLog();
    DB::enableQueryLog();

    $secondTest = E01ArchiveDynamicForm::test()
        ->fill(['full_name' => 'Grace Hopper'])
        ->submit()
        ->assertSuccessful()
        ->assertSubmissionStored();

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $schemaInserts = array_filter(
        $queries,
        static fn (array $entry): bool => str_contains(strtolower($entry['query']), 'insert')
            && str_contains(strtolower($entry['query']), 'form_schema_versions'),
    );

    expect($schemaInserts)->toBeEmpty()
        ->and($secondTest->submission()->schema_hash)->toBe($firstSubmission->schema_hash)
        ->and(DB::table('form_schema_versions')->count())->toBe(1)
        ->and($archivedEvents)->toHaveCount(1);

    // Changing only the canSee closure body must keep the exact same schema_hash and insert 0 rows.
    E01ArchiveDynamicForm::$restrictWithClosure = true;
    E01ArchiveDynamicForm::$closureReturnValue = true;
    $closureHash = app(SchemaArchive::class)->ensure(new E01ArchiveDynamicForm);

    expect($closureHash)->toBe($firstSubmission->schema_hash)
        ->and(DB::table('form_schema_versions')->count())->toBe(1)
        ->and($archivedEvents)->toHaveCount(1);

    // Changing a field label creates a new schema_hash row matching FormSubmission::schemaVersion().
    E01ArchiveDynamicForm::$restrictWithClosure = false;
    E01ArchiveDynamicForm::$titleLabel = 'Legal Full Name';

    $relabeledTest = E01ArchiveDynamicForm::test()
        ->fill(['full_name' => 'Alan Turing'])
        ->submit()
        ->assertSuccessful()
        ->assertSubmissionStored()
        ->assertSchemaArchived();

    $relabeledSubmission = $relabeledTest->submission();
    expect($relabeledSubmission->schema_hash)->not->toBe($firstSubmission->schema_hash)
        ->and(DB::table('form_schema_versions')->count())->toBe(2)
        ->and($archivedEvents)->toHaveCount(2)
        ->and($relabeledSubmission->schemaVersion)->toBeInstanceOf(FormSchemaVersion::class)
        ->and($relabeledSubmission->schemaVersion?->schema_hash)->toBe($relabeledSubmission->schema_hash);
});

it('compresses schemas larger than 64 KB with gz: prefix and round-trips losslessly', function (): void {
    $archive = app(SchemaArchive::class);
    $smallHash = $archive->ensure(new E01ArchiveDynamicForm);
    $smallRaw = (string) DB::table('form_schema_versions')->where('schema_hash', $smallHash)->value('compiled_schema');
    expect($smallRaw)->not->toStartWith('gz:');

    $largeHash = $archive->ensure(new E01LargeSchemaForm);
    $row = DB::table('form_schema_versions')->where('schema_hash', $largeHash)->first();

    expect($row)->not->toBeNull()
        ->and($row->size_bytes)->toBeGreaterThan(SchemaArchive::COMPRESSION_THRESHOLD_BYTES)
        ->and($row->compiled_schema)->toStartWith('gz:');

    $rawBase64 = substr((string) $row->compiled_schema, 3);
    $decodedBytes = base64_decode($rawBase64, true);
    expect($decodedBytes)->toBeString();
    $inflated = gzdecode($decodedBytes);
    expect($inflated)->toBeString()
        ->and(strlen($inflated))->toBe($row->size_bytes);

    $found = $archive->find($largeHash);
    expect($found)->toBeInstanceOf(ArchivedSchema::class)
        ->and($found->schemaHash)->toBe($largeHash)
        ->and($found->sizeBytes)->toBe($row->size_bytes)
        ->and($found->compiledSchema['nodes'] ?? null)->toBeArray()
        ->and($found->compiledSchema['nodes'])->toHaveCount(180);
});

it('enforces FormSchemaVersion immutability on save() and update()', function (): void {
    $hash = app(SchemaArchive::class)->ensure(new E01ArchiveDynamicForm);
    $version = FormSchemaVersion::query()->where('schema_hash', $hash)->firstOrFail();

    expect(static fn () => $version->save())
        ->toThrow(ImmutableSchemaVersionException::class);

    expect(static function () use ($version): void {
        $version->locale = 'fr';
        $version->save();
    })->toThrow(ImmutableSchemaVersionException::class);

    expect(static fn () => $version->update(['locale' => 'de']))
        ->toThrow(ImmutableSchemaVersionException::class);

    expect($version->fresh()?->locale)->toBe('en');
});

it('archives registered forms via form-builder:archive-schemas and fails on unknown --form=', function (): void {
    FormBuilder::register(E01ArchiveCmdFormA::class);
    FormBuilder::register(E01ArchiveCmdFormB::class);

    $exitSingleKey = Artisan::call('form-builder:archive-schemas', ['--form' => 'e01-archive-cmd-a']);
    expect($exitSingleKey)->toBe(Command::SUCCESS)
        ->and(DB::table('form_schema_versions')->where('form_key', 'e01-archive-cmd-a')->count())->toBe(1)
        ->and(DB::table('form_schema_versions')->where('form_key', 'e01-archive-cmd-b')->count())->toBe(0);

    $exitSingleClass = Artisan::call('form-builder:archive-schemas', ['--form' => E01ArchiveCmdFormB::class]);
    expect($exitSingleClass)->toBe(Command::SUCCESS)
        ->and(DB::table('form_schema_versions')->where('form_key', 'e01-archive-cmd-b')->count())->toBe(1);

    $exitAll = Artisan::call('form-builder:archive-schemas');
    expect($exitAll)->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain('already known')
        ->and(DB::table('form_schema_versions')->whereIn('form_key', ['e01-archive-cmd-a', 'e01-archive-cmd-b'])->count())->toBe(2);

    $exitUnknown = Artisan::call('form-builder:archive-schemas', ['--form' => 'does-not-exist']);
    expect($exitUnknown)->toBe(Command::FAILURE);
});

it('prunes only unreferenced expired schema versions and preserves hashes across all 5 reference tables', function (): void {
    $oldTimestamp = CarbonImmutable::now('UTC')->subDays(400)->toDateTimeString();
    $recentTimestamp = CarbonImmutable::now('UTC')->subDays(30)->toDateTimeString();

    $insertVersion = static function (string $label, string $firstSeenAt): string {
        $hash = hash('sha256', $label);
        DB::table('form_schema_versions')->insert([
            'schema_hash' => $hash,
            'tenant_id' => null,
            'form_key' => 'e01-prune-form',
            'form_class' => null,
            'form_version' => 1,
            'package_version' => 'dev',
            'format_version' => 1,
            'locale' => 'en',
            'compiled_schema' => '{"nodes":[]}',
            'size_bytes' => 12,
            'first_seen_at' => $firstSeenAt,
            'created_at' => $firstSeenAt,
            'updated_at' => $firstSeenAt,
        ]);

        return $hash;
    };

    $unreferencedOld = $insertVersion('unreferenced-old', $oldTimestamp);
    $submissionRef = $insertVersion('ref-submission', $oldTimestamp);
    $draftRef = $insertVersion('ref-draft', $oldTimestamp);
    $autosaveRef = $insertVersion('ref-autosave', $oldTimestamp);
    $revisionRef = $insertVersion('ref-revision', $oldTimestamp);
    $consentRef = $insertVersion('ref-consent', $oldTimestamp);
    $recentUnreferenced = $insertVersion('recent-unreferenced', $recentTimestamp);

    FormSubmission::factory()
        ->forForm('e01-prune-form')
        ->create(['schema_hash' => $submissionRef]);

    DB::table('form_drafts')->insert([
        'id' => (string) Str::uuid(),
        'form_key' => 'e01-prune-form',
        'owner_key' => 'user:1',
        'schema_hash' => $draftRef,
        'payload' => '{}',
        'created_at' => $oldTimestamp,
        'updated_at' => $oldTimestamp,
    ]);

    DB::table('form_autosaves')->insert([
        'id' => (string) Str::uuid(),
        'scope_hash' => hash('sha256', 'autosave-scope-1'),
        'form_key' => 'e01-prune-form',
        'owner_key' => 'user:1',
        'schema_hash' => $autosaveRef,
        'payload' => '{}',
        'created_at' => $oldTimestamp,
        'updated_at' => $oldTimestamp,
    ]);

    DB::table('form_revisions')->insert([
        'id' => (string) Str::uuid(),
        'form_key' => 'e01-prune-form',
        'owner_key' => 'user:1',
        'schema_hash' => $revisionRef,
        'payload' => '{}',
        'changes' => '{}',
        'created_at' => $oldTimestamp,
        'updated_at' => $oldTimestamp,
    ]);

    DB::table('form_consent_snapshots')->insert([
        'id' => (string) Str::uuid(),
        'form_key' => 'e01-prune-form',
        'form_class' => E01ArchiveDynamicForm::class,
        'owner_key' => 'user:1',
        'ip_hash' => hash('sha256', 'ip'),
        'schema_hash' => $consentRef,
        'consents' => '[]',
        'submitted_at_utc' => $oldTimestamp,
        'created_at' => $oldTimestamp,
    ]);

    $invalidExit = Artisan::call('form-builder:prune-schema-versions', ['--older-than' => '0']);
    expect($invalidExit)->toBe(Command::FAILURE);

    $dryRunExit = Artisan::call('form-builder:prune-schema-versions', ['--dry-run' => true]);
    expect($dryRunExit)->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain('Would prune 1 unreferenced schema version(s)')
        ->and(DB::table('form_schema_versions')->count())->toBe(7);

    $liveExit = Artisan::call('form-builder:prune-schema-versions');
    expect($liveExit)->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain('Pruned 1 unreferenced schema version(s)')
        ->and(DB::table('form_schema_versions')->where('schema_hash', $unreferencedOld)->exists())->toBeFalse()
        ->and(DB::table('form_schema_versions')->pluck('schema_hash')->all())->toEqualCanonicalizing([
            $submissionRef,
            $draftRef,
            $autosaveRef,
            $revisionRef,
            $consentRef,
            $recentUnreferenced,
        ]);
});

it('permanently prunes expired transient submissions via form-builder:prune-submissions while leaving non-transient and fresh rows untouched', function (): void {
    config()->set('form-builder.submissions.transient_ttl_hours', 24);
    $now = CarbonImmutable::now('UTC');

    $expiredTransient = FormSubmission::factory()
        ->forForm('e01-prune-sub')
        ->transient()
        ->create(['submitted_at' => $now->subHours(25)]);

    $expiredTrashedTransient = FormSubmission::factory()
        ->forForm('e01-prune-sub')
        ->transient()
        ->create([
            'submitted_at' => $now->subHours(30),
            'deleted_at' => $now->subHours(2),
        ]);

    $expiredOtherTenantTransient = FormSubmission::factory()
        ->forForm('e01-prune-sub')
        ->forTenant('tenant-b')
        ->transient()
        ->create(['submitted_at' => $now->subHours(26)]);

    $freshTransient = FormSubmission::factory()
        ->forForm('e01-prune-sub')
        ->transient()
        ->create(['submitted_at' => $now->subHours(23)]);

    $expiredNonTransient = FormSubmission::factory()
        ->forForm('e01-prune-sub')
        ->create(['submitted_at' => $now->subHours(48)]);

    $invalidExit = Artisan::call('form-builder:prune-submissions', ['--hours' => '0']);
    expect($invalidExit)->toBe(Command::FAILURE);

    $dryRunExit = Artisan::call('form-builder:prune-submissions', ['--dry-run' => true]);
    expect($dryRunExit)->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain('Would prune 3 expired transient submission(s)')
        ->and(DB::table('form_submissions')->count())->toBe(5);

    $liveExit = Artisan::call('form-builder:prune-submissions');
    expect($liveExit)->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain('Pruned 3 expired transient submission(s)')
        ->and(DB::table('form_submissions')->whereIn('id', [
            $expiredTransient->id,
            $expiredTrashedTransient->id,
            $expiredOtherTenantTransient->id,
        ])->count())->toBe(0)
        ->and(DB::table('form_submissions')->pluck('id')->all())->toEqualCanonicalizing([
            $freshTransient->id,
            $expiredNonTransient->id,
        ]);

    $customHoursExit = Artisan::call('form-builder:prune-submissions', ['--hours' => 10]);
    expect($customHoursExit)->toBe(Command::SUCCESS)
        ->and(DB::table('form_submissions')->pluck('id')->all())->toBe([$expiredNonTransient->id]);
});

it('reverses and re-applies add_edition_columns_to_form_base_tables.php.stub cleanly on SQLite while preserving base columns', function (): void {
    $migration = require dirname(__DIR__, 2).'/database/migrations/add_edition_columns_to_form_base_tables.php.stub';

    $draftId = (string) Str::uuid();
    $draftHash = hash('sha256', 'draft-v1');
    DB::table('form_drafts')->insert([
        'id' => $draftId,
        'form_key' => 'e01-mig-form',
        'owner_key' => 'user:1',
        'schema_hash' => $draftHash,
        'payload' => '{}',
    ]);

    $autosaveId = (string) Str::uuid();
    $scopeHash = hash('sha256', 'autosave-scope');
    DB::table('form_autosaves')->insert([
        'id' => $autosaveId,
        'scope_hash' => $scopeHash,
        'form_key' => 'e01-mig-form',
        'owner_key' => 'user:1',
        'payload' => '{}',
    ]);

    // Verify all edition columns and indexes exist after TestCase initial up().
    expect(Schema::hasColumns('form_drafts', ['schema_hash', 'meta', 'task_states', 'resume_url', 'client_timezone', 'last_activity_at', 'encrypted_paths']))->toBeTrue()
        ->and(Schema::hasIndex('form_drafts', 'fb_drafts_schema_hash_idx'))->toBeTrue()
        ->and(Schema::hasIndex('form_drafts', 'fb_drafts_last_activity_idx'))->toBeTrue()
        ->and(Schema::hasColumns('form_autosaves', ['scope_hash', 'schema_hash', 'meta', 'task_states', 'client_timezone', 'encrypted_paths']))->toBeTrue()
        ->and(Schema::hasIndex('form_autosaves', 'fb_autosaves_schema_hash_idx'))->toBeTrue()
        ->and(Schema::hasColumns('form_revisions', ['submission_id', 'schema_hash']))->toBeTrue()
        ->and(Schema::hasIndex('form_revisions', 'fb_revisions_submission_idx'))->toBeTrue()
        ->and(Schema::hasIndex('form_revisions', 'fb_revisions_schema_hash_idx'))->toBeTrue()
        ->and(Schema::hasColumns('form_consent_snapshots', ['submission_id', 'schema_hash']))->toBeTrue()
        ->and(Schema::hasIndex('form_consent_snapshots', 'fb_consent_submission_idx'))->toBeTrue()
        ->and(Schema::hasIndex('form_consent_snapshots', 'fb_consent_schema_hash_idx'))->toBeTrue();

    // down() drops added columns/indexes while preserving v0.3.0 form_drafts.schema_hash and form_autosaves.scope_hash.
    $migration->down();

    expect(Schema::hasColumn('form_drafts', 'schema_hash'))->toBeTrue()
        ->and(Schema::hasIndex('form_drafts', 'fb_drafts_schema_hash_idx'))->toBeFalse()
        ->and(Schema::hasIndex('form_drafts', 'fb_drafts_last_activity_idx'))->toBeFalse()
        ->and(Schema::hasColumn('form_drafts', 'meta'))->toBeFalse()
        ->and(Schema::hasColumn('form_drafts', 'task_states'))->toBeFalse()
        ->and(Schema::hasColumn('form_drafts', 'resume_url'))->toBeFalse()
        ->and(Schema::hasColumn('form_drafts', 'client_timezone'))->toBeFalse()
        ->and(Schema::hasColumn('form_drafts', 'last_activity_at'))->toBeFalse()
        ->and(Schema::hasColumn('form_drafts', 'encrypted_paths'))->toBeFalse()
        ->and(Schema::hasColumn('form_autosaves', 'scope_hash'))->toBeTrue()
        ->and(Schema::hasIndex('form_autosaves', 'fb_autosaves_schema_hash_idx'))->toBeFalse()
        ->and(Schema::hasColumn('form_autosaves', 'schema_hash'))->toBeFalse()
        ->and(Schema::hasColumn('form_autosaves', 'meta'))->toBeFalse()
        ->and(Schema::hasColumn('form_autosaves', 'task_states'))->toBeFalse()
        ->and(Schema::hasColumn('form_autosaves', 'client_timezone'))->toBeFalse()
        ->and(Schema::hasColumn('form_autosaves', 'encrypted_paths'))->toBeFalse()
        ->and(Schema::hasIndex('form_revisions', 'fb_revisions_submission_idx'))->toBeFalse()
        ->and(Schema::hasIndex('form_revisions', 'fb_revisions_schema_hash_idx'))->toBeFalse()
        ->and(Schema::hasColumn('form_revisions', 'submission_id'))->toBeFalse()
        ->and(Schema::hasColumn('form_revisions', 'schema_hash'))->toBeFalse()
        ->and(Schema::hasIndex('form_consent_snapshots', 'fb_consent_submission_idx'))->toBeFalse()
        ->and(Schema::hasIndex('form_consent_snapshots', 'fb_consent_schema_hash_idx'))->toBeFalse()
        ->and(Schema::hasColumn('form_consent_snapshots', 'submission_id'))->toBeFalse()
        ->and(Schema::hasColumn('form_consent_snapshots', 'schema_hash'))->toBeFalse();

    // Existing row values in preserved v0.3.0 columns remain intact.
    expect(DB::table('form_drafts')->where('id', $draftId)->value('schema_hash'))->toBe($draftHash)
        ->and(DB::table('form_autosaves')->where('id', $autosaveId)->value('scope_hash'))->toBe($scopeHash);

    // Re-up() and second idempotent up() restore every added column and index cleanly.
    $migration->up();
    $migration->up();

    expect(Schema::hasColumns('form_drafts', ['schema_hash', 'meta', 'task_states', 'resume_url', 'client_timezone', 'last_activity_at', 'encrypted_paths']))->toBeTrue()
        ->and(Schema::hasIndex('form_drafts', 'fb_drafts_schema_hash_idx'))->toBeTrue()
        ->and(Schema::hasIndex('form_drafts', 'fb_drafts_last_activity_idx'))->toBeTrue()
        ->and(Schema::hasColumns('form_autosaves', ['scope_hash', 'schema_hash', 'meta', 'task_states', 'client_timezone', 'encrypted_paths']))->toBeTrue()
        ->and(Schema::hasIndex('form_autosaves', 'fb_autosaves_schema_hash_idx'))->toBeTrue()
        ->and(Schema::hasColumns('form_revisions', ['submission_id', 'schema_hash']))->toBeTrue()
        ->and(Schema::hasIndex('form_revisions', 'fb_revisions_submission_idx'))->toBeTrue()
        ->and(Schema::hasIndex('form_revisions', 'fb_revisions_schema_hash_idx'))->toBeTrue()
        ->and(Schema::hasColumns('form_consent_snapshots', ['submission_id', 'schema_hash']))->toBeTrue()
        ->and(Schema::hasIndex('form_consent_snapshots', 'fb_consent_submission_idx'))->toBeTrue()
        ->and(Schema::hasIndex('form_consent_snapshots', 'fb_consent_schema_hash_idx'))->toBeTrue();
});
