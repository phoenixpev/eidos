<?php

declare(strict_types=1);

use Eidos\Forms\Tests\Fixtures\Forms\HandlesSubmissionController;
use Eidos\Forms\Tests\Fixtures\Forms\OnboardingWizardForm;
use Eidos\Forms\Tests\Fixtures\Forms\OptionalTextForm;
use Eidos\Forms\Tests\Fixtures\Forms\RemoteOptionsForm;
use Eidos\Forms\Tests\Fixtures\Forms\SecondaryValidationForm;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;

function precognitionRequestFor(TestUser $user, string $id = 'sess_prec'): Request
{
    $request = Request::create('/onboarding', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), $id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

it('returns 204 Precognition-Success with Vary and echoed sanitized X-Inertia-Error-Bag on valid input without calling handle()', function (): void {
    $user = TestUser::query()->create(['name' => 'Prec User', 'email' => 'prec@test.local']);
    $form = OnboardingWizardForm::make();
    $token = $form->toInertiaProps(precognitionRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'email',
            'X-Form-Context-Token' => $token,
            'X-Inertia-Error-Bag' => 'onboarding-wizard',
        ])
        ->postJson('/_form-builder/onboarding-wizard/validate', [
            'email' => 'valid@example.test',
            'account_type' => 'personal',
            // Invalid fields outside Precognition-Validate-Only must be ignored.
            'items' => [],
        ])
        ->assertNoContent()
        ->assertHeader('Precognition', 'true')
        ->assertHeader('Precognition-Success', 'true')
        ->assertHeader('Vary', 'Precognition')
        ->assertHeader('X-Inertia-Error-Bag', 'onboarding-wizard');

    expect($form->handleCalls)->toBe(0);
});

it('returns flat 422 JSON error map with sanitized X-Inertia-Error-Bag on invalid Precognition request', function (): void {
    $user = TestUser::query()->create(['name' => 'Prec Invalid', 'email' => 'prec-inv@test.local']);
    $token = OnboardingWizardForm::make()->toInertiaProps(precognitionRequestFor($user))['contextToken'];

    $dirtyBag = 'onboarding_bag<script>alert(1)</script>'.str_repeat('x', 150);
    $expectedBag = substr('onboarding_bagscriptalert1script'.str_repeat('x', 150), 0, 120);

    $response = $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'email',
            'X-Form-Context-Token' => $token,
            'X-Inertia-Error-Bag' => $dirtyBag,
        ])
        ->postJson('/_form-builder/onboarding-wizard/validate', [
            'email' => 'not-an-email',
            'account_type' => 'personal',
        ])
        ->assertStatus(422)
        ->assertHeader('Precognition', 'true')
        ->assertHeader('Vary', 'Precognition')
        ->assertHeader('X-Inertia-Error-Bag', $expectedBag)
        ->assertJsonStructure(['message', 'errors' => ['email']]);

    expect($response->json('errors'))->toBeArray();
    expect($response->json('errors.email'))->toBeArray()->not->toBeEmpty();
    expect($response->json('errors'))->not->toHaveKey('items');
    $response->assertHeaderMissing('Precognition-Success');
});

it('retains composite container errors and descendant items.* errors when Precognition-Validate-Only targets repeater container', function (): void {
    $user = TestUser::query()->create(['name' => 'Prec Comp', 'email' => 'prec-comp@test.local']);
    $token = OnboardingWizardForm::make()->toInertiaProps(precognitionRequestFor($user))['contextToken'];

    $response = $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'items',
            'X-Form-Context-Token' => $token,
            'X-Inertia-Error-Bag' => 'onboarding-wizard',
        ])
        ->postJson('/_form-builder/onboarding-wizard/validate', [
            'email' => 'bad-email', // outside validate-only
            'account_type' => 'business',
            'company_name' => '', // outside validate-only
            'items' => [
                ['name' => '', 'qty' => 0],
            ],
        ])
        ->assertStatus(422)
        ->assertHeader('Precognition', 'true')
        ->assertHeader('Vary', 'Precognition');

    $errors = $response->json('errors');
    expect($errors)->toHaveKey('items');
    expect($errors)->toHaveKey('items.0.name');
    expect($errors)->toHaveKey('items.0.qty');
    expect($errors)->not->toHaveKey('email');
    expect($errors)->not->toHaveKey('company_name');
});

it('skips hidden conditional step required fields during Precognition validation', function (): void {
    $user = TestUser::query()->create(['name' => 'Prec Skip', 'email' => 'prec-skip@test.local']);
    $token = OnboardingWizardForm::make()->toInertiaProps(precognitionRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'X-Form-Context-Token' => $token,
        ])
        ->postJson('/_form-builder/onboarding-wizard/validate', [
            'email' => 'person@example.test',
            'account_type' => 'personal',
            // company step hidden -> company_name is omitted and must not fail
            'items' => [
                ['name' => 'Widget', 'qty' => 1],
                ['name' => 'Gadget', 'qty' => 2],
            ],
        ])
        ->assertNoContent()
        ->assertHeader('Precognition-Success', 'true');
});

it('isolates errorBags across two forms on the same page for both Precognition and full submit via HandlesFormSubmission', function (): void {
    Route::middleware('web')->post('/test-onboarding', [HandlesSubmissionController::class, 'storeOnboarding']);
    Route::middleware('web')->post('/test-secondary', [HandlesSubmissionController::class, 'storeSecondary']);

    $user = TestUser::query()->create(['name' => 'Dual Form', 'email' => 'dual@test.local']);
    $onboardingToken = OnboardingWizardForm::make()->toInertiaProps(precognitionRequestFor($user))['contextToken'];
    $secondaryToken = SecondaryValidationForm::make()->toInertiaProps(precognitionRequestFor($user))['contextToken'];

    // Precognition via HandlesFormSubmission trait echoes distinct error bags.
    $this->actingAs($user)
        ->postJson('/test-onboarding', ['email' => 'bad', 'account_type' => 'personal'], [
            'Precognition' => 'true',
            'X-Form-Context-Token' => $onboardingToken,
            'X-Inertia-Error-Bag' => 'onboarding-wizard',
        ])
        ->assertStatus(422)
        ->assertHeader('X-Inertia-Error-Bag', 'onboarding-wizard')
        ->assertJsonStructure(['message', 'errors' => ['email']]);

    $this->actingAs($user)
        ->postJson('/test-secondary', ['email' => 'bad', 'nickname' => 'a'], [
            'Precognition' => 'true',
            'X-Form-Context-Token' => $secondaryToken,
            'X-Inertia-Error-Bag' => 'secondary-form',
        ])
        ->assertStatus(422)
        ->assertHeader('X-Inertia-Error-Bag', 'secondary-form')
        ->assertJsonStructure(['message', 'errors' => ['email', 'nickname']]);

    // Full submit isolates errors into distinct ValidationException errorBags.
    $onboardingSubmit = Request::create('/test-onboarding', 'POST', [
        'email' => 'bad',
        'account_type' => 'personal',
        'items' => [],
    ]);
    $onboardingSubmit->headers->set('X-Form-Context-Token', $onboardingToken);
    $onboardingSubmit->setUserResolver(static fn (): TestUser => $user);

    $secondarySubmit = Request::create('/test-secondary', 'POST', [
        'email' => 'bad',
        'nickname' => 'a',
    ]);
    $secondarySubmit->headers->set('X-Form-Context-Token', $secondaryToken);
    $secondarySubmit->setUserResolver(static fn (): TestUser => $user);

    try {
        OnboardingWizardForm::make()->submit($onboardingSubmit);
        $this->fail('Expected ValidationException for onboarding form.');
    } catch (ValidationException $e) {
        expect($e->errorBag)->toBe('onboarding-wizard');
        expect($e->errors())->toHaveKeys(['email', 'items']);
    }

    try {
        SecondaryValidationForm::make()->submit($secondarySubmit);
        $this->fail('Expected ValidationException for secondary form.');
    } catch (ValidationException $e) {
        expect($e->errorBag)->toBe('secondary-form');
        expect($e->errors())->toHaveKeys(['email', 'nickname']);
    }

    // Via HTTP Inertia-style full submit, errors are isolated under session error bag keys.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $onboardingToken)
        ->from('/dual-page')
        ->post('/test-onboarding', ['email' => 'bad', 'account_type' => 'personal', 'items' => []])
        ->assertRedirect('/dual-page')
        ->assertSessionHasErrors(['email', 'items'], errorBag: 'onboarding-wizard');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $secondaryToken)
        ->from('/dual-page')
        ->post('/test-secondary', ['email' => 'bad', 'nickname' => 'a'])
        ->assertRedirect('/dual-page')
        ->assertSessionHasErrors(['email', 'nickname'], errorBag: 'secondary-form');

    $errorsBag = session('errors');
    expect($errorsBag->hasBag('onboarding-wizard'))->toBeTrue();
    expect($errorsBag->hasBag('secondary-form'))->toBeTrue();
    expect($errorsBag->getBag('onboarding-wizard')->has('nickname'))->toBeFalse();
    expect($errorsBag->getBag('secondary-form')->has('items'))->toBeFalse();
});

it('returns 204 for blank or null optional TextInput and Textarea fields during Precognition validation', function (array $payload): void {
    $user = TestUser::query()->create(['name' => 'Opt Prec', 'email' => uniqid('opt', true).'@test.local']);
    $token = OptionalTextForm::make()->toInertiaProps(precognitionRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'X-Form-Context-Token' => $token,
        ])
        ->postJson('/_form-builder/optional-text/validate', $payload)
        ->assertNoContent()
        ->assertHeader('Precognition', 'true')
        ->assertHeader('Precognition-Success', 'true');
})->with([
    'empty strings' => [['title' => 'Valid Title', 'nickname' => '', 'bio' => '']],
    'null values' => [['title' => 'Valid Title', 'nickname' => null, 'bio' => null]],
    'omitted optional keys' => [['title' => 'Valid Title']],
]);

it('still returns 422 when optional TextInput or Textarea receives a non-string value or required TextInput is blank', function (): void {
    $user = TestUser::query()->create(['name' => 'Opt Invalid', 'email' => 'opt-invalid@test.local']);
    $token = OptionalTextForm::make()->toInertiaProps(precognitionRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeaders([
            'Precognition' => 'true',
            'X-Form-Context-Token' => $token,
        ])
        ->postJson('/_form-builder/optional-text/validate', [
            'title' => '',
            'nickname' => ['not-a-string'],
            'bio' => ['also-not-a-string'],
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['title', 'nickname', 'bio']]);
});

it('reflashes session errors and flash.formBuilder across concurrent form endpoint requests', function (string $formClass, string $uri, array $headers, array $payload, int $expectedStatus): void {
    Route::middleware('web')->post('/test-flash-seed', static function () {
        $errorBag = new ViewErrorBag;
        $errorBag->put('default', new MessageBag(['email' => ['Preserved error.']]));
        session()->flash('errors', $errorBag);
        session()->flash('flash.formBuilder', [
            'formId' => 'onboarding-wizard',
            'contextToken' => 'tok_preserved',
        ]);

        return response()->noContent();
    });

    Route::middleware('web')->get('/test-flash-read', static fn () => response()->json([
        'errors' => session('errors') instanceof ViewErrorBag
            ? session('errors')->getBag('default')->get('email')
            : null,
        'formBuilder' => session('flash.formBuilder'),
    ]));

    $user = TestUser::query()->create(['name' => 'Reflash User', 'email' => uniqid('reflash', true).'@test.local']);
    $token = $formClass::make()->toInertiaProps(precognitionRequestFor($user, 'sess_reflash_'.$user->id))['contextToken'];

    // Request 1: Simulate a 302 submit flashing errors and flash.formBuilder (ages into _flash.old).
    $this->actingAs($user)->post('/test-flash-seed')->assertNoContent();

    // Request 2: Concurrent package endpoint must reflash session keys instead of letting them expire.
    $this->actingAs($user)
        ->withHeaders([...$headers, 'X-Form-Context-Token' => $token])
        ->postJson($uri, $payload)
        ->assertStatus($expectedStatus);

    // Request 3: Follow-up GET must still receive the preserved flashed keys.
    $this->actingAs($user)
        ->getJson('/test-flash-read')
        ->assertOk()
        ->assertExactJson([
            'errors' => ['Preserved error.'],
            'formBuilder' => [
                'formId' => 'onboarding-wizard',
                'contextToken' => 'tok_preserved',
            ],
        ]);
})->with([
    'validate endpoint' => [
        OnboardingWizardForm::class,
        '/_form-builder/onboarding-wizard/validate',
        ['Precognition' => 'true', 'Precognition-Validate-Only' => 'email'],
        ['email' => 'valid@example.test', 'account_type' => 'personal'],
        204,
    ],
    'options endpoint' => [
        RemoteOptionsForm::class,
        '/_form-builder/remote-options/fields/region_id/options',
        [],
        ['dependencies' => ['country_id' => 'US']],
        200,
    ],
    'autosave endpoint' => [
        OnboardingWizardForm::class,
        '/_form-builder/onboarding-wizard/autosave',
        [],
        ['values' => ['email' => 'saved@example.test']],
        200,
    ],
]);
