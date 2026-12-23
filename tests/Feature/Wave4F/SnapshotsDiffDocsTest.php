<?php

declare(strict_types=1);

use Eidos\Forms\DevTools\Diff\ChangeSeverity;
use Eidos\Forms\DevTools\Diff\FormIntrospection;
use Eidos\Forms\DevTools\Diff\SchemaDiffer;
use Eidos\Forms\DevTools\Docs\FormDictionaryBuilder;
use Eidos\Forms\DevTools\Docs\HtmlDictionaryRenderer;
use Eidos\Forms\DevTools\Docs\MarkdownDictionaryRenderer;
use Eidos\Forms\DevTools\Snapshot\SchemaSnapshotter;
use Eidos\Forms\DevTools\Snapshot\SnapshotRepository;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Illuminate\Support\Facades\File;

final class W4FSnapshotV1Form extends AbstractForm
{
    public static bool $closureExecuted = false;

    protected int $version = 1;

    public function id(): string
    {
        return 'w4f-snap-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4f-snap-form', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full name')->required(),
            PasswordInput::make('secret_pin')->label('PIN')->default('987654'),
            TextInput::make('api_token')->label('API Token')->encrypted()->default('sk_live_secret'),
            TextInput::make('admin_note')
                ->label('Admin Note')
                ->canSee(static function (): bool {
                    self::$closureExecuted = true;

                    return false;
                }),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FSnapshotV2BreakingForm extends AbstractForm
{
    protected int $version = 1;

    public function id(): string
    {
        return 'w4f-snap-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/w4f-snap-form', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('email')->label('Email')->required(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

beforeEach(function (): void {
    W4FSnapshotV1Form::$closureExecuted = false;
});

it('produces deterministic snapshots, never executes canSee closures, and redacts secret defaults', function (): void {
    $snapshotter = app(SchemaSnapshotter::class);
    $first = $snapshotter->snapshotObject(new W4FSnapshotV1Form);
    $second = $snapshotter->snapshotObject(new W4FSnapshotV1Form);

    expect(W4FSnapshotV1Form::$closureExecuted)->toBeFalse();
    expect($first->toCanonicalJson())->toBe($second->toCanonicalJson());
    expect($first->schemaHash)->toBe($second->schemaHash);

    $json = $first->toCanonicalJson();
    expect($json)->not->toContain('987654');
    expect($json)->not->toContain('sk_live_secret');
    expect($first->content['fields']['admin_note']['authorization']['canSee'])->toBe(['$dynamic' => 'closure']);
});

it('diffs breaking removals cleanly and returns expected DiffFormsCommand exit codes', function (): void {
    $tmpDir = sys_get_temp_dir().'/w4f_snap_'.bin2hex(random_bytes(4));
    File::makeDirectory($tmpDir, 0755, true);

    try {
        config()->set('form-builder.dev_tooling.snapshots.path', $tmpDir);
        $snapshotter = app(SchemaSnapshotter::class);
        $baseline = $snapshotter->snapshotObject(new W4FSnapshotV1Form);
        $breaking = $snapshotter->snapshotObject(new W4FSnapshotV2BreakingForm);

        $diff = (new SchemaDiffer)->diff($baseline, $breaking, FormIntrospection::synthetic(false));
        expect($diff->unhandledBreakingCount())->toBeGreaterThan(0);

        $codes = array_map(static fn ($change): string => $change->code, $diff->changes);
        expect($codes)->toContain('field.removed');

        $hasBreaking = false;
        foreach ($diff->changes as $change) {
            if ($change->severity === ChangeSeverity::Breaking && ! $change->handled) {
                $hasBreaking = true;
            }
        }
        expect($hasBreaking)->toBeTrue();

        // Missing snapshot + --require-snapshot => exit 2.
        $registry = app(FormBuilderRegistry::class);
        $registry->register(W4FSnapshotV1Form::class);
        $this->artisan('form-builder:diff', [
            'form' => ['w4f-snap-form'],
            '--require-snapshot' => true,
        ])->assertExitCode(2);

        // Save matching snapshot => exit 0.
        $repo = new SnapshotRepository($tmpDir);
        $repo->write($baseline);
        $this->artisan('form-builder:diff', [
            'form' => ['w4f-snap-form'],
            '--fail-on' => 'breaking',
        ])->assertExitCode(0);

        // Save breaking baseline relative to registered W4FSnapshotV1Form => exit 1.
        $repo->write($breaking);
        $this->artisan('form-builder:diff', [
            'form' => ['w4f-snap-form'],
            '--fail-on' => 'breaking',
        ])->assertExitCode(1);
    } finally {
        File::deleteDirectory($tmpDir);
    }
});

it('refuses form-builder:fixture in production and emits deterministic Markdown and HTML docs', function (): void {
    $originalEnv = $this->app->environment();
    $this->app->detectEnvironment(static fn (): string => 'production');
    try {
        $this->artisan('form-builder:fixture', ['form' => 'w4f-snap-form'])
            ->assertExitCode(3);
    } finally {
        $this->app->detectEnvironment(static fn (): string => $originalEnv);
    }

    $snapshot = app(SchemaSnapshotter::class)->snapshotObject(new W4FSnapshotV1Form);
    $dict = (new FormDictionaryBuilder)->build($snapshot, 'en')->toArray();

    $mdFirst = (new MarkdownDictionaryRenderer)->render([$dict], ['includeGraph' => true, 'withTimestamp' => false]);
    $mdSecond = (new MarkdownDictionaryRenderer)->render([$dict], ['includeGraph' => true, 'withTimestamp' => false]);
    expect($mdFirst)->toBe($mdSecond);
    expect($mdFirst['w4f-snap-form.md'])->toContain('# w4f-snap-form');
    expect($mdFirst['w4f-snap-form.md'])->toContain('full_name');
    expect($mdFirst['index.md'])->toContain('w4f-snap-form');

    $htmlFirst = (new HtmlDictionaryRenderer)->render([$dict], ['includeGraph' => true, 'withTimestamp' => false]);
    $htmlSecond = (new HtmlDictionaryRenderer)->render([$dict], ['includeGraph' => true, 'withTimestamp' => false]);
    expect($htmlFirst)->toBe($htmlSecond);
    expect($htmlFirst['w4f-snap-form.html'])->not->toContain('<script');
    expect($htmlFirst['w4f-snap-form.html'])->toContain('full_name');

    $tmpDocs = sys_get_temp_dir().'/w4f_docs_'.bin2hex(random_bytes(4));
    File::makeDirectory($tmpDocs, 0755, true);
    try {
        app(FormBuilderRegistry::class)->register(W4FSnapshotV1Form::class);
        $this->artisan('form-builder:docs', [
            'form' => ['w4f-snap-form'],
            '--format' => 'markdown',
            '--output' => $tmpDocs,
        ])->assertExitCode(0);

        $this->artisan('form-builder:docs', [
            'form' => ['w4f-snap-form'],
            '--format' => 'markdown',
            '--output' => $tmpDocs,
            '--check' => true,
        ])->assertExitCode(0);
    } finally {
        File::deleteDirectory($tmpDocs);
    }
});
