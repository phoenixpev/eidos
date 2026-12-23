<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\BotDetection\BotClearanceToken;
use Eidos\Forms\BotDetection\BotDetectionGuard;
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Contracts\AnnotationRendererContract;
use Eidos\Forms\Contracts\FileScannerContract;
use Eidos\Forms\Contracts\S3MultipartClientContract;
use Eidos\Forms\Enums\AnnotationTool;
use Eidos\Forms\Enums\ResumableTransport;
use Eidos\Forms\Enums\ScanMode;
use Eidos\Forms\Enums\ScanStatus;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Enums\UploadSessionStatus;
use Eidos\Forms\Events\AnnotationRenderFailed;
use Eidos\Forms\Events\ImageAnnotated;
use Eidos\Forms\Events\MediaTranscoded;
use Eidos\Forms\Events\MediaTranscodeFailed;
use Eidos\Forms\Events\ResumableUploadAborted;
use Eidos\Forms\Events\ResumableUploadCompleted;
use Eidos\Forms\Events\ResumableUploadExpired;
use Eidos\Forms\Events\ResumableUploadStarted;
use Eidos\Forms\Exceptions\AnnotationRenderFailedException;
use Eidos\Forms\Exceptions\InvalidUploadTokenException;
use Eidos\Forms\Facades\FileScanner;
use Eidos\Forms\Facades\FormBuilder;
use Eidos\Forms\Fields\AudioRecorder;
use Eidos\Forms\Fields\CameraCapture;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\VideoRecorder;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Jobs\FinalizeResumableUploadJob;
use Eidos\Forms\Jobs\TranscodeMediaJob;
use Eidos\Forms\Media\AnnotationRenderer;
use Eidos\Forms\Media\FfmpegTranscoder;
use Eidos\Forms\Media\GdAnnotationRenderer;
use Eidos\Forms\Media\MediaDurationInspector;
use Eidos\Forms\Media\TranscodeProfile;
use Eidos\Forms\Media\TranscoderManager;
use Eidos\Forms\Models\FormUploadSession;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Persistence\TempUploadLedger;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Privacy\Dsr\DsrExportWriter;
use Eidos\Forms\Privacy\Dsr\ErasurePlanItem;
use Eidos\Forms\Privacy\Dsr\PrivacyRecordRef;
use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use Eidos\Forms\Privacy\Dsr\SubjectIndex;
use Eidos\Forms\Privacy\ErasureStrategy;
use Eidos\Forms\Privacy\PrivacyManager;
use Eidos\Forms\Privacy\Resources\UploadSessionsPrivacyResource;
use Eidos\Forms\Scanning\FileScannerManager;
use Eidos\Forms\Scanning\ScannerHealth;
use Eidos\Forms\Scanning\ScanResult;
use Eidos\Forms\Scanning\ScanTarget;
use Eidos\Forms\Scanning\StackFileScanner;
use Eidos\Forms\Scanning\VirusTotalFileScanner;
use Eidos\Forms\Support\ContextSigner;
use Eidos\Forms\Support\ContextTokenPayload;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Eidos\Forms\Uploads\S3MultipartUploadDriver;
use Eidos\Forms\Uploads\TempUploadData;
use Eidos\Forms\Uploads\TusUploadDriver;
use Eidos\Forms\Validation\Rules\ValidAnnotationLayer;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class E08TusUploadForm extends AbstractForm
{
    public function id(): string
    {
        return 'e08-tus-upload';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e08-tus-upload', 'POST')
            ->fileScanning(enabled: true, driver: 'fake', mode: ScanMode::Sync, onError: 'reject');
    }

    public function schema(): array
    {
        return [
            FileUpload::make('video')
                ->label('Video')
                ->accept(['text/plain'])
                ->maxFileSize(10_240)
                ->resumable(ResumableTransport::Tus)
                ->chunkSize(1_024),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E08MultipartUploadForm extends AbstractForm
{
    public function id(): string
    {
        return 'e08-multipart-upload';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e08-multipart-upload', 'POST')
            ->fileScanning(enabled: true, driver: 'fake', mode: ScanMode::Sync, onError: 'reject');
    }

    public function schema(): array
    {
        return [
            FileUpload::make('archive')
                ->label('Archive')
                ->accept(['text/plain'])
                ->maxFileSize(10 * 1024 * 1024)
                ->resumable(ResumableTransport::S3Multipart)
                ->chunkSize(S3MultipartUploadDriver::MIN_PART_SIZE_BYTES),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E08BotUploadAndAutosaveForm extends AbstractForm
{
    public function id(): string
    {
        return 'e08-bot-upload-autosave';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e08-bot-upload-autosave', 'POST')
            ->autosave(enabled: true, driver: 'database')
            ->botDetection(static function (BotDetectionStack $stack): void {
                $stack->use('fake_e08');
            });
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
            FileUpload::make('doc')
                ->label('Doc')
                ->accept(['text/plain'])
                ->maxFileSize(10_240)
                ->resumable(ResumableTransport::Tus)
                ->chunkSize(1_024),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E08CaptureMediaForm extends AbstractForm
{
    public function id(): string
    {
        return 'e08-capture-media';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/e08-capture-media', 'POST')
            ->fileScanning(enabled: true, driver: 'fake', mode: ScanMode::Sync, onError: 'reject');
    }

    public function schema(): array
    {
        return [
            CameraCapture::make('damage_photo')
                ->label('Damage Photo')
                ->allowGalleryUpload(true)
                ->maxFileSize(10_240),
            AudioRecorder::make('voice_note')
                ->label('Voice Note')
                ->maxDuration(30)
                ->audioBitsPerSecond(64_000)
                ->accept(['text/plain', 'audio/webm', 'audio/wav', 'audio/mpeg'])
                ->maxFileSize(10_240),
            VideoRecorder::make('walkthrough')
                ->label('Walkthrough')
                ->maxDuration(10)
                ->videoBitsPerSecond(500_000)
                ->accept(['text/plain', 'video/mp4', 'video/webm'])
                ->maxFileSize(10_240),
            ImageUpload::make('evidence_image')
                ->label('Evidence Image')
                ->maxFileSize(10_240)
                ->annotatable(
                    tools: [AnnotationTool::Arrow, AnnotationTool::Blur, AnnotationTool::Redact],
                    colors: ['#e11d48', '#000000', '#ffffff'],
                    required: false,
                )
                ->redactOriginal(),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class E08StaticScanner implements FileScannerContract
{
    public function __construct(
        private readonly string $driverName,
        private readonly ?ScanResult $result = null,
        private readonly ?Throwable $exception = null,
        private readonly ?int $limitBytes = null,
    ) {}

    public function name(): string
    {
        return $this->driverName;
    }

    public function scan(ScanTarget $target): ScanResult
    {
        unset($target);

        if ($this->exception !== null) {
            throw $this->exception;
        }

        return $this->result ?? ScanResult::clean(engine: $this->driverName, engineVersion: '1.0');
    }

    public function health(): ScannerHealth
    {
        return ScannerHealth::healthy(driver: $this->driverName, engineVersion: '1.0');
    }

    public function maxScanBytes(): ?int
    {
        return $this->limitBytes;
    }
}

final class E08FakeS3MultipartClient implements S3MultipartClientContract
{
    public string $nextUploadId = 'mpu-test-upload-1';

    public string $objectContent = '';

    /** @var list<array{partNumber: int, size: int, etag: string}> */
    public array $remoteParts = [];

    /** @var array{size: int, etag: ?string, contentType: ?string}|null */
    public ?array $headOverride = null;

    /** @var list<array{bucket: string, key: string, contentType: ?string, checksumAlgorithm: ?string}> */
    public array $created = [];

    /** @var list<array{bucket: string, key: string, uploadId: string, partNumber: int, contentLength: int, checksumAlgorithm: ?string, checksumValue: ?string}> */
    public array $presigned = [];

    /** @var list<array{bucket: string, key: string, uploadId: string, parts: list<array{partNumber: int, etag: string}>}> */
    public array $completed = [];

    /** @var list<array{bucket: string, key: string, uploadId: string}> */
    public array $aborted = [];

    /** @var list<array{bucket: string, key: string}> */
    public array $deleted = [];

    public int $listPartsCalls = 0;

    public function createMultipartUpload(
        string $bucket,
        string $key,
        ?string $contentType = null,
        ?string $checksumAlgorithm = null,
    ): array {
        $this->created[] = [
            'bucket' => $bucket,
            'key' => $key,
            'contentType' => $contentType,
            'checksumAlgorithm' => $checksumAlgorithm,
        ];

        return ['uploadId' => $this->nextUploadId];
    }

    public function presignUploadPart(
        string $bucket,
        string $key,
        string $uploadId,
        int $partNumber,
        int $contentLength,
        int $ttlSeconds,
        ?string $checksumAlgorithm = null,
        ?string $checksumValue = null,
    ): array {
        $this->presigned[] = [
            'bucket' => $bucket,
            'key' => $key,
            'uploadId' => $uploadId,
            'partNumber' => $partNumber,
            'contentLength' => $contentLength,
            'checksumAlgorithm' => $checksumAlgorithm,
            'checksumValue' => $checksumValue,
        ];

        $headers = ['Content-Length' => (string) $contentLength];
        if ($checksumAlgorithm !== null && $checksumValue !== null) {
            $headers['x-amz-checksum-'.strtolower($checksumAlgorithm)] = $checksumValue;
        }

        return [
            'url' => "https://{$bucket}.s3.example.test/{$key}?partNumber={$partNumber}&uploadId=".rawurlencode($uploadId),
            'headers' => $headers,
            'expiresAt' => CarbonImmutable::now('UTC')->addSeconds($ttlSeconds)->toIso8601String(),
        ];
    }

    public function listParts(string $bucket, string $key, string $uploadId): array
    {
        unset($bucket, $key, $uploadId);
        $this->listPartsCalls++;

        return $this->remoteParts;
    }

    public function completeMultipartUpload(
        string $bucket,
        string $key,
        string $uploadId,
        array $parts,
    ): array {
        $this->completed[] = [
            'bucket' => $bucket,
            'key' => $key,
            'uploadId' => $uploadId,
            'parts' => $parts,
        ];

        return ['etag' => '"completed-etag"'];
    }

    public function abortMultipartUpload(string $bucket, string $key, string $uploadId): void
    {
        $this->aborted[] = [
            'bucket' => $bucket,
            'key' => $key,
            'uploadId' => $uploadId,
        ];
    }

    public function headObject(string $bucket, string $key): ?array
    {
        unset($bucket, $key);

        if ($this->headOverride !== null) {
            return $this->headOverride;
        }

        return [
            'size' => strlen($this->objectContent),
            'etag' => '"completed-etag"',
            'contentType' => 'text/plain',
        ];
    }

    public function getObjectRange(string $bucket, string $key, int $start, int $end): string
    {
        unset($bucket, $key);
        $length = max(0, ($end - $start) + 1);

        return substr($this->objectContent, $start, $length);
    }

    public function readObjectStream(string $bucket, string $key): mixed
    {
        unset($bucket, $key);

        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to open fake S3 object stream.');
        }

        fwrite($stream, $this->objectContent);
        rewind($stream);

        return $stream;
    }

    public function deleteObject(string $bucket, string $key): void
    {
        $this->deleted[] = [
            'bucket' => $bucket,
            'key' => $key,
        ];
    }
}

final class E08StubAnnotationRenderer implements AnnotationRendererContract
{
    public int $renderCalls = 0;

    public function render(
        string $sourcePath,
        array $layer,
        string $format = 'image/webp',
        float $quality = 0.9,
        ?string $fontPath = null,
    ): array {
        unset($quality, $fontPath);
        $this->renderCalls++;

        $out = tempnam(sys_get_temp_dir(), 'e08stubann_');
        if ($out === false) {
            throw AnnotationRenderFailedException::renderError('temp_allocation_failed', 'Unable to allocate stub output.');
        }

        $bytes = @file_get_contents($sourcePath);
        file_put_contents($out, is_string($bytes) ? $bytes : 'stub');

        $info = @getimagesize($sourcePath);
        $width = is_array($info) && $info[0] > 0 ? $info[0] : 1;
        $height = is_array($info) && $info[1] > 0 ? $info[1] : 1;

        return [
            'path' => $out,
            'width' => $width,
            'height' => $height,
            'mime' => $format,
            'size' => (int) (filesize($out) ?: 0),
            'extension' => $format === 'image/png' ? 'png' : ($format === 'image/jpeg' ? 'jpg' : 'webp'),
            'shapeCounts' => ValidAnnotationLayer::shapeCounts($layer),
            'redacted' => ValidAnnotationLayer::hasDestructiveShapes($layer),
        ];
    }
}

/**
 * @param  list<string>  $allowedUploads
 */
function e08IssueContextToken(
    string $formClass,
    string $formKey,
    string $ownerKey,
    array $allowedUploads,
    ?string $idempotencyKey = null,
    ?string $tenantId = null,
    string $purpose = 'form',
    bool $locked = false,
    ?int $expiresAt = null,
): string {
    $now = CarbonImmutable::now('UTC')->getTimestamp();
    $resolvedExpiry = $expiresAt ?? ($now + 3_600);
    $issuedAt = min($now, $resolvedExpiry - 60);

    return ContextSigner::issue(new ContextTokenPayload(
        v: 1,
        purpose: $purpose,
        formClass: $formClass,
        formId: $formKey,
        version: 1,
        subjectType: null,
        subjectId: null,
        tenantId: $tenantId,
        ownerKey: $ownerKey,
        idempotencyKey: $idempotencyKey ?? 'idem_'.Str::random(24),
        optimisticLockHash: null,
        allowedProviders: [],
        allowedUploads: $allowedUploads,
        issuedAt: $issuedAt,
        expiresAt: $resolvedExpiry,
        locked: $locked,
    ));
}

/**
 * @param  array<string, string>  $pairs
 */
function e08EncodeTusMetadata(array $pairs): string
{
    $encoded = [];
    foreach ($pairs as $key => $value) {
        $encoded[] = $key.' '.base64_encode($value);
    }

    return implode(',', $encoded);
}

/**
 * Build a minimal solid-white RGB PNG without requiring ext-gd.
 */
function e08SolidWhitePng(int $width, int $height): string
{
    $signature = "\x89PNG\r\n\x1a\n";
    $ihdrData = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $ihdr = pack('N', strlen($ihdrData)).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));
    $rawScanlines = str_repeat("\x00".str_repeat("\xff\xff\xff", $width), $height);
    $idatData = (string) gzcompress($rawScanlines);
    $idat = pack('N', strlen($idatData)).'IDAT'.$idatData.pack('N', crc32('IDAT'.$idatData));
    $iend = pack('N', 0).'IEND'.pack('N', crc32('IEND'));

    return $signature.$ihdr.$idat.$iend;
}

/**
 * Build a tiny PNG header claiming huge dimensions without allocating pixel buffers.
 */
function e08BombHeaderPng(int $width, int $height): string
{
    $signature = "\x89PNG\r\n\x1a\n";
    $ihdrData = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $ihdr = pack('N', strlen($ihdrData)).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));
    $iend = pack('N', 0).'IEND'.pack('N', crc32('IEND'));

    return $signature.$ihdr.$iend;
}

function e08CreateCleanImageUpload(string $ownerKey, string $pngBytes, int $width, int $height): TempUpload
{
    $uuid = strtolower(Str::uuid()->toString());
    $token = 'tmp_'.$uuid;
    $path = "form-builder/tmp/{$uuid}.png";
    $metaPath = "form-builder/tmp/{$uuid}.meta.json";
    $sha256 = hash('sha256', $pngBytes);

    Storage::disk('local')->put($path, $pngBytes);
    Storage::disk('local')->put($metaPath, json_encode([
        'token' => $token,
        'disk' => 'local',
        'ownerKey' => $ownerKey,
        'tenantId' => null,
        'formId' => 'e08-capture-media',
        'fieldPath' => 'evidence_image',
        'originalName' => 'damage.png',
        'mime' => 'image/png',
        'size' => strlen($pngBytes),
        'width' => $width,
        'height' => $height,
        'storedPath' => $path,
        'checksumSha256' => $sha256,
        'createdAt' => CarbonImmutable::now('UTC')->format(DATE_ATOM),
    ], JSON_THROW_ON_ERROR));

    return app(TempUploadLedger::class)->create(new TempUploadData(
        token: $token,
        formKey: 'e08-capture-media',
        fieldPath: 'evidence_image',
        ownerKey: $ownerKey,
        disk: 'local',
        path: $path,
        originalName: 'damage.png',
        size: strlen($pngBytes),
        expiresAt: CarbonImmutable::now('UTC')->addHours(24),
        status: TempUploadStatus::Clean,
        clientMime: 'image/png',
        detectedMime: 'image/png',
        extension: 'png',
        checksumSha256: $sha256,
        scanDriver: 'fake',
        scanStatus: ScanStatus::Clean->value,
        scannedAt: CarbonImmutable::now('UTC'),
        meta: ['width' => $width, 'height' => $height],
    ));
}

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('form-builder.uploads.temp_disk', 'local');
    config()->set('form-builder.uploads.temp_directory', 'form-builder/tmp');
    config()->set('form-builder.resumable_uploads.enabled', true);
    config()->set('form-builder.resumable_uploads.tus.staging_disk', 'local');
    config()->set('form-builder.resumable_uploads.tus.staging_directory', 'form-builder/tus');
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    FileScanner::clearFake();
    if ($this->app->bound(TranscoderManager::class)) {
        $this->app->make(TranscoderManager::class)->clearFake();
    }
});

// -----------------------------------------------------------------------------
// 1. VirusTotalFileScanner (Http::fake)
// -----------------------------------------------------------------------------

it('scans known malicious hashes with VirusTotalFileScanner and never uploads unknown hashes when upload_unknown is false', function (): void {
    expect(config('form-builder.file_scanning.drivers.virustotal.upload_unknown'))->toBeFalse();

    $payload = 'harmless-sample-for-vt-test';
    $sha256 = hash('sha256', $payload);
    Storage::disk('local')->put('samples/malicious.txt', $payload);
    $target = new ScanTarget(
        disk: 'local',
        path: 'samples/malicious.txt',
        size: strlen($payload),
        sha256: $sha256,
        mime: 'text/plain',
        uploadId: 'up_vt_1',
    );

    Http::fake([
        "https://www.virustotal.com/api/v3/files/{$sha256}" => Http::sequence()
            ->push([
                'data' => [
                    'attributes' => [
                        'last_analysis_stats' => ['malicious' => 2, 'undetected' => 60],
                        'last_analysis_results' => [
                            'EngineA' => ['category' => 'malicious', 'result' => 'Trojan.Generic'],
                            'EngineB' => ['category' => 'undetected', 'result' => null],
                            'EngineC' => ['category' => 'malicious', 'result' => ''],
                        ],
                    ],
                ],
            ], 200)
            ->push(['error' => ['code' => 'NotFoundError']], 404),
    ]);

    config()->set('form-builder.file_scanning.drivers.virustotal.key', 'vt-secret-key');
    $scanner = app(FileScannerManager::class)->driver('virustotal');
    expect($scanner)->toBeInstanceOf(VirusTotalFileScanner::class);

    $infected = $scanner->scan($target);
    expect($infected->isInfected())->toBeTrue();
    expect($infected->engine)->toBe('virustotal');
    expect($infected->signatures)->toBe(['EngineA:Trojan.Generic', 'EngineC:malicious']);

    $unknown = $scanner->scan($target);
    expect($unknown->isUnscannable())->toBeTrue();
    expect($unknown->reason)->toBe('unknown_hash');

    Http::assertSentCount(2);
    Http::assertSent(static fn (HttpClientRequest $req): bool => $req->method() === 'GET'
        && $req->url() === "https://www.virustotal.com/api/v3/files/{$sha256}"
        && $req->hasHeader('x-apikey', 'vt-secret-key'));
    Http::assertNotSent(static fn (HttpClientRequest $req): bool => $req->method() === 'POST');
});

it('reports VirusTotalFileScanner error when api key is missing and checks health status', function (): void {
    Storage::disk('local')->put('samples/clean.txt', 'clean');
    $target = new ScanTarget(disk: 'local', path: 'samples/clean.txt', size: 5, sha256: hash('sha256', 'clean'));

    Http::fake([
        'https://www.virustotal.com/api/v3/files/*' => Http::sequence()
            ->push([], 404)
            ->push([], 401),
    ]);

    $missingKeyScanner = new VirusTotalFileScanner(apiKey: null);
    $missingResult = $missingKeyScanner->scan($target);
    expect($missingResult->isError())->toBeTrue();
    expect($missingResult->reason)->toBe('missing_api_key');
    Http::assertNothingSent();

    $scanner = new VirusTotalFileScanner(apiKey: 'vt-health-key', uploadUnknown: false);
    expect($scanner->health()->healthy)->toBeTrue();
    expect($scanner->health()->healthy)->toBeFalse();
});

// -----------------------------------------------------------------------------
// 2. StackFileScanner
// -----------------------------------------------------------------------------

it('enforces any_infected precedence and deduplicates signatures in StackFileScanner', function (): void {
    Storage::disk('local')->put('samples/stack.txt', 'payload');
    $target = new ScanTarget(disk: 'local', path: 'samples/stack.txt', size: 7, sha256: hash('sha256', 'payload'));

    $allStatuses = new StackFileScanner([
        new E08StaticScanner('clean', ScanResult::clean('clean', '1.0')),
        new E08StaticScanner('skipped', ScanResult::skipped('skipped', 'disabled')),
        new E08StaticScanner('unscannable', ScanResult::unscannable('size_limit', 'unscannable')),
        new E08StaticScanner('boom', exception: new RuntimeException('socket reset')),
        new E08StaticScanner('inf1', ScanResult::infected(['Sig.A', 'Sig.B'], 'inf1', '2.0')),
        new E08StaticScanner('inf2', ScanResult::infected(['Sig.B', 'Sig.C'], 'inf2', '3.0')),
    ]);
    $infectedResult = $allStatuses->scan($target);
    expect($infectedResult->isInfected())->toBeTrue();
    expect($infectedResult->engine)->toBe('stack');
    expect($infectedResult->signatures)->toBe(['Sig.A', 'Sig.B', 'Sig.C']);

    $errorOverUnscannable = new StackFileScanner([
        new E08StaticScanner('clean', ScanResult::clean('clean')),
        new E08StaticScanner('skipped', ScanResult::skipped('skipped')),
        new E08StaticScanner('unscannable', ScanResult::unscannable('size_limit', 'unscannable')),
        new E08StaticScanner('err', ScanResult::error('timeout', 'err')),
    ]);
    $errResult = $errorOverUnscannable->scan($target);
    expect($errResult->isError())->toBeTrue();
    expect($errResult->reason)->toBe('timeout');

    $unscannableOverSkipped = new StackFileScanner([
        new E08StaticScanner('clean', ScanResult::clean('clean')),
        new E08StaticScanner('skipped', ScanResult::skipped('skipped')),
        new E08StaticScanner('unscannable', ScanResult::unscannable('unknown_hash', 'unscannable')),
    ]);
    $unscannableResult = $unscannableOverSkipped->scan($target);
    expect($unscannableResult->isUnscannable())->toBeTrue();
    expect($unscannableResult->reason)->toBe('unknown_hash');

    $skippedOverClean = new StackFileScanner([
        new E08StaticScanner('clean', ScanResult::clean('clean')),
        new E08StaticScanner('skipped', ScanResult::skipped('skipped', 'null_driver')),
    ]);
    expect($skippedOverClean->scan($target)->isSkipped())->toBeTrue();

    $allClean = new StackFileScanner([
        new E08StaticScanner('c1', ScanResult::clean('c1')),
        new E08StaticScanner('c2', ScanResult::clean('c2')),
    ]);
    expect($allClean->scan($target)->isClean())->toBeTrue();
});

it('rejects recursive stack configuration, empty stacks, and unsupported strategies', function (): void {
    expect(static fn (): StackFileScanner => new StackFileScanner([]))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn (): StackFileScanner => new StackFileScanner([
        new E08StaticScanner('c1', ScanResult::clean('c1')),
    ], strategy: 'all_infected'))
        ->toThrow(InvalidArgumentException::class);

    config()->set('form-builder.file_scanning.drivers.stack.drivers', ['null', 'stack']);
    expect(fn (): FileScannerContract => app(FileScannerManager::class)->driver('stack'))
        ->toThrow(InvalidArgumentException::class);
});

// -----------------------------------------------------------------------------
// 3. tus 1.0 protocol
// -----------------------------------------------------------------------------

it('serves full tus 1.0 protocol lifecycle including CORS, error codes, checksum safety, finalization, scan, and result recovery', function (): void {
    Event::fake([
        ResumableUploadStarted::class,
        ResumableUploadCompleted::class,
        ResumableUploadAborted::class,
    ]);

    config()->set('form-builder.file_scanning.enabled', true);
    config()->set('form-builder.file_scanning.driver', 'fake');
    config()->set('form-builder.file_scanning.mode', 'sync');
    config()->set('form-builder.resumable_uploads.tus.chunk_size', 1_024);
    FileScanner::fake();

    FormBuilder::register(E08TusUploadForm::class);
    $owner = TestUser::query()->create(['name' => 'Owner', 'email' => 'tus-owner@test.local']);
    $foreign = TestUser::query()->create(['name' => 'Foreign', 'email' => 'tus-foreign@test.local']);

    $ownerToken = e08IssueContextToken(E08TusUploadForm::class, 'e08-tus-upload', 'user:'.$owner->id, ['video']);
    $foreignToken = e08IssueContextToken(E08TusUploadForm::class, 'e08-tus-upload', 'user:'.$foreign->id, ['video']);

    // OPTIONS discovery & CORS allowlist (canonical X-Form-Context-Token)
    $options = $this->call('OPTIONS', '/_form-builder/e08-tus-upload/uploads/tus');
    $options->assertStatus(204);
    $options->assertHeader('Tus-Resumable', '1.0.0');
    $options->assertHeader('Tus-Version', '1.0.0');
    expect((string) $options->headers->get('Tus-Extension'))
        ->toContain('creation', 'creation-with-upload', 'checksum', 'termination', 'expiration');
    expect((string) $options->headers->get('Tus-Max-Size'))->not->toBe('');
    expect((string) $options->headers->get('Access-Control-Allow-Headers'))
        ->toContain('X-Form-Context-Token', 'Tus-Resumable', 'Upload-Checksum');
    expect((string) $options->headers->get('Access-Control-Expose-Headers'))
        ->toContain('Tus-Resumable', 'Upload-Offset', 'Upload-Length', 'Upload-Expires', 'Location');

    // Upload-Defer-Length rejected with 400
    $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $ownerToken,
            'Tus-Resumable' => '1.0.0',
            'Upload-Defer-Length' => '1',
            'Upload-Metadata' => e08EncodeTusMetadata([
                'filename' => 'notes.txt',
                'filetype' => 'text/plain',
                'field' => 'video',
            ]),
        ])
        ->post('/_form-builder/e08-tus-upload/uploads/tus')
        ->assertStatus(400);

    $chunk1 = 'Hello, ';
    $chunk2 = 'tus world!';
    $fullContent = $chunk1.$chunk2;

    // POST creates tus session
    $this->flushHeaders();
    $create = $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $ownerToken,
            'Tus-Resumable' => '1.0.0',
            'Upload-Length' => (string) strlen($fullContent),
            'Upload-Metadata' => e08EncodeTusMetadata([
                'filename' => 'private-notes.txt',
                'filetype' => 'text/plain',
                'field' => 'video',
                'sha256' => hash('sha256', $fullContent),
            ]),
        ])
        ->post('/_form-builder/e08-tus-upload/uploads/tus');

    $create->assertStatus(201);
    $create->assertHeader('Tus-Resumable', '1.0.0');
    $location = (string) $create->headers->get('Location');
    expect($location)->toContain('/_form-builder/e08-tus-upload/uploads/tus/');
    expect((string) $create->headers->get('Upload-Expires'))->not->toBe('');

    $sessionId = basename($location);
    Event::assertDispatched(ResumableUploadStarted::class, static function (ResumableUploadStarted $event) use ($sessionId): bool {
        $payload = $event->toArray();

        return $event->sessionId === $sessionId
            && $event->protocol === TusUploadDriver::PROTOCOL
            && ! array_key_exists('filename', $payload)
            && ! array_key_exists('path', $payload);
    });

    // HEAD by foreign owner returns 404 WITHOUT Upload-Offset
    $foreignHead = $this->actingAs($foreign)
        ->call('HEAD', $location, [], [], [], $this->transformHeadersToServerVars([
            'X-Form-Context-Token' => $foreignToken,
            'Tus-Resumable' => '1.0.0',
        ]));
    $foreignHead->assertStatus(404);
    expect($foreignHead->headers->has('Upload-Offset'))->toBeFalse();

    // Bad Tus-Resumable returns 412 with Tus-Version
    $this->actingAs($owner)
        ->call('PATCH', $location, [], [], [], array_merge(
            $this->transformHeadersToServerVars([
                'X-Form-Context-Token' => $ownerToken,
                'Tus-Resumable' => '0.2.2',
            ]),
            ['CONTENT_TYPE' => 'application/offset+octet-stream'],
        ), $chunk1)
        ->assertStatus(412)
        ->assertHeader('Tus-Version', '1.0.0');

    // Wrong Content-Type returns 415
    $this->actingAs($owner)
        ->call('PATCH', $location, [], [], [], array_merge(
            $this->transformHeadersToServerVars([
                'X-Form-Context-Token' => $ownerToken,
                'Tus-Resumable' => '1.0.0',
                'Upload-Offset' => '0',
            ]),
            ['CONTENT_TYPE' => 'application/octet-stream'],
        ), $chunk1)
        ->assertStatus(415);

    // Offset mismatch returns 409 leaving offset unchanged
    $this->actingAs($owner)
        ->call('PATCH', $location, [], [], [], array_merge(
            $this->transformHeadersToServerVars([
                'X-Form-Context-Token' => $ownerToken,
                'Tus-Resumable' => '1.0.0',
                'Upload-Offset' => '5',
            ]),
            ['CONTENT_TYPE' => 'application/offset+octet-stream'],
        ), $chunk1)
        ->assertStatus(409);

    // Bad Upload-Checksum returns 460 checksum_mismatch and leaves offset unchanged
    $badChecksum = 'sha256 '.base64_encode(hash('sha256', 'wrong-bytes', true));
    $badPatch = $this->actingAs($owner)
        ->call('PATCH', $location, [], [], [], array_merge(
            $this->transformHeadersToServerVars([
                'X-Form-Context-Token' => $ownerToken,
                'Tus-Resumable' => '1.0.0',
                'Upload-Offset' => '0',
                'Upload-Checksum' => $badChecksum,
            ]),
            ['CONTENT_TYPE' => 'application/offset+octet-stream'],
        ), $chunk1);
    $badPatch->assertStatus(460);
    $badPatch->assertJsonPath('code', FormErrorCode::ChecksumMismatch->value);
    $badPatch->assertHeader('Upload-Offset', '0');

    // Valid chunk 1 PATCH -> 204 offset 7
    $goodChecksum1 = 'sha256 '.base64_encode(hash('sha256', $chunk1, true));
    $patch1 = $this->actingAs($owner)
        ->call('PATCH', $location, [], [], [], array_merge(
            $this->transformHeadersToServerVars([
                'X-Form-Context-Token' => $ownerToken,
                'Tus-Resumable' => '1.0.0',
                'Upload-Offset' => '0',
                'Upload-Checksum' => $goodChecksum1,
            ]),
            ['CONTENT_TYPE' => 'application/offset+octet-stream'],
        ), $chunk1);
    $patch1->assertStatus(204);
    $patch1->assertHeader('Upload-Offset', (string) strlen($chunk1));
    expect((string) $patch1->headers->get('Upload-Expires'))->not->toBe('');

    // HEAD confirms persisted offset
    $this->actingAs($owner)
        ->call('HEAD', $location, [], [], [], $this->transformHeadersToServerVars([
            'X-Form-Context-Token' => $ownerToken,
            'Tus-Resumable' => '1.0.0',
        ]))
        ->assertStatus(200)
        ->assertHeader('Upload-Offset', (string) strlen($chunk1))
        ->assertHeader('Upload-Length', (string) strlen($fullContent));

    // Final chunk PATCH triggers finalization + scan
    $goodChecksum2 = 'sha256 '.base64_encode(hash('sha256', $chunk2, true));
    $this->actingAs($owner)
        ->call('PATCH', $location, [], [], [], array_merge(
            $this->transformHeadersToServerVars([
                'X-Form-Context-Token' => $ownerToken,
                'Tus-Resumable' => '1.0.0',
                'Upload-Offset' => (string) strlen($chunk1),
                'Upload-Checksum' => $goodChecksum2,
            ]),
            ['CONTENT_TYPE' => 'application/offset+octet-stream'],
        ), $chunk2)
        ->assertStatus(204)
        ->assertHeader('Upload-Offset', (string) strlen($fullContent));

    Event::assertDispatched(ResumableUploadCompleted::class, static fn (ResumableUploadCompleted $event): bool => $event->sessionId === $sessionId
        && $event->protocol === TusUploadDriver::PROTOCOL
        && $event->size === strlen($fullContent));

    // GET /result recovers tmp_... token with clean scan & preview URL
    $result = $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $ownerToken,
            'Tus-Resumable' => '1.0.0',
        ])
        ->getJson($location.'/result');

    $result->assertOk();
    $token = (string) $result->json('token');
    expect($token)->toStartWith('tmp_');
    expect($result->json('status'))->toBe(TempUploadStatus::Clean->value);
    expect($result->json('scan.status'))->toBe(ScanStatus::Clean->value);
    expect($result->json('previewUrl'))->not->toBeNull();

    $session = FormUploadSession::query()->findOrFail($sessionId);
    expect($session->status)->toBe(UploadSessionStatus::Completed);
    expect($session->temp_upload_id)->not->toBeNull();

    $ledgerRow = TempUpload::query()->findOrFail($session->temp_upload_id);
    expect($ledgerRow->transport)->toBe('tus');
    expect($ledgerRow->upload_session_id)->toBe($sessionId);
    expect($ledgerRow->checksum_sha256)->toBe(hash('sha256', $fullContent));

    // DELETE aborts an active session and removes its staging file
    $abortCreate = $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $ownerToken,
            'Tus-Resumable' => '1.0.0',
            'Upload-Length' => '20',
            'Upload-Metadata' => e08EncodeTusMetadata([
                'filename' => 'abort.txt',
                'filetype' => 'text/plain',
                'field' => 'video',
            ]),
        ])
        ->post('/_form-builder/e08-tus-upload/uploads/tus')
        ->assertStatus(201);

    $abortLocation = (string) $abortCreate->headers->get('Location');
    $abortSession = FormUploadSession::query()->findOrFail(basename($abortLocation));
    Storage::disk($abortSession->disk)->assertExists($abortSession->path);

    $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $ownerToken,
            'Tus-Resumable' => '1.0.0',
        ])
        ->delete($abortLocation)
        ->assertStatus(204);

    Storage::disk($abortSession->disk)->assertMissing($abortSession->path);
    expect($abortSession->fresh()?->status)->toBe(UploadSessionStatus::Aborted);
    Event::assertDispatched(ResumableUploadAborted::class);
});

// -----------------------------------------------------------------------------
// 4. S3 Multipart (mocked S3MultipartClientContract)
// -----------------------------------------------------------------------------

it('calculates MiB-aligned S3 multipart part sizes for 1 GB, 100 GB, and 50 TB declarations', function (): void {
    $gib = 1_024 * 1_024 * 1_024;
    $tib = 1_024 * $gib;

    $oneGbDefault = S3MultipartUploadDriver::calculatePartSize(1 * $gib);
    $oneGbSmallFloor = S3MultipartUploadDriver::calculatePartSize(1 * $gib, 1_048_576);
    $hundredGb = S3MultipartUploadDriver::calculatePartSize(100 * $gib);
    $fiftyTb = S3MultipartUploadDriver::calculatePartSize(50 * $tib);

    expect($oneGbDefault)->toBe(8 * S3MultipartUploadDriver::MIB);
    expect($oneGbSmallFloor)->toBe(S3MultipartUploadDriver::MIN_PART_SIZE_BYTES);
    expect($hundredGb)->toBe(11 * S3MultipartUploadDriver::MIB);
    expect($fiftyTb)->toBe(5_243 * S3MultipartUploadDriver::MIB);

    foreach ([$oneGbDefault, $oneGbSmallFloor, $hundredGb, $fiftyTb] as $partSize) {
        expect($partSize % S3MultipartUploadDriver::MIB)->toBe(0);
        expect($partSize)->toBeGreaterThanOrEqual(S3MultipartUploadDriver::MIN_PART_SIZE_BYTES);
    }

    expect(S3MultipartUploadDriver::calculatePartCount(1 * $gib, $oneGbDefault))->toBeLessThanOrEqual(S3MultipartUploadDriver::MAX_PARTS);
    expect(S3MultipartUploadDriver::calculatePartCount(100 * $gib, $hundredGb))->toBeLessThanOrEqual(S3MultipartUploadDriver::MAX_PARTS);
    expect(S3MultipartUploadDriver::calculatePartCount(50 * $tib, $fiftyTb))->toBeLessThanOrEqual(S3MultipartUploadDriver::MAX_PARTS);
});

it('handles S3 multipart begin, presign checksum headers, ListParts resume, atomic CAS complete errors, pinned client_sha256, and abort', function (): void {
    Storage::fake('s3');
    config()->set('filesystems.disks.s3.bucket', 'test-bucket');
    config()->set('form-builder.uploads.temp_disk', 's3');
    config()->set('form-builder.file_scanning.enabled', true);
    config()->set('form-builder.file_scanning.driver', 'fake');
    config()->set('form-builder.file_scanning.mode', 'sync');
    FileScanner::fake();

    $fakeS3 = new E08FakeS3MultipartClient;
    $this->app->instance(S3MultipartClientContract::class, $fakeS3);

    FormBuilder::register(E08MultipartUploadForm::class);
    $owner = TestUser::query()->create(['name' => 'S3 Owner', 'email' => 's3-owner@test.local']);
    $token = e08IssueContextToken(E08MultipartUploadForm::class, 'e08-multipart-upload', 'user:'.$owner->id, ['archive']);

    $partSize = S3MultipartUploadDriver::MIN_PART_SIZE_BYTES;
    $tailSize = 100;
    $totalSize = $partSize + $tailSize;
    $fullPayload = str_repeat('A', $partSize).str_repeat('B', $tailSize);
    $pinnedSha256 = hash('sha256', $fullPayload);
    $fakeS3->objectContent = $fullPayload;

    // Begin pins client_sha256
    $begin = $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e08-multipart-upload/uploads/multipart', [
            'field' => 'archive',
            'filename' => 'backup.txt',
            'mime' => 'text/plain',
            'size' => $totalSize,
            'sha256' => $pinnedSha256,
        ]);

    $begin->assertStatus(201);
    $sessionId = (string) $begin->json('sessionId');
    expect($begin->json('partSize'))->toBe($partSize);
    expect($begin->json('partCount'))->toBe(2);
    expect($fakeS3->created)->toHaveCount(1);
    expect($fakeS3->created[0]['bucket'])->toBe('test-bucket');

    // Presign returns signed checksum headers
    $partChecksum = base64_encode(hash('sha256', str_repeat('A', $partSize), true));
    $partsResp = $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson("/_form-builder/e08-multipart-upload/uploads/multipart/{$sessionId}/parts", [
            'parts' => [
                ['partNumber' => 1, 'checksum' => $partChecksum],
            ],
        ]);

    $partsResp->assertOk();
    expect($partsResp->json('parts.0.method'))->toBe('PUT');
    expect($partsResp->json('parts.0.headers.x-amz-checksum-sha256'))->toBe($partChecksum);

    // GET resume returns ListParts truth
    $fakeS3->remoteParts = [
        ['partNumber' => 1, 'size' => $partSize, 'etag' => '"etag-1"'],
    ];
    $resume = $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->getJson("/_form-builder/e08-multipart-upload/uploads/multipart/{$sessionId}");

    $resume->assertOk();
    expect($resume->json('uploaded'))->toBe([
        ['partNumber' => 1, 'size' => $partSize, 'etag' => '"etag-1"'],
    ]);

    // Missing part -> 409 parts_missing and CAS reverts to active
    $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson("/_form-builder/e08-multipart-upload/uploads/multipart/{$sessionId}/complete", [
            'parts' => [
                ['partNumber' => 1, 'etag' => '"etag-1"'],
            ],
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::PartsMissing->value)
        ->assertJsonPath('details.missing', [2]);
    expect(FormUploadSession::query()->findOrFail($sessionId)->status)->toBe(UploadSessionStatus::Active);

    // Wrong part size -> 422 part_size_invalid and CAS reverts to active
    $fakeS3->remoteParts = [
        ['partNumber' => 1, 'size' => $partSize, 'etag' => '"etag-1"'],
        ['partNumber' => 2, 'size' => $tailSize + 5, 'etag' => '"etag-2"'],
    ];
    $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson("/_form-builder/e08-multipart-upload/uploads/multipart/{$sessionId}/complete", [
            'parts' => [
                ['partNumber' => 1, 'etag' => '"etag-1"'],
                ['partNumber' => 2, 'etag' => '"etag-2"'],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::PartSizeInvalid->value);
    expect(FormUploadSession::query()->findOrFail($sessionId)->status)->toBe(UploadSessionStatus::Active);

    // Non-active session -> 409 session_not_active
    FormUploadSession::query()->whereKey($sessionId)->update(['status' => UploadSessionStatus::Completing->value]);
    $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson("/_form-builder/e08-multipart-upload/uploads/multipart/{$sessionId}/complete", [
            'parts' => [
                ['partNumber' => 1, 'etag' => '"etag-1"'],
                ['partNumber' => 2, 'etag' => '"etag-2"'],
            ],
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::SessionNotActive->value);
    FormUploadSession::query()->whereKey($sessionId)->update(['status' => UploadSessionStatus::Active->value]);

    // Pinned client_sha256 cannot be overridden by complete() body
    $fakeS3->remoteParts = [
        ['partNumber' => 1, 'size' => $partSize, 'etag' => '"etag-1"'],
        ['partNumber' => 2, 'size' => $tailSize, 'etag' => '"etag-2"'],
    ];
    $complete = $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson("/_form-builder/e08-multipart-upload/uploads/multipart/{$sessionId}/complete", [
            'sha256' => hash('sha256', 'attacker-override'),
            'parts' => [
                ['partNumber' => 1, 'etag' => '"etag-1"'],
                ['partNumber' => 2, 'etag' => '"etag-2"'],
            ],
        ]);
    $complete->assertOk();
    expect((string) $complete->json('token'))->toStartWith('tmp_');
    expect($complete->json('status'))->toBe(TempUploadStatus::Clean->value);
    expect($fakeS3->completed)->toHaveCount(1);

    // Tampered object bytes fail against pinned begin() sha256 even if complete() supplies the tampered hash
    $fakeS3->nextUploadId = 'mpu-test-upload-tampered';
    $tamperedPayload = str_repeat('X', $partSize).str_repeat('Y', $tailSize);
    $fakeS3->objectContent = $tamperedPayload;
    $beginTampered = $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e08-multipart-upload/uploads/multipart', [
            'field' => 'archive',
            'filename' => 'tampered.txt',
            'mime' => 'text/plain',
            'size' => $totalSize,
            'sha256' => $pinnedSha256,
        ])->assertStatus(201);
    $tamperedId = (string) $beginTampered->json('sessionId');
    $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson("/_form-builder/e08-multipart-upload/uploads/multipart/{$tamperedId}/complete", [
            'sha256' => hash('sha256', $tamperedPayload),
            'parts' => [
                ['partNumber' => 1, 'etag' => '"etag-1"'],
                ['partNumber' => 2, 'etag' => '"etag-2"'],
            ],
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', FormErrorCode::ChecksumMismatch->value);

    // DELETE aborts active multipart upload
    $fakeS3->nextUploadId = 'mpu-test-upload-abort';
    $beginAbort = $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e08-multipart-upload/uploads/multipart', [
            'field' => 'archive',
            'filename' => 'abort.txt',
            'mime' => 'text/plain',
            'size' => $totalSize,
        ])->assertStatus(201);
    $abortId = (string) $beginAbort->json('sessionId');

    $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->delete("/_form-builder/e08-multipart-upload/uploads/multipart/{$abortId}")
        ->assertStatus(204);

    expect($fakeS3->aborted)->toHaveCount(1);
    expect($fakeS3->aborted[0]['uploadId'])->toBe('mpu-test-upload-abort');
    expect(FormUploadSession::query()->findOrFail($abortId)->status)->toBe(UploadSessionStatus::Aborted);
});

// -----------------------------------------------------------------------------
// 5. Expired-token tolerance (resumable_existing)
// -----------------------------------------------------------------------------

it('enforces strict expired-token tolerance rules for resumable_existing sessions only', function (): void {
    $now = CarbonImmutable::parse('2026-12-23 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    FormBuilder::register(E08TusUploadForm::class);
    $owner = TestUser::query()->create(['name' => 'Token Owner', 'email' => 'exp-owner@test.local']);
    $foreign = TestUser::query()->create(['name' => 'Token Foreign', 'email' => 'exp-foreign@test.local']);
    $idempotencyKey = 'idem_resumable_existing_match';

    $freshToken = e08IssueContextToken(E08TusUploadForm::class, 'e08-tus-upload', 'user:'.$owner->id, ['video'], $idempotencyKey);
    $create = $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $freshToken,
            'Tus-Resumable' => '1.0.0',
            'Upload-Length' => '64',
            'Upload-Metadata' => e08EncodeTusMetadata([
                'filename' => 'long.txt',
                'filetype' => 'text/plain',
                'field' => 'video',
            ]),
        ])
        ->post('/_form-builder/e08-tus-upload/uploads/tus')
        ->assertStatus(201);

    $location = (string) $create->headers->get('Location');
    $sessionId = basename($location);
    $expiredAt = $now->subMinutes(10)->getTimestamp();

    $expiredMatchingToken = e08IssueContextToken(
        E08TusUploadForm::class,
        'e08-tus-upload',
        'user:'.$owner->id,
        ['video'],
        $idempotencyKey,
        expiresAt: $expiredAt,
    );
    $expiredWrongIdemToken = e08IssueContextToken(
        E08TusUploadForm::class,
        'e08-tus-upload',
        'user:'.$owner->id,
        ['video'],
        'idem_different_key',
        expiresAt: $expiredAt,
    );
    $expiredPreviewToken = e08IssueContextToken(
        E08TusUploadForm::class,
        'e08-tus-upload',
        'user:'.$owner->id,
        ['video'],
        $idempotencyKey,
        purpose: 'preview',
        expiresAt: $expiredAt,
    );
    $expiredLockedToken = e08IssueContextToken(
        E08TusUploadForm::class,
        'e08-tus-upload',
        'user:'.$owner->id,
        ['video'],
        $idempotencyKey,
        locked: true,
        expiresAt: $expiredAt,
    );
    $expiredForeignToken = e08IssueContextToken(
        E08TusUploadForm::class,
        'e08-tus-upload',
        'user:'.$foreign->id,
        ['video'],
        $idempotencyKey,
        expiresAt: $expiredAt,
    );

    // Accepted for existing non-expired session with matching owner & context_idempotency_hash
    $this->actingAs($owner)
        ->call('HEAD', $location, [], [], [], $this->transformHeadersToServerVars([
            'X-Form-Context-Token' => $expiredMatchingToken,
            'Tus-Resumable' => '1.0.0',
        ]))
        ->assertStatus(200)
        ->assertHeader('Upload-Offset', '0');

    // Rejected for new session creation
    $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $expiredMatchingToken,
            'Tus-Resumable' => '1.0.0',
            'Upload-Length' => '32',
            'Upload-Metadata' => e08EncodeTusMetadata([
                'filename' => 'new.txt',
                'filetype' => 'text/plain',
                'field' => 'video',
            ]),
        ])
        ->post('/_form-builder/e08-tus-upload/uploads/tus')
        ->assertStatus(403);

    $this->flushHeaders();

    // Rejected for mismatched idempotency hash (HEAD has no body per RFC 9110; verify JSON code via /result)
    $this->actingAs($owner)
        ->call('HEAD', $location, [], [], [], $this->transformHeadersToServerVars([
            'X-Form-Context-Token' => $expiredWrongIdemToken,
            'Tus-Resumable' => '1.0.0',
        ]))
        ->assertStatus(403);
    $this->actingAs($owner)
        ->getJson($location.'/result', [
            'X-Form-Context-Token' => $expiredWrongIdemToken,
            'Tus-Resumable' => '1.0.0',
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', FormErrorCode::ContextTokenExpired->value);

    // Rejected for preview token
    $this->actingAs($owner)
        ->call('HEAD', $location, [], [], [], $this->transformHeadersToServerVars([
            'X-Form-Context-Token' => $expiredPreviewToken,
            'Tus-Resumable' => '1.0.0',
        ]))
        ->assertStatus(403);
    $this->actingAs($owner)
        ->getJson($location.'/result', [
            'X-Form-Context-Token' => $expiredPreviewToken,
            'Tus-Resumable' => '1.0.0',
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', FormErrorCode::PreviewTokenReadOnly->value);

    // Rejected for locked token
    $this->actingAs($owner)
        ->call('HEAD', $location, [], [], [], $this->transformHeadersToServerVars([
            'X-Form-Context-Token' => $expiredLockedToken,
            'Tus-Resumable' => '1.0.0',
        ]))
        ->assertStatus(403);
    $this->actingAs($owner)
        ->getJson($location.'/result', [
            'X-Form-Context-Token' => $expiredLockedToken,
            'Tus-Resumable' => '1.0.0',
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', FormErrorCode::AccessLocked->value);

    // Rejected for foreign owner
    $this->actingAs($foreign)
        ->call('HEAD', $location, [], [], [], $this->transformHeadersToServerVars([
            'X-Form-Context-Token' => $expiredForeignToken,
            'Tus-Resumable' => '1.0.0',
        ]))
        ->assertStatus(403);

    // Rejected once the session itself expires
    FormUploadSession::query()->whereKey($sessionId)->update(['expires_at' => $now->subSecond()]);
    $this->actingAs($owner)
        ->call('HEAD', $location, [], [], [], $this->transformHeadersToServerVars([
            'X-Form-Context-Token' => $expiredMatchingToken,
            'Tus-Resumable' => '1.0.0',
        ]))
        ->assertStatus(403);
    $this->actingAs($owner)
        ->getJson($location.'/result', [
            'X-Form-Context-Token' => $expiredMatchingToken,
            'Tus-Resumable' => '1.0.0',
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', FormErrorCode::ContextTokenExpired->value);
});

// -----------------------------------------------------------------------------
// 6. Async FinalizeResumableUploadJob + TempUploadStore::find() owner_key_hash fallback
// -----------------------------------------------------------------------------

it('finalizes uploads asynchronously and enforces owner_key_hash fallback strictly in TempUploadStore::find()', function (): void {
    $owner = TestUser::query()->create(['name' => 'Async Owner', 'email' => 'async-owner@test.local']);
    $foreign = TestUser::query()->create(['name' => 'Async Foreign', 'email' => 'async-foreign@test.local']);
    $ownerKey = 'user:'.$owner->id;
    $foreignKey = 'user:'.$foreign->id;

    $content = 'async-finalized-upload-content';
    $stagingPath = 'form-builder/tus/_global/'.strtolower((string) Str::ulid()).'.part';
    Storage::disk('local')->put($stagingPath, $content);

    $session = FormUploadSession::query()->create([
        'protocol' => TusUploadDriver::PROTOCOL,
        'form_key' => 'e08-tus-upload',
        'field_path' => 'video',
        'owner_key_hash' => hash('sha256', $ownerKey),
        'context_idempotency_hash' => hash('sha256', 'idem_async_job'),
        'status' => UploadSessionStatus::Completing,
        'disk' => 'local',
        'path' => $stagingPath,
        'upload_length' => strlen($content),
        'upload_offset' => strlen($content),
        'client_sha256' => hash('sha256', $content),
        'metadata' => ['filename' => 'async.txt', 'mime' => 'text/plain'],
        'expires_at' => CarbonImmutable::now('UTC')->addHours(12),
    ]);

    $job = new FinalizeResumableUploadJob(
        sessionId: $session->id,
        acceptedTypes: ['text/plain'],
    );
    $job->handle();

    $session->refresh();
    expect($session->status)->toBe(UploadSessionStatus::Completed);
    expect($session->temp_upload_id)->not->toBeNull();

    $ledgerRow = TempUpload::query()->findOrFail($session->temp_upload_id);
    $token = 'tmp_'.pathinfo($ledgerRow->path, PATHINFO_FILENAME);

    $store = app(TempUploadStore::class);

    // Succeeds for owning user via owner_key_hash fallback
    $meta = $store->find($token, $ownerKey, 'e08-tus-upload');
    expect($meta['ownerKey'])->toBe($ownerKey);
    expect($meta['checksumSha256'])->toBe(hash('sha256', $content));

    // Fails closed for foreign owner
    expect(static fn (): array => $store->find($token, $foreignKey, 'e08-tus-upload'))
        ->toThrow(InvalidUploadTokenException::class);

    // Fails closed when ledger row is deleted/missing
    $ledgerRow->delete();
    expect(static fn (): array => $store->find($token, $ownerKey, 'e08-tus-upload'))
        ->toThrow(InvalidUploadTokenException::class);
});

// -----------------------------------------------------------------------------
// 7. VerifyBotDetection:uploads & VerifyBotDetection:autosave wiring
// -----------------------------------------------------------------------------

it('wires VerifyBotDetection:uploads on creation routes only and VerifyBotDetection:autosave on autosave.store', function (): void {
    $routes = Route::getRoutes();

    $expectedUploadsBot = [
        'form-builder.uploads.store',
        'form-builder.uploads.tus.store',
        'form-builder.uploads.multipart.begin',
    ];
    foreach ($expectedUploadsBot as $routeName) {
        $route = $routes->getByName($routeName);
        expect($route)->not->toBeNull();
        expect($route?->gatherMiddleware())->toContain(VerifyBotDetection::class.':uploads');
    }

    $autosaveRoute = $routes->getByName('form-builder.autosave.store');
    expect($autosaveRoute)->not->toBeNull();
    expect($autosaveRoute?->gatherMiddleware())->toContain(VerifyBotDetection::class.':autosave');

    $exemptChunkAndResultRoutes = [
        'form-builder.uploads.tus.head',
        'form-builder.uploads.tus.patch',
        'form-builder.uploads.tus.destroy',
        'form-builder.uploads.tus.result',
        'form-builder.uploads.multipart.parts',
        'form-builder.uploads.multipart.show',
        'form-builder.uploads.multipart.complete',
        'form-builder.uploads.multipart.result',
        'form-builder.uploads.multipart.destroy',
    ];
    foreach ($exemptChunkAndResultRoutes as $routeName) {
        $route = $routes->getByName($routeName);
        expect($route)->not->toBeNull();
        $middleware = $route?->gatherMiddleware() ?? [];
        foreach ($middleware as $entry) {
            expect($entry)->not->toContain(VerifyBotDetection::class);
        }
    }

    config()->set('form-builder.bot_detection.enabled', true);
    config()->set('form-builder.bot_detection.detectors.fake_e08', ['driver' => 'fake']);
    config()->set('form-builder.autosave.driver', 'database');
    $this->app->forgetScopedInstances();

    FormBuilder::register(E08BotUploadAndAutosaveForm::class);
    $owner = TestUser::query()->create(['name' => 'Bot Owner', 'email' => 'bot-e08@test.local']);
    $idemKey = 'idem_bot_e08';
    $token = e08IssueContextToken(E08BotUploadAndAutosaveForm::class, 'e08-bot-upload-autosave', 'user:'.$owner->id, ['doc'], $idemKey);

    // Missing clearance fails closed with 428 on uploads.store, tus.store, multipart.begin, and autosave.store
    $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token, 'Accept' => 'application/json'])
        ->post('/_form-builder/e08-bot-upload-autosave/uploads/temp', [
            'field' => 'doc',
            'file' => UploadedFile::fake()->createWithContent('doc.txt', 'hello'),
        ])
        ->assertStatus(428)
        ->assertJsonPath('code', FormErrorCode::BotClearanceRequired->value);

    $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $token,
            'Tus-Resumable' => '1.0.0',
            'Upload-Length' => '5',
            'Upload-Metadata' => e08EncodeTusMetadata(['filename' => 'doc.txt', 'filetype' => 'text/plain', 'field' => 'doc']),
        ])
        ->post('/_form-builder/e08-bot-upload-autosave/uploads/tus')
        ->assertStatus(428)
        ->assertJsonPath('code', FormErrorCode::BotClearanceRequired->value);

    $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e08-bot-upload-autosave/uploads/multipart', [
            'field' => 'doc',
            'filename' => 'doc.txt',
            'mime' => 'text/plain',
            'size' => 1024,
        ])
        ->assertStatus(428)
        ->assertJsonPath('code', FormErrorCode::BotClearanceRequired->value);

    $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e08-bot-upload-autosave/autosave', [
            'values' => ['title' => 'Draft'],
        ])
        ->assertStatus(428)
        ->assertJsonPath('code', FormErrorCode::BotClearanceRequired->value);

    // Acquire clearance token via /bot/verify
    $verify = $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->postJson('/_form-builder/e08-bot-upload-autosave/bot/verify', [
            BotDetectionGuard::RESERVED_INPUT_KEY => ['v' => 1, 'detectors' => ['fake_e08' => ['token' => 'fake-pass']]],
        ])
        ->assertOk();

    $clearance = (string) $verify->json('clearance');

    $tusCreate = $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $token,
            BotClearanceToken::HEADER => $clearance,
            'Tus-Resumable' => '1.0.0',
            'Upload-Length' => '5',
            'Upload-Metadata' => e08EncodeTusMetadata(['filename' => 'doc.txt', 'filetype' => 'text/plain', 'field' => 'doc']),
        ])
        ->post('/_form-builder/e08-bot-upload-autosave/uploads/tus')
        ->assertStatus(201);

    // Subsequent HEAD & result do NOT require X-Form-Bot-Clearance
    $tusLocation = (string) $tusCreate->headers->get('Location');
    $this->actingAs($owner)
        ->call('HEAD', $tusLocation, [], [], [], $this->transformHeadersToServerVars([
            'X-Form-Context-Token' => $token,
            'Tus-Resumable' => '1.0.0',
        ]))
        ->assertStatus(200);

    $this->actingAs($owner)
        ->withHeaders([
            'X-Form-Context-Token' => $token,
            BotClearanceToken::HEADER => $clearance,
        ])
        ->postJson('/_form-builder/e08-bot-upload-autosave/autosave', [
            'values' => ['title' => 'Saved Draft'],
        ])
        ->assertOk();
});

// -----------------------------------------------------------------------------
// 8. Capture fields: MediaDurationInspector & TempUploadController clean image meta
// -----------------------------------------------------------------------------

it('enforces MediaDurationInspector via injected runner and falls back to size ceiling when ffprobe is unavailable', function (): void {
    $capturedCommands = [];
    $inspector = new MediaDurationInspector(
        ffprobePath: '/usr/bin/ffprobe',
        toleranceSeconds: 1.0,
        timeoutSeconds: 10,
        processRunner: static function (array $command) use (&$capturedCommands): array {
            $capturedCommands[] = $command;

            return [
                'exitCode' => 0,
                'output' => json_encode(['format' => ['duration' => '45.5']], JSON_THROW_ON_ERROR),
                'errorOutput' => '',
            ];
        },
    );

    $over = $inspector->inspect('/tmp/sample.webm', maxDurationSeconds: 30, bitsPerSecond: 64_000, fileSizeBytes: 1_000);
    expect($over['method'])->toBe('ffprobe');
    expect($over['durationSeconds'])->toBe(45.5);
    expect($over['exceeded'])->toBeTrue();
    expect($capturedCommands[0])->toContain('-protocol_whitelist', 'file');

    // Without ffprobe, enforce conservative size ceiling: maxDuration * (bps / 8) * 1.25
    $noProbe = new MediaDurationInspector(ffprobePath: null);
    $expectedCeiling = (int) ceil((64_000 / 8.0) * 10 * 1.25); // 100_000 bytes
    expect(MediaDurationInspector::maxBytesForDuration(10, 64_000))->toBe($expectedCeiling);

    $ceilingOk = $noProbe->inspect('/tmp/sample.webm', maxDurationSeconds: 10, bitsPerSecond: 64_000, fileSizeBytes: $expectedCeiling);
    expect($ceilingOk['method'])->toBe('size_ceiling');
    expect($ceilingOk['exceeded'])->toBeFalse();
    expect($ceilingOk['maxAllowedBytes'])->toBe($expectedCeiling);

    $ceilingExceeded = $noProbe->inspect('/tmp/sample.webm', maxDurationSeconds: 10, bitsPerSecond: 64_000, fileSizeBytes: $expectedCeiling + 1);
    expect($ceilingExceeded['method'])->toBe('size_ceiling');
    expect($ceilingExceeded['exceeded'])->toBeTrue();

    // Verify TempUploadController enforces inspector for AudioRecorder / VideoRecorder and returns clean image meta for CameraCapture
    config()->set('form-builder.file_scanning.enabled', true);
    config()->set('form-builder.file_scanning.driver', 'fake');
    config()->set('form-builder.file_scanning.mode', 'sync');
    FileScanner::fake();

    $this->app->instance(MediaDurationInspector::class, $inspector);
    FormBuilder::register(E08CaptureMediaForm::class);
    $owner = TestUser::query()->create(['name' => 'Capture Owner', 'email' => 'capture@test.local']);
    $token = e08IssueContextToken(
        E08CaptureMediaForm::class,
        'e08-capture-media',
        'user:'.$owner->id,
        ['damage_photo', 'voice_note', 'walkthrough'],
    );

    $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->post('/_form-builder/e08-capture-media/uploads/temp', [
            'field' => 'voice_note',
            'file' => UploadedFile::fake()->createWithContent('voice.txt', 'audio-bytes'),
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', FormErrorCode::ValidationFailed->value)
        ->assertJsonPath('details.reason', 'duration_exceeded')
        ->assertJsonPath('details.method', 'ffprobe');

    $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->post('/_form-builder/e08-capture-media/uploads/temp', [
            'field' => 'walkthrough',
            'file' => UploadedFile::fake()->createWithContent('video.txt', 'video-bytes'),
        ])
        ->assertStatus(422)
        ->assertJsonPath('details.reason', 'duration_exceeded');

    $png = e08SolidWhitePng(64, 48);
    $photoResp = $this->actingAs($owner)
        ->withHeaders(['X-Form-Context-Token' => $token])
        ->post('/_form-builder/e08-capture-media/uploads/temp', [
            'field' => 'damage_photo',
            'file' => UploadedFile::fake()->createWithContent('damage.png', $png),
        ]);

    $photoResp->assertStatus(201);
    expect($photoResp->json('status'))->toBe(TempUploadStatus::Clean->value);
    $photoMeta = $photoResp->json('meta');
    expect($photoMeta)->toBeArray();
    expect($photoMeta['width'] ?? null)->toBe(64);
    expect($photoMeta['height'] ?? null)->toBe(48);
    expect($photoMeta['sha256'] ?? null)->toBeString()->toMatch('/^[0-9a-f]{64}$/');

    $photoRecord = TempUpload::query()
        ->where('token_hash', hash('sha256', (string) $photoResp->json('token')))
        ->firstOrFail();
    $storedBytes = Storage::disk($photoRecord->disk)->get($photoRecord->path);
    expect($photoMeta['sha256'])->toBe($photoRecord->checksum_sha256);
    expect($photoMeta['sha256'])->toBe(hash('sha256', (string) $storedBytes));
});

// -----------------------------------------------------------------------------
// 9. TranscodeMediaJob & FfmpegTranscoder
// -----------------------------------------------------------------------------

it('transcodes only clean rows with -protocol_whitelist file arg array and dispatches MediaTranscodeFailed on error', function (): void {
    Event::fake([MediaTranscoded::class, MediaTranscodeFailed::class]);

    $commands = [];
    $shouldFail = false;

    $transcoder = new FfmpegTranscoder(
        ffmpegPath: '/usr/bin/ffmpeg',
        timeoutSeconds: 60,
        ledger: app(TempUploadLedger::class),
        processRunner: static function (array $command) use (&$commands, &$shouldFail): array {
            $commands[] = $command;
            if ($shouldFail) {
                return ['exitCode' => 1, 'output' => '', 'errorOutput' => 'muxer error'];
            }

            $outputPath = $command[count($command) - 1];
            file_put_contents($outputPath, 'transcoded-mp4-bytes');

            return ['exitCode' => 0, 'output' => '', 'errorOutput' => ''];
        },
    );

    $this->app->make(TranscoderManager::class)->extend('test_ffmpeg', static fn (): FfmpegTranscoder => $transcoder);

    $makeUpload = static function (TempUploadStatus $status): TempUpload {
        $uuid = strtolower(Str::uuid()->toString());
        $path = "form-builder/tmp/{$uuid}.webm";
        Storage::disk('local')->put($path, 'source-video-bytes');

        return app(TempUploadLedger::class)->create(new TempUploadData(
            token: 'tmp_'.$uuid,
            formKey: 'e08-capture-media',
            fieldPath: 'walkthrough',
            ownerKey: 'user:1',
            disk: 'local',
            path: $path,
            originalName: 'clip.webm',
            size: 18,
            expiresAt: CarbonImmutable::now('UTC')->addHours(24),
            status: $status,
            detectedMime: 'video/webm',
            extension: 'webm',
            checksumSha256: hash('sha256', 'source-video-bytes'),
        ));
    };

    // Non-clean rows MUST be skipped without invoking ffmpeg
    foreach ([TempUploadStatus::Uploaded, TempUploadStatus::Scanning, TempUploadStatus::Quarantined, TempUploadStatus::ScanFailed] as $blockedStatus) {
        $blocked = $makeUpload($blockedStatus);
        (new TranscodeMediaJob(
            sourceUploadId: $blocked->id,
            targetMime: 'video/mp4',
            driver: 'test_ffmpeg',
        ))->handle();
    }
    expect($commands)->toBe([]);

    // Attempting to widen -protocol_whitelist via profile args is stripped
    $clean = $makeUpload(TempUploadStatus::Clean);
    (new TranscodeMediaJob(
        sourceUploadId: $clean->id,
        targetMime: 'video/mp4',
        profileArgs: ['-protocol_whitelist', 'file,http,https', '-c:v', 'libx264'],
        driver: 'test_ffmpeg',
    ))->handle();

    expect($commands)->toHaveCount(1);
    $cmd = $commands[0];
    $whitelistIdx = array_search('-protocol_whitelist', $cmd, true);
    expect($whitelistIdx)->not->toBeFalse();
    expect($cmd[$whitelistIdx + 1])->toBe('file');
    expect($cmd)->not->toContain('file,http,https');

    Event::assertDispatched(MediaTranscoded::class, static fn (MediaTranscoded $event): bool => $event->sourceUploadId === $clean->id
        && $event->targetMime === 'video/mp4');

    $derived = TempUpload::query()->where('derived_from_id', $clean->id)->first();
    expect($derived)->not->toBeNull();
    expect($derived?->variant)->toBe('transcoded');
    expect($derived?->status)->toBe(TempUploadStatus::Clean);

    // Direct FfmpegTranscoder guard refuses non-clean source
    $nonClean = $makeUpload(TempUploadStatus::Quarantined);
    expect(static fn (): TempUpload => $transcoder->transcode($nonClean, new TranscodeProfile('video/mp4')))
        ->toThrow(InvalidArgumentException::class);

    // Failure dispatches MediaTranscodeFailed and preserves original
    $shouldFail = true;
    $failingSource = $makeUpload(TempUploadStatus::Clean);
    expect(static function () use ($failingSource): void {
        (new TranscodeMediaJob(
            sourceUploadId: $failingSource->id,
            targetMime: 'video/mp4',
            driver: 'test_ffmpeg',
        ))->handle();
    })->toThrow(RuntimeException::class);

    Event::assertDispatched(MediaTranscodeFailed::class, static function (MediaTranscodeFailed $event) use ($failingSource): bool {
        $payload = $event->toArray();

        return $event->sourceUploadId === $failingSource->id
            && ! array_key_exists('filename', $payload)
            && ! array_key_exists('path', $payload);
    });
    Storage::disk('local')->assertExists($failingSource->path);
});

// -----------------------------------------------------------------------------
// 10. AnnotationRenderer / GdAnnotationRenderer & ValidAnnotationLayer
// -----------------------------------------------------------------------------

it('enforces pre-decode max_pixels, max_dimension, and aggregate max_blur_pixels caps before image decode', function (): void {
    $bombPath = tempnam(sys_get_temp_dir(), 'e08bomb_');
    expect($bombPath)->not->toBeFalse();
    $bombFile = (string) $bombPath;
    file_put_contents($bombFile, e08BombHeaderPng(20_000, 20_000));

    try {
        $renderer = new GdAnnotationRenderer(maxPixels: 50_000_000, maxDimension: 16_384, maxBlurPixels: 1_000);
        $layer = [
            'version' => 1,
            'image' => ['width' => 20_000, 'height' => 20_000, 'sha256' => str_repeat('a', 64)],
            'shapes' => [],
        ];

        try {
            $renderer->render($bombFile, $layer, format: 'image/png');
            $this->fail('Expected AnnotationRenderFailedException for oversized dimensions.');
        } catch (AnnotationRenderFailedException $exception) {
            expect($exception->reason)->toBe('image_limits_exceeded');
            expect($exception->statusCode)->toBe(422);
        }
    } finally {
        @unlink($bombFile);
    }

    $smallPath = tempnam(sys_get_temp_dir(), 'e08blur_');
    expect($smallPath)->not->toBeFalse();
    $smallFile = (string) $smallPath;
    $smallPng = e08SolidWhitePng(100, 100);
    file_put_contents($smallFile, $smallPng);

    try {
        // Pre-decode max_pixels cap
        $pixelCapped = new GdAnnotationRenderer(maxPixels: 5_000, maxDimension: 16_384, maxBlurPixels: 25_000_000);
        try {
            $pixelCapped->render($smallFile, [
                'version' => 1,
                'image' => ['width' => 100, 'height' => 100, 'sha256' => hash('sha256', $smallPng)],
                'shapes' => [],
            ], format: 'image/png');
            $this->fail('Expected AnnotationRenderFailedException for max_pixels.');
        } catch (AnnotationRenderFailedException $exception) {
            expect($exception->reason)->toBe('image_limits_exceeded');
        }

        // Pre-decode aggregate blur pixel budget across multiple shapes
        $blurCapped = new GdAnnotationRenderer(maxPixels: 50_000_000, maxDimension: 16_384, maxBlurPixels: 10_000);
        $blurLayer = [
            'version' => 1,
            'image' => ['width' => 100, 'height' => 100, 'sha256' => hash('sha256', $smallPng)],
            'shapes' => [
                ['id' => 'b1', 'type' => 'blur', 'rect' => [0, 0, 80, 80], 'strength' => 16],
                ['id' => 'b2', 'type' => 'blur', 'rect' => [10, 10, 80, 80], 'strength' => 16],
            ],
        ];
        if (extension_loaded('gd')) {
            try {
                $blurCapped->render($smallFile, $blurLayer, format: 'image/png');
                $this->fail('Expected AnnotationRenderFailedException for aggregate blur budget.');
            } catch (AnnotationRenderFailedException $exception) {
                expect($exception->reason)->toBe('blur_budget_exceeded');
                expect($exception->statusCode)->toBe(422);
            }
        }
    } finally {
        @unlink($smallFile);
    }
});

it('validates annotation layers, renders opaque #000000 redactions, deletes original with redactOriginal(), and reuses identical annotation_layer_sha256 variants', function (): void {
    Event::fake([ImageAnnotated::class, AnnotationRenderFailed::class]);

    $pngBytes = e08SolidWhitePng(64, 64);
    $sha256 = hash('sha256', $pngBytes);

    $layer = [
        'version' => 1,
        'image' => ['width' => 64, 'height' => 64, 'sha256' => $sha256],
        'shapes' => [
            ['id' => 's1', 'type' => 'redact', 'rect' => [10, 10, 20, 20], 'color' => '#000000'],
        ],
    ];

    // ValidAnnotationLayer rejects default-disabled redact tool and mismatched checksums
    $defaultRule = new ValidAnnotationLayer(expectedWidth: 64, expectedHeight: 64, expectedSha256: $sha256);
    expect(Validator::make(['layer' => $layer], ['layer' => $defaultRule])->fails())->toBeTrue();

    $enabledRule = new ValidAnnotationLayer(
        tools: [AnnotationTool::Redact, AnnotationTool::Blur, AnnotationTool::Arrow],
        colors: ['#000000', '#e11d48', '#ffffff'],
        expectedWidth: 64,
        expectedHeight: 64,
        expectedSha256: $sha256,
    );
    expect(Validator::make(['layer' => $layer], ['layer' => $enabledRule])->passes())->toBeTrue();

    $wrongHashRule = new ValidAnnotationLayer(
        tools: [AnnotationTool::Redact],
        colors: ['#000000'],
        expectedWidth: 64,
        expectedHeight: 64,
        expectedSha256: str_repeat('0', 64),
    );
    expect(Validator::make(['layer' => $layer], ['layer' => $wrongHashRule])->fails())->toBeTrue();

    // Use real GdAnnotationRenderer when ext-gd is available; fall back to stub renderer only for non-pixel assertions.
    $stubRenderer = null;
    if (extension_loaded('gd')) {
        $service = new AnnotationRenderer(renderer: new GdAnnotationRenderer);
    } else {
        $stubRenderer = new E08StubAnnotationRenderer;
        $service = new AnnotationRenderer(renderer: $stubRenderer);
    }

    $original = e08CreateCleanImageUpload('user:1', $pngBytes, 64, 64);
    $first = $service->annotate(
        original: $original,
        layer: $layer,
        redactOriginal: false,
        format: 'image/png',
        quality: 1.0,
        ledger: app(TempUploadLedger::class),
    );

    expect($first['reused'])->toBeFalse();
    expect($first['redacted'])->toBeTrue();
    expect($first['originalDeleted'])->toBeFalse();
    expect($first['derived']->variant)->toBe('annotated');
    expect($first['derived']->derived_from_id)->toBe($original->id);
    expect($first['derived']->meta['annotation_layer_sha256'] ?? null)->toBe(ValidAnnotationLayer::layerSha256($layer));

    if (extension_loaded('gd')) {
        $annotatedBytes = Storage::disk('local')->get($first['derived']->path);
        expect($annotatedBytes)->toBeString();
        $decoded = imagecreatefromstring((string) $annotatedBytes);
        expect($decoded)->toBeInstanceOf(GdImage::class);

        if ($decoded instanceof GdImage) {
            // Inside redact box [10, 10, 20, 20] -> opaque #000000
            $inside = imagecolorat($decoded, 15, 15);
            expect($inside)->toBeInt();
            expect(($inside >> 16) & 0xFF)->toBe(0);
            expect(($inside >> 8) & 0xFF)->toBe(0);
            expect($inside & 0xFF)->toBe(0);

            // Outside redact box -> unchanged white #ffffff
            $outside = imagecolorat($decoded, 2, 2);
            expect($outside)->toBeInt();
            expect(($outside >> 16) & 0xFF)->toBe(255);
            expect(($outside >> 8) & 0xFF)->toBe(255);
            expect($outside & 0xFF)->toBe(255);
        }
    }

    // Re-submitting identical layer (even with shuffled key order) reuses existing variant
    $reorderedLayer = [
        'shapes' => [
            ['color' => '#000000', 'rect' => [10, 10, 20, 20], 'type' => 'redact', 'id' => 's1'],
        ],
        'image' => ['sha256' => $sha256, 'height' => 64, 'width' => 64],
        'version' => 1,
    ];
    $reused = $service->annotate(
        original: $original,
        layer: $reorderedLayer,
        redactOriginal: true,
        format: 'image/png',
        quality: 1.0,
        ledger: app(TempUploadLedger::class),
    );

    expect($reused['reused'])->toBeTrue();
    expect($reused['derived']->id)->toBe($first['derived']->id);
    expect($reused['originalDeleted'])->toBeTrue();
    Storage::disk('local')->assertMissing($original->path);
    expect($original->fresh()?->status)->toBe(TempUploadStatus::Deleted);
    if ($stubRenderer !== null) {
        expect($stubRenderer->renderCalls)->toBe(1);
    }

    Event::assertDispatchedTimes(ImageAnnotated::class, 1);
});

// -----------------------------------------------------------------------------
// 11. UploadSessionsPrivacyResource, prune-uploads, form-builder:scan, quarantine
// -----------------------------------------------------------------------------

it('cleans up tus staging files and aborts active S3 MPUs via UploadSessionsPrivacyResource and prune-uploads', function (): void {
    Event::fake([ResumableUploadExpired::class]);

    $fakeS3 = new E08FakeS3MultipartClient;
    $this->app->instance(S3MultipartClientContract::class, $fakeS3);
    Storage::fake('s3');
    config()->set('filesystems.disks.s3.bucket', 'test-bucket');

    $resource = new UploadSessionsPrivacyResource;
    $privacyManager = app(PrivacyManager::class);
    expect($resource->name())->toBe('form_upload_sessions');
    expect($resource->supportsAnonymise())->toBeFalse();
    expect($privacyManager->retainableResources())->toHaveKey('form_upload_sessions');
    expect($privacyManager->subjectResources())->toHaveKey('form_upload_sessions');

    $owner = TestUser::query()->create(['name' => 'Privacy Owner', 'email' => 'priv-owner@test.local']);
    $ownerKeyHash = hash('sha256', 'user:'.$owner->id);

    // tus session erased cleanly (staging deleted + non-nullable metadata row deleted, never set NULL)
    $tusPath = 'form-builder/tus/_global/privacy-tus.part';
    Storage::disk('local')->put($tusPath, 'staging-bytes');
    $tusSession = FormUploadSession::query()->create([
        'protocol' => TusUploadDriver::PROTOCOL,
        'form_key' => 'e08-tus-upload',
        'field_path' => 'video',
        'owner_key_hash' => $ownerKeyHash,
        'context_idempotency_hash' => hash('sha256', 'idem_priv_tus'),
        'status' => UploadSessionStatus::Active,
        'disk' => 'local',
        'path' => $tusPath,
        'upload_length' => 13,
        'upload_offset' => 13,
        'metadata' => ['filename' => 'secret-filename.mp4', 'mime' => 'video/mp4'],
        'expires_at' => CarbonImmutable::now('UTC')->addHours(2),
    ]);

    // Export omits sensitive internal fields
    if (class_exists(ZipArchive::class)) {
        $writer = new DsrExportWriter(encrypt: false);
        $resource->export(new PrivacyRecordRef(
            resource: UploadSessionsPrivacyResource::RESOURCE_NAME,
            recordId: $tusSession->id,
            role: 'subject',
            matchedFieldPaths: ['video'],
        ), $writer);
        $archive = $writer->finish('local', 'exports/e08-upload-session.zip');

        $zip = new ZipArchive;
        expect($zip->open(Storage::disk('local')->path($archive['path'])))->toBeTrue();
        $entryJson = $zip->getFromName("upload_sessions/{$tusSession->id}.json");
        $zip->close();

        expect($entryJson)->toBeString();
        $decodedEntry = json_decode((string) $entryJson, true, 512, JSON_THROW_ON_ERROR);
        expect($decodedEntry)->toBeArray();
        expect($decodedEntry['id'] ?? null)->toBe($tusSession->id);
        expect($decodedEntry['protocol'] ?? null)->toBe(TusUploadDriver::PROTOCOL);
        expect($decodedEntry['metadata']['filename'] ?? null)->toBe('secret-filename.mp4');
        expect($decodedEntry)->not->toHaveKeys(['owner_key_hash', 'context_idempotency_hash', 's3_upload_id', 'path']);
    }

    $located = $resource->locate(
        SubjectIdentity::make()->user($owner),
        app(SubjectIndex::class),
    )->all();
    expect($located)->toHaveCount(1);

    $planItem = $resource->plan($located[0], ErasureStrategy::Delete);
    $outcome = $resource->erase($planItem);
    expect($outcome->status)->toBe('deleted');
    expect($outcome->filesDeleted)->toBe(1);
    expect($outcome->fileErrors)->toBe(0);
    Storage::disk('local')->assertMissing($tusPath);
    expect(FormUploadSession::query()->find($tusSession->id))->toBeNull();

    // Active S3 MPU erased cleanly -> abortMultipartUpload called + row deleted
    $mpuSession = FormUploadSession::query()->create([
        'protocol' => S3MultipartUploadDriver::PROTOCOL,
        'form_key' => 'e08-multipart-upload',
        'field_path' => 'archive',
        'owner_key_hash' => $ownerKeyHash,
        'context_idempotency_hash' => hash('sha256', 'idem_priv_s3'),
        'status' => UploadSessionStatus::Active,
        'disk' => 's3',
        'path' => 'form-builder/tmp/_global/mpu/priv-s3',
        'upload_length' => 10_485_760,
        'part_size' => S3MultipartUploadDriver::MIN_PART_SIZE_BYTES,
        'part_count' => 2,
        's3_upload_id' => 'mpu-priv-abort-id',
        'metadata' => ['filename' => 's3.bin', 'bucket' => 'test-bucket'],
        'expires_at' => CarbonImmutable::now('UTC')->addHours(2),
    ]);

    $mpuOutcome = $resource->erase(new ErasurePlanItem(
        resource: UploadSessionsPrivacyResource::RESOURCE_NAME,
        recordId: $mpuSession->id,
        role: 'subject',
        action: 'delete',
        fieldPaths: ['archive'],
    ));
    expect($mpuOutcome->status)->toBe('deleted');
    expect($mpuOutcome->fileErrors)->toBe(0);
    expect(FormUploadSession::query()->find($mpuSession->id))->toBeNull();
    expect($fakeS3->aborted)->toHaveCount(1);
    expect($fakeS3->aborted[0]['uploadId'])->toBe('mpu-priv-abort-id');

    // prune-uploads expires overdue tus staging file and aborts overdue S3 MPU
    $expiredTusPath = 'form-builder/tus/_global/expired-tus.part';
    Storage::disk('local')->put($expiredTusPath, 'old-bytes');
    $expiredTus = FormUploadSession::query()->create([
        'protocol' => TusUploadDriver::PROTOCOL,
        'form_key' => 'e08-tus-upload',
        'field_path' => 'video',
        'owner_key_hash' => $ownerKeyHash,
        'context_idempotency_hash' => hash('sha256', 'idem_exp_tus'),
        'status' => UploadSessionStatus::Active,
        'disk' => 'local',
        'path' => $expiredTusPath,
        'upload_length' => 9,
        'upload_offset' => 9,
        'metadata' => ['filename' => 'old.txt'],
        'expires_at' => CarbonImmutable::now('UTC')->subMinutes(5),
    ]);

    $expiredS3 = FormUploadSession::query()->create([
        'protocol' => S3MultipartUploadDriver::PROTOCOL,
        'form_key' => 'e08-multipart-upload',
        'field_path' => 'archive',
        'owner_key_hash' => $ownerKeyHash,
        'context_idempotency_hash' => hash('sha256', 'idem_exp_s3'),
        'status' => UploadSessionStatus::Active,
        'disk' => 's3',
        'path' => 'form-builder/tmp/_global/mpu/expired-s3',
        'upload_length' => 10_485_760,
        'part_size' => S3MultipartUploadDriver::MIN_PART_SIZE_BYTES,
        'part_count' => 2,
        's3_upload_id' => 'mpu-expired-abort-id',
        'metadata' => ['filename' => 'old-s3.bin', 'bucket' => 'test-bucket'],
        'expires_at' => CarbonImmutable::now('UTC')->subMinutes(5),
    ]);

    $exitCode = Artisan::call('form-builder:prune-uploads');
    expect($exitCode)->toBe(0);

    Storage::disk('local')->assertMissing($expiredTusPath);
    expect($expiredTus->fresh()?->status)->toBe(UploadSessionStatus::Expired);
    expect($expiredS3->fresh()?->status)->toBe(UploadSessionStatus::Expired);
    expect($fakeS3->aborted)->toHaveCount(2);
    expect($fakeS3->aborted[1]['uploadId'])->toBe('mpu-expired-abort-id');
    Event::assertDispatchedTimes(ResumableUploadExpired::class, 2);
});

it('runs form-builder:scan and filters form-builder:quarantine by --tenant, --since, and --reveal-names', function (): void {
    $cleanPayload = 'safe-object-content';
    $badPayload = 'synthetic-bad-object-payload';
    Storage::disk('local')->put('ops/clean.txt', $cleanPayload);
    Storage::disk('local')->put('ops/bad.txt', $badPayload);

    $fake = FileScanner::fake();
    $fake->infect(hash('sha256', $badPayload), 'E08.Ops.Sig');

    expect(Artisan::call('form-builder:scan', [
        'disk' => 'local',
        'path' => 'ops/clean.txt',
        '--driver' => 'fake',
    ]))->toBe(0);
    expect(Artisan::output())->toContain('Status: clean', 'Result: clean');

    expect(Artisan::call('form-builder:scan', [
        'disk' => 'local',
        'path' => 'ops/bad.txt',
        '--driver' => 'fake',
    ]))->toBe(1);
    expect(Artisan::output())->toContain('Status: infected', 'E08.Ops.Sig', 'Result: infected');

    expect(Artisan::call('form-builder:scan', [
        'disk' => 'local',
        'path' => '../traversal.txt',
    ]))->toBe(1);

    // Seed quarantined uploads across tenants and timestamps
    $now = CarbonImmutable::parse('2026-12-23 12:00:00 UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    $ledger = app(TempUploadLedger::class);
    $oldTenantA = $ledger->create(new TempUploadData(
        token: 'tmp_'.strtolower(Str::uuid()->toString()),
        formKey: 'e08-tus-upload',
        fieldPath: 'video',
        ownerKey: 'user:1',
        disk: 'local',
        path: 'form-builder/tmp/old-a.bin',
        originalName: 'secret-old-a.pdf',
        size: 100,
        expiresAt: $now->addDays(1),
        tenantId: 'tenant-a',
        status: TempUploadStatus::Quarantined,
        scanDriver: 'fake',
        scanStatus: ScanStatus::Infected->value,
        scanSignatures: ['Sig.OldA'],
        scannedAt: $now->subDays(10),
    ));
    $recentTenantA = $ledger->create(new TempUploadData(
        token: 'tmp_'.strtolower(Str::uuid()->toString()),
        formKey: 'e08-tus-upload',
        fieldPath: 'video',
        ownerKey: 'user:1',
        disk: 'local',
        path: 'form-builder/tmp/recent-a.bin',
        originalName: 'secret-recent-a.pdf',
        size: 200,
        expiresAt: $now->addDays(1),
        tenantId: 'tenant-a',
        status: TempUploadStatus::Quarantined,
        scanDriver: 'fake',
        scanStatus: ScanStatus::Infected->value,
        scanSignatures: ['Sig.RecentA'],
        scannedAt: $now->subHour(),
    ));
    $recentTenantB = $ledger->create(new TempUploadData(
        token: 'tmp_'.strtolower(Str::uuid()->toString()),
        formKey: 'e08-tus-upload',
        fieldPath: 'video',
        ownerKey: 'user:2',
        disk: 'local',
        path: 'form-builder/tmp/recent-b.bin',
        originalName: 'secret-recent-b.pdf',
        size: 300,
        expiresAt: $now->addDays(1),
        tenantId: 'tenant-b',
        status: TempUploadStatus::Quarantined,
        scanDriver: 'fake',
        scanStatus: ScanStatus::Infected->value,
        scanSignatures: ['Sig.RecentB'],
        scannedAt: $now->subHour(),
    ));

    // Without --reveal-names, encrypted filenames stay hidden
    expect(Artisan::call('form-builder:quarantine', [
        'action' => 'list',
        '--tenant' => 'tenant-a',
    ]))->toBe(0);
    $tenantAOutput = Artisan::output();
    expect($tenantAOutput)->toContain($oldTenantA->id, $recentTenantA->id);
    expect($tenantAOutput)->not->toContain($recentTenantB->id, 'secret-old-a.pdf', 'secret-recent-a.pdf');

    // Combining --tenant and --since filters both dimensions
    expect(Artisan::call('form-builder:quarantine', [
        'action' => 'list',
        '--tenant' => 'tenant-a',
        '--since' => $now->subDay()->toIso8601String(),
    ]))->toBe(0);
    $sinceOutput = Artisan::output();
    expect($sinceOutput)->toContain($recentTenantA->id);
    expect($sinceOutput)->not->toContain($oldTenantA->id, $recentTenantB->id, 'secret-recent-a.pdf');

    // With --reveal-names, decrypted filename is displayed for matched rows only
    expect(Artisan::call('form-builder:quarantine', [
        'action' => 'list',
        '--tenant' => 'tenant-a',
        '--since' => $now->subDay()->toIso8601String(),
        '--reveal-names' => true,
    ]))->toBe(0);
    $revealedOutput = Artisan::output();
    expect($revealedOutput)->toContain($recentTenantA->id, 'secret-recent-a.pdf');
    expect($revealedOutput)->not->toContain('secret-old-a.pdf', 'secret-recent-b.pdf');
});

// -----------------------------------------------------------------------------
// 12. SQLite up() / down() / re-up() migration reversibility
// -----------------------------------------------------------------------------

it('supports reversible SQLite up(), down(), and re-up() on form_upload_sessions', function (): void {
    $migration = require __DIR__.'/../../database/migrations/create_form_upload_sessions_table.php.stub';

    expect(Schema::hasTable('form_upload_sessions'))->toBeTrue();

    $migration->down();
    expect(Schema::hasTable('form_upload_sessions'))->toBeFalse();

    $migration->up();
    expect(Schema::hasTable('form_upload_sessions'))->toBeTrue();
    expect(Schema::hasColumns('form_upload_sessions', [
        'id',
        'tenant_id',
        'protocol',
        'form_key',
        'field_path',
        'owner_key_hash',
        'context_idempotency_hash',
        'status',
        'disk',
        'path',
        'upload_length',
        'upload_offset',
        'part_size',
        'part_count',
        's3_upload_id',
        'checksum_algorithm',
        'client_sha256',
        'metadata',
        'temp_upload_id',
        'error',
        'expires_at',
    ]))->toBeTrue();
});
