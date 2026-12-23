<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\FormSubmissionExport;
use Eidos\Forms\Privacy\Resources\SubmissionExportsPrivacyResource;
use Eidos\Forms\Privacy\Retention\AnonymisationPlan;
use Eidos\Forms\Privacy\Retention\Anonymiser;
use Eidos\Forms\Submissions\SubmissionExporter;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\Redactor;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class W4FExportForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-export-form';
    }

    public function configure(FormConfig $config): void
    {
        $config->endpoint('/__w4f-export-form', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('formula_eq')->label('=HeaderFormula'),
            TextInput::make('formula_plus')->label('Plus'),
            TextInput::make('formula_minus')->label('Minus'),
            TextInput::make('formula_at')->label('At'),
            TextInput::make('formula_tab')->label('Tab'),
            TextInput::make('formula_cr')->label('CR'),
            TextInput::make('formula_quote')->label('Quote'),
            TextInput::make('safe')->label('Safe'),
            TextInput::make('ssn')->label('SSN')->redacted()->sensitive(),
            TextInput::make('secret')->label('Secret')->encrypted(),
            TextInput::make('note')->label('Note'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

beforeEach(function (): void {
    if (! Schema::hasTable('form_submission_exports')) {
        $migration = require __DIR__.'/../../../database/migrations/create_form_submission_exports_table.php.stub';
        $migration->up();
    }
    Storage::fake('local');
    app(FormBuilderRegistry::class)->register(W4FExportForm::class);
});

/**
 * @param  array<string, mixed>  $payload
 */
function w4fExportSubmission(array $payload, ?string $reference = null): FormSubmission
{
    /** @var FormSubmission $submission */
    $submission = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => $reference ?? 'W4EX-'.strtoupper(Str::random(6)),
        'form_key' => 'w4f-export-form',
        'form_class' => W4FExportForm::class,
        'form_version' => 1,
        'schema_hash' => str_repeat('b', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'payload' => $payload,
        'submitted_at' => CarbonImmutable::parse('2026-12-21 10:00:00 UTC'),
    ]);

    return $submission;
}

it('exports native CSV with formula-injection neutralization, redaction, and encryption filtering', function (): void {
    $rows = [
        w4fExportSubmission([
            'formula_eq' => '=CMD|"/C calc"!A0',
            'formula_plus' => '+1+1',
            'formula_minus' => '-2+3',
            'formula_at' => '@SUM(1+1)',
            'formula_tab' => "\tHYPERLINK(\"http://evil\")",
            'formula_cr' => "\r=1+1",
            'formula_quote' => "'already-quoted",
            'safe' => 'Normal text',
            'ssn' => '123-45-6789',
            'secret' => 'top-secret',
        ], 'W4EX-CSV001'),
    ];

    $columns = [
        ['key' => 'formula_eq', 'label' => '=HeaderFormula'],
        ['key' => 'formula_plus', 'label' => 'Plus'],
        ['key' => 'formula_minus', 'label' => 'Minus'],
        ['key' => 'formula_at', 'label' => 'At'],
        ['key' => 'formula_tab', 'label' => 'Tab'],
        ['key' => 'formula_cr', 'label' => 'CR'],
        ['key' => 'formula_quote', 'label' => 'Quote'],
        ['key' => 'safe', 'label' => 'Safe'],
        ['key' => 'ssn', 'label' => 'SSN', 'redacted' => true],
        ['key' => 'secret', 'label' => 'Secret', 'encrypted' => true],
    ];

    $exporter = app(SubmissionExporter::class);
    $result = $exporter->export(
        request: [
            'format' => 'csv',
            'disk' => 'local',
            'path' => 'exports/test-report.csv',
            'filename' => 'report.csv',
            'csvInjectionGuard' => true,
            'includeRedacted' => false,
            'includeEncrypted' => false,
        ],
        rows: $rows,
        columns: $columns,
    );

    expect($result['format'])->toBe('csv')
        ->and($result['disk'])->toBe('local')
        ->and($result['path'])->toBe('exports/test-report.csv')
        ->and($result['rowCount'])->toBe(1)
        ->and($result['sizeBytes'])->toBeGreaterThan(0)
        ->and($result['sha256'])->toBeString()->toHaveLength(64);

    $csv = (string) Storage::disk('local')->get('exports/test-report.csv');
    $stream = fopen('php://memory', 'r+b');
    expect($stream)->not->toBeFalse();
    fwrite($stream, $csv);
    rewind($stream);

    $header = fgetcsv($stream, 0, ',', '"', '');
    $data = fgetcsv($stream, 0, ',', '"', '');
    fclose($stream);

    expect($header)->toBeArray()->toContain("'=HeaderFormula")->not->toContain('Secret');
    expect($data)->toBeArray()
        ->toContain("'=CMD|\"/C calc\"!A0")
        ->toContain("'+1+1")
        ->toContain("'-2+3")
        ->toContain("'@SUM(1+1)")
        ->toContain("'\tHYPERLINK(\"http://evil\")")
        ->toContain("'\r=1+1")
        ->toContain("''already-quoted")
        ->toContain('Normal text')
        ->toContain(Redactor::MASK)
        ->not->toContain('123-45-6789')
        ->not->toContain('top-secret');

    // Neutralizer helper boundary assertions.
    expect(SubmissionExporter::neutralizeCsvCell(''))->toBe('')
        ->and(SubmissionExporter::neutralizeCsvCell('plain'))->toBe('plain')
        ->and(SubmissionExporter::neutralizeCsvCell('=1+1'))->toBe("'=1+1");
});

it('streams CSV responses with security headers and neutralizes formulas', function (): void {
    $rows = [w4fExportSubmission(['note' => '=1+2'], 'W4EX-STR001')];
    $exporter = app(SubmissionExporter::class);

    $response = $exporter->streamResponse(
        request: [
            'format' => 'csv',
            'filename' => 'stream"evil.csv',
            'csvInjectionGuard' => true,
        ],
        rows: $rows,
        columns: [['key' => 'note', 'label' => 'Note']],
    );

    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and((string) $response->headers->get('Content-Disposition'))->not->toContain('stream"evil');

    ob_start();
    $response->sendContent();
    $output = (string) ob_get_clean();

    expect($output)->toContain("'=1+2");
});

it('rejects unsupported export formats and xlsx without OpenSpout with 422 export_format_unavailable', function (): void {
    $exporter = app(SubmissionExporter::class);

    try {
        $exporter->export(['format' => 'xml'], [], []);
        $this->fail('Expected FormBuilderException for unsupported xml format.');
    } catch (FormBuilderException $exception) {
        expect($exception->errorCode)->toBe(FormErrorCode::ExportFormatUnavailable->value)
            ->and($exception->statusCode)->toBe(422);
    }

    if (! SubmissionExporter::isXlsxAvailable()) {
        try {
            $exporter->export(['format' => 'xlsx'], [], []);
            $this->fail('Expected FormBuilderException for xlsx without OpenSpout.');
        } catch (FormBuilderException $exception) {
            expect($exception->errorCode)->toBe(FormErrorCode::ExportFormatUnavailable->value)
                ->and($exception->statusCode)->toBe(422);
        }
    }
});

it('rejects unsafe storage paths on export', function (string $badPath): void {
    expect(static fn () => SubmissionExporter::sanitizeStoragePath($badPath))
        ->toThrow(InvalidArgumentException::class);
})->with([
    '../escape.csv',
    '/abs/path.csv',
    'exports\\win.csv',
    "exports/bad\0.csv",
    'exports/./file.csv',
    '   ',
]);

it('deletes stored export artifacts when deleting or anonymising via SubmissionExportsPrivacyResource', function (): void {
    $resource = new SubmissionExportsPrivacyResource;

    Storage::disk('local')->put('exports/to-delete.csv', 'a,b');
    Storage::disk('local')->put('exports/to-anon.csv', 'c,d');

    /** @var FormSubmissionExport $deleteExport */
    $deleteExport = FormSubmissionExport::query()->create([
        'tenant_id' => null,
        'form_key' => 'w4f-export-form',
        'requested_by_type' => 'App\\Models\\User',
        'requested_by_id' => '42',
        'format' => 'csv',
        'filters' => ['status' => 'approved'],
        'status' => FormSubmissionExport::STATUS_COMPLETED,
        'row_count' => 1,
        'byte_size' => 3,
        'disk' => 'local',
        'path' => 'exports/to-delete.csv',
    ]);

    /** @var FormSubmissionExport $anonExport */
    $anonExport = FormSubmissionExport::query()->create([
        'tenant_id' => null,
        'form_key' => 'w4f-export-form',
        'requested_by_type' => 'App\\Models\\User',
        'requested_by_id' => '42',
        'format' => 'csv',
        'filters' => ['search' => 'alice@example.test'],
        'status' => FormSubmissionExport::STATUS_COMPLETED,
        'row_count' => 1,
        'byte_size' => 3,
        'disk' => 'local',
        'path' => 'exports/to-anon.csv',
    ]);

    $resource->delete($deleteExport);
    expect(Storage::disk('local')->exists('exports/to-delete.csv'))->toBeFalse()
        ->and(FormSubmissionExport::query()->find($deleteExport->id))->toBeNull();

    $resource->anonymise($anonExport, AnonymisationPlan::make(Anonymiser::null()));
    $fresh = FormSubmissionExport::query()->findOrFail($anonExport->id);

    expect(Storage::disk('local')->exists('exports/to-anon.csv'))->toBeFalse()
        ->and($fresh->requested_by_id)->toBe('anonymised')
        ->and($fresh->filters)->toBeNull()
        ->and($fresh->status)->toBe(FormSubmissionExport::STATUS_EXPIRED)
        ->and($fresh->disk)->toBeNull()
        ->and($fresh->path)->toBeNull()
        ->and($fresh->byte_size)->toBeNull();
});

it('fails closed with blank export cells for missing form_class or unregistered forms even when index_data contains values (SEC-007)', function (): void {
    /** @var FormSubmission $missingClass */
    $missingClass = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4EX-MISS01',
        'form_key' => 'unregistered-missing-form',
        'form_class' => null,
        'form_version' => 1,
        'schema_hash' => str_repeat('d', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'payload' => ['secret' => 'must-not-export-null'],
        'index_data' => ['secret' => 'leaked-from-index-null'],
        'submitted_at' => CarbonImmutable::parse('2026-12-21 10:00:00 UTC'),
    ]);

    /** @var FormSubmission $deletedClass */
    $deletedClass = FormSubmission::query()->create([
        'tenant_id' => null,
        'reference' => 'W4EX-DEL01',
        'form_key' => 'deleted-legacy-form',
        'form_class' => 'App\\Forms\\UnregisteredDeletedForm',
        'form_version' => 1,
        'schema_hash' => str_repeat('e', 64),
        'status' => 'submitted',
        'processing_status' => 'completed',
        'payload' => ['secret' => 'must-not-export-deleted'],
        'index_data' => ['secret' => 'leaked-from-index-deleted'],
        'submitted_at' => CarbonImmutable::parse('2026-12-21 10:00:00 UTC'),
    ]);

    expect($missingClass->values())->toBe([])
        ->and($deletedClass->values())->toBe([]);

    $result = app(SubmissionExporter::class)->export(
        request: [
            'format' => 'csv',
            'disk' => 'local',
            'path' => 'exports/fail-closed.csv',
            'filename' => 'fail-closed.csv',
        ],
        rows: [$missingClass, $deletedClass],
        columns: [['key' => 'secret', 'label' => 'Secret']],
    );

    expect($result['rowCount'])->toBe(2);

    $csv = (string) Storage::disk('local')->get('exports/fail-closed.csv');
    expect($csv)->not->toContain('must-not-export-null')
        ->not->toContain('leaked-from-index-null')
        ->not->toContain('must-not-export-deleted')
        ->not->toContain('leaked-from-index-deleted');

    $stream = fopen('php://memory', 'r+b');
    expect($stream)->not->toBeFalse();
    fwrite($stream, $csv);
    rewind($stream);

    $header = fgetcsv($stream, 0, ',', '"', '');
    $row1 = fgetcsv($stream, 0, ',', '"', '');
    $row2 = fgetcsv($stream, 0, ',', '"', '');
    fclose($stream);

    $secretIdx = is_array($header) ? array_search('Secret', $header, true) : false;
    expect($secretIdx)->toBeInt()
        ->and($row1[$secretIdx] ?? null)->toBe('')
        ->and($row2[$secretIdx] ?? null)->toBe('');
});
