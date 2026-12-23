<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Events\Submissions\SubmissionApproved;
use Eidos\Forms\Events\Submissions\SubmissionChangesRequested;
use Eidos\Forms\Events\Submissions\SubmissionRejected;
use Eidos\Forms\Exceptions\OptimisticLockException;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\FormSubmissionApproval;
use Eidos\Forms\Models\FormSubmissionTransition;
use Eidos\Forms\Privacy\Resources\SubmissionApprovalsPrivacyResource;
use Eidos\Forms\Privacy\Resources\SubmissionTransitionsPrivacyResource;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Workflows\Approvers;
use Eidos\Forms\Workflows\Quorum;
use Eidos\Forms\Workflows\SubmissionWorkflow;
use Eidos\Forms\Workflows\WorkflowEngine;
use Eidos\Forms\Workflows\WorkflowException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class W4FInboxWorkflowForm extends AbstractForm
{
    public static ?SubmissionWorkflow $workflow = null;

    public function id(): string
    {
        return 'w4f-inbox-workflow';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/__w4f-inbox-workflow', 'POST')
            ->storeSubmissions(true, referencePrefix: 'W4IW')
            ->workflow(self::$workflow ?? SubmissionWorkflow::default());
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function w4fEnsureWorkflowTables(): void
{
    $stubs = [
        'form_submission_transitions' => 'create_form_submission_transitions_table.php.stub',
        'form_submission_approvals' => 'create_form_submission_approvals_table.php.stub',
        'form_submission_exports' => 'create_form_submission_exports_table.php.stub',
    ];

    foreach ($stubs as $table => $stub) {
        if (! Schema::hasTable($table)) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }
    }
}

function w4fWorkflowUser(string $label, string $role = 'reviewer'): TestUser
{
    return TestUser::query()->create([
        'name' => $label,
        'email' => Str::slug($label).'-'.uniqid('', true).'@test.local',
        'role' => $role,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function w4fWorkflowSubmission(TestUser $submitter, array $overrides = []): FormSubmission
{
    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4IW-'.strtoupper(Str::random(8)),
        'form_key' => 'w4f-inbox-workflow',
        'form_class' => W4FInboxWorkflowForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('a', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'workflow' => 'default',
        'workflow_round' => 1,
        'submitter_type' => $submitter->getMorphClass(),
        'submitter_id' => (string) $submitter->getKey(),
        'payload' => ['title' => 'Grant Application'],
        'submitted_at' => CarbonImmutable::now('UTC'),
        'processed_at' => CarbonImmutable::now('UTC'),
        'lock_version' => 0,
        ...$overrides,
    ]);

    return $submission;
}

function w4fMountWorkflowAdminRoutes(Router $router): Closure
{
    $original = $router->getRoutes();
    $router->setRoutes(new RouteCollection);
    require __DIR__.'/../../../routes/form-builder.php';
    $router->getRoutes()->refreshNameLookups();
    $router->getRoutes()->refreshActionLookups();

    return static function () use ($router, $original): void {
        $router->setRoutes($original);
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();
    };
}

beforeEach(function (): void {
    w4fEnsureWorkflowTables();
    W4FInboxWorkflowForm::$workflow = null;
    FormBuilder::register(W4FInboxWorkflowForm::class);
});

it('executes multi-stage quorum approvals with lock_version increments and append-only audit rows', function (): void {
    Event::fake([SubmissionApproved::class]);

    $submitter = w4fWorkflowUser('Submitter', 'user');
    $approver1 = w4fWorkflowUser('Approver One', 'approver');
    $approver2 = w4fWorkflowUser('Approver Two', 'approver');

    $workflow = SubmissionWorkflow::default()
        ->stage('finance', Approvers::users([$approver1, $approver2]), label: 'Finance', quorum: Quorum::all());

    $submission = w4fWorkflowSubmission($submitter);
    $engine = app(WorkflowEngine::class);

    $queries = [];
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    $inReview = $engine->apply($submission, 'start_review', $workflow, actor: $approver1, expectedLockVersion: 0);
    expect($inReview->status)->toBe('in_review')
        ->and($inReview->workflow_stage)->toBe('finance')
        ->and($inReview->lock_version)->toBe(1);

    // First approval satisfies 1/2 of quorum; stays in_review.
    $afterFirst = $engine->apply($inReview, 'approve', $workflow, actor: $approver1, comment: 'Looks good', expectedLockVersion: 1);
    expect($afterFirst->status)->toBe('in_review')
        ->and($afterFirst->lock_version)->toBe(2);
    Event::assertNotDispatched(SubmissionApproved::class);

    // Second approval completes quorum and closes submission as approved.
    $approved = $engine->apply($afterFirst, 'approve', $workflow, actor: $approver2, comment: 'Confirmed', expectedLockVersion: 2);
    expect($approved->status)->toBe('approved')
        ->and($approved->workflow_stage)->toBeNull()
        ->and($approved->closed_at)->not->toBeNull()
        ->and($approved->lock_version)->toBe(3);

    Event::assertDispatched(SubmissionApproved::class, 1);

    expect(FormSubmissionTransition::query()->where('submission_id', $submission->id)->count())->toBe(3);
    expect(FormSubmissionApproval::query()->where('submission_id', $submission->id)->count())->toBe(2);

    // Transition rows are strictly append-only.
    $firstTransition = FormSubmissionTransition::query()->where('submission_id', $submission->id)->firstOrFail();
    expect(static function () use ($firstTransition): void {
        $firstTransition->comment = 'tampered';
        $firstTransition->save();
    })->toThrow(LogicException::class);

    // Verify transactional row lookup executed (SQLite omits FOR UPDATE keyword, MySQL/PgSQL include it).
    $hasSubmissionSelect = array_filter(
        $queries,
        static fn (string $sql): bool => str_contains($sql, 'form_submissions') && str_starts_with($sql, 'select'),
    );
    expect($hasSubmissionSelect)->not->toBeEmpty();
});

it('rejects stale lock_version CAS with OptimisticLockException and HTTP 409', function (): void {
    config()->set('form-builder.admin.enabled', true);
    Gate::define('form-builder.inbox.transition', static fn (): bool => true);
    $restore = w4fMountWorkflowAdminRoutes(app('router'));

    try {
        $submitter = w4fWorkflowUser('Cas Submitter', 'user');
        $reviewer = w4fWorkflowUser('Cas Reviewer', 'reviewer');
        $submission = w4fWorkflowSubmission($submitter, ['lock_version' => 2]);

        $workflow = SubmissionWorkflow::default();
        W4FInboxWorkflowForm::$workflow = $workflow;
        $engine = app(WorkflowEngine::class);

        try {
            $engine->apply($submission, 'start_review', $workflow, actor: $reviewer, expectedLockVersion: 1);
            $this->fail('Expected OptimisticLockException for stale lock_version.');
        } catch (OptimisticLockException $exception) {
            expect($exception->statusCode)->toBe(409)
                ->and($exception->details)->toMatchArray(['current_lock_version' => 2]);
        }

        $this->actingAs($reviewer)
            ->postJson("/form-builder/admin/inbox/w4f-inbox-workflow/submissions/{$submission->id}/transitions", [
                'transition' => 'start_review',
                'lockVersion' => 1,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error', FormErrorCode::OptimisticLockConflict->value)
            ->assertJsonPath('code', FormErrorCode::OptimisticLockConflict->value);

        // Unauthenticated and unauthorized boundaries.
        auth()->logout();
        $this->postJson("/form-builder/admin/inbox/w4f-inbox-workflow/submissions/{$submission->id}/transitions", [
            'transition' => 'start_review',
            'lockVersion' => 2,
        ])->assertUnauthorized();

        $unauthorized = w4fWorkflowUser('No Access', 'user');
        Gate::define('form-builder.inbox.transition', static fn (TestUser $user): bool => $user->id === $reviewer->id);
        $this->actingAs($unauthorized)
            ->postJson("/form-builder/admin/inbox/w4f-inbox-workflow/submissions/{$submission->id}/transitions", [
                'transition' => 'start_review',
                'lockVersion' => 2,
            ])
            ->assertForbidden()
            ->assertJsonPath('code', FormErrorCode::Forbidden->value);

        // Valid CAS succeeds with HTTP 200.
        $this->actingAs($reviewer)
            ->postJson("/form-builder/admin/inbox/w4f-inbox-workflow/submissions/{$submission->id}/transitions", [
                'transition' => 'start_review',
                'lockVersion' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('submission.status', 'in_review')
            ->assertJsonPath('submission.lockVersion', 3);
    } finally {
        $restore();
    }
});

it('enforces self_approval_forbidden, already_decided, comment_required, and processing_status guards', function (): void {
    Event::fake([SubmissionRejected::class, SubmissionChangesRequested::class]);

    $submitter = w4fWorkflowUser('Owner', 'approver');
    $approver1 = w4fWorkflowUser('Judge One', 'approver');
    $approver2 = w4fWorkflowUser('Judge Two', 'approver');

    $workflow = SubmissionWorkflow::default()
        ->allowSelfApproval(false)
        ->stage('panel', Approvers::users([$submitter, $approver1, $approver2]), quorum: Quorum::atLeast(2));

    $engine = app(WorkflowEngine::class);

    // Pending submission cannot transition.
    $pending = w4fWorkflowSubmission($submitter, ['processing_status' => 'pending']);
    try {
        $engine->apply($pending, 'start_review', $workflow, actor: $approver1);
        $this->fail('Expected WorkflowException for unprocessed submission.');
    } catch (WorkflowException $exception) {
        expect($exception->errorCode)->toBe(FormErrorCode::SubmissionNotProcessed->value)
            ->and($exception->statusCode)->toBe(422);
    }

    $submission = w4fWorkflowSubmission($submitter);
    $inReview = $engine->apply($submission, 'start_review', $workflow, actor: $approver1, expectedLockVersion: 0);

    // Self-approval forbidden.
    try {
        $engine->apply($inReview, 'approve', $workflow, actor: $submitter, expectedLockVersion: 1);
        $this->fail('Expected self_approval_forbidden.');
    } catch (WorkflowException $exception) {
        expect($exception->errorCode)->toBe(FormErrorCode::SelfApprovalForbidden->value)
            ->and($exception->statusCode)->toBe(422);
    }

    // Comment required on reject.
    try {
        $engine->apply($inReview, 'reject', $workflow, actor: $approver1, comment: '   ', expectedLockVersion: 1);
        $this->fail('Expected comment_required on reject.');
    } catch (WorkflowException $exception) {
        expect($exception->errorCode)->toBe(FormErrorCode::CommentRequired->value)
            ->and($exception->statusCode)->toBe(422);
    }

    // First approval succeeds.
    $afterFirst = $engine->apply($inReview, 'approve', $workflow, actor: $approver1, comment: 'Approved', expectedLockVersion: 1);

    // Duplicate decision in same stage/round throws already_decided.
    try {
        $engine->apply($afterFirst, 'approve', $workflow, actor: $approver1, comment: 'Again', expectedLockVersion: 2);
        $this->fail('Expected already_decided.');
    } catch (WorkflowException $exception) {
        expect($exception->errorCode)->toBe(FormErrorCode::AlreadyDecided->value)
            ->and($exception->statusCode)->toBe(422);
    }

    // request_changes allows empty comment when fieldComments flags are provided.
    $changes = $engine->apply(
        $afterFirst,
        'request_changes',
        $workflow,
        actor: $approver2,
        comment: null,
        expectedLockVersion: 2,
        fieldComments: [['path' => 'title', 'body' => 'Make title specific', 'flag' => 'changes_requested']],
    );
    expect($changes->status)->toBe('changes_requested')
        ->and($changes->editable_until)->not->toBeNull();
    Event::assertDispatched(SubmissionChangesRequested::class, 1);

    // Verify no state leaked from failed transitions.
    expect(FormSubmissionApproval::query()->where('submission_id', $submission->id)->count())->toBe(2);
});

it('anonymises transitions and approvals without colliding on the unique approver index', function (): void {
    $submitter = w4fWorkflowUser('Privacy Owner', 'user');
    $approver1 = w4fWorkflowUser('Approver Alpha', 'approver');
    $approver2 = w4fWorkflowUser('Approver Beta', 'approver');

    $workflow = SubmissionWorkflow::default()
        ->stage('review', Approvers::users([$approver1, $approver2]), quorum: Quorum::all());

    $submission = w4fWorkflowSubmission($submitter);
    $engine = app(WorkflowEngine::class);

    $inReview = $engine->apply($submission, 'start_review', $workflow, actor: $approver1, comment: 'Opening review');
    $afterFirst = $engine->apply($inReview, 'approve', $workflow, actor: $approver1, comment: 'PII note alpha');
    $engine->apply($afterFirst, 'approve', $workflow, actor: $approver2, comment: 'PII note beta');

    $plan = AnonymisationPlan::make(Anonymiser::null());

    $transitionsResource = new SubmissionTransitionsPrivacyResource;
    foreach (FormSubmissionTransition::query()->where('submission_id', $submission->id)->get() as $transition) {
        $transitionsResource->anonymise($transition, $plan);
        $fresh = FormSubmissionTransition::query()->findOrFail($transition->id);
        expect($fresh->actor_type)->toBeNull()
            ->and($fresh->actor_id)->toBeNull()
            ->and($fresh->actor_label)->toBe('anonymised')
            ->and($fresh->comment)->toBeNull();
    }

    $approvalsResource = new SubmissionApprovalsPrivacyResource;
    $approvals = FormSubmissionApproval::query()->where('submission_id', $submission->id)->get();
    expect($approvals)->toHaveCount(2);

    $anonymisedIds = [];
    foreach ($approvals as $approval) {
        $approvalsResource->anonymise($approval, $plan);
        $fresh = FormSubmissionApproval::query()->findOrFail($approval->id);
        expect($fresh->approver_id)->toBe('anon:'.$approval->id)
            ->and($fresh->comment)->toBeNull();
        $anonymisedIds[] = $fresh->approver_id;
    }

    expect(array_unique($anonymisedIds))->toHaveCount(2);
});

it('strips ORDER BY from InboxController status count aggregation query for ONLY_FULL_GROUP_BY safety (PERF-1)', function (): void {
    config()->set('form-builder.admin.enabled', true);
    Gate::define('form-builder.inbox.view', static fn (): bool => true);
    $restore = w4fMountWorkflowAdminRoutes(app('router'));

    try {
        $submitter = w4fWorkflowUser('Count Submitter', 'user');
        $viewer = w4fWorkflowUser('Count Viewer', 'reviewer');
        w4fWorkflowSubmission($submitter, ['status' => 'submitted']);
        w4fWorkflowSubmission($submitter, ['status' => 'in_review']);

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $this->actingAs($viewer)
            ->getJson('/form-builder/admin/inbox/w4f-inbox-workflow')
            ->assertOk();

        $groupByQueries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'form_submissions')
                && str_contains($sql, 'group by')
                && str_contains($sql, 'status'),
        ));

        expect($groupByQueries)->not->toBeEmpty();
        foreach ($groupByQueries as $sql) {
            expect($sql)->not->toContain('order by');
        }
    } finally {
        $restore();
    }
});
