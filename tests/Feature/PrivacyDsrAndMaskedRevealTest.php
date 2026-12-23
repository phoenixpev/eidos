<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Access\InvitationManager;
use Eidos\Forms\Access\Models\FormInvitation;
use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosavePayload;
use Eidos\Forms\Drivers\Autosave\AutosaveRecord;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Events\DataSubjectRequestCompleted;
use Eidos\Forms\Events\DataSubjectRequestCreated;
use Eidos\Forms\Events\DataSubjectRequestOverdue;
use Eidos\Forms\Events\DataSubjectRequestPlanned;
use Eidos\Forms\Events\DataSubjectRequestRejected;
use Eidos\Forms\Events\DataSubjectRequestVerified;
use Eidos\Forms\Events\FieldRevealDenied;
use Eidos\Forms\Events\FieldValueRevealed;
use Eidos\Forms\Events\LegalHoldPlaced;
use Eidos\Forms\Events\LegalHoldReleased;
use Eidos\Forms\Events\RecordsPurged;
use Eidos\Forms\Events\RetentionRunCompleted;
use Eidos\Forms\Events\RetentionRunStarted;
use Eidos\Forms\Events\SensitiveDataExported;
use Eidos\Forms\Events\SubjectDataErased;
use Eidos\Forms\Events\SubjectDataExported;
use Eidos\Forms\Events\SubmissionDeleted;
use Eidos\Forms\Exceptions\InvalidPrivacyStateException;
use Eidos\Forms\Exceptions\MissingBlindIndexKeyException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Facades\Privacy;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\DsrService;
use Eidos\Forms\Privacy\Dsr\DsrStatus;
use Eidos\Forms\Privacy\Dsr\DsrType;
use Eidos\Forms\Privacy\Dsr\DsrVerification;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\Dsr\VerificationMethod;
use Eidos\Forms\Privacy\Masking\MaskedValue;
use Eidos\Forms\Privacy\Masking\MaskedValueResolver;
use Eidos\Forms\Privacy\Models\FormDsrRequest;
use Eidos\Forms\Privacy\Models\FormFieldAccessLog;
use Eidos\Forms\Privacy\Models\FormLegalHold;
use Eidos\Forms\Privacy\Models\FormRetentionRun;
use Eidos\Forms\Privacy\Models\FormSubjectIndex;
use Eidos\Forms\Privacy\PrivacyMaintenance;
use Eidos\Forms\Privacy\Resources\InvitationsPrivacyResource;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Privacy\Retention\LegalHoldScope;
use Eidos\Forms\Privacy\Retention\LegalHoldService;
use Eidos\Forms\Privacy\Retention\RetentionRunner;
use Eidos\Forms\Privacy\SubjectIdentifierType;
use Eidos\Forms\SchemaSerializer;
use Eidos\Forms\Submissions\SubmissionStore;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

final class PrivacyIndexedSubmissionForm extends AbstractForm
{
    public function id(): string
    {
        return 'privacy-indexed-submission';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/test/privacy-indexed', 'POST')
            ->storeSubmissions(true, guestEmailField: 'primary_email');
    }

    public function schema(): array
    {
        return [
            TextInput::make('primary_email')
                ->pii(PiiCategory::Email)
                ->subjectIdentifier(true),
            TextInput::make('national_id')
                ->pii(PiiCategory::GovernmentId)
                ->subjectIdentifier(SubjectIdentifierType::GovernmentId),
            TextInput::make('witness_email')
                ->pii(PiiCategory::Email),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class PrivacyRevealTestForm extends AbstractForm
{
    public function id(): string
    {
        return 'privacy-reveal-test';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/test/privacy-reveal', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('internal_code')
                ->pii(PiiCategory::GovernmentId)
                ->revealable(true),
            TextInput::make('conditional_code')
                ->pii(PiiCategory::Health)
                ->revealable(true),
            FileUpload::make('attachment_path')
                ->disk('local')
                ->pii(PiiCategory::GovernmentId)
                ->revealable(true),
            TextInput::make('title')
                ->notPii(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function mountPrivacyAdminRoutes(Router $router): Closure
{
    $originalRoutes = $router->getRoutes();
    $router->setRoutes(new RouteCollection);
    require __DIR__.'/../../routes/form-builder.php';
    $router->getRoutes()->refreshNameLookups();
    $router->getRoutes()->refreshActionLookups();

    return static function () use ($router, $originalRoutes): void {
        $router->setRoutes($originalRoutes);
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();
    };
}

/**
 * @param  list<array<string, mixed>>  $nodes
 * @return array<string, mixed>|null
 */
function findSerializedFieldByName(array $nodes, string $name): ?array
{
    foreach ($nodes as $node) {
        if (($node['name'] ?? null) === $name && ($node['nodeType'] ?? null) === 'field') {
            return $node;
        }

        if (isset($node['children']) && is_array($node['children'])) {
            /** @var list<array<string, mixed>> $children */
            $children = $node['children'];
            $found = findSerializedFieldByName($children, $name);
            if ($found !== null) {
                return $found;
            }
        }
    }

    return null;
}

function createPrivacyTestUser(string $email, string $role = 'admin'): TestUser
{
    /** @var TestUser $user */
    $user = TestUser::query()->create([
        'name' => 'Privacy User',
        'email' => $email,
        'role' => $role,
        'password' => 'hashed-secret',
    ]);

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function createDsrSubmission(array $overrides = []): FormSubmission
{
    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create(array_merge([
        'tenant_id' => null,
        'reference' => 'DSR-'.Str::upper(Str::random(10)),
        'form_key' => 'privacy-indexed-submission',
        'form_class' => PrivacyIndexedSubmissionForm::class,
        'form_version' => 1,
        'schema_hash' => hash('sha256', 'dsr-schema-v1'),
        'status' => 'submitted',
        'processing_status' => 'processed',
        'payload' => ['primary_email' => 'alice@example.test', 'national_id' => 'AB-123456'],
        'submitted_at' => CarbonImmutable::now('UTC'),
    ], $overrides));

    return $submission;
}

function configureHeaderTenantResolver(): void
{
    FormBuilder::resolveTenantUsing(static function (?Request $request = null): ?string {
        if ($request === null) {
            return null;
        }

        $header = $request->header('X-Tenant-ID');

        return is_string($header) && trim($header) !== '' ? trim($header) : null;
    });
}

it('blind-indexes subject and mention fields automatically on SubmissionReceived and cleans up on SubmissionDeleted', function (): void {
    config()->set('form-builder.privacy.dsr.index_mentions', true);
    FormBuilder::register(PrivacyIndexedSubmissionForm::class);

    $submission = app(SubmissionStore::class)->record(
        form: new PrivacyIndexedSubmissionForm,
        values: [
            'primary_email' => 'Alice@Example.TEST',
            'national_id' => 'ab 123-456',
            'witness_email' => 'witness@example.test',
        ],
        tenantId: 'tenant-a',
    );

    $rows = FormSubjectIndex::query()
        ->where('resource', 'form_submissions')
        ->where('record_id', $submission->id)
        ->get();

    $normalizer = app(SubjectNormalizer::class);
    $emailHash = $normalizer->hash('email', 'alice@example.test');
    $govHash = $normalizer->hash('government_id', 'AB123456');
    $witnessHash = $normalizer->hash('email', 'witness@example.test');

    expect($rows->where('role', 'subject')->pluck('identifier_hash')->all())
        ->toContain($emailHash)
        ->toContain($govHash)
        ->and($rows->where('role', 'mention')->pluck('identifier_hash')->all())
        ->toContain($witnessHash);

    $rawJson = json_encode($rows->toArray(), JSON_THROW_ON_ERROR);
    expect($rawJson)->not->toContain('Alice@Example.TEST')
        ->and($rawJson)->not->toContain('alice@example.test')
        ->and($rawJson)->not->toContain('123-456')
        ->and($rawJson)->not->toContain('witness@example.test');

    event(new SubmissionDeleted($submission));

    expect(FormSubjectIndex::query()->where('record_id', $submission->id)->count())->toBe(0);
});

it('omits mention index entries when index_mentions is disabled', function (): void {
    config()->set('form-builder.privacy.dsr.index_mentions', false);
    FormBuilder::register(PrivacyIndexedSubmissionForm::class);

    $submission = app(SubmissionStore::class)->record(
        form: new PrivacyIndexedSubmissionForm,
        values: [
            'primary_email' => 'subject-only@example.test',
            'national_id' => 'CD998877',
            'witness_email' => 'skip-mention@example.test',
        ],
    );

    $rows = FormSubjectIndex::query()
        ->where('resource', 'form_submissions')
        ->where('record_id', $submission->id)
        ->get();

    expect($rows->where('role', 'subject')->count())->toBeGreaterThanOrEqual(2)
        ->and($rows->where('role', 'mention')->count())->toBe(0);
});

it('backfills blind-index entries via form-builder:privacy:reindex with tenant, since, and key-version filters', function (): void {
    FormBuilder::register(PrivacyIndexedSubmissionForm::class);

    $old = createDsrSubmission([
        'tenant_id' => 'tenant-a',
        'payload' => ['primary_email' => 'old@example.test'],
        'submitted_at' => CarbonImmutable::now('UTC')->subDays(30),
    ]);
    DB::table('form_submissions')->where('id', $old->id)->update([
        'created_at' => CarbonImmutable::now('UTC')->subDays(30)->toDateTimeString(),
    ]);

    $recentA = createDsrSubmission([
        'tenant_id' => 'tenant-a',
        'payload' => ['primary_email' => 'recent-a@example.test'],
    ]);
    $recentB = createDsrSubmission([
        'tenant_id' => 'tenant-b',
        'payload' => ['primary_email' => 'recent-b@example.test'],
    ]);

    $exit = Artisan::call('form-builder:privacy:reindex', [
        '--tenant' => 'tenant-a',
        '--since' => CarbonImmutable::now('UTC')->subDay()->toIso8601String(),
        '--key-version' => 2,
    ]);

    expect($exit)->toBe(Command::SUCCESS)
        ->and(FormSubjectIndex::query()->where('record_id', $old->id)->count())->toBe(0)
        ->and(FormSubjectIndex::query()->where('record_id', $recentB->id)->count())->toBe(0)
        ->and(FormSubjectIndex::query()->where('record_id', $recentA->id)->where('key_version', 2)->count())->toBe(1);

    expect(Artisan::call('form-builder:privacy:reindex', ['--since' => 'not-a-date']))->toBe(Command::FAILURE);
});

it('throws MissingBlindIndexKeyException in production when FORM_BUILDER_BLIND_INDEX_KEY is missing or too short', function (): void {
    $originalEnv = app()->environment();
    app()->instance('env', 'production');
    config()->set('form-builder.security.blind_index_key', null);
    config()->set('form-builder.privacy.blind_index.key', null);

    try {
        try {
            app(SubjectNormalizer::class)->hash('email', 'prod@example.test');
            $this->fail('Expected MissingBlindIndexKeyException in production without blind index key.');
        } catch (MissingBlindIndexKeyException $exception) {
            expect($exception->errorCode)->toBe('missing_blind_index_key')
                ->and($exception->statusCode)->toBe(500);
        }

        config()->set('form-builder.security.blind_index_key', 'short');
        expect(static fn (): string => KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX))
            ->toThrow(MissingBlindIndexKeyException::class);

        config()->set('form-builder.security.blind_index_key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $hash = app(SubjectNormalizer::class)->hash('email', 'prod@example.test');
        expect(strlen($hash))->toBe(64);
    } finally {
        app()->instance('env', $originalEnv);
    }
});

it('executes full DSR erasure lifecycle across built-in resources and emits recipients: []', function (): void {
    Event::fake([SubmissionDeleted::class, SubjectDataErased::class, DataSubjectRequestCompleted::class]);
    Storage::fake('local');
    Storage::disk('local')->put('uploads/dsr-file.txt', 'erased-file-bytes');

    $draftSpy = new class implements DraftDriverContract
    {
        /** @var list<array{ownerKey: string, tenantId: string|null}> */
        public array $erasedOwners = [];

        public function save(DraftKey $key, DraftPayload $payload): DraftRecord
        {
            throw new RuntimeException('Not used');
        }

        public function find(DraftKey $key, ?string $draftId = null): ?DraftRecord
        {
            return null;
        }

        public function list(DraftKey $key): Collection
        {
            return new Collection;
        }

        public function delete(DraftKey $key, ?string $draftId = null): void {}

        public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int
        {
            $this->erasedOwners[] = ['ownerKey' => $ownerKey, 'tenantId' => $tenantId];

            return 1;
        }

        public function pruneExpired(): int
        {
            return 0;
        }
    };

    $autosaveSpy = new class implements AutosaveDriverContract
    {
        /** @var list<array{ownerKey: string, tenantId: string|null}> */
        public array $erasedOwners = [];

        public function save(AutosaveKey $key, AutosavePayload $payload): ?AutosaveRecord
        {
            return null;
        }

        public function find(AutosaveKey $key): ?AutosaveRecord
        {
            return null;
        }

        public function delete(AutosaveKey $key): void {}

        public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int
        {
            $this->erasedOwners[] = ['ownerKey' => $ownerKey, 'tenantId' => $tenantId];

            return 1;
        }

        public function pruneExpired(): int
        {
            return 0;
        }
    };

    FormBuilder::register(PrivacyIndexedSubmissionForm::class);
    FormBuilder::registerDraftDriver('spy_draft', static fn (): DraftDriverContract => $draftSpy);
    FormBuilder::registerAutosaveDriver('spy_autosave', static fn (): AutosaveDriverContract => $autosaveSpy);
    config()->set('form-builder.drafts.driver', 'spy_draft');
    config()->set('form-builder.autosave.driver', 'spy_autosave');
    config()->set('form-builder.privacy.dsr.consent_snapshots_on_erasure', 'anonymise');

    $user = createPrivacyTestUser('subject@example.test', 'user');
    $ownerKey = 'user:'.$user->id;
    $now = CarbonImmutable::now('UTC');

    $submission = createDsrSubmission([
        'submitter_type' => $user::class,
        'submitter_id' => (string) $user->id,
        'payload' => [
            'primary_email' => 'subject@example.test',
            'doc' => ['disk' => 'local', 'path' => 'uploads/dsr-file.txt'],
        ],
    ]);
    Privacy::indexer()->upsertEntry('form_submissions', $submission->id, null, 'email', 'subject@example.test', 'primary_email', 'subject');

    $draftId = (string) Str::uuid();
    DB::table('form_drafts')->insert([
        'id' => $draftId,
        'tenant_id' => null,
        'form_key' => 'privacy-indexed-submission',
        'owner_key' => $ownerKey,
        'payload' => json_encode(['primary_email' => 'subject@example.test'], JSON_THROW_ON_ERROR),
        'created_at' => $now->toDateTimeString(),
        'updated_at' => $now->toDateTimeString(),
    ]);

    $autosaveId = (string) Str::uuid();
    DB::table('form_autosaves')->insert([
        'id' => $autosaveId,
        'scope_hash' => hash('sha256', 'autosave-scope-1'),
        'tenant_id' => null,
        'form_key' => 'privacy-indexed-submission',
        'owner_key' => $ownerKey,
        'payload' => json_encode(['primary_email' => 'subject@example.test'], JSON_THROW_ON_ERROR),
        'created_at' => $now->toDateTimeString(),
        'updated_at' => $now->toDateTimeString(),
    ]);

    $consentId = (string) Str::uuid();
    DB::table('form_consent_snapshots')->insert([
        'id' => $consentId,
        'tenant_id' => null,
        'form_key' => 'privacy-indexed-submission',
        'form_class' => PrivacyIndexedSubmissionForm::class,
        'form_version' => 1,
        'subject_type' => $user::class,
        'subject_id' => (string) $user->id,
        'owner_key' => $ownerKey,
        'idempotency_key' => 'idem-consent-1',
        'ip_hash' => hash('sha256', '127.0.0.1'),
        'user_agent' => 'TestAgent/1.0',
        'consents' => json_encode([
            ['field' => 'marketing', 'accepted' => true, 'wording' => 'I agree to marketing'],
        ], JSON_THROW_ON_ERROR),
        'submitted_at_utc' => $now->toDateTimeString(),
        'created_at' => $now->toDateTimeString(),
    ]);

    $accessLog = FormFieldAccessLog::query()->create([
        'form_key' => 'privacy-indexed-submission',
        'submission_id' => $submission->id,
        'subject_type' => $user::class,
        'subject_id' => (string) $user->id,
        'field_path' => 'national_id',
        'pii_categories' => ['government_id'],
        'action' => 'reveal',
        'record_count' => 1,
        'viewer_type' => TestUser::class,
        'viewer_id' => '999',
        'reason' => 'Verifying identity documents for customer ticket',
    ]);

    $identity = SubjectIdentity::make()->email('subject@example.test')->user($user);
    $dsr = app(DsrService::class);
    $request = $dsr->create(DsrType::Erasure, $identity);
    expect($request->status)->toBe(DsrStatus::Received);

    $request = $dsr->verify($request, new DsrVerification(VerificationMethod::AuthenticatedAccount, 'Verified via SSO'));
    expect($request->status)->toBe(DsrStatus::Verified);

    $report = $dsr->dryRun($request);
    expect($request->fresh()?->status)->toBe(DsrStatus::Planned)
        ->and($report->recipients)->toBe([]);

    $completed = $dsr->execute($request->fresh() ?? $request, $report->hash);

    expect($completed->status)->toBe(DsrStatus::Completed)
        ->and($completed->result['recipients'] ?? null)->toBe([])
        ->and(FormSubmission::withTrashed()->find($submission->id))->toBeNull()
        ->and(Storage::disk('local')->exists('uploads/dsr-file.txt'))->toBeFalse()
        ->and(FormSubjectIndex::query()->where('record_id', $submission->id)->count())->toBe(0)
        ->and(DB::table('form_drafts')->where('id', $draftId)->exists())->toBeFalse()
        ->and(DB::table('form_autosaves')->where('id', $autosaveId)->exists())->toBeFalse()
        ->and($draftSpy->erasedOwners)->toBe([['ownerKey' => $ownerKey, 'tenantId' => null]])
        ->and($autosaveSpy->erasedOwners)->toBe([['ownerKey' => $ownerKey, 'tenantId' => null]]);

    $consentRow = DB::table('form_consent_snapshots')->where('id', $consentId)->first();
    expect($consentRow)->not->toBeNull()
        ->and($consentRow?->owner_key)->toBe('anonymised')
        ->and($consentRow?->subject_type)->toBeNull()
        ->and($consentRow?->subject_id)->toBeNull()
        ->and($consentRow?->idempotency_key)->toBeNull()
        ->and($consentRow?->ip_hash)->toBe('')
        ->and($consentRow?->user_agent)->toBeNull()
        ->and((string) $consentRow?->consents)->not->toContain('I agree to marketing')
        ->and((string) $consentRow?->consents)->toContain(hash('sha256', 'I agree to marketing'));

    $freshLog = $accessLog->fresh();
    expect($freshLog)->not->toBeNull()
        ->and($freshLog?->reason)->toBeNull();

    Event::assertDispatched(SubmissionDeleted::class, static fn (SubmissionDeleted $e): bool => $e->submission->id === $submission->id && $e->permanent === true);
    Event::assertDispatched(SubjectDataErased::class, static fn (SubjectDataErased $e): bool => $e->requestId === $completed->id);
    Event::assertDispatched(DataSubjectRequestCompleted::class);

    // Clear encrypted identifiers on completed requests after retention window while keeping hashes.
    $this->travel(31)->days();
    $cleared = $dsr->clearExpiredIdentifiers(30);
    $rawDsr = DB::table('form_dsr_requests')->where('id', $completed->id)->first();
    expect($cleared)->toBe(1)
        ->and($rawDsr?->subject_identifiers)->toBeNull()
        ->and($rawDsr?->subject_hashes)->not->toBeNull();
});

it('deletes consent snapshots during DSR erasure when consent_snapshots_on_erasure is delete', function (): void {
    config()->set('form-builder.privacy.dsr.consent_snapshots_on_erasure', 'delete');
    $user = createPrivacyTestUser('delete-consent@example.test', 'user');
    $now = CarbonImmutable::now('UTC');
    $consentId = (string) Str::uuid();

    DB::table('form_consent_snapshots')->insert([
        'id' => $consentId,
        'tenant_id' => null,
        'form_key' => 'privacy-indexed-submission',
        'form_class' => PrivacyIndexedSubmissionForm::class,
        'form_version' => 1,
        'subject_type' => $user::class,
        'subject_id' => (string) $user->id,
        'owner_key' => 'user:'.$user->id,
        'ip_hash' => hash('sha256', '127.0.0.1'),
        'consents' => json_encode([['field' => 'tos', 'accepted' => true, 'wording' => 'TOS']], JSON_THROW_ON_ERROR),
        'submitted_at_utc' => $now->toDateTimeString(),
        'created_at' => $now->toDateTimeString(),
    ]);

    $dsr = app(DsrService::class);
    $request = $dsr->create(DsrType::Erasure, SubjectIdentity::make()->user($user), new DsrVerification(VerificationMethod::AuthenticatedAccount));
    $report = $dsr->dryRun($request);
    $dsr->execute($request->fresh() ?? $request, $report->hash);

    expect(DB::table('form_consent_snapshots')->where('id', $consentId)->exists())->toBeFalse();
});

it('marks invitations anonymised with revoked_at during InvitationsPrivacyResource::anonymise()', function (): void {
    /** @var FormInvitation $invitation */
    $invitation = FormInvitation::query()->create([
        'form_key' => 'privacy-indexed-submission',
        'email' => 'invitee@example.test',
        'email_hash' => InvitationManager::hashEmail('invitee@example.test'),
        'name' => 'Invitee Name',
        'attributes' => ['department' => 'legal'],
        'token_hash' => InvitationManager::hashToken('plain-invite-token'),
        'status' => FormInvitation::STATUS_PENDING,
    ]);

    app(InvitationsPrivacyResource::class)->anonymise($invitation, AnonymisationPlan::make(Anonymiser::null()));
    $fresh = $invitation->fresh();

    expect($fresh)->not->toBeNull()
        ->and($fresh?->status)->toBe('anonymised')
        ->and($fresh?->revoked_at)->not->toBeNull()
        ->and($fresh?->email)->toBe('')
        ->and($fresh?->name)->toBeNull()
        ->and($fresh?->attributes)->toBeNull()
        ->and($fresh?->email_hash)->not->toBe(InvitationManager::hashEmail('invitee@example.test'))
        ->and($fresh?->token_hash)->not->toBe(InvitationManager::hashToken('plain-invite-token'));
});

it('strictly withholds legally held records and files during DSR erasure', function (): void {
    Event::fake([SubjectDataErased::class]);
    Storage::fake('local');
    Storage::disk('local')->put('uploads/held-dsr.txt', 'must-survive');
    Storage::disk('local')->put('uploads/free-dsr.txt', 'can-delete');

    $heldSub = createDsrSubmission([
        'payload' => ['primary_email' => 'mixed@example.test', 'doc' => ['disk' => 'local', 'path' => 'uploads/held-dsr.txt']],
    ]);
    $freeSub = createDsrSubmission([
        'payload' => ['primary_email' => 'mixed@example.test', 'doc' => ['disk' => 'local', 'path' => 'uploads/free-dsr.txt']],
    ]);

    Privacy::indexer()->upsertEntry('form_submissions', $heldSub->id, null, 'email', 'mixed@example.test', 'primary_email', 'subject');
    Privacy::indexer()->upsertEntry('form_submissions', $freeSub->id, null, 'email', 'mixed@example.test', 'primary_email', 'subject');

    app(LegalHoldService::class)->place(LegalHoldScope::submission($heldSub->id), 'Regulatory inquiry');

    $dsr = app(DsrService::class);
    $request = $dsr->create(DsrType::Erasure, SubjectIdentity::make()->email('mixed@example.test'), new DsrVerification(VerificationMethod::EmailLink));
    $report = $dsr->dryRun($request);

    $heldItem = collect($report->items)->firstWhere('recordId', $heldSub->id);
    expect($heldItem?->action)->toBe('withheld')
        ->and($heldItem?->reason)->toBe('legal_hold');

    $completed = $dsr->execute($request->fresh() ?? $request, $report->hash);

    expect($completed->result['withheld'] ?? 0)->toBe(1)
        ->and(FormSubmission::withTrashed()->find($heldSub->id))->not->toBeNull()
        ->and(Storage::disk('local')->exists('uploads/held-dsr.txt'))->toBeTrue()
        ->and(FormSubmission::withTrashed()->find($freeSub->id))->toBeNull()
        ->and(Storage::disk('local')->exists('uploads/free-dsr.txt'))->toBeFalse();

    Event::assertDispatched(SubjectDataErased::class, static fn (SubjectDataErased $e): bool => $e->withheldCount === 1);
});

it('enforces four-eyes approval, expired plan, and stale or changed plan guards on DSR execute', function (): void {
    $planner = createPrivacyTestUser('planner@example.test');
    $approver = createPrivacyTestUser('approver@example.test');
    $sub = createDsrSubmission(['payload' => ['primary_email' => 'guard@example.test']]);
    Privacy::indexer()->upsertEntry('form_submissions', $sub->id, null, 'email', 'guard@example.test', 'primary_email', 'subject');

    config()->set('form-builder.privacy.dsr.require_second_approver', true);
    config()->set('form-builder.privacy.dsr.dry_run_valid_minutes', 60);

    $dsr = app(DsrService::class);
    $request = $dsr->create(DsrType::Erasure, SubjectIdentity::make()->email('guard@example.test'), new DsrVerification(VerificationMethod::DocumentCheck));
    $report = $dsr->dryRun($request, by: $planner);

    try {
        $dsr->execute($request->fresh() ?? $request, $report->hash, by: $planner);
        $this->fail('Same author must be rejected when require_second_approver is enabled.');
    } catch (InvalidPrivacyStateException $exception) {
        expect($exception->errorCode)->toBe('second_approver_required')
            ->and($exception->statusCode)->toBe(409);
    }

    try {
        $dsr->execute($request->fresh() ?? $request, 'wrong-hash', by: $approver);
        $this->fail('Mismatched confirmation hash must throw plan_changed.');
    } catch (InvalidPrivacyStateException $exception) {
        expect($exception->errorCode)->toBe('plan_changed')
            ->and($exception->statusCode)->toBe(409);
    }

    // Adding a legal hold after dryRun invalidates the plan hash before deletion occurs.
    $lateHold = app(LegalHoldService::class)->place(LegalHoldScope::submission($sub->id), 'Late hold');
    try {
        $dsr->execute($request->fresh() ?? $request, $report->hash, by: $approver);
        $this->fail('New legal hold after dryRun must throw plan_changed.');
    } catch (InvalidPrivacyStateException $exception) {
        expect($exception->errorCode)->toBe('plan_changed')
            ->and($exception->statusCode)->toBe(409)
            ->and(FormSubmission::withTrashed()->find($sub->id))->not->toBeNull();
    }
    app(LegalHoldService::class)->release($lateHold->id);

    // Travel beyond dry_run_valid_minutes to trigger plan_expired.
    $this->travel(61)->minutes();
    try {
        $dsr->execute($request->fresh() ?? $request, $report->hash, by: $approver);
        $this->fail('Expired dry-run plan must throw plan_expired.');
    } catch (InvalidPrivacyStateException $exception) {
        expect($exception->errorCode)->toBe('plan_expired')
            ->and($exception->statusCode)->toBe(409);
    }

    $this->travelBack();
    $freshReport = $dsr->dryRun($request->fresh() ?? $request, by: $planner);
    $completed = $dsr->execute($request->fresh() ?? $request, $freshReport->hash, by: $approver);

    expect($completed->status)->toBe(DsrStatus::Completed)
        ->and(FormSubmission::withTrashed()->find($sub->id))->toBeNull();
});

it('encrypts DSR export archives with AES-256 by default without falling back to unencrypted or ZipCrypto', function (): void {
    Storage::fake('local');
    $sub = createDsrSubmission(['payload' => ['primary_email' => 'zip-default@example.test', 'national_id' => 'ZZ-9999']]);
    Privacy::indexer()->upsertEntry('form_submissions', $sub->id, null, 'email', 'zip-default@example.test', 'primary_email', 'subject');

    $dsr = app(DsrService::class);
    $request = $dsr->create(DsrType::Access, SubjectIdentity::make()->email('zip-default@example.test'), new DsrVerification(VerificationMethod::EmailLink));
    $completed = $dsr->export($request);
    $password = $dsr->consumeLastExportPassword();

    expect($completed->result['encrypted'] ?? null)->toBeTrue()
        ->and($password)->not->toBeNull()
        ->and($dsr->consumeLastExportPassword())->toBeNull()
        ->and($completed->export_path)->not->toBeNull();

    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('local')->path((string) $completed->export_path)))->toBeTrue();
    try {
        expect($zip->numFiles)->toBeGreaterThan(0);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            expect(is_array($stat))->toBeTrue()
                ->and($stat['encryption_method'] ?? null)->toBe(ZipArchive::EM_AES_256);
        }
    } finally {
        $zip->close();
    }
});

it('writes AES-256 encrypted ZIP archives via DsrExportWriter and requires the password to read contents', function (): void {
    Storage::fake('local');
    $writer = new DsrExportWriter(encrypt: true);
    $writer->addJson('manifest.json', ['format_version' => '1', 'secret' => 'portable-value']);
    $finished = $writer->finish('local', 'dsr-exports/direct-aes256.zip');

    $zipPath = Storage::disk('local')->path($finished['path']);
    $zip = new ZipArchive;
    expect($zip->open($zipPath))->toBeTrue();
    try {
        $stat = $zip->statName('manifest.json');
        expect(is_array($stat))->toBeTrue()
            ->and($stat['encryption_method'] ?? null)->toBe(ZipArchive::EM_AES_256)
            ->and($zip->getFromName('manifest.json'))->toBeFalse();

        $zip->setPassword((string) $finished['password']);
        expect((string) $zip->getFromName('manifest.json'))->toContain('portable-value');
    } finally {
        $zip->close();
    }
});

it('serves DSR export downloads with requester, tenant, expiry, headers, and fail-closed dsr_export audit log', function (): void {
    Storage::fake('local');
    configureHeaderTenantResolver();
    // Explicit boolean isolates HTTP download/audit/header assertions from the default 'aes256' string config bug.
    config()->set('form-builder.privacy.dsr.zip_encryption', true);
    config()->set('form-builder.admin.enabled', true);

    $requester = createPrivacyTestUser('requester@example.test');
    $otherUser = createPrivacyTestUser('other-exporter@example.test');
    Gate::define('form-builder.privacy.dsr', static fn (): bool => true);
    Gate::define('form-builder.privacy.export-sensitive', static fn (): bool => true);

    $restoreRoutes = mountPrivacyAdminRoutes(app('router'));
    try {
        $sub = createDsrSubmission(['tenant_id' => 'tenant-a', 'payload' => ['primary_email' => 'dl@example.test']]);
        Privacy::indexer()->upsertEntry('form_submissions', $sub->id, 'tenant-a', 'email', 'dl@example.test', 'primary_email', 'subject');

        $dsr = app(DsrService::class);
        $record = $dsr->create(DsrType::Access, SubjectIdentity::make('tenant-a')->email('dl@example.test'), new DsrVerification(VerificationMethod::EmailLink), requestedBy: $requester, tenantId: 'tenant-a');

        $exportResponse = $this->actingAs($requester)
            ->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson("/form-builder/admin/privacy/requests/{$record->id}/export");

        $password = $exportResponse->json('password');
        $rawRow = DB::table('form_dsr_requests')->where('id', $record->id)->first();

        $downloadUrl = (string) $exportResponse->json('downloadUrl');
        $exportResponse->assertOk()
            ->assertJsonStructure(['data', 'password', 'downloadUrl']);
        expect($password)->toBeString()->not->toBe('')
            ->and($downloadUrl)->toContain('signature=')
            ->and(json_encode($rawRow, JSON_THROW_ON_ERROR))->not->toContain((string) $password);

        // Unsigned download URL is rejected by the signed middleware.
        $this->actingAs($requester)
            ->withHeader('X-Tenant-ID', 'tenant-a')
            ->getJson("/form-builder/admin/privacy/requests/{$record->id}/download")
            ->assertForbidden();

        // Wrong authenticated user (even with export ability) is denied.
        $this->actingAs($otherUser)
            ->withHeader('X-Tenant-ID', 'tenant-a')
            ->getJson($downloadUrl)
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');

        // Wrong tenant returns 404.
        $this->actingAs($requester)
            ->withHeader('X-Tenant-ID', 'tenant-b')
            ->getJson($downloadUrl)
            ->assertNotFound();

        // Authorized requester receives headers + synchronous dsr_export audit log.
        $download = $this->actingAs($requester)
            ->withHeader('X-Tenant-ID', 'tenant-a')
            ->get($downloadUrl);

        $download->assertOk()
            ->assertHeader('Content-Type', 'application/zip')
            ->assertHeader('Pragma', 'no-cache')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        expect((string) $download->headers->get('Cache-Control'))->toContain('no-store')
            ->and((string) $download->headers->get('Content-Security-Policy'))
            ->toContain("default-src 'none'")
            ->toContain('sandbox');

        expect(FormFieldAccessLog::query()->where('action', 'dsr_export')->where('viewer_id', (string) $requester->id)->count())->toBe(1);

        // Fail closed when access log write fails: zero ZIP bytes streamed.
        Schema::drop('form_field_access_logs');
        try {
            $failResponse = $this->actingAs($requester)
                ->withHeader('X-Tenant-ID', 'tenant-a')
                ->getJson($downloadUrl);

            $failResponse->assertStatus(500)
                ->assertJsonPath('code', 'access_log_failed');
            expect((string) $failResponse->getContent())->not->toContain('PK');
        } finally {
            $migration = require __DIR__.'/../../database/migrations/create_form_field_access_logs_table.php.stub';
            $migration->up();
        }

        // Expired export returns 410 export_expired.
        DB::table('form_dsr_requests')->where('id', $record->id)->update([
            'export_expires_at' => CarbonImmutable::now('UTC')->subMinute()->toDateTimeString(),
        ]);

        $this->actingAs($requester)
            ->withHeader('X-Tenant-ID', 'tenant-a')
            ->getJson($downloadUrl)
            ->assertStatus(410)
            ->assertJsonPath('code', 'export_expired');
    } finally {
        $restoreRoutes();
    }
});

it('dispatches DataSubjectRequestOverdue only for overdue non-terminal requests', function (): void {
    Event::fake([DataSubjectRequestOverdue::class]);
    $dsr = app(DsrService::class);

    $overdueOpen = $dsr->create(DsrType::Access, SubjectIdentity::make('t1')->email('late@example.test'), new DsrVerification(VerificationMethod::EmailLink), receivedAt: CarbonImmutable::now('UTC')->subDays(45), tenantId: 't1');
    $dsr->create(DsrType::Access, SubjectIdentity::make('t1')->email('ontime@example.test'), new DsrVerification(VerificationMethod::EmailLink), receivedAt: CarbonImmutable::now('UTC')->subDays(5), tenantId: 't1');
    $overdueDone = $dsr->create(DsrType::Access, SubjectIdentity::make('t1')->email('done@example.test'), new DsrVerification(VerificationMethod::EmailLink), receivedAt: CarbonImmutable::now('UTC')->subDays(45), tenantId: 't1');
    $overdueDone->status = DsrStatus::Completed;
    $overdueDone->save();
    $dsr->create(DsrType::Access, SubjectIdentity::make('t2')->email('other@example.test'), new DsrVerification(VerificationMethod::EmailLink), receivedAt: CarbonImmutable::now('UTC')->subDays(45), tenantId: 't2');

    $exit = Artisan::call('form-builder:privacy:dsr-overdue', ['--tenant' => 't1']);

    expect($exit)->toBe(Command::SUCCESS);
    Event::assertDispatchedTimes(DataSubjectRequestOverdue::class, 1);
    Event::assertDispatched(DataSubjectRequestOverdue::class, static fn (DataSubjectRequestOverdue $e): bool => $e->request->id === $overdueOpen->id);
});

it('masks PII in serialized props, round-trips MaskedValue tokens, and rejects tampered or stale tokens', function (): void {
    $viewer = createPrivacyTestUser('mask-viewer@example.test');
    $project = Project::query()->create([
        'title' => 'Public Title',
        'internal_code' => 'SSN-SECRET-1234',
        'conditional_code' => 'DIAGNOSIS-CONFIDENTIAL',
    ]);

    Gate::define('form-builder.reveal', static fn (TestUser $user): bool => $user->id === $viewer->id);
    $request = Request::create('/_form-builder/privacy-reveal-test/schema', 'GET');
    $request->setUserResolver(static fn (): TestUser => $viewer);

    $form = (new PrivacyRevealTestForm)->forRecord($project);
    $serialized = app(SchemaSerializer::class)->serialize($form, $request);
    $encodedProps = json_encode($serialized, JSON_THROW_ON_ERROR);

    expect($encodedProps)->not->toContain('SSN-SECRET-1234')
        ->and($encodedProps)->not->toContain('DIAGNOSIS-CONFIDENTIAL');

    /** @var array<string, mixed> $initialValues */
    $initialValues = $serialized['initialValues'];
    expect(MaskedValue::isMaskedPayload($initialValues['internal_code'] ?? null))->toBeTrue()
        ->and(MaskedValue::isMaskedPayload($initialValues['conditional_code'] ?? null))->toBeTrue();

    $resolver = app(MaskedValueResolver::class);
    $resolved = $resolver->resolve(
        data: ['internal_code' => $initialValues['internal_code']],
        tenantId: null,
        formKey: 'privacy-reveal-test',
        viewerKey: 'user:'.$viewer->id,
        valueLoader: static fn (): string => 'SSN-SECRET-1234',
    );
    expect($resolved['internal_code'])->toBe('SSN-SECRET-1234');

    try {
        $resolver->resolve(
            data: ['internal_code' => ['$masked' => true, 'maskToken' => 'mt_corrupted', 'display' => '•••• 1234']],
            tenantId: null,
            formKey: 'privacy-reveal-test',
            viewerKey: 'user:'.$viewer->id,
            valueLoader: static fn (): string => 'SSN-SECRET-1234',
        );
        $this->fail('Corrupted mask token must throw mask_invalid.');
    } catch (InvalidPrivacyStateException $exception) {
        expect($exception->errorCode)->toBe('mask_invalid')
            ->and($exception->statusCode)->toBe(422);
    }

    try {
        $resolver->resolve(
            data: ['internal_code' => $initialValues['internal_code']],
            tenantId: null,
            formKey: 'privacy-reveal-test',
            viewerKey: 'user:'.$viewer->id,
            valueLoader: static fn (): string => 'CHANGED-VALUE',
        );
        $this->fail('Changed stored value must throw mask_stale.');
    } catch (InvalidPrivacyStateException $exception) {
        expect($exception->errorCode)->toBe('mask_stale')
            ->and($exception->statusCode)->toBe(409);
    }
});

it('handles audited reveal HTTP endpoint, reason validation, rate limiting, fail-closed 500, and signed reveal-file URLs', function (): void {
    Event::fake([FieldValueRevealed::class, FieldRevealDenied::class]);
    Storage::fake('local');
    Storage::disk('local')->put('secure/passport-scan.txt', 'SECRET-FILE-PAYLOAD');
    configureHeaderTenantResolver();

    $viewer = createPrivacyTestUser('reveal-ok@example.test');
    $otherViewer = createPrivacyTestUser('reveal-other@example.test');
    $project = Project::query()->create([
        'title' => 'Case File',
        'internal_code' => 'ID-TOP-SECRET-9988',
        'conditional_code' => 'RARE-CONDITION-XYZ',
        'attachment_path' => 'secure/passport-scan.txt',
    ]);

    Gate::define('form-builder.reveal', static fn (TestUser $user): bool => $user->id === $viewer->id);
    FormBuilder::register(PrivacyRevealTestForm::class);

    $schemaRequest = Request::create('/_form-builder/privacy-reveal-test/schema', 'GET');
    $schemaRequest->headers->set('X-Tenant-ID', 'tenant-a');
    $schemaRequest->setUserResolver(static fn (): TestUser => $viewer);
    $serialized = app(SchemaSerializer::class)->serialize((new PrivacyRevealTestForm)->forRecord($project), $schemaRequest);

    /** @var list<array<string, mixed>> $nodes */
    $nodes = $serialized['schema'];
    $idField = findSerializedFieldByName($nodes, 'internal_code');
    $healthField = findSerializedFieldByName($nodes, 'conditional_code');
    $fileField = findSerializedFieldByName($nodes, 'attachment_path');
    $contextToken = (string) $serialized['contextToken'];

    $headers = [
        'X-Form-Context-Token' => $contextToken,
        'X-Tenant-ID' => 'tenant-a',
    ];

    // Special-category reveal requires reason >= min_length.
    $this->actingAs($viewer)->withHeaders($headers)
        ->postJson('/_form-builder/privacy-reveal-test/fields/conditional_code/reveal', [
            'maskToken' => $healthField['masked']['maskToken'] ?? '',
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'reason_required');

    $this->actingAs($viewer)->withHeaders($headers)
        ->postJson('/_form-builder/privacy-reveal-test/fields/conditional_code/reveal', [
            'maskToken' => $healthField['masked']['maskToken'] ?? '',
            'reason' => 'short',
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'reason_too_short');

    // Unauthorized viewer with their own valid mask token is denied and emits FieldRevealDenied.
    $otherSchemaRequest = Request::create('/_form-builder/privacy-reveal-test/schema', 'GET');
    $otherSchemaRequest->headers->set('X-Tenant-ID', 'tenant-a');
    $otherSchemaRequest->setUserResolver(static fn (): TestUser => $otherViewer);
    $otherSerialized = app(SchemaSerializer::class)->serialize((new PrivacyRevealTestForm)->forRecord($project), $otherSchemaRequest);
    /** @var list<array<string, mixed>> $otherNodes */
    $otherNodes = $otherSerialized['schema'];
    $otherIdField = findSerializedFieldByName($otherNodes, 'internal_code');

    $this->actingAs($otherViewer)->withHeaders([
        'X-Form-Context-Token' => (string) $otherSerialized['contextToken'],
        'X-Tenant-ID' => 'tenant-a',
    ])
        ->postJson('/_form-builder/privacy-reveal-test/fields/internal_code/reveal', [
            'maskToken' => $otherIdField['masked']['maskToken'] ?? '',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'reveal_forbidden');

    Event::assertDispatched(FieldRevealDenied::class, static fn (FieldRevealDenied $e): bool => $e->fieldPath === 'internal_code' && $e->reasonCode === 'ability');

    // Happy path reveal returns plaintext + security headers + access log.
    $revealResponse = $this->actingAs($viewer)->withHeaders($headers)
        ->postJson('/_form-builder/privacy-reveal-test/fields/conditional_code/reveal', [
            'maskToken' => $healthField['masked']['maskToken'] ?? '',
            'reason' => 'Clinical triage verification required',
        ]);

    $revealResponse->assertOk()
        ->assertJsonPath('value', 'RARE-CONDITION-XYZ')
        ->assertHeader('Pragma', 'no-cache')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect((string) $revealResponse->headers->get('Cache-Control'))->toContain('no-store');

    $log = FormFieldAccessLog::query()->firstOrFail();
    expect($log->ip_hash)->not->toBe('127.0.0.1');
    Event::assertDispatched(FieldValueRevealed::class, static function (FieldValueRevealed $event): bool {
        $payload = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        return ! str_contains($payload, 'RARE-CONDITION-XYZ')
            && ! str_contains($payload, 'Clinical triage')
            && ! str_contains($payload, '127.0.0.1');
    });

    // File reveal returns 60s signed URL bound to viewer and tenant.
    $fileReveal = $this->actingAs($viewer)->withHeaders($headers)
        ->postJson('/_form-builder/privacy-reveal-test/fields/attachment_path/reveal', [
            'maskToken' => $fileField['masked']['maskToken'] ?? '',
        ]);

    $fileReveal->assertOk()->assertJsonPath('value', null);
    $signedUrl = (string) $fileReveal->json('file.url');
    expect($signedUrl)->not->toBe('');

    $signedFileResponse = $this->actingAs($viewer)->withHeader('X-Tenant-ID', 'tenant-a')->get($signedUrl);
    $signedFileResponse->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect((string) $signedFileResponse->headers->get('Cache-Control'))->toContain('no-store')
        ->and($signedFileResponse->streamedContent())->toBe('SECRET-FILE-PAYLOAD');

    $this->actingAs($otherViewer)->withHeader('X-Tenant-ID', 'tenant-a')->get($signedUrl)
        ->assertForbidden()
        ->assertJsonPath('code', 'reveal_forbidden');

    $this->actingAs($viewer)->withHeader('X-Tenant-ID', 'tenant-b')->get($signedUrl)
        ->assertForbidden()
        ->assertJsonPath('code', 'reveal_forbidden');

    // Freshly signed URL carrying an expired encrypted ft payload returns 410 mask_token_expired.
    $expiredFt = Crypt::encryptString(json_encode([
        'v' => 1,
        'formKey' => 'privacy-reveal-test',
        'fieldPath' => 'attachment_path',
        'viewerId' => (string) $viewer->id,
        'tenantId' => 'tenant-a',
        'disk' => 'local',
        'path' => 'secure/passport-scan.txt',
        'mime' => 'text/plain',
        'name' => 'passport-scan.txt',
        'iat' => CarbonImmutable::now('UTC')->subSeconds(120)->getTimestamp(),
        'exp' => CarbonImmutable::now('UTC')->subSeconds(60)->getTimestamp(),
    ], JSON_THROW_ON_ERROR));
    $expiredPayloadUrl = URL::temporarySignedRoute('form-builder.fields.reveal-file', CarbonImmutable::now('UTC')->addSeconds(30), [
        'formKey' => 'privacy-reveal-test',
        'field' => 'attachment_path',
        'ft' => $expiredFt,
    ]);
    $this->actingAs($viewer)->withHeader('X-Tenant-ID', 'tenant-a')->get($expiredPayloadUrl)
        ->assertStatus(410)
        ->assertJsonPath('code', 'mask_token_expired');

    // Fail closed 500 access_log_failed returns zero plaintext.
    Schema::drop('form_field_access_logs');
    try {
        $failReveal = $this->actingAs($viewer)->withHeaders($headers)
            ->postJson('/_form-builder/privacy-reveal-test/fields/internal_code/reveal', [
                'maskToken' => $idField['masked']['maskToken'] ?? '',
            ]);

        $failReveal->assertStatus(500)
            ->assertJsonPath('code', 'access_log_failed');
        expect((string) $failReveal->getContent())->not->toContain('ID-TOP-SECRET-9988');
    } finally {
        $migration = require __DIR__.'/../../database/migrations/create_form_field_access_logs_table.php.stub';
        $migration->up();
    }

    // Rate limit 429 on reveal bucket.
    RateLimiter::for('form-builder.reveal', static fn (): Limit => Limit::perMinute(1)->by('reveal-rate-test'));
    $this->actingAs($viewer)->withHeaders($headers)
        ->postJson('/_form-builder/privacy-reveal-test/fields/internal_code/reveal', [
            'maskToken' => $idField['masked']['maskToken'] ?? '',
        ])
        ->assertOk();

    $this->actingAs($viewer)->withHeaders($headers)
        ->postJson('/_form-builder/privacy-reveal-test/fields/internal_code/reveal', [
            'maskToken' => $idField['masked']['maskToken'] ?? '',
        ])
        ->assertStatus(429)
        ->assertJsonPath('error', 'rate_limited')
        ->assertHeader('Retry-After');
});

it('enforces append-only FormFieldAccessLog outside PrivacyMaintenance and hides own reason and ip_hash in admin API', function (): void {
    configureHeaderTenantResolver();
    config()->set('form-builder.admin.enabled', true);
    config()->set('form-builder.privacy.access_log.show_reason_to_auditors', true);

    $viewer = createPrivacyTestUser('viewer-log@example.test');
    $auditor = createPrivacyTestUser('auditor-log@example.test');

    $log = FormFieldAccessLog::query()->create([
        'tenant_id' => 'tenant-a',
        'form_key' => 'privacy-reveal-test',
        'field_path' => 'conditional_code',
        'pii_categories' => ['health'],
        'action' => 'reveal',
        'record_count' => 1,
        'viewer_type' => $viewer::class,
        'viewer_id' => (string) $viewer->id,
        'reason' => 'Sensitive audit reason text',
        'ip_hash' => hash('sha256', 'secret-ip'),
    ]);

    expect(static function () use ($log): void {
        $log->reason = 'tampered';
        $log->save();
    })->toThrow(LogicException::class);

    expect(static fn () => $log->delete())->toThrow(LogicException::class);

    PrivacyMaintenance::run(static function () use ($log): void {
        $log->reason = 'Updated under maintenance';
        $log->save();
    });

    // Gate closed again immediately after PrivacyMaintenance::run().
    expect(static fn () => $log->delete())->toThrow(LogicException::class);

    Gate::define('form-builder.privacy.audit', static fn (): bool => true);
    $restoreRoutes = mountPrivacyAdminRoutes(app('router'));
    try {
        // Viewer sees their own entry with reason hidden and ip_hash omitted.
        $own = $this->actingAs($viewer)->withHeader('X-Tenant-ID', 'tenant-a')
            ->getJson('/form-builder/admin/privacy/access-logs');
        $own->assertOk()
            ->assertJsonPath('data.0.reason', null)
            ->assertJsonMissingPath('data.0.ip_hash');

        // Different auditor sees reason, still without ip_hash.
        $other = $this->actingAs($auditor)->withHeader('X-Tenant-ID', 'tenant-a')
            ->getJson('/form-builder/admin/privacy/access-logs');
        $other->assertOk()
            ->assertJsonPath('data.0.reason', 'Updated under maintenance')
            ->assertJsonMissingPath('data.0.ip_hash');

        // Other tenant sees zero rows.
        $tenantB = $this->actingAs($auditor)->withHeader('X-Tenant-ID', 'tenant-b')
            ->getJson('/form-builder/admin/privacy/access-logs');
        $tenantB->assertOk()->assertJsonPath('meta.total', 0);
    } finally {
        $restoreRoutes();
    }
});

it('gates admin /privacy/* routes behind admin.enabled, Gate abilities, tenant isolation, and no context token', function (): void {
    // Default config has admin.enabled = false -> 404.
    expect(config('form-builder.admin.enabled'))->toBeFalse();
    $this->getJson('/form-builder/admin/privacy/holds')->assertNotFound();
    $this->getJson('/form-builder/admin/privacy/requests')->assertNotFound();
    $this->getJson('/form-builder/admin/privacy/retention/runs')->assertNotFound();
    $this->getJson('/form-builder/admin/privacy/access-logs')->assertNotFound();

    configureHeaderTenantResolver();
    config()->set('form-builder.admin.enabled', true);
    config()->set('form-builder.privacy.retention.enabled', false);

    $admin = createPrivacyTestUser('admin-privacy@example.test');
    $restoreRoutes = mountPrivacyAdminRoutes(app('router'));
    try {
        // Missing Gate ability returns 403 missing_ability.
        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
            ->getJson('/form-builder/admin/privacy/holds')
            ->assertForbidden()
            ->assertJsonPath('code', 'missing_ability');

        Gate::define('form-builder.privacy.view', static fn (): bool => true);
        Gate::define('form-builder.privacy.holds', static fn (): bool => true);
        Gate::define('form-builder.privacy.retention', static fn (): bool => true);

        // Succeeds with NO X-Form-Context-Token header.
        $createdHold = $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson('/form-builder/admin/privacy/holds', [
                'scope_type' => 'form',
                'scope_ref' => 'privacy-indexed-submission',
                'reason' => 'Active subpoena',
            ]);
        $createdHold->assertCreated();
        $holdId = (string) $createdHold->json('data.id');

        // Tenant B cannot release tenant A's hold.
        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-b')
            ->postJson("/form-builder/admin/privacy/holds/{$holdId}/release")
            ->assertNotFound();

        // Tenant A releases once, second release returns 409 already_released.
        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson("/form-builder/admin/privacy/holds/{$holdId}/release", ['note' => 'Done'])
            ->assertOk();

        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson("/form-builder/admin/privacy/holds/{$holdId}/release")
            ->assertStatus(409)
            ->assertJsonPath('code', 'already_released');

        // Retention execute returns 422 retention_disabled when disabled, 409 retention_running when locked.
        $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
            ->postJson('/form-builder/admin/privacy/retention/execute')
            ->assertStatus(422)
            ->assertJsonPath('code', 'retention_disabled');

        config()->set('form-builder.privacy.retention.enabled', true);
        $lock = Cache::store()->lock(RetentionRunner::LOCK_KEY, 60);
        expect($lock->get())->toBeTrue();
        try {
            $this->actingAs($admin)->withHeader('X-Tenant-ID', 'tenant-a')
                ->postJson('/form-builder/admin/privacy/retention/execute')
                ->assertStatus(409)
                ->assertJsonPath('code', 'retention_running');
        } finally {
            $lock->release();
        }
    } finally {
        $restoreRoutes();
    }
});

it('keeps zero PII and zero plaintext across all E06 event toArray() payloads', function (): void {
    $secretEmail = 'event-leak-check@example.test';
    $secretSsn = 'SSN-EVENT-776655';
    $secretReason = 'ULTRA-SECRET-REASON-TEXT';
    $secretIp = '198.51.100.77';

    $run = new FormRetentionRun;
    $run->id = (string) Str::ulid();
    $run->tenant_id = 'tenant-e';
    $run->dry_run = false;
    $run->status = 'completed';
    $run->triggered_by = 'cli';
    $run->started_at = CarbonImmutable::now('UTC');
    $run->finished_at = CarbonImmutable::now('UTC');
    $run->totals = ['form_submissions' => ['deleted' => 1, 'anonymised' => 0, 'fields_purged' => 0, 'skipped_hold' => 0, 'file_errors' => 0]];

    $hold = new FormLegalHold;
    $hold->id = (string) Str::ulid();
    $hold->tenant_id = 'tenant-e';
    $hold->scope_type = 'subject';
    $hold->scope_ref = null;
    $hold->reason = $secretReason;
    $hold->placed_at = CarbonImmutable::now('UTC');
    $hold->released_at = CarbonImmutable::now('UTC');

    $dsrRequest = new FormDsrRequest;
    $dsrRequest->id = (string) Str::ulid();
    $dsrRequest->tenant_id = 'tenant-e';
    $dsrRequest->type = DsrType::Erasure;
    $dsrRequest->status = DsrStatus::Completed;
    $dsrRequest->subject_identifiers = ['identifiers' => [['type' => 'email', 'value' => $secretEmail]]];
    $dsrRequest->verification_method = VerificationMethod::EmailLink;
    $dsrRequest->verification_note = $secretReason;
    $dsrRequest->rejection_reason = $secretReason;
    $dsrRequest->received_at = CarbonImmutable::now('UTC');
    $dsrRequest->verified_at = CarbonImmutable::now('UTC');
    $dsrRequest->dry_run_at = CarbonImmutable::now('UTC');
    $dsrRequest->due_at = CarbonImmutable::now('UTC')->addDays(30);
    $dsrRequest->completed_at = CarbonImmutable::now('UTC');

    $accessLog = new FormFieldAccessLog;
    $accessLog->id = (string) Str::ulid();
    $accessLog->tenant_id = 'tenant-e';
    $accessLog->form_key = 'privacy-reveal-test';
    $accessLog->field_path = 'internal_code';
    $accessLog->action = 'reveal';
    $accessLog->pii_categories = ['government_id'];
    $accessLog->reason = $secretReason;
    $accessLog->ip_hash = hash('sha256', $secretIp);

    $events = [
        new RetentionRunStarted($run),
        new RetentionRunCompleted($run),
        new RecordsPurged('form_submissions', 'privacy-reveal-test', 'delete', 1, ['01ABC'], 'tenant-e'),
        new LegalHoldPlaced($hold),
        new LegalHoldReleased($hold),
        new DataSubjectRequestCreated($dsrRequest),
        new DataSubjectRequestVerified($dsrRequest),
        new DataSubjectRequestPlanned($dsrRequest, hash('sha256', 'plan')),
        new DataSubjectRequestCompleted($dsrRequest),
        new DataSubjectRequestRejected($dsrRequest),
        new DataSubjectRequestOverdue($dsrRequest),
        new SubjectDataErased($dsrRequest->id, ['form_submissions' => ['deleted' => 1]], ['01ABC'], 0, 'tenant-e'),
        new SubjectDataExported($dsrRequest->id, ['form_submissions' => 1], 'tenant-e'),
        new SensitiveDataExported('privacy-reveal-test', ['internal_code'], 1, 'export', TestUser::class, '1', 'tenant-e'),
        new FieldValueRevealed($accessLog),
        new FieldRevealDenied('privacy-reveal-test', 'internal_code', 'ability', TestUser::class, '1', 'tenant-e'),
    ];

    foreach ($events as $event) {
        $json = json_encode($event->toArray(), JSON_THROW_ON_ERROR);
        expect($json)->not->toContain($secretEmail)
            ->and($json)->not->toContain($secretSsn)
            ->and($json)->not->toContain($secretReason)
            ->and($json)->not->toContain($secretIp)
            ->and($json)->not->toContain(hash('sha256', $secretIp));
    }
});
