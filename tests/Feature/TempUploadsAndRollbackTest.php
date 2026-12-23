<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Persistence\TempUploadStore;
use Eidos\Forms\Tests\Fixtures\Forms\UploadForm;
use Eidos\Forms\Tests\Fixtures\Models\TestUser;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Storage;

function uploadRequestFor(TestUser $user): Request
{
    $request = Request::create('/upload-form', 'GET');
    $session = new Store('test', new ArraySessionHandler(120), 'sess_up_'.$user->id);
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): TestUser => $user);

    return $request;
}

/**
 * Build a minimal valid PNG binary with exact dimensions so both `finfo` and `getimagesize` pass without requiring GD.
 */
function makeMinimalPng(int $width, int $height): string
{
    $sig = "\x89PNG\r\n\x1a\n";
    $ihdrData = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $ihdr = pack('N', strlen($ihdrData)).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));
    $rawScanline = str_repeat("\x00".str_repeat("\xff\x00\x00", $width), $height);
    $idatData = function_exists('gzcompress') ? (string) gzcompress($rawScanline) : '';
    $idat = pack('N', strlen($idatData)).'IDAT'.$idatData.pack('N', crc32('IDAT'.$idatData));
    $iend = pack('N', 0).'IEND'.pack('N', crc32('IEND'));

    return $sig.$ihdr.$idat.$iend;
}

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    UploadForm::$shouldThrowInHandle = false;
    UploadForm::$lastHandledData = null;
});

it('rejects executable extensions (.php, .htaccess, .svg, .svgz) and spoofed MIME types via finfo', function (string $filename, string $content): void {
    $user = TestUser::query()->create(['name' => 'Sec Up', 'email' => uniqid('sec', true).'@test.local']);
    $token = UploadForm::make()->toInertiaProps(uploadRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent($filename, $content),
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['file']]);
})->with([
    'php shell' => ['shell.php', '<?php echo 1;'],
    'htaccess' => ['.htaccess', 'AddType application/x-httpd-php .txt'],
    'svg vector' => ['vector.svg', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>'],
    'svgz compressed' => ['icon.svgz', "\x1f\x8b\x08\x00"],
    'spoofed php renamed to pdf' => ['invoice.pdf', '<?php echo "not a pdf"; ?>'],
]);

it('rejects unauthorized upload fields with 403 forbidden_upload_field', function (): void {
    $user = TestUser::query()->create(['name' => 'Unauth Up', 'email' => 'unauth-up@test.local']);
    $token = UploadForm::make()->toInertiaProps(uploadRequestFor($user))['contextToken'];

    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'forbidden_doc',
            'file' => UploadedFile::fake()->createWithContent('doc.txt', 'hello'),
        ])
        ->assertForbidden()
        ->assertJsonPath('error', 'forbidden_upload_field');
});

it('validates ImageUpload minDimensions and stores valid PNG dimensions accurately', function (): void {
    $user = TestUser::query()->create(['name' => 'Img Up', 'email' => 'img-up@test.local']);
    $token = UploadForm::make()->toInertiaProps(uploadRequestFor($user))['contextToken'];

    // Too small (100x50 < 200x100)
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'banner',
            'file' => UploadedFile::fake()->createWithContent('small.png', makeMinimalPng(100, 50)),
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['file']]);

    // Valid (240x120 >= 200x100)
    $ok = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'banner',
            'file' => UploadedFile::fake()->createWithContent('ok.png', makeMinimalPng(240, 120)),
        ])
        ->assertCreated()
        ->assertJsonPath('width', 240)
        ->assertJsonPath('height', 120);

    $previewUrl = (string) $ok->json('previewUrl');
    expect($previewUrl)->not->toBe('');

    // Signed preview serves raster image inline with nosniff.
    $this->get($previewUrl)
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Disposition', 'inline; filename="ok.png"');

    // Unsigned preview URL is rejected (403).
    $unsigned = strtok($previewUrl, '?');
    $this->get((string) $unsigned)->assertForbidden();
});

it('forces attachment, nosniff, CSP sandbox, and Referrer-Policy no-referrer for non-image previews and supports DELETE', function (): void {
    $user = TestUser::query()->create(['name' => 'Doc Up', 'email' => 'doc-up@test.local']);
    $other = TestUser::query()->create(['name' => 'Other Up', 'email' => 'other-up@test.local']);

    $userToken = UploadForm::make()->toInertiaProps(uploadRequestFor($user))['contextToken'];
    $otherToken = UploadForm::make()->toInertiaProps(uploadRequestFor($other))['contextToken'];

    $resp = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $userToken)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('notes.txt', 'Plain text document body'),
        ])
        ->assertCreated();

    $uploadToken = (string) $resp->json('token');
    $previewUrl = (string) $resp->json('previewUrl');

    $this->get($previewUrl)
        ->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="notes.txt"')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; img-src 'self'; media-src 'self'; sandbox")
        ->assertHeader('Referrer-Policy', 'no-referrer');

    // Other user cannot delete someone else's upload (404).
    $this->actingAs($other)
        ->withHeader('X-Form-Context-Token', $otherToken)
        ->deleteJson("/_form-builder/upload-form/uploads/temp/{$uploadToken}")
        ->assertNotFound();

    // Owner deletes upload cleanly (204) and files disappear from temp disk.
    $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $userToken)
        ->deleteJson("/_form-builder/upload-form/uploads/temp/{$uploadToken}")
        ->assertNoContent();

    expect(Storage::disk('local')->files('form-builder/tmp'))->toBe([]);
});

it('rolls back promoted permanent file when DB transaction throws while keeping temp file intact for retry', function (): void {
    $user = TestUser::query()->create(['name' => 'Rollback Up', 'email' => 'rb-up@test.local']);
    $token = UploadForm::make()->toInertiaProps(uploadRequestFor($user))['contextToken'];

    $uploaded = $this->actingAs($user)
        ->withHeader('X-Form-Context-Token', $token)
        ->postJson('/_form-builder/upload-form/uploads/temp', [
            'field' => 'document',
            'file' => UploadedFile::fake()->createWithContent('report.txt', 'Quarterly numbers'),
        ])
        ->assertCreated();

    $tempToken = (string) $uploaded->json('token');
    expect(Storage::disk('local')->files('form-builder/tmp'))->toHaveCount(2); // file + .meta.json

    // First submit throws inside handle() -> permanent file MUST be rolled back, temp pair MUST stay intact!
    UploadForm::$shouldThrowInHandle = true;
    $failingReq = Request::create('/upload-form', 'POST', [
        'title' => 'Q4 Report',
        'document' => $tempToken,
    ]);
    $failingReq->headers->set('X-Form-Context-Token', $token);
    $failingReq->setUserResolver(static fn (): TestUser => $user);

    expect(static fn () => UploadForm::make()->submit($failingReq))
        ->toThrow(RuntimeException::class, 'Simulated DB failure after file promotion.');

    expect(Storage::disk('public')->files('permanent/docs'))->toBe([]);
    expect(Storage::disk('local')->files('form-builder/tmp'))->toHaveCount(2);

    // Retry succeeds using the preserved temp token -> permanent file committed, temp pair cleaned up!
    UploadForm::$shouldThrowInHandle = false;
    $retryReq = Request::create('/upload-form', 'POST', [
        'title' => 'Q4 Report',
        'document' => $tempToken,
    ]);
    $retryReq->headers->set('X-Form-Context-Token', $token);
    $retryReq->setUserResolver(static fn (): TestUser => $user);

    $result = UploadForm::make()->submit($retryReq);
    expect($result['document'])->toStartWith('permanent/docs/');
    expect(Storage::disk('public')->exists($result['document']))->toBeTrue();
    expect(Storage::disk('local')->files('form-builder/tmp'))->toBe([]);
});

it('defaults signed preview URL TTL to 30 minutes when preview_ttl_minutes config key is absent', function (): void {
    $now = CarbonImmutable::parse('2026-12-20 12:00:00', 'UTC');
    $this->travelTo($now);

    config()->set('form-builder.uploads', array_diff_key((array) config('form-builder.uploads'), ['preview_ttl_minutes' => true]));

    $stored = app(TempUploadStore::class)->store(
        file: UploadedFile::fake()->createWithContent('ttl-check.txt', 'TTL body'),
        ownerKey: 'user:1',
        formId: 'upload-form',
        fieldPath: 'document',
        acceptedTypes: ['text/plain'],
    );

    expect($stored['previewUrl'])->not->toBeNull();
    $query = [];
    parse_str((string) parse_url((string) $stored['previewUrl'], PHP_URL_QUERY), $query);

    expect(isset($query['expires']))->toBeTrue();
    expect((int) $query['expires'])->toBe($now->addMinutes(30)->getTimestamp());
});
