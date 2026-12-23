<?php

declare(strict_types=1);

use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Testing\Parity\EngineRegistryExporter;
use Eidos\Forms\Testing\Parity\ParityRunner;

it('keeps tests/parity/registry.json strictly synced with PHP EngineRegistryExporter', function (): void {
    $registryPath = dirname(__DIR__, 2).'/parity/registry.json';
    $diff = (new EngineRegistryExporter)->check($registryPath);

    expect($diff)->toBeNull();
})->group('parity');

it('satisfies all E10 parity corpus minimums with zero skips', function (): void {
    $parityRoot = dirname(__DIR__, 2).'/parity';
    $registryRaw = file_get_contents($parityRoot.'/registry.json');
    if ($registryRaw === false) {
        throw new RuntimeException('Unable to read tests/parity/registry.json.');
    }

    /** @var array{engineVersion: int, operators: list<string>, quantifiers: list<string>, combinators: list<string>, functions: list<string>, errorCodes: list<string>} $registry */
    $registry = json_decode($registryRaw, true, 512, JSON_THROW_ON_ERROR);
    $entries = (new ParityRunner)->loadFixtures($parityRoot.'/fixtures/**/*.json');

    $countOps = static function (array $node, array &$counts) use (&$countOps): void {
        $op = $node['op'] ?? null;
        if (is_string($op) && array_key_exists($op, $counts)) {
            $counts[$op]++;
        }

        if (isset($node['rules']) && is_array($node['rules'])) {
            foreach ($node['rules'] as $child) {
                if (is_array($child)) {
                    $countOps($child, $counts);
                }
            }
        }

        if (isset($node['rule']) && is_array($node['rule'])) {
            $countOps($node['rule'], $counts);
        }

        if (isset($node['where']) && is_array($node['where'])) {
            $countOps($node['where'], $counts);
        }
    };

    expect($registry['engineVersion'])->toBe(Engine::VERSION);
    expect(count($entries))->toBeGreaterThanOrEqual(1100);

    $opCounts = [];
    foreach ([...$registry['operators'], ...$registry['quantifiers'], ...$registry['combinators']] as $op) {
        $opCounts[$op] = 0;
    }

    $fnCounts = [];
    $fnByNormalized = [];
    foreach ($registry['functions'] as $fn) {
        $fnCounts[$fn] = 0;
        $fnByNormalized[str_replace('_', '', strtolower($fn))] = $fn;
    }

    $errorCounts = [];
    foreach ($registry['errorCodes'] as $code) {
        $errorCounts[$code] = 0;
    }

    $suiteCounts = [];
    $skipCount = 0;
    $formatLocales = [];

    foreach ($entries as $entry) {
        $suite = $entry['suite'];
        $case = $entry['case'];
        $suiteCounts[$suite] = ($suiteCounts[$suite] ?? 0) + 1;

        if (array_key_exists('skip', $case)) {
            $skipCount++;
        }

        $kind = (string) ($case['kind'] ?? '');
        if ($kind === 'condition' && isset($case['ast']) && is_array($case['ast'])) {
            /** @var array<string, mixed> $ast */
            $ast = $case['ast'];
            $countOps($ast, $opCounts);
        }

        if ($kind === 'formula') {
            $expression = (string) ($case['expression'] ?? '');
            if (preg_match_all('/\b([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $expression, $matches) > 0) {
                foreach ($matches[1] as $rawFn) {
                    $normalized = str_replace('_', '', strtolower($rawFn));
                    if (isset($fnByNormalized[$normalized])) {
                        $fnCounts[$fnByNormalized[$normalized]]++;
                    }
                }
            }

            if (isset($case['expectError']) && is_string($case['expectError']) && array_key_exists($case['expectError'], $errorCounts)) {
                $errorCounts[$case['expectError']]++;
            }

            if ($suite === 'formulas/format') {
                if (isset($entry['env']['locale']) && is_string($entry['env']['locale'])) {
                    $formatLocales[$entry['env']['locale']] = true;
                }
                if (preg_match("/'([a-z]{2}(?:[-_][A-Za-z]{2})?)'\s*\)/", $expression, $locMatch) === 1) {
                    $formatLocales[str_replace('_', '-', $locMatch[1])] = true;
                }
            }
        }
    }

    expect($skipCount)->toBe(0);

    $underCoveredOps = array_filter($opCounts, static fn (int $count): bool => $count < 5);
    expect($underCoveredOps)->toBe([], 'Operators/quantifiers/combinators below 5 cases: '.json_encode($underCoveredOps));

    $underCoveredFns = array_filter($fnCounts, static fn (int $count): bool => $count < 5);
    expect($underCoveredFns)->toBe([], 'Formula functions below 5 cases: '.json_encode($underCoveredFns));

    $missingErrors = array_filter($errorCounts, static fn (int $count): bool => $count < 1);
    expect($missingErrors)->toBe([], 'FormulaErrorCode values without coverage: '.json_encode($missingErrors));

    expect($suiteCounts['conditions/quantifiers'] ?? 0)->toBeGreaterThanOrEqual(60);
    expect(($suiteCounts['conditions/dates'] ?? 0) + ($suiteCounts['formulas/dates'] ?? 0))->toBeGreaterThanOrEqual(120);
    expect($suiteCounts['conditions/length'] ?? 0)->toBeGreaterThanOrEqual(30);
    expect($suiteCounts['formulas/arithmetic'] ?? 0)->toBeGreaterThanOrEqual(80);
    expect($suiteCounts['formulas/functions'] ?? 0)->toBeGreaterThanOrEqual(150);
    expect($suiteCounts['formulas/strings-unicode'] ?? 0)->toBeGreaterThanOrEqual(40);
    expect($suiteCounts['formulas/format'] ?? 0)->toBeGreaterThanOrEqual(60);
    expect(count($formatLocales))->toBeGreaterThanOrEqual(8);
    expect($suiteCounts['formulas/errors'] ?? 0)->toBeGreaterThanOrEqual(40);
})->group('parity');

it('passes every fb-parity/1 fixture case under Pacific/Auckland host timezone', function (): void {
    $prevIniTz = ini_get('date.timezone');
    $prevDefaultTz = date_default_timezone_get();

    ini_set('date.timezone', 'Pacific/Auckland');
    date_default_timezone_set('Pacific/Auckland');

    try {
        $glob = dirname(__DIR__, 2).'/parity/fixtures/**/*.json';
        $result = (new ParityRunner)->run($glob);

        expect($result['total'])->toBeGreaterThanOrEqual(1100);
        expect($result['failed'])->toBe(
            0,
            "PHP Engine v2 parity failures ({$result['failed']}/{$result['total']}):\n".implode("\n", array_slice($result['failures'], 0, 50)),
        );
    } finally {
        if ($prevIniTz !== false) {
            ini_set('date.timezone', $prevIniTz);
        }
        date_default_timezone_set($prevDefaultTz);
    }
})->group('parity');
