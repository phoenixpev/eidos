<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Documents\DocumentGenerator;
use Eidos\Forms\Documents\DocumentTemplate;
use Eidos\Forms\Fields\ImageUpload;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Jobs\ProcessDeferredSubmissionJob;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Persistence\DeferredSubmissionStore;
use Eidos\Forms\Persistence\FormTransactionManager;
use Eidos\Forms\Persistence\Media\DefaultStorageMediaAdapter;
use Eidos\Forms\Persistence\Media\MediaUploadMeta;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Submissions\SubmissionExporter;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class W4FPostV04PolishForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-post-v04-polish-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__w4f-post-v04-polish-form', 'POST');
    }

    public function schema(): array
    {
        return [
            ImageUpload::make('avatar')
                ->label('Avatar')
                ->accept(['image/png'])
                ->disk('local')
                ->directory('uploads'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

final class W4FPolishUndoFallbackForm extends AbstractForm
{
    public static int $handleCalls = 0;

    public function id(): string
    {
        return 'w4f-post-v04-polish-undo-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__w4f-post-v04-polish-undo-form', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('title')->label('Title'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        self::$handleCalls++;

        return $data;
    }
}

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('form-builder.uploads.disk', 'local');
    config()->set('form-builder.uploads.temp_disk', 'local');
    config()->set('form-builder.uploads.temp_directory', 'form-builder/tmp');
    W4FPolishUndoFallbackForm::$handleCalls = 0;
    app(FormBuilderRegistry::class)->register(W4FPostV04PolishForm::class);
    app(FormBuilderRegistry::class)->register(W4FPolishUndoFallbackForm::class);
});

/**
 * Build a minimal valid RGB PNG binary without requiring ext-gd.
 */
function w4fPolishMakePng(int $width = 16, int $height = 16): string
{
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data))
        .$type
        .$data
        .pack('N', crc32($type.$data));

    $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $row = "\x00".str_repeat("\x20\x90\xee", $width);
    $compressed = gzcompress(str_repeat($row, $height));
    if (! is_string($compressed)) {
        throw new RuntimeException('Failed to compress test PNG scanlines.');
    }

    return "\x89PNG\r\n\x1a\n"
        .$chunk('IHDR', $ihdr)
        .$chunk('IDAT', $compressed)
        .$chunk('IEND', '');
}

/**
 * Store and promote a PNG upload via TempUploadStore::promote().
 */
function w4fPolishPromoteUpload(?string $directory, int|string|null $tenantId = null): string
{
    $store = app(TempUploadStore::class);
    $stored = $store->store(
        file: UploadedFile::fake()->createWithContent('badge.png', w4fPolishMakePng()),
        ownerKey: 'user:1',
        formId: 'w4f-post-v04-polish-form',
        fieldPath: 'avatar',
        acceptedTypes: ['image/png'],
        tenantId: $tenantId,
    );

    $transactions = app(FormTransactionManager::class);

    return $transactions->run(static fn (): string => $store->promote(
        token: $stored['token'],
        ownerKey: 'user:1',
        formId: 'w4f-post-v04-polish-form',
        fieldPath: 'avatar',
        disk: 'local',
        directory: $directory,
        transactions: $transactions,
        tenantId: $tenantId,
    ));
}

/**
 * @param  array<string, mixed>  $payload
 */
function w4fPolishSubmission(array $payload, ?string $tenantId = null): FormSubmission
{
    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => $tenantId,
        'reference' => 'W4PL-'.strtoupper(Str::random(6)),
        'form_key' => 'w4f-post-v04-polish-form',
        'form_class' => W4FPostV04PolishForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('a', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'payload' => $payload,
        'submitted_at' => CarbonImmutable::parse('2026-12-23 12:00:00 UTC'),
    ]);

    return $submission;
}

/**
 * Extract the Avatar cell value from an exported CSV file.
 */
function w4fPolishReadExportedAvatarCell(string $exportPath): string
{
    $csv = (string) Storage::disk('local')->get($exportPath);
    $stream = fopen('php://memory', 'r+b');
    expect($stream)->not->toBeFalse();
    fwrite($stream, $csv);
    rewind($stream);

    $header = fgetcsv($stream, 0, ',', '"', '');
    $row = fgetcsv($stream, 0, ',', '"', '');
    fclose($stream);

    $idx = is_array($header) ? array_search('Avatar', $header, true) : false;
    expect($idx)->toBeInt();

    return (string) ($row[$idx] ?? '');
}

/**
 * Extract all Avatar cell values from an exported CSV file.
 *
 * @return list<string>
 */
function w4fPolishReadExportedAvatarCells(string $exportPath): array
{
    $csv = (string) Storage::disk('local')->get($exportPath);
    $stream = fopen('php://memory', 'r+b');
    expect($stream)->not->toBeFalse();
    if ($stream === false) {
        throw new RuntimeException('Failed to open memory stream for CSV export.');
    }

    try {
        fwrite($stream, $csv);
        rewind($stream);

        $header = fgetcsv($stream, 0, ',', '"', '');
        $idx = is_array($header) ? array_search('Avatar', $header, true) : false;
        expect($idx)->toBeInt();
        if (! is_int($idx)) {
            throw new RuntimeException('Missing Avatar column in exported CSV.');
        }

        $cells = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $cells[] = (string) ($row[$idx] ?? '');
        }

        return $cells;
    } finally {
        fclose($stream);
    }
}

it('appends TenantContext::pathSegment() in TempUploadStore::promote() for tenant uploads without double-appending and preserves non-tenant paths', function (): void {
    $alphaSegment = TenantContext::pathSegment('tenant-alpha');
    expect($alphaSegment)->toBeString()->toStartWith('t_');

    // Default directory with string tenant ID appends the tenant segment once.
    $defaultTenantPath = w4fPolishPromoteUpload(directory: null, tenantId: 'tenant-alpha');
    expect($defaultTenantPath)->toMatch('#^uploads/'.preg_quote($alphaSegment, '#').'/[0-9a-f-]{36}\.png$#')
        ->and(Storage::disk('local')->exists($defaultTenantPath))->toBeTrue();

    // Custom nested directory with integer tenant ID appends normalized integer tenant segment once.
    $intSegment = TenantContext::pathSegment(42);
    expect($intSegment)->toBeString()->toStartWith('t_');
    $intTenantPath = w4fPolishPromoteUpload(directory: 'permanent/avatars', tenantId: 42);
    expect($intTenantPath)->toMatch('#^permanent/avatars/'.preg_quote($intSegment, '#').'/[0-9a-f-]{36}\.png$#')
        ->and(Storage::disk('local')->exists($intTenantPath))->toBeTrue();

    // Already-prefixed directories (exact, trailing slash, nested, and segment-only) must not double-append.
    $alreadyExact = w4fPolishPromoteUpload(directory: "uploads/{$alphaSegment}", tenantId: 'tenant-alpha');
    expect($alreadyExact)->toMatch('#^uploads/'.preg_quote($alphaSegment, '#').'/[0-9a-f-]{36}\.png$#')
        ->and(substr_count($alreadyExact, $alphaSegment))->toBe(1);

    $alreadyTrailingSlash = w4fPolishPromoteUpload(directory: "uploads/{$alphaSegment}/", tenantId: 'tenant-alpha');
    expect($alreadyTrailingSlash)->toMatch('#^uploads/'.preg_quote($alphaSegment, '#').'/[0-9a-f-]{36}\.png$#')
        ->and(substr_count($alreadyTrailingSlash, $alphaSegment))->toBe(1);

    $alreadyNested = w4fPolishPromoteUpload(directory: "uploads/{$alphaSegment}/avatars", tenantId: 'tenant-alpha');
    expect($alreadyNested)->toMatch('#^uploads/'.preg_quote($alphaSegment, '#').'/avatars/[0-9a-f-]{36}\.png$#')
        ->and(substr_count($alreadyNested, $alphaSegment))->toBe(1);

    $segmentOnly = w4fPolishPromoteUpload(directory: $alphaSegment, tenantId: 'tenant-alpha');
    expect($segmentOnly)->toMatch('#^'.preg_quote($alphaSegment, '#').'/[0-9a-f-]{36}\.png$#')
        ->and(substr_count($segmentOnly, $alphaSegment))->toBe(1);

    // Non-tenant (null) uploads remain at uploads/{uuid}.{ext}.
    $globalPath = w4fPolishPromoteUpload(directory: null, tenantId: null);
    expect($globalPath)->toMatch('#^uploads/[0-9a-f-]{36}\.png$#')
        ->and($globalPath)->not->toContain('t_')
        ->and(Storage::disk('local')->exists($globalPath))->toBeTrue();

    $globalExplicitDirPath = w4fPolishPromoteUpload(directory: 'uploads', tenantId: null);
    expect($globalExplicitDirPath)->toMatch('#^uploads/[0-9a-f-]{36}\.png$#')
        ->and($globalExplicitDirPath)->not->toContain('t_')
        ->and(Storage::disk('local')->exists($globalExplicitDirPath))->toBeTrue();

    // Whitespace-only tenant IDs normalize to single-tenant mode.
    $store = app(TempUploadStore::class);
    $stored = $store->store(
        file: UploadedFile::fake()->createWithContent('badge.png', w4fPolishMakePng()),
        ownerKey: 'user:1',
        formId: 'w4f-post-v04-polish-form',
        fieldPath: 'avatar',
        acceptedTypes: ['image/png'],
        tenantId: null,
    );
    $transactions = app(FormTransactionManager::class);
    $blankTenantPath = $transactions->run(static fn (): string => $store->promote(
        token: $stored['token'],
        ownerKey: 'user:1',
        formId: 'w4f-post-v04-polish-form',
        fieldPath: 'avatar',
        disk: 'local',
        directory: 'uploads',
        transactions: $transactions,
        tenantId: '   ',
    ));
    expect($blankTenantPath)->toMatch('#^uploads/[0-9a-f-]{36}\.png$#')
        ->and($blankTenantPath)->not->toContain('t_');
});

it('appends TenantContext::pathSegment() in DefaultStorageMediaAdapter::store() without double-appending and leaves non-tenant paths unchanged', function (): void {
    $adapter = new DefaultStorageMediaAdapter(defaultDisk: 'local', defaultDirectory: 'uploads');
    $png = w4fPolishMakePng();
    $tempPath = 'form-builder/tmp/media-source.png';
    Storage::disk('local')->put($tempPath, $png);

    $makeMeta = static fn (?string $tenantId, ?string $targetDirectory = null): MediaUploadMeta => new MediaUploadMeta(
        token: 'tmp_'.Str::uuid()->toString(),
        ownerKey: 'user:1',
        formId: 'w4f-post-v04-polish-form',
        fieldPath: 'avatar',
        originalName: 'badge.png',
        mime: 'image/png',
        size: strlen($png),
        tempDisk: 'local',
        tempPath: $tempPath,
        targetDisk: 'local',
        targetDirectory: $targetDirectory,
        tenantId: $tenantId,
    );

    $alphaSegment = TenantContext::pathSegment('tenant-alpha');
    expect($alphaSegment)->toBeString()->toStartWith('t_');

    // Default directory with tenant appends segment once.
    $defaultTenantRef = $adapter->store('', $makeMeta('tenant-alpha', null));
    expect($defaultTenantRef->path)->toMatch('#^uploads/'.preg_quote($alphaSegment, '#').'/[0-9a-f-]{36}\.png$#')
        ->and(Storage::disk('local')->exists($defaultTenantRef->path))->toBeTrue();

    // Custom directory with tenant appends segment once.
    $customTenantRef = $adapter->store('', $makeMeta('tenant-alpha', 'media/docs'));
    expect($customTenantRef->path)->toMatch('#^media/docs/'.preg_quote($alphaSegment, '#').'/[0-9a-f-]{36}\.png$#')
        ->and(Storage::disk('local')->exists($customTenantRef->path))->toBeTrue();

    // Pre-prefixed directories must not double-append.
    $alreadyExactRef = $adapter->store('', $makeMeta('tenant-alpha', "uploads/{$alphaSegment}"));
    expect($alreadyExactRef->path)->toMatch('#^uploads/'.preg_quote($alphaSegment, '#').'/[0-9a-f-]{36}\.png$#')
        ->and(substr_count($alreadyExactRef->path, $alphaSegment))->toBe(1);

    $alreadyNestedRef = $adapter->store('', $makeMeta('tenant-alpha', "media/{$alphaSegment}/docs"));
    expect($alreadyNestedRef->path)->toMatch('#^media/'.preg_quote($alphaSegment, '#').'/docs/[0-9a-f-]{36}\.png$#')
        ->and(substr_count($alreadyNestedRef->path, $alphaSegment))->toBe(1);

    // Non-tenant (null) and blank tenant values keep paths unchanged.
    $globalDefaultRef = $adapter->store('', $makeMeta(null, null));
    expect($globalDefaultRef->path)->toMatch('#^uploads/[0-9a-f-]{36}\.png$#')
        ->and($globalDefaultRef->path)->not->toContain('t_')
        ->and(Storage::disk('local')->exists($globalDefaultRef->path))->toBeTrue();

    $globalCustomRef = $adapter->store('', $makeMeta(null, 'media/docs'));
    expect($globalCustomRef->path)->toMatch('#^media/docs/[0-9a-f-]{36}\.png$#')
        ->and($globalCustomRef->path)->not->toContain('t_');

    $blankTenantRef = $adapter->store('', $makeMeta('   ', 'uploads'));
    expect($blankTenantRef->path)->toMatch('#^uploads/[0-9a-f-]{36}\.png$#')
        ->and($blankTenantRef->path)->not->toContain('t_');

    // Directory traversal protection remains intact.
    expect(static fn () => $adapter->store('', $makeMeta('tenant-alpha', 'uploads/../escape')))
        ->toThrow(InvalidArgumentException::class);
});

it('accepts promoted tenant-prefixed paths for the matching tenant and rejects cross-tenant access in DocumentGenerator::buildData()', function (): void {
    $alphaPromotedPath = w4fPolishPromoteUpload(directory: 'uploads', tenantId: 'tenant-alpha');
    $betaSegment = TenantContext::pathSegment('tenant-beta');
    expect($betaSegment)->toBeString();

    $adapter = new DefaultStorageMediaAdapter(defaultDisk: 'local', defaultDirectory: 'uploads');
    $png = w4fPolishMakePng();
    $tempPath = 'form-builder/tmp/doc-media.png';
    Storage::disk('local')->put($tempPath, $png);
    $alphaMediaRef = $adapter->store('', new MediaUploadMeta(
        token: 'tmp_'.Str::uuid()->toString(),
        ownerKey: 'user:1',
        formId: 'w4f-post-v04-polish-form',
        fieldPath: 'avatar',
        originalName: 'media-badge.png',
        mime: 'image/png',
        size: strlen($png),
        tempDisk: 'local',
        tempPath: $tempPath,
        targetDisk: 'local',
        targetDirectory: 'uploads',
        tenantId: 'tenant-alpha',
    ));

    $globalPromotedPath = w4fPolishPromoteUpload(directory: 'uploads', tenantId: null);

    $form = W4FPostV04PolishForm::make();
    $generator = app(DocumentGenerator::class);
    $template = DocumentTemplate::make('badge')
        ->docx('badges/base.docx')
        ->image('photo', 'avatar', 120, 120);

    // Matching tenant succeeds with both TempUploadStore::promote() and DefaultStorageMediaAdapter::store() paths.
    $matchingUploadData = $generator->buildData(
        $form,
        w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaPromotedPath]], tenantId: 'tenant-alpha'),
        $template,
    );
    expect($matchingUploadData->toDriverArray()['images']['photo'])->toBe([
        'disk' => 'local',
        'path' => $alphaPromotedPath,
        'width' => 120,
        'height' => 120,
    ]);

    $matchingMediaData = $generator->buildData(
        $form,
        w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaMediaRef->path]], tenantId: 'tenant-alpha'),
        $template,
    );
    expect($matchingMediaData->toDriverArray()['images']['photo'])->toBe([
        'disk' => 'local',
        'path' => $alphaMediaRef->path,
        'width' => 120,
        'height' => 120,
    ]);

    // Single-tenant submission accepts non-tenant path.
    $globalData = $generator->buildData(
        $form,
        w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $globalPromotedPath]], tenantId: null),
        $template,
    );
    expect($globalData->toDriverArray()['images']['photo'])->toBe([
        'disk' => 'local',
        'path' => $globalPromotedPath,
        'width' => 120,
        'height' => 120,
    ]);

    // Cross-tenant access (tenant-beta referencing tenant-alpha path) is rejected.
    $crossTenantSubmission = w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaPromotedPath]], tenantId: 'tenant-beta');
    expect(static fn () => $generator->buildData($form, $crossTenantSubmission, $template))
        ->toThrow(InvalidArgumentException::class);

    // Cross-tenant access using media adapter path is rejected.
    $crossTenantMediaSubmission = w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaMediaRef->path]], tenantId: 'tenant-beta');
    expect(static fn () => $generator->buildData($form, $crossTenantMediaSubmission, $template))
        ->toThrow(InvalidArgumentException::class);

    // Non-tenant submission referencing a tenant-prefixed path is rejected.
    $globalReferencingTenant = w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaPromotedPath]], tenantId: null);
    expect(static fn () => $generator->buildData($form, $globalReferencingTenant, $template))
        ->toThrow(InvalidArgumentException::class);

    // Tenant submission referencing a non-tenant path is rejected.
    $tenantReferencingGlobal = w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $globalPromotedPath]], tenantId: 'tenant-alpha');
    expect(static fn () => $generator->buildData($form, $tenantReferencingGlobal, $template))
        ->toThrow(InvalidArgumentException::class);

    // Mixed tenant segments inside one path are rejected.
    $mixedPath = str_replace('/'.basename($alphaPromotedPath), '/'.$betaSegment.'/'.basename($alphaPromotedPath), $alphaPromotedPath);
    $mixedSubmission = w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $mixedPath]], tenantId: 'tenant-alpha');
    expect(static fn () => $generator->buildData($form, $mixedSubmission, $template))
        ->toThrow(InvalidArgumentException::class);
});

it('generates temporary URLs for matching promoted tenant-prefixed paths and suppresses cross-tenant URLs in SubmissionExporter', function (): void {
    $requestedPaths = [];
    Storage::disk('local')->buildTemporaryUrlsUsing(
        function (string $path, DateTimeInterface $expiration, array $options = []) use (&$requestedPaths): string {
            $requestedPaths[] = $path;

            return "https://files.test/{$path}?expires={$expiration->getTimestamp()}";
        },
    );

    $alphaPromotedPath = w4fPolishPromoteUpload(directory: 'uploads', tenantId: 'tenant-alpha');
    $globalPromotedPath = w4fPolishPromoteUpload(directory: 'uploads', tenantId: null);

    $adapter = new DefaultStorageMediaAdapter(defaultDisk: 'local', defaultDirectory: 'uploads');
    $png = w4fPolishMakePng();
    $tempPath = 'form-builder/tmp/export-media.png';
    Storage::disk('local')->put($tempPath, $png);
    $alphaMediaRef = $adapter->store('', new MediaUploadMeta(
        token: 'tmp_'.Str::uuid()->toString(),
        ownerKey: 'user:1',
        formId: 'w4f-post-v04-polish-form',
        fieldPath: 'avatar',
        originalName: 'media.png',
        mime: 'image/png',
        size: strlen($png),
        tempDisk: 'local',
        tempPath: $tempPath,
        targetDisk: 'local',
        targetDirectory: 'uploads',
        tenantId: 'tenant-alpha',
    ));

    $exporter = app(SubmissionExporter::class);
    $columns = [['key' => 'avatar', 'label' => 'Avatar']];
    $baseRequest = [
        'format' => 'csv',
        'disk' => 'local',
        'includeFileUrls' => true,
        'meta' => ['fieldDisks' => ['avatar' => 'local']],
    ];

    // Matching tenant receives signed URL for TempUploadStore::promote() path.
    $exporter->export(
        request: [...$baseRequest, 'path' => 'exports/alpha-match.csv'],
        rows: [w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaPromotedPath, 'name' => 'badge.png']], tenantId: 'tenant-alpha')],
        columns: $columns,
    );
    expect(w4fPolishReadExportedAvatarCell('exports/alpha-match.csv'))
        ->toStartWith("badge.png (https://files.test/{$alphaPromotedPath}?expires=");

    // Matching tenant receives signed URL for DefaultStorageMediaAdapter::store() path.
    $exporter->export(
        request: [...$baseRequest, 'path' => 'exports/alpha-media-match.csv'],
        rows: [w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaMediaRef->path, 'name' => 'media.png']], tenantId: 'tenant-alpha')],
        columns: $columns,
    );
    expect(w4fPolishReadExportedAvatarCell('exports/alpha-media-match.csv'))
        ->toStartWith("media.png (https://files.test/{$alphaMediaRef->path}?expires=");

    // Non-tenant receives signed URL for non-tenant path.
    $exporter->export(
        request: [...$baseRequest, 'path' => 'exports/global-match.csv'],
        rows: [w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $globalPromotedPath, 'name' => 'global.png']], tenantId: null)],
        columns: $columns,
    );
    expect(w4fPolishReadExportedAvatarCell('exports/global-match.csv'))
        ->toStartWith("global.png (https://files.test/{$globalPromotedPath}?expires=");

    $requestedPaths = [];

    // Cross-tenant submission (tenant-beta referencing tenant-alpha path) suppresses URL and never invokes temporaryUrl().
    $exporter->export(
        request: [...$baseRequest, 'path' => 'exports/cross-tenant.csv'],
        rows: [w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaPromotedPath, 'name' => 'badge.png']], tenantId: 'tenant-beta')],
        columns: $columns,
    );
    expect(w4fPolishReadExportedAvatarCell('exports/cross-tenant.csv'))->toBe('badge.png')
        ->and($requestedPaths)->toBe([]);

    // Non-tenant submission referencing tenant-prefixed path suppresses URL and never invokes temporaryUrl().
    $exporter->export(
        request: [...$baseRequest, 'path' => 'exports/global-cross-tenant.csv'],
        rows: [w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaMediaRef->path, 'name' => 'media.png']], tenantId: null)],
        columns: $columns,
    );
    expect(w4fPolishReadExportedAvatarCell('exports/global-cross-tenant.csv'))->toBe('media.png')
        ->and($requestedPaths)->toBe([]);

    // Tenant submission referencing non-tenant path suppresses URL and never invokes temporaryUrl().
    $exporter->export(
        request: [...$baseRequest, 'path' => 'exports/tenant-referencing-global.csv'],
        rows: [w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $globalPromotedPath, 'name' => 'global.png']], tenantId: 'tenant-alpha')],
        columns: $columns,
    );
    expect(w4fPolishReadExportedAvatarCell('exports/tenant-referencing-global.csv'))->toBe('global.png')
        ->and($requestedPaths)->toBe([]);

    // Mixed tenant segments inside one path suppress URL and never invoke temporaryUrl().
    $betaSegment = TenantContext::pathSegment('tenant-beta');
    expect($betaSegment)->toBeString();
    $mixedPath = str_replace('/'.basename($alphaPromotedPath), '/'.$betaSegment.'/'.basename($alphaPromotedPath), $alphaPromotedPath);
    $exporter->export(
        request: [...$baseRequest, 'path' => 'exports/mixed-tenant-segments.csv'],
        rows: [w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $mixedPath, 'name' => 'mixed.png']], tenantId: 'tenant-alpha')],
        columns: $columns,
    );
    expect(w4fPolishReadExportedAvatarCell('exports/mixed-tenant-segments.csv'))->toBe('mixed.png')
        ->and($requestedPaths)->toBe([]);
});

it('logs temporaryUrl failures once per export without paths or PII and resets the guard on subsequent exports', function (): void {
    $alphaPathOne = w4fPolishPromoteUpload(directory: 'uploads', tenantId: 'tenant-alpha');
    $alphaPathTwo = w4fPolishPromoteUpload(directory: 'uploads', tenantId: 'tenant-alpha');
    $rows = [
        w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaPathOne, 'name' => 'badge-1.png']], tenantId: 'tenant-alpha'),
        w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaPathTwo, 'name' => 'badge-2.png']], tenantId: 'tenant-alpha'),
    ];

    $exporter = app(SubmissionExporter::class);
    $columns = [['key' => 'avatar', 'label' => 'Avatar']];
    $baseRequest = [
        'format' => 'csv',
        'disk' => 'local',
        'includeFileUrls' => true,
        'meta' => ['fieldDisks' => ['avatar' => 'local']],
    ];

    $attempts = 0;
    Storage::disk('local')->buildTemporaryUrlsUsing(
        function (string $path, DateTimeInterface $expiration, array $options = []) use (&$attempts): string {
            $attempts++;

            throw new LogicException("Unexpected signer failure for {$path} (tenant-alpha, secret@example.com)");
        },
    );

    Log::spy();

    $exporter->export(
        request: [...$baseRequest, 'path' => 'exports/file-url-logic-exception.csv'],
        rows: $rows,
        columns: $columns,
    );

    expect($attempts)->toBe(2)
        ->and(w4fPolishReadExportedAvatarCells('exports/file-url-logic-exception.csv'))
        ->toBe(['badge-1.png', 'badge-2.png']);

    Log::shouldHaveReceived('warning')->once();
    Log::shouldHaveReceived('warning')->once()->withArgs(
        static fn (mixed ...$args): bool => count($args) === 2
            && ($args[0] ?? null) === 'form_builder.export.file_url_generation_failed'
            && ($args[1] ?? null) === ['disk' => 'local', 'exception' => LogicException::class],
    );
    Log::shouldNotHaveReceived('debug');

    // A subsequent export on the same exporter instance must reset the once-per-export failure flag.
    $attempts = 0;
    Storage::disk('local')->buildTemporaryUrlsUsing(
        function (string $path, DateTimeInterface $expiration, array $options = []) use (&$attempts): string {
            $attempts++;

            throw new RuntimeException("Temporary URLs unavailable for {$path} (tenant-alpha, secret@example.com)");
        },
    );

    $exporter->export(
        request: [...$baseRequest, 'path' => 'exports/file-url-runtime-exception.csv'],
        rows: $rows,
        columns: $columns,
    );

    expect($attempts)->toBe(2)
        ->and(w4fPolishReadExportedAvatarCells('exports/file-url-runtime-exception.csv'))
        ->toBe(['badge-1.png', 'badge-2.png']);

    Log::shouldHaveReceived('warning')->once();
    Log::shouldHaveReceived('debug')->once();
    Log::shouldHaveReceived('debug')->once()->withArgs(
        static fn (mixed ...$args): bool => count($args) === 2
            && ($args[0] ?? null) === 'form_builder.export.file_url_generation_unavailable'
            && ($args[1] ?? null) === ['disk' => 'local', 'exception' => RuntimeException::class],
    );
});

it('logs RuntimeException subclasses at warning without paths or PII when temporaryUrl fails during export', function (): void {
    $alphaPathOne = w4fPolishPromoteUpload(directory: 'uploads', tenantId: 'tenant-alpha');
    $alphaPathTwo = w4fPolishPromoteUpload(directory: 'uploads', tenantId: 'tenant-alpha');
    $rows = [
        w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaPathOne, 'name' => 'badge-1.png']], tenantId: 'tenant-alpha'),
        w4fPolishSubmission(['avatar' => ['disk' => 'local', 'path' => $alphaPathTwo, 'name' => 'badge-2.png']], tenantId: 'tenant-alpha'),
    ];

    $exporter = app(SubmissionExporter::class);
    $columns = [['key' => 'avatar', 'label' => 'Avatar']];
    $request = [
        'format' => 'csv',
        'disk' => 'local',
        'path' => 'exports/file-url-runtime-subclass.csv',
        'includeFileUrls' => true,
        'meta' => ['fieldDisks' => ['avatar' => 'local']],
    ];

    $attempts = 0;
    Storage::disk('local')->buildTemporaryUrlsUsing(
        function (string $path, DateTimeInterface $expiration, array $options = []) use (&$attempts): string {
            $attempts++;

            throw new UnexpectedValueException("Unexpected signer response for {$path} (tenant-alpha, secret@example.com)");
        },
    );

    Log::spy();

    $exporter->export(
        request: $request,
        rows: $rows,
        columns: $columns,
    );

    expect($attempts)->toBe(2)
        ->and(w4fPolishReadExportedAvatarCells('exports/file-url-runtime-subclass.csv'))
        ->toBe(['badge-1.png', 'badge-2.png']);

    Log::shouldHaveReceived('warning')->once();
    Log::shouldHaveReceived('warning')->once()->withArgs(
        static fn (mixed ...$args): bool => count($args) === 2
            && ($args[0] ?? null) === 'form_builder.export.file_url_generation_failed'
            && ($args[1] ?? null) === ['disk' => 'local', 'exception' => UnexpectedValueException::class],
    );
    Log::shouldNotHaveReceived('debug');
});

it('rejects path traversal and null bytes in TempUploadStore::promote() and normalizes slash-only directories to uploads', function (): void {
    $alphaSegment = TenantContext::pathSegment('tenant-alpha');
    expect($alphaSegment)->toBeString()->toStartWith('t_');
    if (! is_string($alphaSegment)) {
        throw new RuntimeException('Expected tenant path segment for tenant-alpha.');
    }

    $rejectedDirectories = [
        'uploads/../other',
        'uploads/'.$alphaSegment.'/../../other',
        "uploads/\0bad",
        'uploads\\..\\other',
    ];

    foreach ($rejectedDirectories as $directory) {
        expect(static fn () => w4fPolishPromoteUpload(directory: $directory, tenantId: 'tenant-alpha'))
            ->toThrow(InvalidArgumentException::class);
    }

    foreach (['uploads/../other', "uploads/\0bad", 'uploads\\..\\other'] as $directory) {
        expect(static fn () => w4fPolishPromoteUpload(directory: $directory, tenantId: null))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(Storage::disk('local')->allFiles('uploads'))->toBe([])
        ->and(Storage::disk('local')->allFiles('other'))->toBe([]);

    // Slash-only directories must normalize to uploads[/t_<hash>]/<uuid>.png rather than form-builder/tmp/...
    foreach (['/', '///'] as $slashDir) {
        $globalPath = w4fPolishPromoteUpload(directory: $slashDir, tenantId: null);
        expect($globalPath)->toMatch('#^uploads/[0-9a-f-]{36}\.png$#')
            ->and($globalPath)->not->toStartWith('form-builder/tmp/')
            ->and($globalPath)->not->toContain('t_')
            ->and(Storage::disk('local')->exists($globalPath))->toBeTrue();

        $tenantPath = w4fPolishPromoteUpload(directory: $slashDir, tenantId: 'tenant-alpha');
        expect($tenantPath)->toMatch('#^uploads/'.preg_quote($alphaSegment, '#').'/[0-9a-f-]{36}\.png$#')
            ->and($tenantPath)->not->toStartWith('form-builder/tmp/')
            ->and(Storage::disk('local')->exists($tenantPath))->toBeTrue();
    }
});

it('aborts ProcessDeferredSubmissionJob when the linked form_submissions row is cancelled with null idempotency_key via deferred payload undo-send fallback', function (): void {
    Log::spy();
    W4FPolishUndoFallbackForm::$handleCalls = 0;

    $store = app(DeferredSubmissionStore::class);
    $created = $store->createOrFind(
        tenantId: null,
        formKey: 'w4f-post-v04-polish-undo-form',
        formClass: W4FPolishUndoFallbackForm::class,
        formVersion: 1,
        ownerKey: 'user:1',
        actorType: null,
        actorId: null,
        subjectType: null,
        subjectId: null,
        actionName: null,
        idempotencyKey: 'idem-undo-fallback-001',
        status: 'queued',
        queueConnection: null,
        queueName: null,
        scheduledFor: null,
        maxAttempts: 2,
        envelope: [
            'validated' => ['title' => 'Cancelled send'],
            'persistable' => ['title' => 'Cancelled send'],
            'undoSend' => true,
            'undoSendSeconds' => 10,
        ],
    );

    $deferredId = DeferredSubmissionStore::stringProperty($created['row'], 'id');
    expect($deferredId)->toBeString()->not->toBe('');
    if (! is_string($deferredId) || $deferredId === '') {
        throw new RuntimeException('Expected deferred submission ID.');
    }

    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4PL-UNDO1',
        'form_key' => 'w4f-post-v04-polish-undo-form',
        'form_class' => W4FPolishUndoFallbackForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('b', 64),
        'status' => 'submitted',
        'processing_status' => 'cancelled',
        'payload' => null,
        'idempotency_key' => null,
        'meta' => ['deferred_submission_id' => $deferredId],
        'submitted_at' => CarbonImmutable::parse('2026-12-23 12:00:00 UTC'),
    ]);

    (new ProcessDeferredSubmissionJob($deferredId, null))->handle();

    expect(W4FPolishUndoFallbackForm::$handleCalls)->toBe(0);

    $freshDeferred = DB::table('form_deferred_submissions')->where('id', $deferredId)->first();
    expect($freshDeferred)->not->toBeNull()
        ->and($freshDeferred?->status)->toBe('processing')
        ->and($freshDeferred?->completed_at)->toBeNull()
        ->and($freshDeferred?->failed_at)->toBeNull()
        ->and($freshDeferred?->error_message)->toBeNull();

    $freshSubmission = DB::table('form_submissions')->where('id', $submission->id)->first();
    expect($freshSubmission)->not->toBeNull()
        ->and($freshSubmission?->processing_status)->toBe('cancelled')
        ->and($freshSubmission?->idempotency_key)->toBeNull();

    Log::shouldHaveReceived('warning')->withArgs(static function (string $message, array $context) use ($deferredId): bool {
        return $message === 'Deferred submission aborted because linked form submission was cancelled.'
            && ($context['submission_id'] ?? null) === $deferredId
            && ($context['reason_code'] ?? null) === 'cancelled';
    });
});
