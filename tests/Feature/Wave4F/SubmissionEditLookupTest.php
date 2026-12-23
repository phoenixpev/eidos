<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Events\Submissions\SubmissionLinkRequested;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Controllers\Submissions\SubmissionLookupController;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class W4FLookupEnabledForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-lookup-enabled';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__w4f-lookup-enabled', 'POST')
            ->storeSubmissions(true, referencePrefix: 'W4LK')
            ->submissionLookup(true);
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FLookupDisabledForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-lookup-disabled';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__w4f-lookup-disabled', 'POST')
            ->submissionLookup(false);
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FEditableRepeaterForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-editable-repeater';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__w4f-editable-repeater', 'POST')
            ->storeSubmissions(true, referencePrefix: 'W4ED');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            Repeater::make('items')->schema([
                TextInput::make('label')->label('Item Label')->required(),
                Toggle::make('approved')->label('Approved')->canEdit(false),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FEditableFileUploadForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-editable-file-upload';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__w4f-editable-file-upload', 'POST')
            ->storeSubmissions(true, referencePrefix: 'W4EF');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            FileUpload::make('attachment')->label('Attachment'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FEditableExcludedFieldsForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-editable-excluded';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__w4f-editable-excluded', 'POST')
            ->storeSubmissions(true, referencePrefix: 'W4EX');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            PasswordInput::make('api_password')->label('API Password'),
            TextInput::make('transient_code')->label('Transient Code')->excludeFromSubmissionStore(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FEditableBlockBuilderForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-editable-blocks';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__w4f-editable-blocks', 'POST')
            ->storeSubmissions(true, referencePrefix: 'W4BB');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            BlockBuilder::make('sections')->blocks([
                Block::make('internal')->canSee(false)->schema([
                    TextInput::make('note')->label('Internal Note'),
                ]),
                Block::make('public')->schema([
                    TextInput::make('body')->label('Public Body'),
                ]),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

beforeEach(function (): void {
    if (! Schema::hasTable('form_submission_transitions')) {
        $migration = require __DIR__.'/../../../database/migrations/create_form_submission_transitions_table.php.stub';
        $migration->up();
    }
    Cache::flush();
    config()->set('form-builder.submissions.lookup.enabled', true);
    config()->set('form-builder.submissions.lookup.min_response_ms', 0);
    config()->set('form-builder.submissions.lookup.rate_limit_reference', '3,60');
    FormBuilder::register(W4FLookupEnabledForm::class);
    FormBuilder::register(W4FLookupDisabledForm::class);
    FormBuilder::register(W4FEditableRepeaterForm::class);
    FormBuilder::register(W4FEditableFileUploadForm::class);
    FormBuilder::register(W4FEditableExcludedFieldsForm::class);
    FormBuilder::register(W4FEditableBlockBuilderForm::class);
});

it('registers lookup routes before whereUlid submission routes so lookup is never shadowed', function (): void {
    $routes = Route::getRoutes();

    $getLookup = $routes->match(Request::create('/_form-builder/w4f-lookup-enabled/submissions/lookup', 'GET'));
    $postLookup = $routes->match(Request::create('/_form-builder/w4f-lookup-enabled/submissions/lookup', 'POST'));

    expect($getLookup->getName())->toBe('form-builder.submissions.lookup.create')
        ->and($postLookup->getName())->toBe('form-builder.submissions.lookup.store');

    $ulid = (string) Str::ulid();
    $getView = $routes->match(Request::create("/_form-builder/w4f-lookup-enabled/submissions/{$ulid}", 'GET'));
    expect($getView->getName())->toBe('form-builder.submissions.view');

    // Non-ULID segments must not match submissions.view.
    $this->getJson('/_form-builder/w4f-lookup-enabled/submissions/not-a-ulid')
        ->assertNotFound();
});

it('serves lookup create endpoint only when enabled and rejects unauthorized submission views', function (): void {
    $response = $this->getJson('/_form-builder/w4f-lookup-enabled/submissions/lookup');

    $response->assertOk()
        ->assertJsonStructure(['formKey', 'contextToken'])
        ->assertJsonPath('formKey', 'w4f-lookup-enabled');
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');

    $this->getJson('/_form-builder/w4f-lookup-disabled/submissions/lookup')
        ->assertNotFound()
        ->assertJsonPath('code', FormErrorCode::FormNotFound->value);

    $this->getJson('/_form-builder/non-existent-form/submissions/lookup')
        ->assertNotFound()
        ->assertJsonPath('code', FormErrorCode::FormNotFound->value);

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4LK-VIEW01',
        'form_key' => 'w4f-lookup-enabled',
        'form_class' => W4FLookupEnabledForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('c', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'submitted_at' => CarbonImmutable::now('UTC'),
    ]);

    $this->getJson("/_form-builder/w4f-lookup-enabled/submissions/{$submission->id}")
        ->assertForbidden()
        ->assertJsonPath('code', FormErrorCode::EditLinkInvalid->value);
});

it('returns identical 202 anti-oracle responses for matching, non-matching, and disabled lookup submissions', function (): void {
    Event::fake([SubmissionLinkRequested::class]);

    $blindKey = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);
    $email = 'guest@example.test';
    $emailHash = hash_hmac('sha256', 'type:guest_email:'.strtolower($email), $blindKey);

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4LK-MATCH1',
        'form_key' => 'w4f-lookup-enabled',
        'form_class' => W4FLookupEnabledForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('d', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'guest_email' => $email,
        'guest_email_hash' => $emailHash,
        'submitted_at' => CarbonImmutable::now('UTC'),
    ]);

    $expectedBody = ['message' => SubmissionLookupController::DEFAULT_RESPONSE_MESSAGE];

    // Matching lookup dispatches event (normalizes case/whitespace on reference + email).
    $this->postJson('/_form-builder/w4f-lookup-enabled/submissions/lookup', [
        'reference' => '  w4lk-match1 ',
        'email' => 'GUEST@example.test',
    ])
        ->assertStatus(202)
        ->assertExactJson($expectedBody);

    Event::assertDispatched(
        SubmissionLinkRequested::class,
        static fn (SubmissionLinkRequested $event): bool => $event->submission->id === $submission->id,
    );

    // Wrong email returns identical 202 and does NOT dispatch.
    $this->postJson('/_form-builder/w4f-lookup-enabled/submissions/lookup', [
        'reference' => 'W4LK-MATCH1',
        'email' => 'wrong@example.test',
    ])
        ->assertStatus(202)
        ->assertExactJson($expectedBody);

    // Unknown reference returns identical 202.
    $this->postJson('/_form-builder/w4f-lookup-enabled/submissions/lookup', [
        'reference' => 'W4LK-MISSING',
        'email' => $email,
    ])
        ->assertStatus(202)
        ->assertExactJson($expectedBody);

    // Disabled form returns identical 202.
    $this->postJson('/_form-builder/w4f-lookup-disabled/submissions/lookup', [
        'reference' => 'W4LK-MATCH1',
        'email' => $email,
    ])
        ->assertStatus(202)
        ->assertExactJson($expectedBody);

    Event::assertDispatched(SubmissionLinkRequested::class, 1);

    // Invalid input still returns 422 validation_failed.
    $this->postJson('/_form-builder/w4f-lookup-enabled/submissions/lookup', [
        'reference' => '',
        'email' => 'not-an-email',
    ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::ValidationFailed->value);
});

it('silently suppresses lookup emails past the per-reference rate limit while still returning 202', function (): void {
    Event::fake([SubmissionLinkRequested::class]);
    config()->set('form-builder.submissions.lookup.rate_limit_reference', '2,60');

    $blindKey = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);
    $email = 'capped@example.test';
    $emailHash = hash_hmac('sha256', 'type:guest_email:'.strtolower($email), $blindKey);

    FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4LK-CAP01',
        'form_key' => 'w4f-lookup-enabled',
        'form_class' => W4FLookupEnabledForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('e', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'guest_email' => $email,
        'guest_email_hash' => $emailHash,
        'submitted_at' => CarbonImmutable::now('UTC'),
    ]);

    for ($i = 0; $i < 3; $i++) {
        $this->postJson('/_form-builder/w4f-lookup-enabled/submissions/lookup', [
            'reference' => 'W4LK-CAP01',
            'email' => $email,
        ])->assertStatus(202);
    }

    Event::assertDispatched(SubmissionLinkRequested::class, 2);
});

it('returns 404 on lookup create and anti-oracle 202 without dispatching when submissions.lookup.enabled is false', function (): void {
    Event::fake([SubmissionLinkRequested::class]);
    config()->set('form-builder.submissions.lookup.enabled', false);

    $blindKey = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);
    $email = 'killswitch@example.test';
    $emailHash = hash_hmac('sha256', 'type:guest_email:'.strtolower($email), $blindKey);

    FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4LK-OFF01',
        'form_key' => 'w4f-lookup-enabled',
        'form_class' => W4FLookupEnabledForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('f', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'guest_email' => $email,
        'guest_email_hash' => $emailHash,
        'submitted_at' => CarbonImmutable::now('UTC'),
    ]);

    $this->getJson('/_form-builder/w4f-lookup-enabled/submissions/lookup')
        ->assertNotFound()
        ->assertJsonPath('code', FormErrorCode::FormNotFound->value);

    $this->postJson('/_form-builder/w4f-lookup-enabled/submissions/lookup', [
        'reference' => 'W4LK-OFF01',
        'email' => $email,
    ])
        ->assertStatus(202)
        ->assertExactJson(['message' => SubmissionLookupController::DEFAULT_RESPONSE_MESSAGE]);

    Event::assertNotDispatched(SubmissionLinkRequested::class);
});

it('preserves wildcard items.*.approved canEdit(false) fields and includes details.current_lock_version on stale 409', function (): void {
    $owner = TestUser::query()->create(['name' => 'Edit Owner', 'email' => 'edit-owner@test.local']);
    $now = CarbonImmutable::now('UTC');

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4ED-0001',
        'form_key' => 'w4f-editable-repeater',
        'form_class' => W4FEditableRepeaterForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('a', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'submitter_type' => $owner->getMorphClass(),
        'submitter_id' => (string) $owner->getKey(),
        'payload' => [
            'title' => 'Original Title',
            'items' => [
                ['label' => 'Row One', 'approved' => false],
            ],
        ],
        'editable_until' => $now->addHour(),
        'edit_token_version' => 1,
        'lock_version' => 2,
        'submitted_at' => $now,
    ]);

    $token = ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FEditableRepeaterForm::class,
        formId: 'w4f-editable-repeater',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: 'user:'.$owner->id,
        idempotencyKey: 'idem-edit-sec005',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now->getTimestamp(),
        expiresAt: $now->addMinutes(30)->getTimestamp(),
        meta: ['mode' => 'submission_edit'],
        submissionId: $submission->id,
        editGrant: 1,
    ));

    // Stale lockVersion returns 409 with details.current_lock_version (ARCH-8).
    $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $token)
        ->putJson("/_form-builder/w4f-editable-repeater/submissions/{$submission->id}", [
            'lockVersion' => 1,
            'values' => [
                'title' => 'Stale Edit',
                'items' => [
                    ['label' => 'Row One', 'approved' => true],
                ],
            ],
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::OptimisticLockConflict->value)
        ->assertJsonPath('details.current_lock_version', 2);

    // Valid lockVersion updates editable fields while keeping items.*.approved=false intact (SEC-005).
    $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $token)
        ->putJson("/_form-builder/w4f-editable-repeater/submissions/{$submission->id}", [
            'lockVersion' => 2,
            'values' => [
                'title' => 'Updated Title',
                'items' => [
                    ['label' => 'Updated Row One', 'approved' => true],
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('submission.lockVersion', 3);

    $afterNested = $submission->fresh()?->getAttribute('payload');
    expect($afterNested['title'] ?? null)->toBe('Updated Title')
        ->and($afterNested['items'][0]['label'] ?? null)->toBe('Updated Row One')
        ->and($afterNested['items'][0]['approved'] ?? null)->toBeFalse();

    // Dotted wildcard key cannot bypass canEdit(false) either.
    $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $token)
        ->putJson("/_form-builder/w4f-editable-repeater/submissions/{$submission->id}", [
            'lockVersion' => 3,
            'values' => [
                'title' => 'Dotted Title',
                'items.0.approved' => true,
            ],
        ])
        ->assertOk()
        ->assertJsonPath('submission.lockVersion', 4);

    $afterDotted = $submission->fresh()?->getAttribute('payload');
    expect($afterDotted['title'] ?? null)->toBe('Dotted Title')
        ->and($afterDotted['items'][0]['approved'] ?? null)->toBeFalse();
});

it('rejects forged file metadata arrays on editable FileUpload fields with 422 without mutating submission (SEC-014)', function (): void {
    $owner = TestUser::query()->create(['name' => 'File Owner', 'email' => 'file-owner@test.local']);
    $now = CarbonImmutable::now('UTC');
    $originalPayload = ['title' => 'Initial'];

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4EF-SEC014',
        'form_key' => 'w4f-editable-file-upload',
        'form_class' => W4FEditableFileUploadForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('1', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'submitter_type' => $owner->getMorphClass(),
        'submitter_id' => (string) $owner->getKey(),
        'payload' => $originalPayload,
        'editable_until' => $now->addHour(),
        'edit_token_version' => 1,
        'lock_version' => 1,
        'submitted_at' => $now,
    ]);

    $token = ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FEditableFileUploadForm::class,
        formId: 'w4f-editable-file-upload',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: 'user:'.$owner->id,
        idempotencyKey: 'idem-edit-sec014',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: ['attachment'],
        issuedAt: $now->getTimestamp(),
        expiresAt: $now->addMinutes(30)->getTimestamp(),
        meta: ['mode' => 'submission_edit'],
        submissionId: $submission->id,
        editGrant: 1,
    ));

    $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $token)
        ->putJson("/_form-builder/w4f-editable-file-upload/submissions/{$submission->id}", [
            'lockVersion' => 1,
            'values' => [
                'title' => 'Changed',
                'attachment' => [
                    'disk' => 'local',
                    'path' => 'tenant-b/secret.png',
                ],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::ValidationFailed->value);

    $fresh = $submission->fresh();
    expect($fresh?->getAttribute('payload'))->toBe($originalPayload)
        ->and($fresh?->lock_version)->toBe(1);
});

it('does not persist PasswordInput or excludeFromSubmissionStore field values into submission payload on edit (SEC-016)', function (): void {
    $owner = TestUser::query()->create(['name' => 'Excluded Owner', 'email' => 'excluded-owner@test.local']);
    $now = CarbonImmutable::now('UTC');

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4EX-SEC016',
        'form_key' => 'w4f-editable-excluded',
        'form_class' => W4FEditableExcludedFieldsForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('2', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'submitter_type' => $owner->getMorphClass(),
        'submitter_id' => (string) $owner->getKey(),
        'payload' => ['title' => 'Before'],
        'editable_until' => $now->addHour(),
        'edit_token_version' => 1,
        'lock_version' => 1,
        'submitted_at' => $now,
    ]);

    $token = ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FEditableExcludedFieldsForm::class,
        formId: 'w4f-editable-excluded',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: 'user:'.$owner->id,
        idempotencyKey: 'idem-edit-sec016',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now->getTimestamp(),
        expiresAt: $now->addMinutes(30)->getTimestamp(),
        meta: ['mode' => 'submission_edit'],
        submissionId: $submission->id,
        editGrant: 1,
    ));

    $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $token)
        ->putJson("/_form-builder/w4f-editable-excluded/submissions/{$submission->id}", [
            'lockVersion' => 1,
            'values' => [
                'title' => 'After',
                'api_password' => 'super-secret-pw',
                'transient_code' => 'ephemeral-123',
            ],
        ])
        ->assertOk()
        ->assertJsonPath('submission.lockVersion', 2);

    /** @var array<string, mixed> $after */
    $after = $submission->fresh()?->getAttribute('payload') ?? [];
    expect($after['title'] ?? null)->toBe('After')
        ->and(array_key_exists('api_password', $after))->toBeFalse()
        ->and(array_key_exists('transient_code', $after))->toBeFalse();
});

it('preserves hidden canSee(false) BlockBuilder rows verbatim when a visible block is submitted at the same index 0 (SEC-017)', function (): void {
    $owner = TestUser::query()->create(['name' => 'Block Owner', 'email' => 'block-owner@test.local']);
    $now = CarbonImmutable::now('UTC');
    $hiddenRow = ['type' => 'internal', 'data' => ['note' => 'Hidden reviewer note']];

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4BB-SEC017',
        'form_key' => 'w4f-editable-blocks',
        'form_class' => W4FEditableBlockBuilderForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('3', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'submitter_type' => $owner->getMorphClass(),
        'submitter_id' => (string) $owner->getKey(),
        'payload' => [
            'title' => 'Original',
            'sections' => [
                $hiddenRow,
                ['type' => 'public', 'data' => ['body' => 'Old public copy']],
            ],
        ],
        'editable_until' => $now->addHour(),
        'edit_token_version' => 1,
        'lock_version' => 1,
        'submitted_at' => $now,
    ]);

    $token = ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: 'form',
        formClass: W4FEditableBlockBuilderForm::class,
        formId: 'w4f-editable-blocks',
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: null,
        ownerKey: 'user:'.$owner->id,
        idempotencyKey: 'idem-edit-sec017',
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now->getTimestamp(),
        expiresAt: $now->addMinutes(30)->getTimestamp(),
        meta: ['mode' => 'submission_edit'],
        submissionId: $submission->id,
        editGrant: 1,
    ));

    $updatedVisibleRow = ['type' => 'public', 'data' => ['body' => 'New public copy']];

    $this->actingAs($owner)
        ->withHeader('X-Form-Context-Token', $token)
        ->putJson("/_form-builder/w4f-editable-blocks/submissions/{$submission->id}", [
            'lockVersion' => 1,
            'values' => [
                'title' => 'Edited',
                'sections' => [
                    $updatedVisibleRow,
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('submission.lockVersion', 2);

    /** @var array<string, mixed> $after */
    $after = $submission->fresh()?->getAttribute('payload') ?? [];
    expect($after['title'] ?? null)->toBe('Edited')
        ->and($after['sections'] ?? [])->toHaveCount(2)
        ->toContain($hiddenRow, $updatedVisibleRow);
});
