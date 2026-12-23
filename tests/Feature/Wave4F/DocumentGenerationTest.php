<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Documents\DocumentGenerator;
use Eidos\Forms\Documents\DocumentTemplate;
use Eidos\Forms\Documents\DocumentValue;
use Eidos\Forms\Drivers\DocumentTemplate\DocumentTemplateManager;
use Eidos\Forms\Drivers\DocumentTemplate\DocxDriver;
use Eidos\Forms\Drivers\DocumentTemplate\FakeDocumentTemplateDriver;
use Eidos\Forms\Events\Documents\DocumentGenerated;
use Eidos\Forms\Events\Documents\DocumentGenerationFailed;
use Eidos\Forms\Events\Documents\DocumentGenerationStarted;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Models\FormGeneratedDocument;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\Redactor;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class W4FDocumentForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-doc-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__w4f-doc-form', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full Name'),
            TextInput::make('ssn')->label('SSN')->sensitive(),
            TextInput::make('secret_pin')->label('PIN')->redacted(),
            TextInput::make('tax_id')->label('Tax ID')->encrypted(),
            TextInput::make('avatar')->label('Avatar'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

beforeEach(function (): void {
    if (! Schema::hasTable('form_generated_documents')) {
        $migration = require __DIR__.'/../../../database/migrations/create_form_generated_documents_table.php.stub';
        $migration->up();
    }

    config()->set('form-builder.documents.enabled', true);
    Storage::fake('local');
});

/**
 * @param  array<string, mixed>  $payload
 */
function w4fDocumentSubmission(array $payload, ?string $tenantId = null): FormSubmission
{
    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => $tenantId,
        'reference' => 'W4DC-'.strtoupper(Str::random(6)),
        'form_key' => 'w4f-doc-form',
        'form_class' => W4FDocumentForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('f', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'payload' => $payload,
        'submitted_at' => CarbonImmutable::parse('2026-12-21 10:00:00 UTC'),
    ]);

    return $submission;
}

/**
 * @param  array<string, string>  $entries
 */
function w4fWriteZip(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'w4f_docx_');
    expect($path)->not->toBeFalse();

    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::OVERWRITE | ZipArchive::CREATE))->toBeTrue();
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();

    return $path;
}

it('rejects traversal paths, absolute paths, stream wrappers, and macro-enabled extensions', function (string $badPath): void {
    expect(static fn () => DocumentTemplate::assertSafeTemplatePath($badPath))
        ->toThrow(InvalidArgumentException::class);
})->with([
    '../secret.docx',
    'nested/../../secret.docx',
    '/etc/passwd.docx',
    'C:/Windows/win.docx',
    'phar://archive.phar/template.docx',
    'https://evil.example/template.docx',
    "bad\0.docx",
    'contract.docm',
    'contract.dotm',
    'sheet.xlsm',
]);

it('redacts sensitive, redacted, and encrypted fields unless explicitly opted in with DocumentValue::sensitive()', function (): void {
    $submission = w4fDocumentSubmission([
        'full_name' => 'Jane Doe',
        'ssn' => '123-45-6789',
        'secret_pin' => '9876',
        'tax_id' => 'TAX-555111',
    ]);

    $template = DocumentTemplate::make('agreement')
        ->docx('agreements/base.docx')
        ->map([
            'full_name' => 'full_name',
            'ssn_default' => 'ssn',
            'ssn_path' => DocumentValue::path('ssn'),
            'ssn_explicit' => DocumentValue::sensitive('ssn'),
            'pin_default' => 'secret_pin',
            'tax_default' => 'tax_id',
        ]);

    $data = app(DocumentGenerator::class)->buildData(W4FDocumentForm::make(), $submission, $template);
    $scalars = $data->toDriverArray()['scalars'];

    expect($scalars['full_name'])->toBe('Jane Doe')
        ->and($scalars['ssn_default'])->toBe(Redactor::MASK)
        ->and($scalars['ssn_path'])->toBe(Redactor::MASK)
        ->and($scalars['ssn_explicit'])->toBe('123-45-6789')
        ->and($scalars['pin_default'])->toBe(Redactor::MASK)
        ->and($scalars['tax_default'])->toBe(Redactor::MASK);
});

it('rejects remote image URIs and invalid tenant path segments', function (): void {
    $generator = app(DocumentGenerator::class);
    $submission = w4fDocumentSubmission(['avatar' => 'https://attacker.example/ssrf.png']);

    $imageTemplate = DocumentTemplate::make('badge')
        ->docx('badges/base.docx')
        ->image('photo', 'avatar', 120, 120);

    expect(static fn () => $generator->buildData(W4FDocumentForm::make(), $submission, $imageTemplate))
        ->toThrow(InvalidArgumentException::class);

    expect(static fn () => $generator->canonicalTenantSegment('../escape'))
        ->toThrow(InvalidArgumentException::class);
    expect(static fn () => $generator->canonicalTenantSegment('_internal'))
        ->toThrow(InvalidArgumentException::class);
    expect($generator->canonicalTenantSegment('acme-corp'))->toBe('acme-corp');
    expect($generator->canonicalTenantSegment(null))->toBe('global');
});

it('generates and persists private artifacts and rejects unmapped placeholders in strict mode', function (): void {
    Event::fake([DocumentGenerationStarted::class, DocumentGenerated::class, DocumentGenerationFailed::class]);

    $submission = w4fDocumentSubmission(['full_name' => 'John Smith']);
    $template = DocumentTemplate::make('summary')
        ->docx('summary.docx')
        ->output('docx')
        ->map(['full_name' => 'full_name']);

    $generator = app(DocumentGenerator::class);
    $generator->fake(true);

    $generated = $generator->generateSynchronously(W4FDocumentForm::make(), $submission, $template);

    expect($generated->status)->toBe(FormGeneratedDocument::STATUS_COMPLETED)
        ->and($generated->path)->not->toBeNull()
        ->and($generated->sha256)->toBeString()->toHaveLength(64)
        ->and($generated->size_bytes)->toBeGreaterThan(0)
        ->and(Storage::disk('local')->exists((string) $generated->path))->toBeTrue();

    Event::assertDispatched(DocumentGenerationStarted::class, 1);
    Event::assertDispatched(DocumentGenerated::class, 1);

    // Strict placeholder enforcement rejects unmapped placeholders and marks ledger row failed.
    config()->set('form-builder.documents.driver_map.docx', 'fake');
    config()->set('form-builder.documents.strict_placeholders', true);
    $generator->fake(false);

    $fakeDriver = app(DocumentTemplateManager::class)->driver('fake');
    expect($fakeDriver)->toBeInstanceOf(FakeDocumentTemplateDriver::class);
    $fakeDriver->fakeFields('summary', ['full_name', 'unmapped_secret']);

    try {
        $generator->generateSynchronously(W4FDocumentForm::make(), $submission, $template);
        $this->fail('Expected FormBuilderException for unmapped placeholders.');
    } catch (FormBuilderException $exception) {
        expect($exception->errorCode)->toBe('unmapped_document_placeholders')
            ->and($exception->statusCode)->toBe(422)
            ->and($exception->details)->toMatchArray(['missing' => ['unmapped_secret']]);
    }

    $failed = FormGeneratedDocument::query()->orderByDesc('revision')->firstOrFail();
    expect($failed->status)->toBe(FormGeneratedDocument::STATUS_FAILED)
        ->and($failed->error)->toContain('unmapped_secret');
    Event::assertDispatched(DocumentGenerationFailed::class, 1);
});

it('rejects macro-enabled .docm templates and unsafe DOCX archives in DocxDriver', function (): void {
    $driver = new DocxDriver;

    expect($driver->supports(['key' => 't', 'sourceType' => 'docx', 'disk' => 'local', 'path' => 'form.docm']))->toBeFalse();
    expect($driver->supports(['key' => 't', 'sourceType' => 'docx', 'disk' => 'local', 'path' => 'form.dotm']))->toBeFalse();
    expect($driver->supports(['key' => 't', 'sourceType' => 'docx', 'disk' => 'local', 'path' => 'form.docx']))->toBeTrue();

    // Non-ZIP file rejected.
    $plain = tempnam(sys_get_temp_dir(), 'w4f_plain_');
    file_put_contents($plain, 'not a zip');

    try {
        expect(static fn () => $driver->assertSafeDocxArchive($plain))
            ->toThrow(FormBuilderException::class);
    } finally {
        @unlink($plain);
    }

    // Macro payload rejected.
    $macroZip = w4fWriteZip([
        'word/document.xml' => '<w:document/>',
        'word/vbaProject.bin' => 'macro',
    ]);
    try {
        expect(static fn () => $driver->assertSafeDocxArchive($macroZip))
            ->toThrow(FormBuilderException::class);
    } finally {
        @unlink($macroZip);
    }

    // Zip-Slip path rejected.
    $zipSlip = w4fWriteZip([
        '../evil.xml' => '<evil/>',
    ]);
    try {
        expect(static fn () => $driver->assertSafeDocxArchive($zipSlip))
            ->toThrow(FormBuilderException::class);
    } finally {
        @unlink($zipSlip);
    }

    // XXE DOCTYPE rejected.
    $xxe = w4fWriteZip([
        'word/document.xml' => '<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><w:document/>',
    ]);
    try {
        expect(static fn () => $driver->assertSafeDocxArchive($xxe))
            ->toThrow(FormBuilderException::class);
    } finally {
        @unlink($xxe);
    }

    // External relationship rejected.
    $extRel = w4fWriteZip([
        'word/_rels/document.xml.rels' => '<Relationships><Relationship Target="https://evil.example" TargetMode="External"/></Relationships>',
    ]);
    try {
        expect(static fn () => $driver->assertSafeDocxArchive($extRel))
            ->toThrow(FormBuilderException::class);
    } finally {
        @unlink($extRel);
    }

    // Minimal clean DOCX archive passes.
    $clean = w4fWriteZip([
        '[Content_Types].xml' => '<Types/>',
        'word/document.xml' => '<w:document/>',
        'word/_rels/document.xml.rels' => '<Relationships/>',
    ]);
    try {
        $driver->assertSafeDocxArchive($clean);
        expect(true)->toBeTrue();
    } finally {
        @unlink($clean);
    }
});

it('fails closed with documents_disabled when form-builder.documents.enabled is false', function (): void {
    config()->set('form-builder.documents.enabled', false);

    $submission = w4fDocumentSubmission(['full_name' => 'Kill Switch']);
    $template = DocumentTemplate::make('disabled-summary')
        ->docx('summary.docx')
        ->output('docx')
        ->map(['full_name' => 'full_name']);

    $generator = app(DocumentGenerator::class);

    try {
        $generator->generateSynchronously(W4FDocumentForm::make(), $submission, $template);
        $this->fail('Expected FormBuilderException when document generation is disabled.');
    } catch (FormBuilderException $exception) {
        expect($exception->errorCode)->toBe('documents_disabled')
            ->and($exception->statusCode)->toBe(403);
    }

    expect(FormGeneratedDocument::query()->count())->toBe(0);
});
