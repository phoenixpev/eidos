<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\FileScannerContract;
use Eidos\Forms\Enums\OversizePolicy;
use Eidos\Forms\Enums\ScanMode;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\ScannerUnhealthy;
use Eidos\Forms\Events\TempUploadExpired;
use Eidos\Forms\Events\TempUploadRejected;
use Eidos\Forms\Events\UploadQuarantined;
use Eidos\Forms\Events\UploadScanBypassed;
use Eidos\Forms\Events\UploadScanFailed;
use Eidos\Forms\Events\UploadScanned;
use Eidos\Forms\Exceptions\UploadScanBlockedException;
use Eidos\Forms\Facades\FileScanner;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Jobs\ScanTempUploadJob;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Scanning\FakeFileScanner;
use Eidos\Forms\Scanning\FileScannerManager;
use Eidos\Forms\Scanning\ScanCoordinator;
use Eidos\Forms\Scanning\ScannerHealth;
use Eidos\Forms\Scanning\ScanResult;
use Eidos\Forms\Scanning\ScanTarget;
use Eidos\Forms\Support\FormLinter;
use Eidos\Forms\Tests\Fixtures\Forms\UploadForm;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Uploads\TempUploadData;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;

final class ScanBypassFieldForm extends AbstractForm
{
    public function id(): string
    {
        return 'scan-bypass-field-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/scan-bypass-field-form', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            FileUpload::make('unscanned_doc')
                ->label('Unscanned Doc')
                ->accept(['text/plain'])
                ->disk('public')
                ->directory('permanent/unscanned')
                ->withoutScanning(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class ScanFormOverrideForm extends AbstractForm
{
    public function id(): string
    {
        return 'scan-form-override-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/scan-form-override-form', 'POST')
            ->fileScanning(enabled: true, driver: 'fake', mode: ScanMode::Async, onError: 'reject');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title')->required(),
            FileUpload::make('document')
                ->label('Document')
                ->accept(['text/plain'])
                ->disk('public')
                ->directory('permanent/override-docs'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

function scanTestUploadRequest(TestUser $user, ?string $tenantId = null): Request
{
    $request = Request::create('/upload-form', 'GET');
    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-ID', $tenantId);
    }

    $session = new Store('test', new ArraySessionHandler(120), 'sess_scan_'.$user->id.'_'.($tenantId ?? 'global'));
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

/**
 * Return a harmless synthetic payload registered via FakeFileScanner::infect() so host AV never deletes temp files.
 */
function scanTestInfectedPayload(): string
{
    return 'synthetic-infected-fixture-payload-for-test';
}

/**
 * @param  list<string>|null  $signatures
 * @return array{
 *     token: string,
 *     storedPath: string,
 *     metaPath: string,
 *     quarantinePath: string|null,
 *     record: TempUpload,
 * }
 */
function scanTestSeedTempUpload(
    string $ownerKey,
    TempUploadStatus $status,
    string $content = 'clean document content',
    string $originalName = 'document.txt',
    ?string $scanStatus = null,
    int $scanAttempts = 0,
    ?array $signatures = null,
    ?CarbonImmutable $expiresAt = null,
    ?CarbonImmutable $scannedAt = null,
    bool $withQuarantineBlob = false,
): array {
    $uuid = strtolower(Str::uuid()->toString());
    $token = 'tmp_'.$uuid;
    $storedPath = "form-builder/tmp/{$uuid}.txt";
    $metaPath = "form-builder/tmp/{$uuid}.meta.json";

    Storage::disk('local')->put($storedPath, $content);
    Storage::disk('local')->put($metaPath, json_encode([
        'token' => $token,
        'disk' => 'local',
        'ownerKey' => $ownerKey,
        'tenantId' => null,
        'formId' => 'upload-form',
        'fieldPath' => 'document',
        'originalName' => $originalName,
        'mime' => 'text/plain',
        'size' => strlen($content),
        'width' => null,
        'height' => null,
        'storedPath' => $storedPath,
        'checksumSha256' => hash('sha256', $content),
        'createdAt' => ($scannedAt ?? CarbonImmutable::now('UTC'))->format(DATE_ATOM),
    ], JSON_THROW_ON_ERROR));

    $quarantineDisk = null;
    $quarantinePath = null;
    if ($withQuarantineBlob) {
        $quarantineDisk = 'quarantine';
        $quarantinePath = "form-builder/quarantine/2026/12/{$uuid}.quarantine";
        Storage::disk('quarantine')->put($quarantinePath, $content);
    }

    $record = app(TempUploadLedger::class)->create(new TempUploadData(
        token: $token,
        formKey: 'upload-form',
        fieldPath: 'document',
        ownerKey: $ownerKey,
        disk: 'local',
        path: $storedPath,
        originalName: $originalName,
        size: strlen($content),
        expiresAt: $expiresAt ?? CarbonImmutable::now('UTC')->addHours(24),
        status: $status,
        detectedMime: 'text/plain',
        extension: 'txt',
        checksumSha256: hash('sha256', $content),
        scanDriver: 'fake',
        scanStatus: $scanStatus,
        scanSignatures: $signatures,
        scanAttempts: $scanAttempts,
        scannedAt: $scannedAt,
        quarantineDisk: $quarantineDisk,
        quarantinePath: $quarantinePath,
    ));

    return [
        'token' => $token,
        'storedPath' => $storedPath,
        'metaPath' => $metaPath,
        'quarantinePath' => $quarantinePath,
        'record' => $record,
    ];
}

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    Storage::fake('quarantine');
    Cache::flush();

    config()->set('form-builder.file_scanning.enabled', true);
    config()->set('form-builder.file_scanning.driver', 'fake');
    config()->set('form-builder.file_scanning.mode', 'sync');
    config()->set('form-builder.file_scanning.require_clean', true);
    config()->set('form-builder.file_scanning.promotion_wait_seconds', 0);
    config()->set('form-builder.file_scanning.on_error', 'reject');
    config()->set('form-builder.file_scanning.on_oversize', 'reject');
    config()->set('form-builder.file_scanning.quarantine.disk', 'quarantine');
    config()->set('form-builder.file_scanning.quarantine.directory', 'form-builder/quarantine');
    config()->set('form-builder.file_scanning.quarantine.retention_days', 30);

    FormBuilder::register(UploadForm::class);
    UploadForm::$shouldThrowInHandle = false;
    UploadForm::$lastHandledData = null;
});

afterEach(function (): void {
    FileScanner::clearFake();
    FormBuilder::resolveTenantUsing(null);
});

it('detects infected payload via FileScanner::fake(), moves it to private quarantine, deletes temp artifacts, and emits redacted UploadQuarantined', function (): void {
    Event::fake([UploadScanned::class, UploadQuarantined::class]);
    $infectedPayload = scanTestInfectedPayload();
    $fake = FileScanner::fake();
    $fake->infect(hash('sha256', $infectedPayload), FakeFileScanner::EICAR_SIGNATURE);

    $secretFilename = 'secret-payroll-eicar.txt';
    $user = TestUser::query()->create(['name' => 'Eicar User', 'email' => 'eicar@test.local']);
    $contextToken = UploadForm::make()->toInertiaProps(scanTestUploadRequest($user))['contextToken'];

    $response = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent($secretFilename, $infectedPayload),
        ])
        ->assertCreated()
        ->assertJsonPath('status', 'quarantined')
        ->assertJsonPath('scan.status', 'infected')
        ->assertJsonPath('previewUrl', null);

    $uploadToken = (string) $response->json('token');
    $record = TempUpload::query()->where('token_hash', hash('sha256', $uploadToken))->first();
    expect($record)->not->toBeNull();
    assert($record !== null);

    expect($record->status)->toBe(TempUploadStatus::Quarantined)
        ->and($record->scan_status)->toBe('infected')
        ->and($record->scan_driver)->toBe('fake')
        ->and($record->scan_signatures)->toBe([FakeFileScanner::EICAR_SIGNATURE])
        ->and($record->quarantine_disk)->toBe('quarantine')
        ->and($record->quarantine_path)->toBeString()->toEndWith('.quarantine');

    // Temp object and JSON sidecar must be removed; quarantine copy must hold the isolated payload.
    expect(Storage::disk('local')->files('form-builder/tmp'))->toBe([])
        ->and(Storage::disk('quarantine')->exists((string) $record->quarantine_path))->toBeTrue()
        ->and(Storage::disk('quarantine')->get((string) $record->quarantine_path))->toBe($infectedPayload);

    Event::assertDispatched(UploadScanned::class, static function (UploadScanned $event) use ($record): bool {
        return $event->uploadId === $record->id
            && $event->status === ScanStatus::Infected
            && $event->signatures === [FakeFileScanner::EICAR_SIGNATURE];
    });

    Event::assertDispatched(UploadQuarantined::class, static function (UploadQuarantined $event) use ($record, $secretFilename, $infectedPayload, $uploadToken): bool {
        $payload = $event->toArray();
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

        expect($event->uploadId)->toBe($record->id)
            ->and($payload['status'])->toBe('infected')
            ->and($payload['signatures'])->toBe([FakeFileScanner::EICAR_SIGNATURE])
            ->and($payload['sha256'])->toBe(hash('sha256', $infectedPayload))
            ->and($encoded)->not->toContain($secretFilename)
            ->and($encoded)->not->toContain($infectedPayload)
            ->and($encoded)->not->toContain($uploadToken)
            ->and($encoded)->not->toContain($record->path)
            ->and($encoded)->not->toContain((string) $record->quarantine_path);

        return true;
    });

    // Submitting a quarantined upload is blocked by preflightPromotable() before temp artifact lookup.
    $submitRequest = Request::create('/upload-form', 'POST', [
        'title' => 'Blocked Report',
        'document' => $uploadToken,
    ]);
    $submitRequest->headers->set('X-Form-Context-Token', $contextToken);
    $submitRequest->setUserResolver(static fn (): TestUser => $user);

    $blockedException = null;
    try {
        UploadForm::make()->submit($submitRequest);
    } catch (UploadScanBlockedException $exception) {
        $blockedException = $exception;
    }

    expect($blockedException)->toBeInstanceOf(UploadScanBlockedException::class)
        ->and($blockedException?->translationKey)->toBe('upload.infected');
    expect(Storage::disk('public')->files('permanent/docs'))->toBe([]);
});

it('blocks promotion fail-closed for scanning, scan_failed, and quarantined uploads with exact translation keys', function (
    TempUploadStatus $status,
    string $scanStatus,
    string $expectedTranslationKey,
): void {
    $user = TestUser::query()->create(['name' => 'Gate User', 'email' => uniqid('gate', true).'@test.local']);
    $ownerKey = 'user:'.$user->id;
    $contextToken = UploadForm::make()->toInertiaProps(scanTestUploadRequest($user))['contextToken'];

    $seeded = scanTestSeedTempUpload(
        ownerKey: $ownerKey,
        status: $status,
        scanStatus: $scanStatus,
        scanAttempts: 1,
        signatures: $status === TempUploadStatus::Quarantined ? [FakeFileScanner::EICAR_SIGNATURE] : null,
        withQuarantineBlob: $status === TempUploadStatus::Quarantined,
    );

    $coordinator = app(ScanCoordinator::class);
    $caughtFromCoordinator = null;
    try {
        $coordinator->assertPromotable($seeded['record'], 'document');
    } catch (UploadScanBlockedException $exception) {
        $caughtFromCoordinator = $exception;
    }

    expect($caughtFromCoordinator)->toBeInstanceOf(UploadScanBlockedException::class)
        ->and($caughtFromCoordinator?->translationKey)->toBe($expectedTranslationKey)
        ->and($caughtFromCoordinator?->statusCode)->toBe(422)
        ->and($caughtFromCoordinator?->fieldPath)->toBe('document');

    $submitRequest = Request::create('/upload-form', 'POST', [
        'title' => 'Blocked Submit',
        'document' => $seeded['token'],
    ]);
    $submitRequest->headers->set('X-Form-Context-Token', $contextToken);
    $submitRequest->setUserResolver(static fn (): TestUser => $user);

    $caughtFromSubmit = null;
    try {
        UploadForm::make()->submit($submitRequest);
    } catch (UploadScanBlockedException $exception) {
        $caughtFromSubmit = $exception;
    }

    expect($caughtFromSubmit)->toBeInstanceOf(UploadScanBlockedException::class)
        ->and($caughtFromSubmit?->translationKey)->toBe($expectedTranslationKey)
        ->and(Storage::disk('public')->files('permanent/docs'))->toBe([]);
})->with([
    'scanning' => [TempUploadStatus::Scanning, 'pending', 'upload.scan_pending'],
    'scan_failed' => [TempUploadStatus::ScanFailed, 'error', 'upload.scan_failed'],
    'quarantined' => [TempUploadStatus::Quarantined, 'infected', 'upload.infected'],
]);

it('fails closed on on_error=reject and emits UploadScanBypassed on on_error=allow', function (): void {
    Event::fake([UploadScanFailed::class, UploadScanBypassed::class, UploadScanned::class]);

    $user = TestUser::query()->create(['name' => 'Error Policy User', 'email' => 'errpolicy@test.local']);
    $contextToken = UploadForm::make()->toInertiaProps(scanTestUploadRequest($user))['contextToken'];

    $fake = FileScanner::fake();
    $fake->failNext('scanner_error');

    config()->set('form-builder.file_scanning.on_error', 'reject');
    $rejectedResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('fail-closed.txt', 'body 1'),
        ])
        ->assertCreated()
        ->assertJsonPath('status', 'scan_failed')
        ->assertJsonPath('scan.status', 'error')
        ->assertJsonPath('previewUrl', null);

    $rejectedToken = (string) $rejectedResp->json('token');
    expect($rejectedToken)->not->toBe('');
    Event::assertDispatched(UploadScanFailed::class);
    Event::assertNotDispatched(UploadScanBypassed::class);

    // Switch to on_error=allow -> marks clean with bypass metadata and emits redacted UploadScanBypassed.
    $fake->failNext('scanner_error');
    config()->set('form-builder.file_scanning.on_error', 'allow');
    $secretName = 'bypassed-secret-file.txt';
    $allowedResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent($secretName, 'body 2'),
        ])
        ->assertCreated()
        ->assertJsonPath('status', 'clean')
        ->assertJsonPath('scan.status', 'error');

    expect($allowedResp->json('previewUrl'))->toBeString()->not->toBe('');

    $allowedToken = (string) $allowedResp->json('token');
    $allowedRecord = TempUpload::query()->where('token_hash', hash('sha256', $allowedToken))->first();
    expect($allowedRecord)->not->toBeNull();
    assert($allowedRecord !== null);
    expect($allowedRecord->meta['scan_bypass_reason'] ?? null)->toBe('scanner_error');

    Event::assertDispatched(UploadScanBypassed::class, static function (UploadScanBypassed $event) use ($allowedRecord, $secretName, $allowedToken): bool {
        $encoded = json_encode($event->toArray(), JSON_THROW_ON_ERROR);

        expect($event->uploadId)->toBe($allowedRecord?->id)
            ->and($event->reason)->toBe('scanner_error')
            ->and($encoded)->not->toContain($secretName)
            ->and($encoded)->not->toContain('body 2')
            ->and($encoded)->not->toContain($allowedToken);

        return true;
    });
});

it('enforces on_oversize reject, allow, and quarantine policies cleanly', function (): void {
    Event::fake([TempUploadRejected::class, UploadScanned::class, UploadScanBypassed::class, UploadQuarantined::class]);
    FileScanner::fake(new FakeFileScanner(maxScanBytes: 10));

    $user = TestUser::query()->create(['name' => 'Oversize User', 'email' => 'oversize@test.local']);
    $contextToken = UploadForm::make()->toInertiaProps(scanTestUploadRequest($user))['contextToken'];
    $oversizeContent = str_repeat('A', 25);

    // Policy: reject -> deletes temp object & sidecar, transitions to Rejected, emits TempUploadRejected.
    config()->set('form-builder.file_scanning.on_oversize', OversizePolicy::Reject->value);
    $rejectResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('too-big-reject.txt', $oversizeContent),
        ])
        ->assertCreated()
        ->assertJsonPath('status', 'rejected')
        ->assertJsonPath('scan.status', 'unscannable')
        ->assertJsonPath('previewUrl', null);

    $rejectToken = (string) $rejectResp->json('token');
    $rejectRecord = TempUpload::query()->where('token_hash', hash('sha256', $rejectToken))->first();
    expect($rejectRecord)->not->toBeNull();
    assert($rejectRecord !== null);
    expect($rejectRecord->status)->toBe(TempUploadStatus::Rejected)
        ->and($rejectRecord->scan_status)->toBe('unscannable')
        ->and(Storage::disk('local')->files('form-builder/tmp'))->toBe([])
        ->and(Storage::disk('quarantine')->allFiles())->toBe([]);

    Event::assertDispatched(TempUploadRejected::class, static fn (TempUploadRejected $event): bool => $event->uploadId === $rejectRecord->id);
    Event::assertDispatched(UploadScanned::class, static fn (UploadScanned $event): bool => $event->uploadId === $rejectRecord->id && $event->status === ScanStatus::Unscannable && $event->reason === 'size_limit');

    // Policy: allow -> transitions to Clean, preserves file & previewUrl, emits UploadScanBypassed.
    config()->set('form-builder.file_scanning.on_oversize', OversizePolicy::Allow->value);
    $allowResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('too-big-allow.txt', $oversizeContent),
        ])
        ->assertCreated()
        ->assertJsonPath('status', 'clean')
        ->assertJsonPath('scan.status', 'unscannable');

    expect($allowResp->json('previewUrl'))->toBeString()->not->toBe('');
    $allowToken = (string) $allowResp->json('token');
    $allowRecord = TempUpload::query()->where('token_hash', hash('sha256', $allowToken))->first();
    expect($allowRecord)->not->toBeNull();
    assert($allowRecord !== null);
    expect($allowRecord->meta['scan_bypass_reason'] ?? null)->toBe('size_limit');
    Event::assertDispatched(UploadScanBypassed::class, static fn (UploadScanBypassed $event): bool => $event->uploadId === $allowRecord->id && $event->status === ScanStatus::Unscannable && $event->reason === 'size_limit');

    // Clean temp files before quarantine policy assertion.
    Storage::disk('local')->delete(Storage::disk('local')->files('form-builder/tmp'));

    // Policy: quarantine -> copies to private quarantine disk, deletes temp artifacts, emits UploadQuarantined.
    config()->set('form-builder.file_scanning.on_oversize', OversizePolicy::Quarantine->value);
    $quarantineResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('too-big-quarantine.txt', $oversizeContent),
        ])
        ->assertCreated()
        ->assertJsonPath('status', 'quarantined')
        ->assertJsonPath('scan.status', 'unscannable')
        ->assertJsonPath('previewUrl', null);

    $quarantineToken = (string) $quarantineResp->json('token');
    $quarantineRecord = TempUpload::query()->where('token_hash', hash('sha256', $quarantineToken))->first();
    expect($quarantineRecord)->not->toBeNull();
    assert($quarantineRecord !== null);
    expect($quarantineRecord->status)->toBe(TempUploadStatus::Quarantined)
        ->and($quarantineRecord->scan_status)->toBe('unscannable')
        ->and($quarantineRecord->quarantine_disk)->toBe('quarantine')
        ->and(Storage::disk('local')->files('form-builder/tmp'))->toBe([])
        ->and(Storage::disk('quarantine')->exists((string) $quarantineRecord->quarantine_path))->toBeTrue();

    Event::assertDispatched(UploadQuarantined::class, static fn (UploadQuarantined $event): bool => $event->uploadId === $quarantineRecord->id && $event->status === ScanStatus::Unscannable && $event->reason === 'size_limit');
});

it('emits ScannerUnhealthy on 3 consecutive connection_refused failures within 60 seconds and resets after recovery or window expiry', function (): void {
    Event::fake([ScannerUnhealthy::class]);
    $fake = FileScanner::fake();

    $user = TestUser::query()->create(['name' => 'Health User', 'email' => 'health@test.local']);
    $contextToken = UploadForm::make()->toInertiaProps(scanTestUploadRequest($user))['contextToken'];

    $uploadOne = function (string $name) use ($user, $contextToken): void {
        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $contextToken)
            ->postJson('/_form-builder/upload-form/uploads/temp', [
                'field' => 'document',
                'file' => UploadedFile::fake()->createWithContent($name, 'probe body'),
            ])
            ->assertCreated();
    };

    // 2 refusals followed by a clean scan resets the counter.
    $fake->failNext(connectionRefused: true)->failNext(connectionRefused: true);
    $uploadOne('r1.txt');
    $uploadOne('r2.txt');
    Event::assertNotDispatched(ScannerUnhealthy::class);

    $uploadOne('ok.txt'); // Resets counter.

    // 2 refusals followed by 61s expiry does not trigger ScannerUnhealthy on the next refusal.
    $fake->failNext(connectionRefused: true)->failNext(connectionRefused: true);
    $uploadOne('r3.txt');
    $uploadOne('r4.txt');
    Event::assertNotDispatched(ScannerUnhealthy::class);

    $this->travel(61)->seconds();
    $fake->failNext(connectionRefused: true)->failNext(connectionRefused: true)->failNext(connectionRefused: true);
    $uploadOne('r5.txt');
    Event::assertNotDispatched(ScannerUnhealthy::class);

    $uploadOne('r6.txt');
    Event::assertNotDispatched(ScannerUnhealthy::class);

    $uploadOne('r7.txt');
    Event::assertDispatched(ScannerUnhealthy::class, static function (ScannerUnhealthy $event): bool {
        $payload = $event->toArray();
        expect($event->driver)->toBe('fake')
            ->and($event->reason)->toBe('connection_refused')
            ->and($event->consecutiveFailures)->toBe(3);
        foreach (['filename', 'original_name', 'path', 'token', 'bytes'] as $forbiddenKey) {
            expect($payload)->not->toHaveKey($forbiddenKey);
        }

        return true;
    });
});

it('runs form-builder:scanner-health across disabled, healthy, unhealthy, and unknown drivers', function (): void {
    config()->set('form-builder.file_scanning.enabled', false);
    $disabledExit = Artisan::call('form-builder:scanner-health');
    $disabledOutput = Artisan::output();
    expect($disabledExit)->toBe(0)->and($disabledOutput)->toContain('Status: disabled');

    config()->set('form-builder.file_scanning.enabled', true);
    $healthyExit = Artisan::call('form-builder:scanner-health', ['--driver' => 'fake']);
    $healthyOutput = Artisan::output();
    expect($healthyExit)->toBe(0)
        ->and($healthyOutput)->toContain('Driver: fake')
        ->and($healthyOutput)->toContain('Version: fake-1.0')
        ->and($healthyOutput)->toContain('Status: healthy');

    app(FileScannerManager::class)->extend('broken', static fn (): FileScannerContract => new class implements FileScannerContract
    {
        public function name(): string
        {
            return 'broken';
        }

        public function scan(ScanTarget $target): ScanResult
        {
            return ScanResult::error('connection_refused', engine: 'broken');
        }

        public function health(): ScannerHealth
        {
            return ScannerHealth::unhealthy('broken', 'connection_refused', latencyMs: 12);
        }

        public function maxScanBytes(): ?int
        {
            return null;
        }
    });

    $unhealthyExit = Artisan::call('form-builder:scanner-health', ['--driver' => 'broken']);
    $unhealthyOutput = Artisan::output();
    expect($unhealthyExit)->toBe(1)
        ->and($unhealthyOutput)->toContain('Driver: broken')
        ->and($unhealthyOutput)->toContain('Latency: 12 ms')
        ->and($unhealthyOutput)->toContain('Status: unhealthy')
        ->and($unhealthyOutput)->toContain('Reason: connection_refused');

    $unknownExit = Artisan::call('form-builder:scanner-health', ['--driver' => 'does-not-exist']);
    expect($unknownExit)->toBe(1);
});

it('manages quarantined uploads via form-builder:quarantine without exposing plaintext filenames', function (): void {
    $emptyExit = Artisan::call('form-builder:quarantine', ['action' => 'list']);
    expect($emptyExit)->toBe(0)->and(Artisan::output())->toContain('No quarantined uploads found.');

    $now = CarbonImmutable::now('UTC');
    $secretName = 'ultra-secret-malware-sample.pdf';

    $old = scanTestSeedTempUpload(
        ownerKey: 'user:1',
        status: TempUploadStatus::Quarantined,
        originalName: $secretName,
        scanStatus: 'infected',
        scanAttempts: 1,
        signatures: [FakeFileScanner::EICAR_SIGNATURE],
        scannedAt: $now->subDays(45),
        withQuarantineBlob: true,
    );
    $recent = scanTestSeedTempUpload(
        ownerKey: 'user:1',
        status: TempUploadStatus::Quarantined,
        originalName: 'another-hidden-name.pdf',
        scanStatus: 'infected',
        scanAttempts: 1,
        signatures: ['Test.Threat.Two'],
        scannedAt: $now->subDays(2),
        withQuarantineBlob: true,
    );

    $listExit = Artisan::call('form-builder:quarantine', ['action' => 'list']);
    $listOutput = Artisan::output();
    expect($listExit)->toBe(0)
        ->and($listOutput)->toContain($old['record']->id)
        ->and($listOutput)->toContain($recent['record']->id)
        ->and($listOutput)->toContain(FakeFileScanner::EICAR_SIGNATURE)
        ->and($listOutput)->not->toContain($secretName)
        ->and($listOutput)->not->toContain('another-hidden-name.pdf');

    // Purge removes records and blobs older than 30 days while retaining recent rows.
    $purgeExit = Artisan::call('form-builder:quarantine', ['action' => 'purge', '--older-than' => '30']);
    expect($purgeExit)->toBe(0)
        ->and(TempUpload::query()->find($old['record']->id))->toBeNull()
        ->and(Storage::disk('quarantine')->exists((string) $old['quarantinePath']))->toBeFalse()
        ->and(TempUpload::query()->find($recent['record']->id))->not->toBeNull()
        ->and(Storage::disk('quarantine')->exists((string) $recent['quarantinePath']))->toBeTrue();

    // Delete specific quarantined row by ULID.
    $deleteExit = Artisan::call('form-builder:quarantine', ['action' => 'delete', '--id' => $recent['record']->id]);
    expect($deleteExit)->toBe(0)
        ->and(TempUpload::query()->find($recent['record']->id)?->status)->toBe(TempUploadStatus::Deleted)
        ->and(TempUpload::query()->find($recent['record']->id)?->quarantine_disk)->toBeNull()
        ->and(TempUpload::query()->find($recent['record']->id)?->quarantine_path)->toBeNull()
        ->and(Storage::disk('quarantine')->exists((string) $recent['quarantinePath']))->toBeFalse();

    expect(Artisan::call('form-builder:quarantine', ['action' => 'delete']))->toBe(1);
    expect(Artisan::call('form-builder:quarantine', ['action' => 'invalid']))->toBe(1);
});

it('prunes expired temp files, ledger rows, and expired quarantine blobs via form-builder:prune-uploads', function (): void {
    Event::fake([TempUploadExpired::class]);
    $now = CarbonImmutable::now('UTC');

    $expiredTemp = scanTestSeedTempUpload(
        ownerKey: 'user:1',
        status: TempUploadStatus::Uploaded,
        expiresAt: $now->subHours(2),
        scannedAt: $now->subHours(48),
    );
    $freshTemp = scanTestSeedTempUpload(
        ownerKey: 'user:1',
        status: TempUploadStatus::Clean,
        scanStatus: 'clean',
        expiresAt: $now->addHours(24),
        scannedAt: $now,
    );
    $expiredQuarantine = scanTestSeedTempUpload(
        ownerKey: 'user:1',
        status: TempUploadStatus::Quarantined,
        scanStatus: 'infected',
        signatures: [FakeFileScanner::EICAR_SIGNATURE],
        scannedAt: $now->subDays(40),
        withQuarantineBlob: true,
    );
    $freshQuarantine = scanTestSeedTempUpload(
        ownerKey: 'user:1',
        status: TempUploadStatus::Quarantined,
        scanStatus: 'infected',
        signatures: [FakeFileScanner::EICAR_SIGNATURE],
        scannedAt: $now->subDays(5),
        withQuarantineBlob: true,
    );

    $exit = Artisan::call('form-builder:prune-uploads');
    expect($exit)->toBe(0);

    expect(TempUpload::query()->find($expiredTemp['record']->id))->toBeNull()
        ->and(Storage::disk('local')->exists($expiredTemp['storedPath']))->toBeFalse()
        ->and(Storage::disk('local')->exists($expiredTemp['metaPath']))->toBeFalse()
        ->and(TempUpload::query()->find($freshTemp['record']->id))->not->toBeNull()
        ->and(Storage::disk('local')->exists($freshTemp['storedPath']))->toBeTrue()
        ->and(TempUpload::query()->find($expiredQuarantine['record']->id))->toBeNull()
        ->and(Storage::disk('quarantine')->exists((string) $expiredQuarantine['quarantinePath']))->toBeFalse()
        ->and(TempUpload::query()->find($freshQuarantine['record']->id))->not->toBeNull()
        ->and(Storage::disk('quarantine')->exists((string) $freshQuarantine['quarantinePath']))->toBeTrue();

    Event::assertDispatched(TempUploadExpired::class, static fn (TempUploadExpired $event): bool => $event->uploadId === $expiredTemp['record']->id);
});

it('supports TestableForm::withTempUpload(..., scan: ScanStatus::Infected)->assertUploadQuarantined()', function (): void {
    $user = TestUser::query()->create(['name' => 'Testable Scan', 'email' => 'testable-scan@test.local']);
    $infectedPayload = scanTestInfectedPayload();

    $testable = UploadForm::test()
        ->actingAs($user)
        ->fill(['title' => 'Infected Submission'])
        ->withTempUpload(
            'document',
            UploadedFile::fake()->createWithContent('infected.txt', $infectedPayload),
            scan: ScanStatus::Infected,
        )
        ->assertUploadQuarantined('document');

    expect(static fn () => $testable->submit())
        ->toThrow(UploadScanBlockedException::class);

    expect(static fn () => UploadForm::test()
        ->actingAs($user)
        ->withTempUpload(
            'document',
            UploadedFile::fake()->createWithContent('clean.txt', 'safe contents'),
            scan: ScanStatus::Clean,
        )
        ->assertUploadQuarantined('document'))
        ->toThrow(AssertionFailedError::class);
});

it('reports FormLinter warnings for fail-open scanning in production, public quarantine disk, oversize maxFileSize, and withoutScanning()', function (): void {
    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'lint-scan-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/lint-scan', 'POST')
                ->fileScanning(enabled: true, onError: 'allow');
        }

        public function schema(): array
        {
            return [
                FileUpload::make('oversized_doc')->maxFileSize(4),
                FileUpload::make('unscanned_doc')->withoutScanning(),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    config()->set('form-builder.file_scanning.quarantine.disk', 'public');
    config()->set('form-builder.file_scanning.drivers.clamav.stream_max_length', 2048);

    $previousEnv = app()->bound('env') ? app()->make('env') : 'testing';
    app()->instance('env', 'production');
    try {
        $result = app(FormLinter::class)->lint($form, $form->id());
    } finally {
        app()->instance('env', $previousEnv);
    }

    $warnings = [];
    foreach ($result['diagnostics'] as $diagnostic) {
        if ($diagnostic['severity'] === 'warning') {
            $warnings[$diagnostic['rule']] = $diagnostic;
        }
    }

    expect($warnings)->toHaveKeys([
        'scan_fail_open_in_production',
        'public_quarantine_disk',
        'upload_exceeds_scanner_stream_limit',
        'upload_scanning_disabled',
    ])
        ->and($warnings['upload_exceeds_scanner_stream_limit']['path'])->toBe('oversized_doc')
        ->and($warnings['upload_scanning_disabled']['path'])->toBe('unscanned_doc');

    // Clean configuration must emit none of those 4 scanning warnings.
    $cleanForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'lint-scan-clean';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/lint-scan-clean', 'POST')
                ->fileScanning(enabled: true, onError: 'reject');
        }

        public function schema(): array
        {
            return [
                FileUpload::make('safe_doc')->maxFileSize(1),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    config()->set('form-builder.file_scanning.quarantine.disk', 'quarantine');
    config()->set('form-builder.file_scanning.drivers.clamav.stream_max_length', 10240);

    app()->instance('env', 'production');
    try {
        $cleanResult = app(FormLinter::class)->lint($cleanForm, $cleanForm->id());
    } finally {
        app()->instance('env', $previousEnv);
    }

    $cleanRules = array_column($cleanResult['diagnostics'], 'rule');
    expect($cleanRules)
        ->not->toContain('scan_fail_open_in_production')
        ->and($cleanRules)->not->toContain('public_quarantine_disk')
        ->and($cleanRules)->not->toContain('upload_exceeds_scanner_stream_limit')
        ->and($cleanRules)->not->toContain('upload_scanning_disabled');
});

it('honors per-field withoutScanning() and per-form FileScanningConfig at promotion and propagates on_error into ScanTempUploadJob', function (): void {
    $fake = FileScanner::fake();
    FormBuilder::register(ScanBypassFieldForm::class);
    FormBuilder::register(ScanFormOverrideForm::class);

    $user = TestUser::query()->create(['name' => 'Override User', 'email' => 'override@test.local']);

    // Global enabled: true + per-field withoutScanning() skips scanning and promotes cleanly.
    config()->set('form-builder.file_scanning.enabled', true);
    config()->set('form-builder.file_scanning.require_clean', true);

    $bypassContextToken = ScanBypassFieldForm::make()->toInertiaProps(scanTestUploadRequest($user))['contextToken'];
    $bypassUpload = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $bypassContextToken)
        ->postJson('/_form-builder/scan-bypass-field-form/uploads/temp', [
            'field' => 'unscanned_doc',
            'file' => UploadedFile::fake()->createWithContent('bypass.txt', 'unscanned body'),
        ])
        ->assertCreated()
        ->assertJsonPath('status', 'uploaded')
        ->assertJsonPath('scan.status', 'skipped');

    expect($bypassUpload->json('previewUrl'))->toBeString()->not->toBe('')
        ->and($fake->scannedCount())->toBe(0);

    $bypassToken = (string) $bypassUpload->json('token');
    $bypassSubmit = Request::create('/scan-bypass-field-form', 'POST', [
        'title' => 'Allowed Unscanned',
        'unscanned_doc' => $bypassToken,
    ]);
    $bypassSubmit->headers->set('X-Form-Context-Token', $bypassContextToken);
    $bypassSubmit->setUserResolver(static fn (): TestUser => $user);

    ScanBypassFieldForm::make()->submit($bypassSubmit);
    expect(Storage::disk('public')->files('permanent/unscanned'))->toHaveCount(1)
        ->and(TempUpload::query()->where('token_hash', hash('sha256', $bypassToken))->first()?->status)->toBe(TempUploadStatus::Promoted);

    // Global enabled: false & on_error: allow + form fileScanning(enabled: true, onError: 'reject') enforces gate and propagates on_error.
    Bus::fake([ScanTempUploadJob::class]);
    config()->set('form-builder.file_scanning.enabled', false);
    config()->set('form-builder.file_scanning.on_error', 'allow');

    $overrideContextToken = ScanFormOverrideForm::make()->toInertiaProps(scanTestUploadRequest($user))['contextToken'];
    $overrideUpload = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $overrideContextToken)
        ->postJson('/_form-builder/scan-form-override-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('strict.txt', 'must scan body'),
        ])
        ->assertCreated()
        ->assertJsonPath('status', 'scanning')
        ->assertJsonPath('scan.status', 'pending')
        ->assertJsonPath('previewUrl', null);

    $overrideToken = (string) $overrideUpload->json('token');
    $overrideRecord = TempUpload::query()->where('token_hash', hash('sha256', $overrideToken))->first();
    expect($overrideRecord)->not->toBeNull();
    assert($overrideRecord instanceof TempUpload);

    $dispatched = Bus::dispatched(
        ScanTempUploadJob::class,
        static fn (ScanTempUploadJob $job): bool => $job->uploadId === $overrideRecord->id,
    );
    expect($dispatched)->toHaveCount(1);
    $job = $dispatched->first();
    expect($job)->toBeInstanceOf(ScanTempUploadJob::class);
    assert($job instanceof ScanTempUploadJob);
    expect($job->driver)->toBe('fake')
        ->and($job->scanOverrides['enabled'] ?? null)->toBeTrue()
        ->and($job->scanOverrides['on_error'] ?? null)->toBe('reject');

    $overrideSubmit = Request::create('/scan-form-override-form', 'POST', [
        'title' => 'Blocked Until Clean',
        'document' => $overrideToken,
    ]);
    $overrideSubmit->headers->set('X-Form-Context-Token', $overrideContextToken);
    $overrideSubmit->setUserResolver(static fn (): TestUser => $user);

    $blocked = null;
    try {
        ScanFormOverrideForm::make()->submit($overrideSubmit);
    } catch (UploadScanBlockedException $exception) {
        $blocked = $exception;
    }

    expect($blocked)->toBeInstanceOf(UploadScanBlockedException::class)
        ->and($blocked?->translationKey)->toBe('upload.scan_pending')
        ->and(Storage::disk('public')->files('permanent/override-docs'))->toBe([]);

    // Running the dispatched async job with its propagated overrides fails closed despite global on_error: 'allow'.
    $fake->failNext('scanner_error');
    $outcome = app(ScanCoordinator::class)->runScanAttempt(
        upload: $overrideRecord,
        overrides: $job->scanOverrides,
        attempt: 1,
        canReleaseForRetry: false,
    );
    expect($outcome['upload']?->status)->toBe(TempUploadStatus::ScanFailed);
});

it('fires ScannerUnhealthy globally after 3 connection_refused failures across different tenants and resets via health()', function (): void {
    Event::fake([ScannerUnhealthy::class]);
    $fake = FileScanner::fake();
    FormBuilder::resolveTenantUsing(static fn (?Request $request): ?string => $request?->header('X-Tenant-ID'));

    $user = TestUser::query()->create(['name' => 'Multi Tenant Health', 'email' => 'mt-health@test.local']);
    $tokens = [
        'tenant-alpha' => UploadForm::make()->toInertiaProps(scanTestUploadRequest($user, 'tenant-alpha'))['contextToken'],
        'tenant-beta' => UploadForm::make()->toInertiaProps(scanTestUploadRequest($user, 'tenant-beta'))['contextToken'],
        'tenant-gamma' => UploadForm::make()->toInertiaProps(scanTestUploadRequest($user, 'tenant-gamma'))['contextToken'],
    ];

    $uploadForTenant = function (string $tenantId, string $name) use ($user, $tokens): void {
        $this->actingAs($user)
            ->withHeaders([
                'X-Form-Context-Token' => $tokens[$tenantId],
                'X-Tenant-ID' => $tenantId,
            ])
            ->postJson('/_form-builder/upload-form/uploads/temp', [
                'field' => 'document',
                'file' => UploadedFile::fake()->createWithContent($name, 'tenant probe body'),
            ])
            ->assertCreated();
    };

    // 2 refusals across distinct tenants followed by a healthy probe must reset the global counter.
    $fake->failNext(connectionRefused: true)->failNext(connectionRefused: true);
    $uploadForTenant('tenant-alpha', 'pre1.txt');
    $uploadForTenant('tenant-beta', 'pre2.txt');
    Event::assertNotDispatched(ScannerUnhealthy::class);

    expect(app(ScanCoordinator::class)->health('fake')->healthy)->toBeTrue();

    // 3 consecutive refusals across 3 different tenants within 60 seconds fire ScannerUnhealthy globally.
    $fake->failNext(connectionRefused: true)
        ->failNext(connectionRefused: true)
        ->failNext(connectionRefused: true);
    $uploadForTenant('tenant-gamma', 'f1.txt');
    Event::assertNotDispatched(ScannerUnhealthy::class);

    $uploadForTenant('tenant-alpha', 'f2.txt');
    Event::assertNotDispatched(ScannerUnhealthy::class);

    $uploadForTenant('tenant-beta', 'f3.txt');
    Event::assertDispatchedTimes(ScannerUnhealthy::class, 1);
    Event::assertDispatched(ScannerUnhealthy::class, static function (ScannerUnhealthy $event): bool {
        return $event->driver === 'fake'
            && $event->reason === 'connection_refused'
            && $event->consecutiveFailures === 3;
    });
});

it('reports FormLinter warnings for global uploads.max_size_kb exceeding stream_max_length, null driver in production, and oversize fail-open in production', function (): void {
    $form = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'lint-global-scan-form';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/lint-global-scan', 'POST')
                ->fileScanning(
                    enabled: true,
                    driver: 'null',
                    requireClean: false,
                    onOversize: OversizePolicy::Allow,
                );
        }

        public function schema(): array
        {
            return [
                FileUpload::make('global_max_doc'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    config()->set('form-builder.uploads.max_size_kb', 4096);
    config()->set('form-builder.file_scanning.drivers.clamav.stream_max_length', 2_097_152);
    config()->set('form-builder.file_scanning.quarantine.disk', 'quarantine');

    $previousEnv = app()->bound('env') ? app()->make('env') : 'testing';
    app()->instance('env', 'production');
    try {
        $result = app(FormLinter::class)->lint($form, $form->id());
    } finally {
        app()->instance('env', $previousEnv);
    }

    $warnings = [];
    foreach ($result['diagnostics'] as $diagnostic) {
        if ($diagnostic['severity'] === 'warning') {
            $warnings[$diagnostic['rule']] = $diagnostic;
        }
    }

    expect($warnings)->toHaveKeys([
        'upload_exceeds_scanner_stream_limit',
        'scan_null_driver_in_production',
        'scan_oversize_fail_open_in_production',
    ])
        ->and($warnings['upload_exceeds_scanner_stream_limit']['path'])->toBe('global_max_doc')
        ->and($warnings['scan_null_driver_in_production']['meta'])->toHaveKey('driver', 'null')
        ->and($warnings['scan_null_driver_in_production']['meta'])->toHaveKey('requireClean', false)
        ->and($warnings['scan_oversize_fail_open_in_production']['meta'])->toHaveKey('onOversize', 'allow');

    $safeForm = new class extends AbstractForm
    {
        public function id(): string
        {
            return 'lint-global-scan-safe';
        }

        public function configure(FormConfig $config): void
        {
            $config->endpoint('/lint-global-scan-safe', 'POST')
                ->fileScanning(
                    enabled: true,
                    driver: 'clamav',
                    requireClean: true,
                    onOversize: OversizePolicy::Reject,
                );
        }

        public function schema(): array
        {
            return [
                FileUpload::make('global_safe_doc'),
            ];
        }

        public function handle(mixed $data): mixed
        {
            return $data;
        }
    };

    config()->set('form-builder.uploads.max_size_kb', 1024);

    app()->instance('env', 'production');
    try {
        $safeResult = app(FormLinter::class)->lint($safeForm, $safeForm->id());
    } finally {
        app()->instance('env', $previousEnv);
    }

    $safeRules = array_column($safeResult['diagnostics'], 'rule');
    expect($safeRules)->not->toContain('upload_exceeds_scanner_stream_limit')
        ->and($safeRules)->not->toContain('scan_null_driver_in_production')
        ->and($safeRules)->not->toContain('scan_oversize_fail_open_in_production');
});
