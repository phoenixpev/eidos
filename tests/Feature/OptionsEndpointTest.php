<?php

declare(strict_types=1);

use Eidos\Forms\Tests\Fixtures\Forms\RemoteOptionsForm;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Validation\ValidationException;

function optionsRequestFor(TestUser $user): Request
{
    $request = Request::create('/remote-options', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_opts_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

it('blocks unlisted and canSee(false) fields with 403 forbidden_provider', function (): void {
    $user = TestUser::query()->create(['name' => 'Opts User', 'email' => 'opts@test.local']);
    $token = RemoteOptionsForm::make()->toInertiaProps(optionsRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/remote-options/fields/unlisted_field/options')
        ->assertForbidden()
        ->assertJsonPath('error', 'forbidden_provider');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/remote-options/fields/hidden_provider/options')
        ->assertForbidden()
        ->assertJsonPath('error', 'forbidden_provider');
});

it('supports search, pagination, dependencies, and resolveSelected pinning', function (): void {
    $user = TestUser::query()->create(['name' => 'Search User', 'email' => 'search@test.local']);
    $token = RemoteOptionsForm::make()->toInertiaProps(optionsRequestFor($user))['contextToken'];

    // Page 1 of US regions (4 total, perPage 2) with pinned selected item from another page/search.
    $page1 = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/remote-options/fields/region_id/options', [
            'dependencies' => ['country_id' => 'US'],
            'perPage' => 2,
            'page' => 1,
            'selected' => ['WA'],
        ])
        ->assertOk()
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.has_more', true)
        ->assertJsonPath('meta.total', 4)
        ->assertJsonPath('selected.0.value', 'WA')
        ->assertJsonPath('selected.0.label', 'Washington');

    expect($page1->json('data'))->toHaveCount(2);
    expect($page1->json('data.0.value'))->toBe('CA');

    // Page 2 finishes pagination.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/remote-options/fields/region_id/options', [
            'dependencies' => ['country_id' => 'US'],
            'perPage' => 2,
            'page' => 2,
        ])
        ->assertOk()
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('meta.has_more', false)
        ->assertJsonPath('data.0.value', 'TX');

    // Search filters results while keeping selected pinned.
    $searched = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/remote-options/fields/region_id/options', [
            'dependencies' => ['country_id' => 'US'],
            'search' => 'york',
            'selected' => ['CA'],
        ])
        ->assertOk();

    expect($searched->json('data'))->toHaveCount(1);
    expect($searched->json('data.0.value'))->toBe('NY');
    expect($searched->json('selected.0.value'))->toBe('CA');
});

it('matches index-stripped repeater field paths like assignments.0.assignee_id', function (): void {
    $member = TestUser::query()->create(['name' => 'Member', 'email' => 'rep-opt-m@test.local', 'role' => 'user']);
    $admin = TestUser::query()->create(['name' => 'Admin', 'email' => 'rep-opt-a@test.local', 'role' => 'admin']);

    $memberToken = RemoteOptionsForm::make()->toInertiaProps(optionsRequestFor($member))['contextToken'];
    $memberResp = $this->actingAs($member)
        ->withHeader('X-Form-Context-Token', $memberToken)
        ->postJson('/_form-builder/remote-options/fields/assignments.0.assignee_id/options', [
            'search' => 'admin',
        ])
        ->assertOk();
    expect($memberResp->json('data'))->toBe([]);

    $adminToken = RemoteOptionsForm::make()->toInertiaProps(optionsRequestFor($admin))['contextToken'];
    $adminResp = $this->actingAs($admin)
        ->withHeader('X-Form-Context-Token', $adminToken)
        ->postJson('/_form-builder/remote-options/fields/assignments.2.assignee_id/options', [
            'search' => 'admin',
        ])
        ->assertOk();
    expect($adminResp->json('data.0.value'))->toBe('u_admin');
});

it('validates query parameter bounds with 422 on options endpoint', function (): void {
    $user = TestUser::query()->create(['name' => 'Bad Query', 'email' => 'badq@test.local']);
    $token = RemoteOptionsForm::make()->toInertiaProps(optionsRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/remote-options/fields/region_id/options', [
            'page' => 0,
            'perPage' => 500,
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['page', 'perPage']]);
});

it('rejects tampered remote option values on submit via validateValues()', function (): void {
    $user = TestUser::query()->create(['name' => 'Tamper Opt', 'email' => 'tamper@test.local']);
    $token = RemoteOptionsForm::make()->toInertiaProps(optionsRequestFor($user))['contextToken'];

    // LDN belongs to GB, not US!
    $tamperedReq = Request::create('/remote-options', 'POST', [
        'country_id' => 'US',
        'region_id' => 'LDN',
    ]);
    $tamperedReq->headers->set('X-Form-Context-Token', $token);
    $tamperedReq->setUserResolver(static fn (): TestUser => $user);

    try {
        RemoteOptionsForm::make()->submit($tamperedReq);
        $this->fail('Expected ValidationException for tampered remote option.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('region_id');
    }

    // Valid dependency pair succeeds.
    $validReq = Request::create('/remote-options', 'POST', [
        'country_id' => 'US',
        'region_id' => 'CA',
    ]);
    $validReq->headers->set('X-Form-Context-Token', $token);
    $validReq->setUserResolver(static fn (): TestUser => $user);

    $result = RemoteOptionsForm::make()->submit($validReq);
    expect($result['region_id'])->toBe('CA');
});
