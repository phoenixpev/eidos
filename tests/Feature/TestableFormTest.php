<?php

declare(strict_types=1);

use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Autosave\AutosavePayload;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Tests\Fixtures\Forms\AuthScopedForm;
use Eidos\Forms\Tests\Fixtures\Forms\EloquentProjectForm;
use Eidos\Forms\Tests\Fixtures\Forms\OnboardingWizardForm;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;

it('tests field visibility, readonly state, remote options, step validation, and full submission via TestableForm', function (): void {
    $user = TestUser::query()->create(['name' => 'Test User', 'email' => 'tester@test.local', 'role' => 'user']);

    OnboardingWizardForm::test()
        ->actingAs($user)
        ->fill(['account_type' => 'personal', 'country_id' => 'US'])
        ->assertFieldVisible('email')
        ->assertFieldHidden('region_id')
        ->assertFieldHidden('company_name')
        ->fill(['account_type' => 'business'])
        ->assertFieldVisible('region_id')
        ->assertFieldVisible('company_name')
        ->assertFieldOptionsAvailable('region_id', ['CA', 'California'])
        ->fill(['email' => 'bad-email'])
        ->validateStep('account')
        ->assertHasErrors(['email'])
        ->assertHasNoErrors(['company_name', 'items'])
        ->fill([
            'email' => 'founder@acme.test',
            'region_id' => 'CA',
            'company_name' => 'Acme Inc',
            'items' => [
                ['name' => 'Seat', 'qty' => 2],
                ['name' => 'Addon', 'qty' => 1],
            ],
        ])
        ->validateStep('account')
        ->assertHasNoErrors()
        ->submit()
        ->assertSuccessful();
});

it('asserts readonly fields and bound records via FormBuilder::test()->forRecord()', function (): void {
    $member = TestUser::query()->create(['name' => 'RO Member', 'email' => 'ro-member@test.local', 'role' => 'user']);
    $project = Project::query()->create(['title' => 'Locked', 'internal_code' => 'XYZ-9']);

    FormBuilder::test(AuthScopedForm::class)
        ->actingAs($member)
        ->forRecord($project)
        ->assertFieldVisible('title')
        ->assertFieldHidden('secret_notes')
        ->assertFieldReadonly('internal_code');
});

it('loads a draft via withDraft() and verifies assertDraftCleared() and assertAutosaveCleared() after submit', function (): void {
    $user = TestUser::query()->create(['name' => 'Draft Tester', 'email' => 'draft-tester@test.local']);
    $ownerKey = 'user:'.$user->id;

    $draft = app(DraftManager::class)->driver('database')->save(
        new DraftKey('onboarding-wizard', $ownerKey),
        new DraftPayload([
            'email' => 'from-draft@acme.test',
            'account_type' => 'personal',
            'items' => [
                ['name' => 'One', 'qty' => 1],
                ['name' => 'Two', 'qty' => 2],
            ],
        ], version: 1),
    );

    app(AutosaveManager::class)->driver('database')->save(
        new AutosaveKey('onboarding-wizard', $ownerKey),
        new AutosavePayload(['email' => 'autosaved@acme.test'], version: 1),
    );

    OnboardingWizardForm::test()
        ->actingAs($user)
        ->withDraft($draft->id)
        ->submit()
        ->assertSuccessful()
        ->assertDraftCleared()
        ->assertAutosaveCleared();

    // Ensure EloquentProjectForm can also submit cleanly via TestableForm forRecord.
    $project = Project::query()->create(['title' => 'Before'])->refresh();
    EloquentProjectForm::test()
        ->actingAs($user)
        ->forRecord($project)
        ->fill(['title' => 'After'])
        ->submit()
        ->assertSuccessful();

    expect($project->fresh()?->title)->toBe('After');
});

it('does not treat a 409 optimistic lock conflict JsonResponse as successful in TestableForm', function (): void {
    $user = TestUser::query()->create(['name' => 'Conflict Tester', 'email' => 'conflict-tester@test.local']);
    $project = Project::query()->create(['title' => 'Before'])->refresh();

    $testable = EloquentProjectForm::test()
        ->actingAs($user)
        ->forRecord($project)
        ->fill(['title' => 'Stale Update']);

    // Force schema capture, then simulate a concurrent DB update.
    $testable->schema();
    DB::table('projects')
        ->where('id', $project->id)
        ->update(['title' => 'Concurrent Edit', 'version' => 2]);

    $testable->submit();

    expect($testable->errors())->toBe([]);
    expect($testable->response())->toBeInstanceOf(JsonResponse::class);
    expect($testable->response()->getStatusCode())->toBe(409);

    expect(fn () => $testable->assertSuccessful())
        ->toThrow(AssertionFailedError::class);
});
