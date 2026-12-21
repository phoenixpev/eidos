<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\TempUploadExpired;
use Eidos\Forms\Events\TempUploadPromoted;
use Eidos\Forms\Events\TempUploadReceived;
use Eidos\Forms\Events\TempUploadRejected;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Exceptions\InvalidUploadTransitionException;
use Eidos\Forms\Facades\FileScanner;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Jobs\ScanTempUploadJob;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Scanning\ScanCoordinator;
use Eidos\Forms\Tests\Fixtures\Forms\UploadForm;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Uploads\TempUploadData;
use Eidos\Forms\Uploads\UploadOwner;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

function ledgerTestUploadRequest(TestUser $user, ?string $tenantId = null): Request
{
    $request = Request::create('/upload-form', 'GET');
    if ($tenantId !== null) {
        $request->headers->set('X-Tenant-ID', $tenantId);
    }

    $session = new Store('test', new ArraySessionHandler(120), 'sess_ledger_'.$user->id.'_'.($tenantId ?? 'global'));
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

function ledgerTestMinimalPng(int $width, int $height): string
{
    $sig = "\x89PNG\r\n\x1a\n";
    $ihdrData = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $ihdr = pack('N', strlen($ihdrData)).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));
    $rawScanline = str_repeat("\x00".str_repeat("\x00\x80\xff", $width), $height);
    $idatData = function_exists('gzcompress') ? (string) gzcompress($rawScanline) : '';
    $idat = pack('N', strlen($idatData)).'IDAT'.$idatData.pack('N', crc32('IDAT'.$idatData));
    $iend = pack('N', 0).'IEND'.pack('N', crc32('IEND'));

    return $sig.$ihdr.$idat.$iend;
}

function ledgerTestMakeData(
    string $token,
    string $ownerKey = 'user:1',
    string $formKey = 'upload-form',
    string $fieldPath = 'document',
    ?string $tenantId = null,
    string $originalName = 'secret-contract.pdf',
    TempUploadStatus $status = TempUploadStatus::Uploaded,
    ?CarbonImmutable $expiresAt = null,
    ?string $scanStatus = null,
    int $scanAttempts = 0,
    ?string $detectedMime = 'application/pdf',
    ?string $path = null,
): TempUploadData {
    $uuid = str_starts_with($token, 'tmp_') ? substr($token, 4) : strtolower(Str::uuid()->toString());

    return new TempUploadData(
        token: $token,
        formKey: $formKey,
        fieldPath: $fieldPath,
        ownerKey: $ownerKey,
        disk: 'local',
        path: $path ?? "form-builder/tmp/{$uuid}.pdf",
        originalName: $originalName,
        size: 128,
        expiresAt: $expiresAt ?? CarbonImmutable::now('UTC')->addHours(24),
        tenantId: $tenantId,
        status: $status,
        detectedMime: $detectedMime,
        scanStatus: $scanStatus,
        scanAttempts: $scanAttempts,
    );
}

/**
 * Create a matching temp object, JSON sidecar, and ledger record for direct preview/status assertions.
 *
 * @return array{token: string, record: TempUpload, previewUrl: string}
 */
function ledgerTestCreateStoredUpload(
    string $ownerKey,
    string $content,
    string $originalName,
    string $mime,
    string $extension,
    TempUploadStatus $status,
    ?string $scanStatus = null,
    int $scanAttempts = 0,
    ?string $tenantId = null,
    string $formKey = 'upload-form',
    string $fieldPath = 'document',
): array {
    $uuid = strtolower(Str::uuid()->toString());
    $token = 'tmp_'.$uuid;
    $dir = 'form-builder/tmp';
    $storedPath = "{$dir}/{$uuid}.{$extension}";
    $metaPath = "{$dir}/{$uuid}.meta.json";

    Storage::disk('local')->put($storedPath, $content);
    Storage::disk('local')->put($metaPath, json_encode([
        'token' => $token,
        'disk' => 'local',
        'ownerKey' => $ownerKey,
        'tenantId' => $tenantId,
        'formId' => $formKey,
        'fieldPath' => $fieldPath,
        'originalName' => $originalName,
        'mime' => $mime,
        'size' => strlen($content),
        'width' => null,
        'height' => null,
        'storedPath' => $storedPath,
        'checksumSha256' => hash('sha256', $content),
        'createdAt' => CarbonImmutable::now('UTC')->format(DATE_ATOM),
    ], JSON_THROW_ON_ERROR));

    $ledger = app(TempUploadLedger::class);
    $record = $ledger->create(new TempUploadData(
        token: $token,
        formKey: $formKey,
        fieldPath: $fieldPath,
        ownerKey: $ownerKey,
        disk: 'local',
        path: $storedPath,
        originalName: $originalName,
        size: strlen($content),
        expiresAt: CarbonImmutable::now('UTC')->addHours(24),
        tenantId: $tenantId,
        status: $status,
        detectedMime: $mime,
        extension: $extension,
        checksumSha256: hash('sha256', $content),
        scanDriver: 'fake',
        scanStatus: $scanStatus,
        scanAttempts: $scanAttempts,
        scannedAt: $status === TempUploadStatus::Clean ? CarbonImmutable::now('UTC') : null,
    ));

    $previewUrl = URL::temporarySignedRoute(
        'form-builder.uploads.preview',
        CarbonImmutable::now('UTC')->addMinutes(30),
        ['formKey' => $formKey, 'token' => $token],
    );

    return [
        'token' => $token,
        'record' => $record,
        'previewUrl' => $previewUrl,
    ];
}

final class LedgerRevocableUploadForm extends AbstractForm
{
    public static bool $allowUpload = true;

    public function id(): string
    {
        return 'ledger-revocable-upload';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/ledger-revocable-upload', 'POST');
    }

    public function schema(): array
    {
        return [
            FileUpload::make('document')
                ->label('Document')
                ->accept(['text/plain'])
                ->disk('public')
                ->directory('permanent/docs')
                ->canSee(static fn (): bool => self::$allowUpload),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    FormBuilder::register(UploadForm::class);
    UploadForm::$shouldThrowInHandle = false;
    UploadForm::$lastHandledData = null;
    LedgerRevocableUploadForm::$allowUpload = true;
});

afterEach(function (): void {
    FileScanner::clearFake();
    FormBuilder::resolveTenantUsing(null);
    LedgerRevocableUploadForm::$allowUpload = true;
});

it('stores SHA-256 token_hash and owner_key_hash only and encrypts original_name in the raw DB row', function (): void {
    $token = 'tmp_'.strtolower(Str::uuid()->toString());
    $ownerKey = 'user:42-super-secret-owner';
    $originalName = 'executive-compensation-2026.pdf';

    $ledger = app(TempUploadLedger::class);
    $record = $ledger->create(ledgerTestMakeData(
        token: $token,
        ownerKey: $ownerKey,
        tenantId: 'tenant-alpha',
        originalName: $originalName,
    ));

    $raw = DB::table('form_temp_uploads')->where('id', $record->id)->first();
    expect($raw)->not->toBeNull();
    assert($raw !== null);

    expect($raw->token_hash)->toBe(hash('sha256', $token))
        ->and($raw->owner_key_hash)->toBe(hash('sha256', $ownerKey))
        ->and($raw->original_name)->not->toBe($originalName)
        ->and(Crypt::decryptString((string) $raw->original_name))->toBe($originalName)
        ->and($record->original_name)->toBe($originalName);

    $rawJson = json_encode((array) $raw, JSON_THROW_ON_ERROR);
    expect($rawJson)->not->toContain($token)
        ->and($rawJson)->not->toContain($ownerKey)
        ->and($rawJson)->not->toContain($originalName);

    $modelArray = $record->toArray();
    foreach ([
        'token_hash',
        'owner_key_hash',
        'original_name',
        'path',
        'quarantine_disk',
        'quarantine_path',
    ] as $hiddenKey) {
        expect($modelArray)->not->toHaveKey($hiddenKey);
    }
});

it('enforces tenant, form, field, owner, and token matching in TempUploadLedger::findByToken()', function (): void {
    $token = 'tmp_'.strtolower(Str::uuid()->toString());
    $ledger = app(TempUploadLedger::class);

    $record = $ledger->create(ledgerTestMakeData(
        token: $token,
        ownerKey: 'user:10',
        formKey: 'upload-form',
        fieldPath: 'document',
        tenantId: 'tenant-a',
    ));

    $exact = UploadOwner::make('upload-form', 'document', 'user:10', 'tenant-a');
    expect($ledger->findByToken($token, $exact)?->id)->toBe($record->id);

    expect($ledger->findByToken($token, UploadOwner::make('upload-form', 'document', 'user:10', 'tenant-b')))->toBeNull()
        ->and($ledger->findByToken($token, UploadOwner::make('upload-form', 'document', 'user:10', null)))->toBeNull()
        ->and($ledger->findByToken($token, UploadOwner::make('other-form', 'document', 'user:10', 'tenant-a')))->toBeNull()
        ->and($ledger->findByToken($token, UploadOwner::make('upload-form', 'avatar', 'user:10', 'tenant-a')))->toBeNull()
        ->and($ledger->findByToken($token, UploadOwner::make('upload-form', 'document', 'user:99', 'tenant-a')))->toBeNull()
        ->and($ledger->findByToken('tmp_'.strtolower(Str::uuid()->toString()), $exact))->toBeNull();
});

it('enforces guarded TempUploadStatus state machine transitions and clears promoted_at on rollback', function (): void {
    $ledger = app(TempUploadLedger::class);

    $upload = $ledger->create(ledgerTestMakeData(
        token: 'tmp_'.strtolower(Str::uuid()->toString()),
        status: TempUploadStatus::Uploaded,
    ));

    $scanning = $ledger->transition($upload, TempUploadStatus::Scanning, ['scan_driver' => 'fake']);
    expect($scanning->status)->toBe(TempUploadStatus::Scanning);

    $clean = $ledger->transition($scanning, TempUploadStatus::Clean, ['scan_status' => 'clean']);
    expect($clean->status)->toBe(TempUploadStatus::Clean);

    $promoted = $ledger->transition($clean, TempUploadStatus::Promoted);
    expect($promoted->status)->toBe(TempUploadStatus::Promoted)
        ->and($promoted->promoted_at)->not->toBeNull();

    // Promoted -> Uploaded must be rejected.
    expect(static fn () => $ledger->transition($promoted, TempUploadStatus::Uploaded))
        ->toThrow(InvalidUploadTransitionException::class);

    // Promoted -> Clean is explicitly allowed for transaction rollback and clears promoted_at.
    $reverted = $ledger->transition($promoted, TempUploadStatus::Clean);
    expect($reverted->status)->toBe(TempUploadStatus::Clean)
        ->and($reverted->promoted_at)->toBeNull();

    // Stale model whose status changed concurrently must throw InvalidUploadTransitionException.
    expect(static fn () => $ledger->transition($promoted, TempUploadStatus::Clean))
        ->toThrow(InvalidUploadTransitionException::class);
});

it('rejects disallowed TempUploadStatus transitions across the state machine', function (
    TempUploadStatus $from,
    TempUploadStatus $to,
): void {
    $ledger = app(TempUploadLedger::class);
    $upload = $ledger->create(ledgerTestMakeData(
        token: 'tmp_'.strtolower(Str::uuid()->toString()),
        status: $from,
    ));

    expect(static fn () => $ledger->transition($upload, $to))
        ->toThrow(InvalidUploadTransitionException::class);
})->with([
    'uploaded -> infected' => [TempUploadStatus::Uploaded, TempUploadStatus::Infected],
    'uploaded -> quarantined' => [TempUploadStatus::Uploaded, TempUploadStatus::Quarantined],
    'clean -> uploaded' => [TempUploadStatus::Clean, TempUploadStatus::Uploaded],
    'infected -> clean' => [TempUploadStatus::Infected, TempUploadStatus::Clean],
    'infected -> deleted' => [TempUploadStatus::Infected, TempUploadStatus::Deleted],
    'quarantined -> clean' => [TempUploadStatus::Quarantined, TempUploadStatus::Clean],
    'quarantined -> promoted' => [TempUploadStatus::Quarantined, TempUploadStatus::Promoted],
    'promoted -> uploaded' => [TempUploadStatus::Promoted, TempUploadStatus::Uploaded],
    'promoted -> deleted' => [TempUploadStatus::Promoted, TempUploadStatus::Deleted],
    'rejected -> scanning' => [TempUploadStatus::Rejected, TempUploadStatus::Scanning],
    'expired -> uploaded' => [TempUploadStatus::Expired, TempUploadStatus::Uploaded],
    'deleted -> uploaded' => [TempUploadStatus::Deleted, TempUploadStatus::Uploaded],
]);

it('serves upload status for the owner and returns 404 for wrong owner, wrong tenant, or unknown token', function (): void {
    config()->set('form-builder.file_scanning.enabled', true);
    config()->set('form-builder.file_scanning.driver', 'fake');
    config()->set('form-builder.file_scanning.mode', 'async');
    Bus::fake([ScanTempUploadJob::class]);

    FormBuilder::resolveTenantUsing(static fn (?Request $request): ?string => $request?->header('X-Tenant-ID'));

    $owner = TestUser::query()->create(['name' => 'Owner', 'email' => 'status-owner@test.local']);
    $other = TestUser::query()->create(['name' => 'Other', 'email' => 'status-other@test.local']);

    $ownerTenantAToken = UploadForm::make()->toInertiaProps(ledgerTestUploadRequest($owner, 'tenant-a'))['contextToken'];
    $ownerTenantBToken = UploadForm::make()->toInertiaProps(ledgerTestUploadRequest($owner, 'tenant-b'))['contextToken'];
    $otherTenantAToken = UploadForm::make()->toInertiaProps(ledgerTestUploadRequest($other, 'tenant-a'))['contextToken'];

    $uploaded = $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $ownerTenantAToken,
            'X-Tenant-ID' => 'tenant-a',
        ])
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('policy.txt', 'clean policy body'),
        ])
        ->assertCreated()
        ->assertJsonPath('status', 'scanning')
        ->assertJsonPath('scan.status', 'pending')
        ->assertJsonPath('previewUrl', null);

    $uploadToken = (string) $uploaded->json('token');
    Bus::assertDispatched(ScanTempUploadJob::class);

    // Owner in matching tenant gets 200 with previewUrl still null while scanning.
    $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $ownerTenantAToken,
            'X-Tenant-ID' => 'tenant-a',
        ])
        ->getJson("/_form-builder/upload-form/uploads/temp/{$uploadToken}/status")
        ->assertOk()
        ->assertJsonPath('token', $uploadToken)
        ->assertJsonPath('status', 'scanning')
        ->assertJsonPath('scan.status', 'pending')
        ->assertJsonPath('previewUrl', null);

    // Wrong owner -> 404.
    $this->actingAs($other)
        ->withHeaders([
            'X-Form-Context-Token' => $otherTenantAToken,
            'X-Tenant-ID' => 'tenant-a',
        ])
        ->getJson("/_form-builder/upload-form/uploads/temp/{$uploadToken}/status")
        ->assertNotFound();

    // Same user under wrong tenant -> 404.
    $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $ownerTenantBToken,
            'X-Tenant-ID' => 'tenant-b',
        ])
        ->getJson("/_form-builder/upload-form/uploads/temp/{$uploadToken}/status")
        ->assertNotFound();

    // Unknown token -> 404.
    $unknown = 'tmp_'.strtolower(Str::uuid()->toString());
    $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $ownerTenantAToken,
            'X-Tenant-ID' => 'tenant-a',
        ])
        ->getJson("/_form-builder/upload-form/uploads/temp/{$unknown}/status")
        ->assertNotFound();
});

it('allows rescan on scan_failed with attempts remaining and returns 409 rescan_not_allowed otherwise', function (): void {
    config()->set('form-builder.file_scanning.enabled', true);
    config()->set('form-builder.file_scanning.driver', 'fake');
    config()->set('form-builder.file_scanning.max_attempts', 3);
    Bus::fake([ScanTempUploadJob::class]);

    $user = TestUser::query()->create(['name' => 'Rescan User', 'email' => 'rescan@test.local']);
    $other = TestUser::query()->create(['name' => 'Other Rescan', 'email' => 'rescan-other@test.local']);
    $contextToken = UploadForm::make()->toInertiaProps(ledgerTestUploadRequest($user))['contextToken'];
    $otherContextToken = UploadForm::make()->toInertiaProps(ledgerTestUploadRequest($other))['contextToken'];
    $ownerKey = 'user:'.$user->id;
    $ledger = app(TempUploadLedger::class);

    // Retryable scan_failed upload (1 < 3) -> 202 { status: 'scanning' }.
    $retryToken = 'tmp_'.strtolower(Str::uuid()->toString());
    $retryUpload = $ledger->create(ledgerTestMakeData(
        token: $retryToken,
        ownerKey: $ownerKey,
        status: TempUploadStatus::ScanFailed,
        scanStatus: 'error',
        scanAttempts: 1,
    ));

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->postJson("/_form-builder/upload-form/uploads/temp/{$retryToken}/rescan")
        ->assertStatus(202)
        ->assertExactJson(['status' => 'scanning']);

    expect($retryUpload->fresh()?->status)->toBe(TempUploadStatus::Scanning);
    Bus::assertDispatched(ScanTempUploadJob::class, static fn (ScanTempUploadJob $job): bool => $job->uploadId === $retryUpload->id);

    // Foreign owner cannot rescan (404).
    $this->actingAs($other)
        ->withHeader('X-Form-Context-Token', $otherContextToken)
        ->postJson("/_form-builder/upload-form/uploads/temp/{$retryToken}/rescan")
        ->assertNotFound();

    // Disallowed statuses & exhausted attempts -> 409 rescan_not_allowed.
    $cases = [
        'clean' => [TempUploadStatus::Clean, 'clean', 1],
        'quarantined' => [TempUploadStatus::Quarantined, 'infected', 1],
        'promoted' => [TempUploadStatus::Promoted, 'clean', 1],
        'max attempts' => [TempUploadStatus::ScanFailed, 'error', 3],
    ];

    foreach ($cases as $label => [$status, $scanStatus, $attempts]) {
        $token = 'tmp_'.strtolower(Str::uuid()->toString());
        $ledger->create(ledgerTestMakeData(
            token: $token,
            ownerKey: $ownerKey,
            status: $status,
            scanStatus: $scanStatus,
            scanAttempts: $attempts,
        ));

        $response = $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $contextToken)
            ->postJson("/_form-builder/upload-form/uploads/temp/{$token}/rescan")
            ->assertStatus(409)
            ->assertJsonPath('error', 'rescan_not_allowed')
            ->assertJsonPath('code', 'rescan_not_allowed')
            ->assertJsonStructure(['error', 'code', 'message']);

        expect((string) $response->json('message'))->not->toBe('', "Expected non-empty message for case [{$label}].");
    }
});

it('withholds previewUrl until clean when scanning is enabled, issues it immediately when disabled, and enforces strict preview headers including SVG attachment', function (): void {
    $user = TestUser::query()->create(['name' => 'Preview User', 'email' => 'preview@test.local']);
    $ownerKey = 'user:'.$user->id;
    $contextToken = UploadForm::make()->toInertiaProps(ledgerTestUploadRequest($user))['contextToken'];

    // Scanning disabled -> previewUrl issued immediately alongside additive status/scan keys.
    config()->set('form-builder.file_scanning.enabled', false);
    $disabledResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'banner',
            'file' => UploadedFile::fake()->createWithContent('banner.png', ledgerTestMinimalPng(240, 120)),
        ])
        ->assertCreated()
        ->assertJsonPath('status', 'uploaded')
        ->assertJsonPath('scan.status', 'skipped');

    expect($disabledResp->json('previewUrl'))->toBeString()->not->toBe('');

    // Scanning enabled -> signed preview returns 404 while status is scanning/scan_failed/quarantined.
    config()->set('form-builder.file_scanning.enabled', true);
    config()->set('form-builder.file_scanning.driver', 'fake');

    foreach ([
        [TempUploadStatus::Scanning, 'pending'],
        [TempUploadStatus::ScanFailed, 'error'],
        [TempUploadStatus::Quarantined, 'infected'],
    ] as [$blockedStatus, $blockedScanStatus]) {
        $blocked = ledgerTestCreateStoredUpload(
            ownerKey: $ownerKey,
            content: ledgerTestMinimalPng(240, 120),
            originalName: 'blocked.png',
            mime: 'image/png',
            extension: 'png',
            status: $blockedStatus,
            scanStatus: $blockedScanStatus,
            scanAttempts: 1,
        );

        $this->actingAs($user)
            ->withHeader('X-Form-Context-Token', $contextToken)
            ->getJson("/_form-builder/upload-form/uploads/temp/{$blocked['token']}/status")
            ->assertOk()
            ->assertJsonPath('previewUrl', null);

        $this->get($blocked['previewUrl'])->assertNotFound();
    }

    // Clean SVG must force Content-Disposition: attachment plus strict security headers.
    $svg = ledgerTestCreateStoredUpload(
        ownerKey: $ownerKey,
        content: '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16"/></svg>',
        originalName: 'diagram.svg',
        mime: 'image/svg+xml',
        extension: 'svg',
        status: TempUploadStatus::Clean,
        scanStatus: 'clean',
        scanAttempts: 1,
    );

    $statusResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->getJson("/_form-builder/upload-form/uploads/temp/{$svg['token']}/status")
        ->assertOk()
        ->assertJsonPath('status', 'clean')
        ->assertJsonPath('scan.status', 'clean');

    $signedPreviewUrl = (string) $statusResp->json('previewUrl');
    expect($signedPreviewUrl)->not->toBe('');

    $previewResp = $this->get($signedPreviewUrl)
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; img-src 'self'; media-src 'self'; sandbox")
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Content-Disposition', 'attachment; filename="diagram.svg"');

    expect((string) $previewResp->headers->get('Cache-Control'))
        ->toContain('private')
        ->toContain('no-store');
});

it('falls back gracefully on store and status when the form_temp_uploads table is unmigrated', function (): void {
    $user = TestUser::query()->create(['name' => 'Unmigrated User', 'email' => 'unmigrated@test.local']);
    $other = TestUser::query()->create(['name' => 'Other Unmigrated', 'email' => 'unmigrated-other@test.local']);
    $contextToken = UploadForm::make()->toInertiaProps(ledgerTestUploadRequest($user))['contextToken'];
    $otherContextToken = UploadForm::make()->toInertiaProps(ledgerTestUploadRequest($other))['contextToken'];

    Schema::dropIfExists('form_temp_uploads');
    expect(app(TempUploadLedger::class)->isAvailable())->toBeFalse();

    // With scanning disabled, store and status succeed via JSON sidecar fallback.
    config()->set('form-builder.file_scanning.enabled', false);
    $stored = app(TempUploadStore::class)->store(
        file: UploadedFile::fake()->createWithContent('legacy.txt', 'sidecar body'),
        ownerKey: 'user:'.$user->id,
        formId: 'upload-form',
        fieldPath: 'document',
        acceptedTypes: ['text/plain'],
    );

    expect($stored['status'])->toBe('uploaded')
        ->and($stored['scan'])->toBe(['status' => 'skipped'])
        ->and($stored['previewUrl'])->toBeString()->not->toBe('');

    $legacyStatusResp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->getJson("/_form-builder/upload-form/uploads/temp/{$stored['token']}/status")
        ->assertOk()
        ->assertJsonPath('token', $stored['token'])
        ->assertJsonPath('status', 'uploaded')
        ->assertJsonPath('scan.status', 'skipped');

    expect($legacyStatusResp->json('previewUrl'))->toBeString()->not->toBe('');

    $this->actingAs($other)
        ->withHeader('X-Form-Context-Token', $otherContextToken)
        ->getJson("/_form-builder/upload-form/uploads/temp/{$stored['token']}/status")
        ->assertNotFound();

    // With scanning enabled and ledger absent, store fails closed (no previewUrl, scan error).
    config()->set('form-builder.file_scanning.enabled', true);
    $failClosed = app(TempUploadStore::class)->store(
        file: UploadedFile::fake()->createWithContent('blocked-legacy.txt', 'sensitive body'),
        ownerKey: 'user:'.$user->id,
        formId: 'upload-form',
        fieldPath: 'document',
        acceptedTypes: ['text/plain'],
    );

    expect($failClosed['previewUrl'])->toBeNull()
        ->and($failClosed['scan']['status'])->toBe('error');
});

it('omits filenames, file bytes, raw tokens, owner keys, and storage paths from TempUpload lifecycle event payloads', function (): void {
    Event::fake([
        TempUploadReceived::class,
        TempUploadRejected::class,
        TempUploadPromoted::class,
        TempUploadExpired::class,
    ]);

    $ledger = app(TempUploadLedger::class);
    $sensitiveName = 'confidential-passport-scan-999.pdf';
    $sensitiveOwner = 'user:secret-owner-999';
    $tokenA = 'tmp_'.strtolower(Str::uuid()->toString());
    $tokenB = 'tmp_'.strtolower(Str::uuid()->toString());
    $tokenC = 'tmp_'.strtolower(Str::uuid()->toString());
    $pathA = 'form-builder/tmp/sensitive-path-a.pdf';
    $pathB = 'form-builder/tmp/sensitive-path-b.pdf';
    $pathC = 'form-builder/tmp/sensitive-path-c.pdf';

    $uploadA = $ledger->create(ledgerTestMakeData(
        token: $tokenA,
        ownerKey: $sensitiveOwner,
        originalName: $sensitiveName,
        status: TempUploadStatus::Uploaded,
        path: $pathA,
    ));
    $scanningA = $ledger->transition($uploadA, TempUploadStatus::Scanning);
    $ledger->transition($scanningA, TempUploadStatus::Rejected);

    $uploadB = $ledger->create(ledgerTestMakeData(
        token: $tokenB,
        ownerKey: $sensitiveOwner,
        originalName: $sensitiveName,
        status: TempUploadStatus::Clean,
        path: $pathB,
    ));
    $ledger->transition($uploadB, TempUploadStatus::Promoted);

    $ledger->create(ledgerTestMakeData(
        token: $tokenC,
        ownerKey: $sensitiveOwner,
        originalName: $sensitiveName,
        status: TempUploadStatus::Uploaded,
        expiresAt: CarbonImmutable::now('UTC')->subMinutes(10),
        path: $pathC,
    ));
    expect($ledger->pruneExpired(CarbonImmutable::now('UTC')))->toBe(1);

    $forbidden = [
        $sensitiveName,
        $sensitiveOwner,
        $tokenA,
        $tokenB,
        $tokenC,
        $pathA,
        $pathB,
        $pathC,
    ];

    $assertRedacted = static function (array $payload) use ($forbidden): void {
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        foreach ($forbidden as $needle) {
            expect($encoded)->not->toContain($needle);
        }
        foreach (['original_name', 'filename', 'token', 'owner_key', 'path', 'bytes', 'content'] as $forbiddenKey) {
            expect($payload)->not->toHaveKey($forbiddenKey);
        }
    };

    Event::assertDispatched(TempUploadReceived::class, static function (TempUploadReceived $event) use ($assertRedacted): bool {
        $assertRedacted($event->toArray());

        return true;
    });
    Event::assertDispatched(TempUploadRejected::class, static function (TempUploadRejected $event) use ($assertRedacted): bool {
        $assertRedacted($event->toArray());

        return true;
    });
    Event::assertDispatched(TempUploadPromoted::class, static function (TempUploadPromoted $event) use ($assertRedacted): bool {
        $assertRedacted($event->toArray());

        return true;
    });
    Event::assertDispatched(TempUploadExpired::class, static function (TempUploadExpired $event) use ($assertRedacted): bool {
        $assertRedacted($event->toArray());

        return true;
    });
});

it('enforces expires_at across findByToken(), status, preview, and requestRescan()', function (): void {
    config()->set('form-builder.file_scanning.enabled', true);
    config()->set('form-builder.file_scanning.driver', 'fake');
    config()->set('form-builder.file_scanning.max_attempts', 3);
    Bus::fake([ScanTempUploadJob::class]);

    $user = TestUser::query()->create(['name' => 'Expiry User', 'email' => 'expiry@test.local']);
    $ownerKey = 'user:'.$user->id;
    $contextToken = UploadForm::make()->toInertiaProps(ledgerTestUploadRequest($user))['contextToken'];
    $expiredAt = CarbonImmutable::now('UTC')->subMinute();

    // Keep sidecar createdAt fresh so only the ledger expires_at column is expired.
    $clean = ledgerTestCreateStoredUpload(
        ownerKey: $ownerKey,
        content: 'expiring document body',
        originalName: 'expiring.txt',
        mime: 'text/plain',
        extension: 'txt',
        status: TempUploadStatus::Clean,
        scanStatus: 'clean',
        scanAttempts: 1,
    );

    DB::table('form_temp_uploads')
        ->where('id', $clean['record']->id)
        ->update(['expires_at' => $expiredAt->toDateTimeString()]);

    $ledger = app(TempUploadLedger::class);
    $owner = UploadOwner::make('upload-form', 'document', $ownerKey);
    expect($ledger->findByToken($clean['token'], $owner))->toBeNull();

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->getJson("/_form-builder/upload-form/uploads/temp/{$clean['token']}/status")
        ->assertNotFound()
        ->assertJsonPath('error', 'invalid_upload_token')
        ->assertJsonPath('code', 'invalid_upload_token');

    $this->get($clean['previewUrl'])
        ->assertNotFound()
        ->assertJsonPath('error', 'invalid_upload_token')
        ->assertJsonPath('code', 'invalid_upload_token');

    $expiredFailed = $ledger->create(ledgerTestMakeData(
        token: 'tmp_'.strtolower(Str::uuid()->toString()),
        ownerKey: $ownerKey,
        status: TempUploadStatus::ScanFailed,
        expiresAt: $expiredAt,
        scanStatus: 'error',
        scanAttempts: 1,
    ));

    expect(static fn () => app(ScanCoordinator::class)->requestRescan($expiredFailed))
        ->toThrow(InvalidUploadTokenException::class);

    expect($expiredFailed->fresh()?->status)->toBe(TempUploadStatus::ScanFailed);
    Bus::assertNotDispatched(ScanTempUploadJob::class);
});

it('fails closed on store(), status(), and preview() when the ledger is unmigrated and scanning requires clean uploads', function (): void {
    $user = TestUser::query()->create(['name' => 'Fail Closed User', 'email' => 'fail-closed@test.local']);
    $ownerKey = 'user:'.$user->id;
    $contextToken = UploadForm::make()->toInertiaProps(ledgerTestUploadRequest($user))['contextToken'];

    Schema::dropIfExists('form_temp_uploads');
    app(TempUploadLedger::class)->resetAvailabilityCache();
    expect(app(TempUploadLedger::class)->isAvailable())->toBeFalse();

    // Seed one valid sidecar-backed upload while scanning is disabled so status() and preview() can target it.
    config()->set('form-builder.file_scanning.enabled', false);
    $existing = app(TempUploadStore::class)->store(
        file: UploadedFile::fake()->createWithContent('existing-sidecar.txt', 'sidecar body'),
        ownerKey: $ownerKey,
        formId: 'upload-form',
        fieldPath: 'document',
        acceptedTypes: ['text/plain'],
    );
    expect($existing['previewUrl'])->toBeString()->not->toBe('');
    $beforeFiles = Storage::disk('local')->files('form-builder/tmp');

    config()->set('form-builder.file_scanning.enabled', true);
    config()->set('form-builder.file_scanning.require_clean', true);

    $failClosed = app(TempUploadStore::class)->store(
        file: UploadedFile::fake()->createWithContent('blocked-unmigrated.txt', 'sensitive body'),
        ownerKey: $ownerKey,
        formId: 'upload-form',
        fieldPath: 'document',
        acceptedTypes: ['text/plain'],
    );

    expect($failClosed['status'])->toBe(TempUploadStatus::ScanFailed->value)
        ->and($failClosed['scan']['status'])->toBe('error')
        ->and($failClosed['scan']['message'] ?? '')->toBeString()->not->toBe('')
        ->and($failClosed['previewUrl'])->toBeNull()
        ->and(Storage::disk('local')->exists($failClosed['storedPath']))->toBeFalse()
        ->and(Storage::disk('local')->files('form-builder/tmp'))->toBe($beforeFiles);

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->getJson("/_form-builder/upload-form/uploads/temp/{$existing['token']}/status")
        ->assertOk()
        ->assertJsonPath('token', $existing['token'])
        ->assertJsonPath('status', 'scan_failed')
        ->assertJsonPath('scan.status', 'error')
        ->assertJsonPath('previewUrl', null);

    $this->get((string) $existing['previewUrl'])
        ->assertNotFound()
        ->assertJsonPath('error', 'invalid_upload_token')
        ->assertJsonPath('code', 'invalid_upload_token');
});

it('returns 403 on rescan() when upload field authorization is revoked', function (): void {
    config()->set('form-builder.file_scanning.enabled', true);
    config()->set('form-builder.file_scanning.driver', 'fake');
    config()->set('form-builder.file_scanning.max_attempts', 3);
    Bus::fake([ScanTempUploadJob::class]);
    FormBuilder::register(LedgerRevocableUploadForm::class);

    $user = TestUser::query()->create(['name' => 'Revoked Rescan User', 'email' => 'revoked-rescan@test.local']);
    $ownerKey = 'user:'.$user->id;
    $ledger = app(TempUploadLedger::class);

    // Mint a context token while authorized, then revoke field visibility before calling rescan().
    LedgerRevocableUploadForm::$allowUpload = true;
    $revocableContextToken = LedgerRevocableUploadForm::make()->toInertiaProps(ledgerTestUploadRequest($user))['contextToken'];
    $revokedToken = 'tmp_'.strtolower(Str::uuid()->toString());
    $revokedRecord = $ledger->create(ledgerTestMakeData(
        token: $revokedToken,
        ownerKey: $ownerKey,
        formKey: 'ledger-revocable-upload',
        fieldPath: 'document',
        status: TempUploadStatus::ScanFailed,
        scanStatus: 'error',
        scanAttempts: 1,
    ));

    LedgerRevocableUploadForm::$allowUpload = false;
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $revocableContextToken)
        ->postJson("/_form-builder/ledger-revocable-upload/uploads/temp/{$revokedToken}/rescan")
        ->assertStatus(403)
        ->assertJsonPath('error', 'forbidden_upload_field')
        ->assertJsonPath('code', 'forbidden_upload_field');

    expect($revokedRecord->fresh()?->status)->toBe(TempUploadStatus::ScanFailed);

    // Upload targeting a field absent from allowedUploads also returns 403.
    $uploadContextToken = UploadForm::make()->toInertiaProps(ledgerTestUploadRequest($user))['contextToken'];
    $forbiddenToken = 'tmp_'.strtolower(Str::uuid()->toString());
    $forbiddenRecord = $ledger->create(ledgerTestMakeData(
        token: $forbiddenToken,
        ownerKey: $ownerKey,
        formKey: 'upload-form',
        fieldPath: 'forbidden_doc',
        status: TempUploadStatus::ScanFailed,
        scanStatus: 'error',
        scanAttempts: 1,
    ));

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $uploadContextToken)
        ->postJson("/_form-builder/upload-form/uploads/temp/{$forbiddenToken}/rescan")
        ->assertStatus(403)
        ->assertJsonPath('error', 'forbidden_upload_field')
        ->assertJsonPath('code', 'forbidden_upload_field');

    expect($forbiddenRecord->fresh()?->status)->toBe(TempUploadStatus::ScanFailed);
    Bus::assertNotDispatched(ScanTempUploadJob::class);
});

it('marks TempUploadPromoted to dispatch after database commit', function (): void {
    expect(is_subclass_of(TempUploadPromoted::class, ShouldDispatchAfterCommit::class))->toBeTrue();
});

it('includes matching error and code fields on TempUploadController 404 and 403 responses', function (): void {
    $user = TestUser::query()->create(['name' => 'Error Shape User', 'email' => 'error-shape@test.local']);
    $contextToken = UploadForm::make()->toInertiaProps(ledgerTestUploadRequest($user))['contextToken'];
    $unknown = 'tmp_'.strtolower(Str::uuid()->toString());

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->getJson("/_form-builder/upload-form/uploads/temp/{$unknown}/status")
        ->assertNotFound()
        ->assertJsonPath('error', 'invalid_upload_token')
        ->assertJsonPath('code', 'invalid_upload_token');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->postJson("/_form-builder/upload-form/uploads/temp/{$unknown}/rescan")
        ->assertNotFound()
        ->assertJsonPath('error', 'invalid_upload_token')
        ->assertJsonPath('code', 'invalid_upload_token');

    $unknownPreviewUrl = URL::temporarySignedRoute(
        'form-builder.uploads.preview',
        CarbonImmutable::now('UTC')->addMinutes(30),
        ['formKey' => 'upload-form', 'token' => $unknown],
    );
    $this->get($unknownPreviewUrl)
        ->assertNotFound()
        ->assertJsonPath('error', 'invalid_upload_token')
        ->assertJsonPath('code', 'invalid_upload_token');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->deleteJson("/_form-builder/upload-form/uploads/temp/{$unknown}")
        ->assertNotFound()
        ->assertJsonPath('error', 'invalid_upload_token')
        ->assertJsonPath('code', 'invalid_upload_token');

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $contextToken)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'forbidden_doc',
            'file' => UploadedFile::fake()->createWithContent('denied.txt', 'denied body'),
        ])
        ->assertStatus(403)
        ->assertJsonPath('error', 'forbidden_upload_field')
        ->assertJsonPath('code', 'forbidden_upload_field');
});
