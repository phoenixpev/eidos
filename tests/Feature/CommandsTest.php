<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosaveManager;
use Eidos\Forms\Drivers\Autosave\AutosavePayload;
use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftManager;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Persistence\TempUploadStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

afterEach(function (): void {
    foreach ([
        app_path('Forms'),
        resource_path('js/components/forms'),
    ] as $dir) {
        if (File::isDirectory($dir)) {
            File::deleteDirectory($dir);
        }
    }
});

it('generates form classes with --steps, --modal, --model, and --dto options via make:form', function (): void {
    $this->artisan('make:form', [
        'name' => 'Billing/InvoiceForm',
        '--steps' => true,
        '--force' => true,
    ])->assertSuccessful();

    $stepsPath = app_path('Forms/Billing/InvoiceForm.php');
    expect(File::exists($stepsPath))->toBeTrue();
    expect(File::get($stepsPath))->toContain('Step::make')->toContain('class InvoiceForm');

    $this->artisan('make:form', [
        'name' => 'QuickNoteModalForm',
        '--modal' => true,
        '--model' => 'App\\Models\\Note',
        '--dto' => 'App\\Dtos\\NoteDto',
        '--force' => true,
    ])->assertSuccessful();

    $modalPath = app_path('Forms/QuickNoteModalForm.php');
    expect(File::exists($modalPath))->toBeTrue();
    $modalContent = File::get($modalPath);
    expect($modalContent)->toContain('FormMode::Modal');
    expect($modalContent)->toContain('// Bound model: \\App\\Models\\Note');
    expect($modalContent)->toContain('->dto(\\App\\Dtos\\NoteDto::class)');
});

it('generates custom fields with --vue and --options flags via make:form-field', function (): void {
    $this->artisan('make:form-field', [
        'name' => 'RatingPicker',
        '--vue' => true,
        '--options' => true,
        '--force' => true,
    ])->assertSuccessful();

    $phpPath = app_path('Forms/Fields/RatingPicker.php');
    $vuePath = resource_path('js/components/forms/RatingPicker.vue');

    expect(File::exists($phpPath))->toBeTrue();
    expect(File::exists($vuePath))->toBeTrue();
    expect(File::get($phpPath))->toContain('extends AbstractOptionField');
});

it('generates option provider classes via make:option-provider', function (): void {
    $this->artisan('make:option-provider', [
        'name' => 'CountryProvider',
        '--model' => 'App\\Models\\Country',
        '--force' => true,
    ])->assertSuccessful();

    $path = app_path('Forms/OptionProviders/CountryProvider.php');
    expect(File::exists($path))->toBeTrue();
    expect(File::get($path))
        ->toContain('implements OptionProviderContract')
        ->toContain('// Query model: \\App\\Models\\Country');
});

it('prunes expired temporary uploads via form-builder:prune-uploads while keeping fresh uploads', function (): void {
    Storage::fake('local');
    $store = app(TempUploadStore::class);

    $stale = $store->store(
        file: UploadedFile::fake()->createWithContent('stale.txt', 'old'),
        ownerKey: 'user:1',
        formId: 'upload-form',
        fieldPath: 'document',
    );
    $fresh = $store->store(
        file: UploadedFile::fake()->createWithContent('fresh.txt', 'new'),
        ownerKey: 'user:1',
        formId: 'upload-form',
        fieldPath: 'document',
    );

    // Backdate stale upload metadata createdAt & file mtime.
    $staleUuid = substr($stale['token'], 4);
    $staleMetaPath = "form-builder/tmp/{$staleUuid}.meta.json";
    $staleMeta = json_decode((string) Storage::disk('local')->get($staleMetaPath), true, 512, JSON_THROW_ON_ERROR);
    $staleMeta['createdAt'] = CarbonImmutable::now('UTC')->subHours(30)->format(DATE_ATOM);
    Storage::disk('local')->put($staleMetaPath, json_encode($staleMeta, JSON_THROW_ON_ERROR));

    $this->artisan('form-builder:prune-uploads', ['--hours' => 24])
        ->assertSuccessful()
        ->expectsOutputToContain('Pruned 1 expired temporary upload(s).');

    expect(Storage::disk('local')->exists($stale['storedPath']))->toBeFalse();
    expect(Storage::disk('local')->exists($staleMetaPath))->toBeFalse();
    expect(Storage::disk('local')->exists($fresh['storedPath']))->toBeTrue();

    $this->artisan('form-builder:prune-uploads', ['--hours' => 0])
        ->assertFailed();
});

it('prunes expired drafts and autosaves via form-builder:prune-drafts', function (): void {
    $draftDriver = app(DraftManager::class)->driver('database');
    $draftKey = new DraftKey('prune-test', 'user:1');
    $draftDriver->save($draftKey, new DraftPayload(['a' => 1], 1, expiresAt: CarbonImmutable::now('UTC')->subHour()));
    $activeDraft = $draftDriver->save($draftKey, new DraftPayload(['a' => 2], 1, expiresAt: CarbonImmutable::now('UTC')->addHour()));

    $autosaveDriver = app(AutosaveManager::class)->driver('database');
    $autoKey = new AutosaveKey('prune-test', 'user:1');
    $autosaveDriver->save($autoKey, new AutosavePayload(['b' => 1], 1, expiresAt: CarbonImmutable::now('UTC')->subHour()));

    $this->artisan('form-builder:prune-drafts', ['--driver' => 'database'])
        ->assertSuccessful()
        ->expectsOutputToContain('Pruned 1 expired draft(s) and 1 expired autosave(s) for driver [database].');

    expect($draftDriver->find($draftKey, $activeDraft->id))->not->toBeNull();
    expect($autosaveDriver->find($autoKey))->toBeNull();

    $this->artisan('form-builder:prune-drafts', ['--driver' => 'nonexistent'])
        ->assertFailed();
});
