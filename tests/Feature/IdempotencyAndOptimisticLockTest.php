<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;
use Eidos\Forms\Tests\Fixtures\Forms\EloquentProjectForm;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function idemRequestFor(TestUser $user): Request
{
    $request = Request::create('/projects', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_idem_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

beforeEach(function (): void {
    EloquentProjectForm::$throwOnHandle = false;
    EloquentProjectForm::$handleCount = 0;
    EloquentProjectForm::$lastData = null;
});

it('replays cached result for duplicate idempotencyKey without re-running handle()', function (): void {
    $user = TestUser::query()->create(['name' => 'Idem User', 'email' => 'idem@test.local']);
    $token = EloquentProjectForm::make()->toInertiaProps(idemRequestFor($user))['contextToken'];

    $req1 = Request::create('/projects', 'POST', ['title' => 'Unique Submit']);
    $req1->headers->set('X-Form-Context-Token', $token);
    $req1->setUserResolver(static fn (): TestUser => $user);

    $req2 = Request::create('/projects', 'POST', ['title' => 'Unique Submit']);
    $req2->headers->set('X-Form-Context-Token', $token);
    $req2->setUserResolver(static fn (): TestUser => $user);

    $first = EloquentProjectForm::make()->submit($req1);
    $second = EloquentProjectForm::make()->submit($req2);

    expect($first)->toBe(['ok' => true, 'handleCount' => 1]);
    expect($second)->toBe(['ok' => true, 'handleCount' => 1]);
    expect(EloquentProjectForm::$handleCount)->toBe(1);
});

it('does not poison idempotency cache when handle() throws an exception', function (): void {
    $user = TestUser::query()->create(['name' => 'Retry User', 'email' => 'retry@test.local']);
    $token = EloquentProjectForm::make()->toInertiaProps(idemRequestFor($user))['contextToken'];

    EloquentProjectForm::$throwOnHandle = true;

    $req1 = Request::create('/projects', 'POST', ['title' => 'Transient Failure']);
    $req1->headers->set('X-Form-Context-Token', $token);
    $req1->setUserResolver(static fn (): TestUser => $user);

    expect(static fn () => EloquentProjectForm::make()->submit($req1))
        ->toThrow(RuntimeException::class, 'Simulated failure in handle.');

    expect(EloquentProjectForm::$handleCount)->toBe(1);

    // Retry with the exact same token executes handle() again and caches the successful outcome.
    EloquentProjectForm::$throwOnHandle = false;
    $req2 = Request::create('/projects', 'POST', ['title' => 'Transient Failure']);
    $req2->headers->set('X-Form-Context-Token', $token);
    $req2->setUserResolver(static fn (): TestUser => $user);

    $recovered = EloquentProjectForm::make()->submit($req2);
    expect($recovered)->toBe(['ok' => true, 'handleCount' => 2]);

    // Third call now replays cached success.
    $replayed = EloquentProjectForm::make()->submit($req2);
    expect($replayed)->toBe(['ok' => true, 'handleCount' => 2]);
    expect(EloquentProjectForm::$handleCount)->toBe(2);
});

it('returns 409 JSON or _conflict Inertia ValidationException on concurrent model update', function (): void {
    $user = TestUser::query()->create(['name' => 'Lock User', 'email' => 'lock@test.local']);
    $baseTime = CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC');

    $project = Project::query()->create(['title' => 'Initial']);
    DB::table('projects')->where('id', $project->id)->update([
        'updated_at' => $baseTime->toDateTimeString(),
        'version' => 1,
    ]);
    $project->refresh();

    $token = EloquentProjectForm::make()->forRecord($project)->toInertiaProps(idemRequestFor($user))['contextToken'];

    // Simulate concurrent edit by another user.
    DB::table('projects')->where('id', $project->id)->update([
        'title' => 'Edited By Someone Else',
        'updated_at' => $baseTime->addMinutes(2)->toDateTimeString(),
        'version' => 2,
    ]);

    // JSON request -> 409 Conflict JSON.
    $jsonReq = Request::create('/projects', 'PUT', ['title' => 'My Stale Edit']);
    $jsonReq->headers->set('Accept', 'application/json');
    $jsonReq->headers->set('X-Form-Context-Token', $token);
    $jsonReq->setUserResolver(static fn (): TestUser => $user);

    $jsonResp = EloquentProjectForm::make()->forRecord($project)->submit($jsonReq);
    expect($jsonResp)->toBeInstanceOf(JsonResponse::class);
    expect($jsonResp->getStatusCode())->toBe(409);
    expect($jsonResp->getData(true))->toMatchArray([
        'error' => 'optimistic_lock_conflict',
    ]);
    expect($jsonResp->getData(true))->toHaveKey('currentUpdatedAt');

    // Inertia request -> ValidationException with `_conflict` key inside form errorBag.
    $tokenInertia = EloquentProjectForm::make()->forRecord($project->fresh() ?? $project)->toInertiaProps(idemRequestFor($user))['contextToken'];
    DB::table('projects')->where('id', $project->id)->update([
        'updated_at' => $baseTime->addMinutes(5)->toDateTimeString(),
        'version' => 3,
    ]);

    $inertiaReq = Request::create('/projects', 'PUT', ['title' => 'My Stale Inertia Edit']);
    $inertiaReq->headers->set('Accept', 'application/json');
    $inertiaReq->headers->set('X-Inertia', 'true');
    $inertiaReq->headers->set('X-Form-Context-Token', $tokenInertia);
    $inertiaReq->setUserResolver(static fn (): TestUser => $user);

    try {
        EloquentProjectForm::make()->forRecord($project)->submit($inertiaReq);
        $this->fail('Expected ValidationException with _conflict on Inertia optimistic lock conflict.');
    } catch (ValidationException $e) {
        expect($e->errorBag)->toBe('eloquent-project');
        expect($e->errors())->toHaveKey('_conflict');
    }

    expect($project->fresh()?->title)->toBe('Edited By Someone Else');
});

it('preserves empty initialValues as JSON object {} across initial response and idempotent JSON replay', function (): void {
    $user = TestUser::query()->create(['name' => 'Replay Json', 'email' => 'replay-json@test.local']);
    $handleCount = 0;

    $makeForm = static function () use (&$handleCount): AbstractForm {
        return new class($handleCount) extends AbstractForm
        {
            public function __construct(private int &$count) {}

            public function id(): string
            {
                return 'empty-replay-json';
            }

            public function configure(FormConfig $config): void
            {
                $config->endpoint('/empty-replay-json', 'POST');
            }

            public function schema(): array
            {
                return [
                    TextInput::make('title')->label('Title'),
                ];
            }

            public function handle(mixed $data): mixed
            {
                $this->count++;

                return FormSubmissionResult::stayAndRehydrate(initialValues: []);
            }
        };
    };

    $token = $makeForm()->toInertiaProps(idemRequestFor($user))['contextToken'];

    $req1 = Request::create('/empty-replay-json', 'POST', ['title' => 'First']);
    $req1->headers->set('Accept', 'application/json');
    $req1->headers->set('X-Form-Context-Token', $token);
    $req1->setUserResolver(static fn (): TestUser => $user);

    $req2 = Request::create('/empty-replay-json', 'POST', ['title' => 'First']);
    $req2->headers->set('Accept', 'application/json');
    $req2->headers->set('X-Form-Context-Token', $token);
    $req2->setUserResolver(static fn (): TestUser => $user);

    $first = $makeForm()->submit($req1);
    $replayed = $makeForm()->submit($req2);

    expect($handleCount)->toBe(1);
    expect($first)->toBeInstanceOf(JsonResponse::class);
    expect($replayed)->toBeInstanceOf(JsonResponse::class);

    expect($first->getData(false)->initialValues)->toBeInstanceOf(stdClass::class);
    expect((string) $first->getContent())->toContain('"initialValues":{}');
    expect((string) $first->getContent())->not->toContain('"initialValues":[]');

    expect($replayed->getData(false)->initialValues)->toBeInstanceOf(stdClass::class);
    expect((string) $replayed->getContent())->toContain('"initialValues":{}');
    expect((string) $replayed->getContent())->not->toContain('"initialValues":[]');
});
