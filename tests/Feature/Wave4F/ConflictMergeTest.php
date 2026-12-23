<?php

declare(strict_types=1);

use Eidos\Forms\Conflicts\ConflictResolver;
use Eidos\Forms\Events\Ux\OptimisticLockConflicted;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Controllers\ConflictController;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Persistence\OptimisticLockGuard;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Tests\Fixtures\Models\Project;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

final class W4FConflictProjectForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-conflict-project';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4f-conflict-project', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
            TextInput::make('status')->label('Status')->canEdit(false),
            TextInput::make('internal_code')->label('Internal code')->redacted(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function makeW4FConflictToken(
    TestUser $user,
    Project $project,
    string $lockHash,
    string $purpose = 'form',
): string {
    $now = now()->getTimestamp();

    return ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: $purpose,
        formClass: W4FConflictProjectForm::class,
        formId: 'w4f-conflict-project',
        version: 1,
        subjectType: $project->getMorphClass(),
        subjectId: $project->id,
        tenantId: null,
        ownerKey: 'user:'.$user->id,
        idempotencyKey: 'idem-w4f-conflict',
        optimisticLockHash: $lockHash,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now,
        expiresAt: $now + 3600,
    ));
}

it('masks redacted/encrypted/sensitive values, forces non-editable fields to theirs, and rejects unknown resolution paths', function (): void {
    $project = Project::query()->create([
        'title' => 'Server Title',
        'status' => 'approved',
        'internal_code' => 'TOP-SECRET-999',
        'version' => 2,
    ]);

    $form = new W4FConflictProjectForm;
    $resolver = app(ConflictResolver::class);

    $details = $resolver->diffDetailed(
        form: $form,
        fresh: $project,
        mine: ['title' => 'My Title', 'status' => 'draft', 'internal_code' => 'MY-SECRET'],
        base: ['title' => 'Base Title', 'status' => 'draft', 'internal_code' => 'BASE-SECRET'],
    );

    $byPath = [];
    foreach ($details as $entry) {
        $byPath[$entry['path']] = $entry;
    }

    expect($byPath['title']['status'])->toBe('conflict');
    expect($byPath['title']['mine'])->toBe('My Title');
    expect($byPath['title']['theirs'])->toBe('Server Title');
    expect($byPath['title']['masked'])->toBeFalse();
    expect($byPath['title']['editable'])->toBeTrue();

    expect($byPath['status']['status'])->toBe('theirs_only');
    expect($byPath['status']['suggested'])->toBe('theirs');

    // Masked field must NEVER leak base/mine/theirs values.
    expect($byPath['internal_code']['masked'])->toBeTrue();
    expect($byPath['internal_code']['editable'])->toBeFalse();
    expect($byPath['internal_code']['base'])->toBeNull();
    expect($byPath['internal_code']['mine'])->toBeNull();
    expect($byPath['internal_code']['theirs'])->toBeNull();

    // apply() forces canEdit(false) fields to theirs even if client passes 'mine'.
    $merged = $resolver->apply(
        form: $form,
        fresh: $project,
        mine: ['title' => 'My Title', 'status' => 'tampered'],
        resolution: ['title' => 'mine', 'status' => 'mine'],
    );
    expect($merged['title'])->toBe('My Title');
    expect($merged['status'])->toBe('approved');

    // Unknown resolution paths are rejected.
    expect(static fn () => $resolver->apply(
        form: $form,
        fresh: $project,
        mine: ['title' => 'My Title'],
        resolution: ['nonexistent_field' => 'mine'],
    ))->toThrow(InvalidArgumentException::class);
});

it('returns diff with masked fields and resolution token, 409 when no conflict, 410 subject_deleted, and 403 for preview tokens', function (): void {
    $registry = app(FormBuilderRegistry::class);
    $registry->register(W4FConflictProjectForm::class);

    $user = TestUser::query()->create(['name' => 'Editor', 'email' => 'conflict@test.local']);
    $project = Project::query()->create([
        'title' => 'Original',
        'status' => 'draft',
        'internal_code' => 'SECRET-1',
        'version' => 1,
    ]);
    $staleHash = OptimisticLockGuard::computeHash($project);

    // Same lock hash -> 409 no_conflict.
    $matchingToken = makeW4FConflictToken($user, $project, $staleHash);
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $matchingToken)
        ->postJson('/_form-builder/w4f-conflict-project/conflict', [
            'mine' => ['title' => 'Edited'],
            'base' => ['title' => 'Original'],
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'no_conflict');

    // Advance record so lock hash diverges -> 200 with diff & fresh resolution token.
    $project->title = 'Their Update';
    $project->internal_code = 'SECRET-2';
    $project->version = 2;
    $project->save();

    Event::fake([OptimisticLockConflicted::class]);
    $diffRes = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $matchingToken)
        ->postJson('/_form-builder/w4f-conflict-project/conflict', [
            'mine' => ['title' => 'My Update', 'internal_code' => 'MY-CODE'],
            'base' => ['title' => 'Original', 'internal_code' => 'SECRET-1'],
        ]);

    $diffRes->assertOk()
        ->assertJsonPath('conflict.baseSource', 'client')
        ->assertJsonStructure(['conflict' => ['theirs' => ['updatedAt', 'updatedBy'], 'baseSource', 'fields', 'resolutionToken']]);
    expect($diffRes->getContent())->not->toContain('SECRET-1');
    expect($diffRes->getContent())->not->toContain('SECRET-2');
    expect($diffRes->getContent())->not->toContain('MY-CODE');
    Event::assertDispatched(OptimisticLockConflicted::class);

    // Preview token -> 403 both through middleware and directly in ConflictController.
    $previewToken = makeW4FConflictToken($user, $project, $staleHash, purpose: 'preview');
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $previewToken)
        ->postJson('/_form-builder/w4f-conflict-project/conflict', [
            'mine' => ['title' => 'My Update'],
        ])
        ->assertStatus(403);

    $now = now()->getTimestamp();
    $previewPayload = new ContextTokenPayload(
        v: 1,
        purpose: 'preview',
        formClass: W4FConflictProjectForm::class,
        formId: 'w4f-conflict-project',
        version: 1,
        subjectType: $project->getMorphClass(),
        subjectId: $project->id,
        tenantId: null,
        ownerKey: 'user:'.$user->id,
        idempotencyKey: 'idem-prev',
        optimisticLockHash: $staleHash,
        allowedProviders: [],
        allowedUploads: [],
        issuedAt: $now,
        expiresAt: $now + 600,
    );
    $previewReq = Request::create('/_form-builder/w4f-conflict-project/conflict', 'POST', ['mine' => ['title' => 'x']]);
    $previewReq->attributes->set(VerifyFormContextToken::CONTEXT_ATTRIBUTE, $previewPayload);
    $previewReq->attributes->set(RunFormMiddleware::FORM_ATTRIBUTE, new W4FConflictProjectForm);
    $directRes = app(ConflictController::class)->diff($previewReq, 'w4f-conflict-project');
    expect($directRes->getStatusCode())->toBe(403);
    expect($directRes->getData(true)['code'] ?? null)->toBe('preview_token_read_only');

    // Deleted record -> 410 subject_deleted.
    $project->delete();
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $matchingToken)
        ->postJson('/_form-builder/w4f-conflict-project/conflict', [
            'mine' => ['title' => 'My Update'],
        ])
        ->assertStatus(410)
        ->assertJsonPath('code', 'subject_deleted');
});
