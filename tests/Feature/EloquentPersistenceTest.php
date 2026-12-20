<?php

declare(strict_types=1);

use Eidos\Forms\Tests\Fixtures\Dtos\OnboardingDto;
use Eidos\Forms\Tests\Fixtures\Forms\DtoForm;
use Eidos\Forms\Tests\Fixtures\Forms\EloquentProjectForm;
use Eidos\Forms\Tests\Fixtures\Models\LineItem;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\Tag;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;

function persistRequestFor(TestUser $user): Request
{
    $request = Request::create('/projects', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_pers_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

it('hydrates and persists Eloquent models with hasOne Group, hasMany Repeater CRUD+orderColumn, belongsToMany MultiSelect, pivotSchema Repeater, DateRangePicker::mapTo, and casts', function (): void {
    $actor = TestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.local']);
    $alice = TestUser::query()->create(['name' => 'Alice', 'email' => 'alice-pm@test.local']);
    $bob = TestUser::query()->create(['name' => 'Bob', 'email' => 'bob-pm@test.local']);

    $tagPhp = Tag::query()->create(['name' => 'PHP', 'slug' => 'php']);
    $tagVue = Tag::query()->create(['name' => 'Vue', 'slug' => 'vue']);
    $tagSql = Tag::query()->create(['name' => 'SQL', 'slug' => 'sql']);

    $project = Project::query()->create([
        'title' => 'Initial Project',
        'status' => 'draft',
        'budget_cents' => 12500,
        'launch_date' => '2026-12-01',
        'start_date' => '2026-12-05',
        'end_date' => '2026-12-20',
    ]);
    $project->profile()->create(['summary' => 'Old summary', 'website' => 'https://old.test']);
    $keepItem = $project->lineItems()->create(['description' => 'Keep me', 'qty' => 1, 'unit_price_cents' => 100, 'sort_order' => 0]);
    $deleteItem = $project->lineItems()->create(['description' => 'Remove me', 'qty' => 2, 'unit_price_cents' => 200, 'sort_order' => 1]);
    $project->tags()->sync([$tagPhp->id]);
    $project->members()->sync([$alice->id => ['role' => 'member', 'position' => 0]]);
    $project->refresh();

    $props = EloquentProjectForm::make()->forRecord($project)->toInertiaProps(persistRequestFor($actor));

    // Verify model hydration including casts, DateRangePicker::mapTo, hasOne, hasMany, belongsToMany.
    expect($props['initialValues']['budget_cents'])->toBe(125.0);
    expect($props['initialValues']['status'])->toBe('draft');
    expect($props['initialValues']['launch_date'])->toBe('2026-12-01');
    expect($props['initialValues']['window'])->toBe(['start' => '2026-12-05', 'end' => '2026-12-20']);
    expect($props['initialValues']['profile']['summary'])->toBe('Old summary');
    expect($props['initialValues']['line_items'])->toHaveCount(2);
    expect($props['initialValues']['tags'])->toBe([$tagPhp->id]);

    // Submit update: update keepItem, delete deleteItem, create new item, reorder, swap tags, update member pivots!
    $submitReq = Request::create('/projects', 'PUT', [
        'title' => 'Updated Project',
        'status' => 'active',
        'budget_cents' => 450.75,
        'launch_date' => '2027-01-15',
        'window' => ['start' => '2027-01-01', 'end' => '2027-01-31'],
        'ephemeral_note' => 'must-not-save',
        'conditional_code' => 'ACT-01',
        'profile' => ['summary' => 'New summary', 'website' => 'https://new.test'],
        'line_items' => [
            ['description' => 'New First', 'qty' => 5, 'unit_price_cents' => 500],
            ['id' => $keepItem->id, 'description' => 'Updated Second', 'qty' => 3, 'unit_price_cents' => 300],
        ],
        'tags' => [$tagVue->id, $tagSql->id],
        'members' => [
            ['id' => $bob->id, 'role' => 'lead'],
            ['id' => $alice->id, 'role' => 'member'],
        ],
    ]);
    $submitReq->headers->set('X-Form-Context-Token', $props['contextToken']);
    $submitReq->setUserResolver(static fn (): TestUser => $actor);

    EloquentProjectForm::make()->forRecord($project)->submit($submitReq);

    $fresh = $project->fresh(['profile', 'lineItems', 'tags', 'members']);
    expect($fresh->title)->toBe('Updated Project');
    expect($fresh->status)->toBe('active');
    expect($fresh->budget_cents)->toBe(45075);
    expect(substr((string) $fresh->launch_date, 0, 10))->toBe('2027-01-15');
    expect($fresh->start_date)->toBe('2027-01-01');
    expect($fresh->end_date)->toBe('2027-01-31');

    // hasOne updated
    expect($fresh->profile?->summary)->toBe('New summary');
    expect($fresh->profile?->website)->toBe('https://new.test');

    // hasMany create/update/delete + orderColumn
    expect(LineItem::query()->find($deleteItem->id))->toBeNull();
    expect($fresh->lineItems)->toHaveCount(2);
    expect($fresh->lineItems[0]->description)->toBe('New First');
    expect($fresh->lineItems[0]->sort_order)->toBe(0);
    expect($fresh->lineItems[1]->description)->toBe('Updated Second');
    expect($fresh->lineItems[1]->sort_order)->toBe(1);

    // belongsToMany MultiSelect
    expect($fresh->tags->pluck('id')->sort()->values()->all())->toBe([$tagVue->id, $tagSql->id]);

    // belongsToMany Repeater with pivotSchema + orderColumn
    expect($fresh->members)->toHaveCount(2);
    expect($fresh->members[0]->id)->toBe($bob->id);
    expect($fresh->members[0]->pivot->role)->toBe('lead');
    expect($fresh->members[0]->pivot->position)->toBe(0);
    expect($fresh->members[1]->id)->toBe($alice->id);
    expect($fresh->members[1]->pivot->role)->toBe('member');
    expect($fresh->members[1]->pivot->position)->toBe(1);

    // saveWhen(false) excluded, saveWhen(Closure) included when status === active.
    $handledData = EloquentProjectForm::$lastData;
    expect($handledData)->not->toHaveKey('ephemeral_note');
    expect($handledData['conditional_code'])->toBe('ACT-01');

    // Existing hasMany row ID must be preserved (updated in place, not deleted & recreated).
    expect($fresh->lineItems[1]->id)->toBe($keepItem->id);
});

it('hydrates plain PHP readonly DTOs cleanly via DtoHydrator on form submission', function (): void {
    DtoForm::$captured = null;
    $user = TestUser::query()->create(['name' => 'DTO User', 'email' => 'dto@test.local']);
    $token = DtoForm::make()->toInertiaProps(persistRequestFor($user))['contextToken'];

    $req = Request::create('/dto-form', 'POST', [
        'full_name' => 'Ada Lovelace',
        'email' => 'ada@example.test',
        'plan' => 'pro',
        'interests' => ['php', 'vue'],
    ]);
    $req->headers->set('X-Form-Context-Token', $token);
    $req->setUserResolver(static fn (): TestUser => $user);

    $dto = DtoForm::make()->submit($req);

    expect($dto)->toBeInstanceOf(OnboardingDto::class);
    expect(DtoForm::$captured)->toBeInstanceOf(OnboardingDto::class);
    expect($dto->full_name)->toBe('Ada Lovelace');
    expect($dto->email)->toBe('ada@example.test');
    expect($dto->plan)->toBe('pro');
    expect($dto->interests)->toBe(['php', 'vue']);
});

it('hydrates belongsToMany Repeater pivotSchema fields into initialValues', function (): void {
    $actor = TestUser::query()->create(['name' => 'Owner Hydrate', 'email' => 'owner-hyd@test.local']);
    $alice = TestUser::query()->create(['name' => 'Alice Hydrate', 'email' => 'alice-hyd@test.local']);
    $project = Project::query()->create(['title' => 'Pivot Hydrate'])->refresh();
    $project->members()->sync([$alice->id => ['role' => 'member', 'position' => 0]]);

    $props = EloquentProjectForm::make()->forRecord($project)->toInertiaProps(persistRequestFor($actor));

    expect($props['initialValues']['members'])->toHaveCount(1);
    expect($props['initialValues']['members'][0]['id'])->toBe($alice->id);
    expect($props['initialValues']['members'][0]['role'])->toBe('member');
});
