<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Events\Submissions\HistoricalSchemaMissing;
use Eidos\Forms\Events\Submissions\SubmissionDecryptionFailed;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Layouts\Grid;
use Eidos\Forms\Models\FormSchemaVersion;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Policies\FormSubmissionPolicy;
use Eidos\Forms\Schema\History\HistoricalSchemaResolver;
use Eidos\Forms\Schema\History\SchemaArchive;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class W4FCurrentHistoricalForm extends AbstractForm
{
    public static bool $allowSurvivingSecret = false;

    public function id(): string
    {
        return 'w4f-historical-form';
    }

    public function version(): int
    {
        return 2;
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__w4f-historical-form', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
            TextInput::make('internal_note')
                ->label('Internal Note')
                ->canSee(static fn (): bool => self::$allowSurvivingSecret),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

/**
 * @param  array<string, mixed>  $compiledSchema
 */
function w4fSeedArchive(array $compiledSchema, int $formatVersion = SchemaArchive::FORMAT_VERSION, ?string $hash = null): string
{
    $schemaHash = $hash ?? hash('sha256', (string) Str::uuid());
    $json = json_encode($compiledSchema, JSON_THROW_ON_ERROR);

    FormSchemaVersion::query()->create([
        'schema_hash' => $schemaHash,
        'tenant_id' => null,
        'form_key' => 'w4f-historical-form',
        'form_class' => W4FCurrentHistoricalForm::class,
        'form_version' => 1,
        'package_version' => '0.4.0',
        'format_version' => $formatVersion,
        'locale' => 'en',
        'compiled_schema' => $json,
        'size_bytes' => strlen($json),
        'first_seen_at' => CarbonImmutable::now('UTC'),
    ]);

    return $schemaHash;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function w4fHistoricalSubmission(string $schemaHash, array $overrides = []): FormSubmission
{
    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4HS-'.strtoupper(Str::random(8)),
        'form_key' => 'w4f-historical-form',
        'form_class' => W4FCurrentHistoricalForm::class,
        'form_version' => 1,
        'schema_hash' => $schemaHash,
        'status' => 'submitted',
        'processing_status' => 'completed',
        'payload' => [
            'title' => 'Legacy Submission',
            'internal_note' => 'Top secret note',
            'removed_public' => 'Old value',
            'removed_hidden' => 'Always hidden',
            'removed_closure' => 'Restricted history',
            'removed_ability' => 'Ability gated',
        ],
        'submitted_at' => CarbonImmutable::now('UTC'),
        ...$overrides,
    ]);

    return $submission;
}

beforeEach(function (): void {
    W4FCurrentHistoricalForm::$allowSurvivingSecret = false;
    config()->set('form-builder.schema_history.removed_field_policy', 'show');
});

it('falls back gracefully and dispatches HistoricalSchemaMissing for missing or unsupported archive versions', function (): void {
    Event::fake([HistoricalSchemaMissing::class]);

    $resolver = app(HistoricalSchemaResolver::class);
    $missingHash = str_repeat('1', 64);
    $missingSub = w4fHistoricalSubmission($missingHash);

    $missingResult = $resolver->forSubmission($missingSub, currentForm: W4FCurrentHistoricalForm::make());
    expect($missingResult['meta']['isHistoricalSchema'])->toBeFalse()
        ->and($missingResult['meta']['fallbackReason'])->toBe('missing_archive')
        ->and($missingResult['nodes'])->toBe([]);

    Event::assertDispatched(
        HistoricalSchemaMissing::class,
        static fn (HistoricalSchemaMissing $event): bool => $event->reason === 'missing_archive' && $event->schemaHash === $missingHash,
    );

    $futureHash = w4fSeedArchive(['nodes' => []], formatVersion: SchemaArchive::FORMAT_VERSION + 1);
    $futureSub = w4fHistoricalSubmission($futureHash);

    $futureResult = $resolver->forSubmission($futureSub, currentForm: W4FCurrentHistoricalForm::make());
    expect($futureResult['meta']['isHistoricalSchema'])->toBeFalse()
        ->and($futureResult['meta']['fallbackReason'])->toBe('unsupported_format');

    Event::assertDispatched(
        HistoricalSchemaMissing::class,
        static fn (HistoricalSchemaMissing $event): bool => $event->reason === 'unsupported_format' && $event->schemaHash === $futureHash,
    );
});

it('applies removed_field_policy show and hide while enforcing canSee markers on historical and surviving fields', function (): void {
    $viewer = TestUser::query()->create(['name' => 'Viewer', 'email' => 'hist-viewer@test.local']);
    $schemaHash = w4fSeedArchive([
        'nodes' => [
            ['nodeType' => 'field', 'component' => 'text-input', 'name' => 'title', 'path' => 'title', 'canSee' => true],
            ['nodeType' => 'field', 'component' => 'text-input', 'name' => 'internal_note', 'path' => 'internal_note', 'canSee' => true],
            ['nodeType' => 'field', 'component' => 'text-input', 'name' => 'removed_public', 'path' => 'removed_public', 'canSee' => true],
            ['nodeType' => 'field', 'component' => 'text-input', 'name' => 'removed_hidden', 'path' => 'removed_hidden', 'canSee' => false],
            ['nodeType' => 'field', 'component' => 'text-input', 'name' => 'removed_closure', 'path' => 'removed_closure', 'canSee' => ['closure' => true]],
            ['nodeType' => 'field', 'component' => 'legacy-widget', 'name' => 'removed_ability', 'path' => 'removed_ability', 'canSee' => ['ability' => 'view-legacy-field']],
        ],
    ]);

    $submission = w4fHistoricalSubmission($schemaHash);
    $resolver = app(HistoricalSchemaResolver::class);

    // Without restricted-history or field ability gates under removed_field_policy = 'show':
    $shown = $resolver->forSubmission($submission, viewer: $viewer, currentForm: W4FCurrentHistoricalForm::make());
    $shownPaths = array_column($shown['nodes'], 'path');

    expect($shown['meta']['isHistoricalSchema'])->toBeTrue()
        ->and($shown['meta']['fallbackReason'])->toBeNull()
        ->and($shown['meta']['currentFormVersion'])->toBe(2)
        ->and($shown['meta']['removedFields'])->toBe(['removed_public'])
        ->and($shownPaths)->toBe(['title', 'removed_public'])
        ->and($shown['values'])->toHaveKeys(['title', 'removed_public'])
        ->and($shown['values'])->not->toHaveKeys(['internal_note', 'removed_hidden', 'removed_closure', 'removed_ability']);

    $removedNode = $shown['nodes'][1];
    expect($removedNode['removed'] ?? false)->toBeTrue()
        ->and($removedNode['state'] ?? null)->toBe('removed');

    // viewRestrictedHistory alone WITHOUT inbox view must NOT bypass FormSubmissionPolicy.
    $policy = app(FormSubmissionPolicy::class);
    Gate::define('form-builder.submissions.viewRestrictedHistory', static fn (): bool => true);
    expect($policy->viewRestrictedHistory($viewer, $submission))->toBeFalse()
        ->and(Gate::forUser($viewer)->allows('viewRestrictedHistory', $submission))->toBeFalse();

    // Grant inbox view alongside restricted history and legacy field ability: closure + ability fields appear,
    // and unknown component gets fallbackComponent.
    Gate::define('form-builder.inbox.view', static fn (): bool => true);
    Gate::define('view-legacy-field', static fn (): bool => true);
    expect($policy->viewRestrictedHistory($viewer, $submission))->toBeTrue()
        ->and(Gate::forUser($viewer)->allows('viewRestrictedHistory', $submission))->toBeTrue();

    $elevated = $resolver->forSubmission($submission, viewer: $viewer, currentForm: W4FCurrentHistoricalForm::make());
    $elevatedPaths = array_column($elevated['nodes'], 'path');

    expect($elevatedPaths)->toBe(['title', 'removed_public', 'removed_closure', 'removed_ability'])
        ->and($elevated['nodes'][3]['fallbackComponent'] ?? null)->toBe(HistoricalSchemaResolver::FALLBACK_COMPONENT);

    // Under removed_field_policy = 'hide', ALL removed fields and their values are stripped.
    config()->set('form-builder.schema_history.removed_field_policy', 'hide');
    $hidden = $resolver->forSubmission($submission, viewer: $viewer, currentForm: W4FCurrentHistoricalForm::make());
    expect(array_column($hidden['nodes'], 'path'))->toBe(['title'])
        ->and($hidden['meta']['removedFields'])->toBe([])
        ->and($hidden['values'])->toBe(['title' => 'Legacy Submission']);
});

it('flags decryption failures and missing form definitions cleanly', function (): void {
    Event::fake([SubmissionDecryptionFailed::class]);

    $schemaHash = w4fSeedArchive([
        'nodes' => [
            ['nodeType' => 'field', 'component' => 'text-input', 'name' => 'title', 'path' => 'title', 'canSee' => true],
        ],
    ]);

    $submission = w4fHistoricalSubmission($schemaHash, [
        'form_class' => 'App\\Forms\\DeletedFormThatDoesNotExist',
    ]);
    DB::table('form_submissions')
        ->where('id', $submission->id)
        ->update(['payload' => 'not-valid-encrypted-ciphertext']);

    $result = app(HistoricalSchemaResolver::class)->forSubmission($submission->fresh());

    expect($result['decryptionFailed'])->toBeTrue()
        ->and($result['formDefinitionMissing'])->toBeTrue()
        ->and($result['values'])->toBe([]);

    Event::assertDispatched(
        SubmissionDecryptionFailed::class,
        static fn (SubmissionDecryptionFailed $event): bool => $event->submissionId === $submission->id,
    );
});

it('requires both inbox view and restricted history gates in FormSubmissionPolicy::viewRestrictedHistory()', function (): void {
    $viewer = TestUser::query()->create(['name' => 'Policy Viewer', 'email' => 'hist-policy@test.local']);
    $schemaHash = w4fSeedArchive([
        'nodes' => [
            ['nodeType' => 'field', 'component' => 'text-input', 'name' => 'title', 'path' => 'title', 'canSee' => true],
        ],
    ]);
    $submission = w4fHistoricalSubmission($schemaHash);
    $policy = app(FormSubmissionPolicy::class);

    // Neither gate granted -> denied.
    expect($policy->viewRestrictedHistory($viewer, $submission))->toBeFalse()
        ->and(Gate::forUser($viewer)->allows('viewRestrictedHistory', $submission))->toBeFalse();

    // Inbox view alone -> denied.
    Gate::define('form-builder.inbox.view', static fn (): bool => true);
    expect($policy->viewRestrictedHistory($viewer, $submission))->toBeFalse()
        ->and(Gate::forUser($viewer)->allows('viewRestrictedHistory', $submission))->toBeFalse();

    // Restricted history alone without inbox view -> denied.
    Gate::define('form-builder.inbox.view', static fn (): bool => false);
    Gate::define('form-builder.submissions.viewRestrictedHistory', static fn (): bool => true);
    expect($policy->viewRestrictedHistory($viewer, $submission))->toBeFalse()
        ->and(Gate::forUser($viewer)->allows('viewRestrictedHistory', $submission))->toBeFalse();

    // Both gates granted -> allowed.
    Gate::define('form-builder.inbox.view', static fn (): bool => true);
    expect($policy->viewRestrictedHistory($viewer, $submission))->toBeTrue()
        ->and(Gate::forUser($viewer)->allows('viewRestrictedHistory', $submission))->toBeTrue();
});

final class W4FUnnamedGridHistoricalForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-unnamed-grid-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__w4f-unnamed-grid-form', 'POST');
    }

    public function schema(): array
    {
        return [
            Grid::make(2)->schema([
                TextInput::make('first_name')->label('First Name'),
                TextInput::make('last_name')->label('Last Name'),
            ]),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('preserves surviving child fields and values inside unnamed Grid containers when removed_field_policy is hide (BE-1)', function (): void {
    config()->set('form-builder.schema_history.removed_field_policy', 'hide');

    $form = W4FUnnamedGridHistoricalForm::make();
    $schemaHash = app(SchemaArchive::class)->ensure($form);

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4HS-BE1GRID',
        'form_key' => 'w4f-unnamed-grid-form',
        'form_class' => W4FUnnamedGridHistoricalForm::class,
        'form_version' => 1,
        'schema_hash' => $schemaHash,
        'status' => 'submitted',
        'processing_status' => 'completed',
        'payload' => [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
        ],
        'submitted_at' => CarbonImmutable::now('UTC'),
    ]);

    $result = app(HistoricalSchemaResolver::class)->forSubmission($submission, currentForm: $form);

    expect($result['meta']['isHistoricalSchema'])->toBeTrue()
        ->and($result['meta']['fallbackReason'])->toBeNull()
        ->and($result['meta']['removedFields'])->toBe([])
        ->and($result['values'])->toBe([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
        ])
        ->and($result['nodes'])->toHaveCount(1)
        ->and($result['nodes'][0]['component'] ?? null)->toBe('grid')
        ->and(array_column($result['nodes'][0]['children'] ?? [], 'path'))->toBe(['first_name', 'last_name']);
});
