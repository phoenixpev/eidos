<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Events\Submissions\SubmissionLinkRequested;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Controllers\Submissions\SubmissionLookupController;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\KeyDerivation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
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

beforeEach(function (): void {
    Cache::flush();
    config()->set('form-builder.submissions.lookup.min_response_ms', 0);
    config()->set('form-builder.submissions.lookup.rate_limit_reference', '3,60');
    FormBuilder::register(W4FLookupEnabledForm::class);
    FormBuilder::register(W4FLookupDisabledForm::class);
});

it('registers lookup routes before whereUlid submission routes so lookup is never shadowed', function (): void {
    $routes = Route::getRoutes();

    $getLookup = $routes->match(Illuminate\Http\Request::create('/_form-builder/w4f-lookup-enabled/submissions/lookup', 'GET'));
    $postLookup = $routes->match(Illuminate\Http\Request::create('/_form-builder/w4f-lookup-enabled/submissions/lookup', 'POST'));

    expect($getLookup->getName())->toBe('form-builder.submissions.lookup.create')
        ->and($postLookup->getName())->toBe('form-builder.submissions.lookup.store');

    $ulid = (string) Str::ulid();
    $getView = $routes->match(Illuminate\Http\Request::create("/_form-builder/w4f-lookup-enabled/submissions/{$ulid}", 'GET'));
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
