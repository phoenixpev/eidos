<?php

declare(strict_types=1);

use Eidos\Forms\DevTools\Snapshot\PhpStanManifestBuilder;
use Eidos\Forms\DevTools\Snapshot\SchemaSnapshotter;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\PHPStan\Manifest\ManifestRepository;
use Eidos\Forms\PHPStan\Rules\DtoHandleSignatureRule;
use Eidos\Forms\PHPStan\Rules\FieldPathReferenceRule;
use Eidos\Forms\PHPStan\Rules\FormulaReferenceRule;
use Eidos\Forms\PHPStan\Rules\ManifestStaleRule;
use Eidos\Forms\PHPStan\Rules\OperatorLiteralRule;
use Illuminate\Support\Facades\File;

final class W4FPhpStanSampleForm extends AbstractForm
{
    public function id(): string
    {
        return 'w4f-phpstan-sample';
    }

    public function configure(FormConfig $config): void
    {
        $config
            ->endpoint('/w4f-phpstan-sample', 'POST')
            ->computedVariable('total_score', '1 + 2');
    }

    public function schema(): array
    {
        return [
            TextInput::make('full_name')->label('Full name')->required(),
            TextInput::make('legacy_code')->label('Legacy')->deprecated('Use new_code instead.'),
        ];
    }

    public function handle(mixed $data): mixed
    {
        return $data;
    }
}

it('builds and loads PHPStan manifests cleanly via PhpStanManifestBuilder and ManifestRepository', function (): void {
    $snapshot = app(SchemaSnapshotter::class)->snapshotObject(new W4FPhpStanSampleForm);
    $manifestData = (new PhpStanManifestBuilder)->build([$snapshot], [
        'App\\Forms\\SharedAddress' => ['line1', 'city', 'line1'],
    ]);

    expect($manifestData['formatVersion'])->toBe(1);
    expect($manifestData['forms'])->toHaveKey(W4FPhpStanSampleForm::class);
    $entry = $manifestData['forms'][W4FPhpStanSampleForm::class];
    expect($entry['paths'])->toBe(['full_name', 'legacy_code']);
    expect($entry['computedVariables'])->toBe(['total_score']);
    expect($entry['deprecated'])->toBe(['legacy_code' => 'Use new_code instead.']);
    expect($entry['sourceHash'])->toStartWith('sha1:');
    expect($manifestData['subSchemas']['App\\Forms\\SharedAddress']['paths'])->toBe(['city', 'line1']);

    $tmpPath = sys_get_temp_dir().'/w4f_phpstan_manifest_'.bin2hex(random_bytes(4)).'.json';
    try {
        file_put_contents($tmpPath, json_encode($manifestData, JSON_THROW_ON_ERROR));

        $repo = new ManifestRepository($tmpPath);
        expect($repo->isConfigured())->toBeTrue();
        expect($repo->exists())->toBeTrue();
        expect($repo->isStale(W4FPhpStanSampleForm::class))->toBeFalse();
        expect($repo->getForm(W4FPhpStanSampleForm::class)['paths'] ?? null)->toBe(['full_name', 'legacy_code']);
        expect($repo->getSubSchema('App\\Forms\\SharedAddress')['paths'] ?? null)->toBe(['city', 'line1']);

        // Tampered sourceHash is reported stale.
        $manifestData['forms'][W4FPhpStanSampleForm::class]['sourceHash'] = 'sha1:'.str_repeat('0', 40);
        file_put_contents($tmpPath, json_encode($manifestData, JSON_THROW_ON_ERROR));
        $staleRepo = new ManifestRepository($tmpPath);
        expect($staleRepo->isStale(W4FPhpStanSampleForm::class))->toBeTrue();

        // Missing path reports exists() === false cleanly.
        $missingRepo = new ManifestRepository($tmpPath.'.missing');
        expect($missingRepo->isConfigured())->toBeTrue();
        expect($missingRepo->exists())->toBeFalse();
        expect($missingRepo->getForm(W4FPhpStanSampleForm::class))->toBeNull();
    } finally {
        File::delete($tmpPath);
    }
});

it('declares all 5 PHPStan rule classes and identifiers in src/PHPStan/Rules/', function (): void {
    $expectedRules = [
        DtoHandleSignatureRule::class => ['DtoHandleSignatureRule.php', 'formBuilder.dtoClassNotFound', 'formBuilder.handleDtoMismatch', 'formBuilder.dtoParameterUnmapped'],
        FieldPathReferenceRule::class => ['FieldPathReferenceRule.php', 'formBuilder.unknownFieldPath', 'formBuilder.deprecatedFieldReference'],
        FormulaReferenceRule::class => ['FormulaReferenceRule.php', 'formBuilder.formulaSyntax', 'formBuilder.unknownFieldPath', 'formBuilder.unknownComputedVariable'],
        ManifestStaleRule::class => ['ManifestStaleRule.php', 'formBuilder.manifestStale'],
        OperatorLiteralRule::class => ['OperatorLiteralRule.php', 'formBuilder.unknownOperator'],
    ];

    $rulesDir = dirname(__DIR__, 3).'/src/PHPStan/Rules';
    foreach ($expectedRules as $meta) {
        $path = $rulesDir.'/'.$meta[0];
        expect(is_file($path))->toBeTrue();
        $source = (string) file_get_contents($path);
        for ($i = 1, $len = count($meta); $i < $len; $i++) {
            expect($source)->toContain($meta[$i]);
        }
    }
});
