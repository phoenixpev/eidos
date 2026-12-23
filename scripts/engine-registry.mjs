#!/usr/bin/env node
import { mkdirSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const repoRoot = resolve(__dirname, '..');

const VERSION_FILE = resolve(repoRoot, 'packages/form-builder-core/src/engine/version.ts');
const REGISTRY_FILE = resolve(repoRoot, 'packages/form-builder-core/src/engine/engineRegistry.ts');
const DEFAULT_OUTPUT = resolve(repoRoot, 'tests/parity/registry.json');

const QUANTIFIERS = ['all', 'any', 'count', 'none'];
const COMBINATORS = ['and', 'const', 'not', 'or', 'server'];
const ARRAY_KEYS = ['operators', 'quantifiers', 'combinators', 'functions', 'errorCodes'];

/**
 * Extracts `export const ENGINE_VERSION = <int>;` from version.ts without needing a TS loader.
 */
function readEngineVersion(source) {
    const match = source.match(/export\s+const\s+ENGINE_VERSION\s*=\s*(\d+)\s*(?:as\s+const)?\s*;/);
    if (!match) {
        throw new Error(`Could not extract ENGINE_VERSION from ${VERSION_FILE}`);
    }
    return Number(match[1]);
}

/**
 * Extracts a string-literal array exported from engineRegistry.ts.
 */
function readStringArray(source, exportName) {
    const pattern = new RegExp(
        `export\\s+const\\s+${exportName}(?:\\s*:\\s*[^=]+)?\\s*=\\s*\\[([\\s\\S]*?)\\](?:\\s+as\\s+const)?;`,
    );
    const match = source.match(pattern);
    if (!match) {
        throw new Error(`Could not extract ${exportName} from ${REGISTRY_FILE}`);
    }
    const items = [];
    const literalRe = /'([^']*)'|"([^"]*)"/g;
    let m;
    while ((m = literalRe.exec(match[1])) !== null) {
        items.push(m[1] ?? m[2]);
    }
    return [...new Set(items)].sort();
}

function buildRegistry() {
    const versionSource = readFileSync(VERSION_FILE, 'utf8');
    const registrySource = readFileSync(REGISTRY_FILE, 'utf8');

    const operators = readStringArray(registrySource, 'CONDITION_LEAF_OPERATORS');
    const quantifiers = [...QUANTIFIERS].sort();
    const combinators = [...COMBINATORS].sort();
    const astOperators = readStringArray(registrySource, 'CONDITION_AST_OPERATORS');
    const expectedAstOperators = [...new Set([...operators, ...quantifiers, ...combinators])].sort();

    const astDiffs = diffArrays('CONDITION_AST_OPERATORS', expectedAstOperators, astOperators);
    if (astDiffs.length > 0) {
        throw new Error(
            `CONDITION_AST_OPERATORS is out of sync with operators/quantifiers/combinators:\n${astDiffs.join('\n')}`,
        );
    }

    return {
        engineVersion: readEngineVersion(versionSource),
        operators,
        quantifiers,
        combinators,
        functions: readStringArray(registrySource, 'FORMULA_FUNCTIONS'),
        errorCodes: readStringArray(registrySource, 'FORMULA_ERROR_CODES'),
    };
}

function diffArrays(label, expected, actual) {
    const expSet = new Set(expected);
    const actSet = new Set(actual);
    const missing = expected.filter((item) => !actSet.has(item));
    const extra = actual.filter((item) => !expSet.has(item));
    const lines = [];
    if (missing.length > 0) {
        lines.push(`  ${label}: missing from registry.json: ${missing.join(', ')}`);
    }
    if (extra.length > 0) {
        lines.push(`  ${label}: extra in registry.json: ${extra.join(', ')}`);
    }
    if (lines.length === 0 && JSON.stringify(expected) !== JSON.stringify(actual)) {
        lines.push(`  ${label}: order or duplicates differ from canonical sorted list`);
    }
    return lines;
}

function parseArgs(argv) {
    let mode = 'check';
    let targetPath = DEFAULT_OUTPUT;

    for (let i = 0; i < argv.length; i += 1) {
        const arg = argv[i];
        if (arg === '--write') {
            mode = 'write';
        } else if (arg === '--check') {
            mode = 'check';
        } else if (arg === '--stdout') {
            mode = 'stdout';
        } else if (arg === '--file') {
            const candidate = argv[i + 1];
            if (!candidate) {
                throw new Error('Missing value for --file');
            }
            targetPath = resolve(process.cwd(), candidate);
            i += 1;
        } else if (arg.startsWith('--path=')) {
            const candidate = arg.slice('--path='.length).trim();
            if (!candidate) {
                throw new Error('Missing value for --path=');
            }
            targetPath = resolve(process.cwd(), candidate);
        } else if (arg === '--help' || arg === '-h') {
            console.log(
                'Usage: node scripts/engine-registry.mjs [--check | --write | --stdout] [--file <path> | --path=<path>]',
            );
            process.exit(0);
        } else {
            throw new Error(`Unknown argument: ${arg}`);
        }
    }

    return { mode, targetPath };
}

function main() {
    const { mode, targetPath } = parseArgs(process.argv.slice(2));
    const registry = buildRegistry();
    const formatted = `${JSON.stringify(registry, null, 4)}\n`;

    if (mode === 'stdout') {
        process.stdout.write(formatted);
        return;
    }

    if (mode === 'write') {
        mkdirSync(dirname(targetPath), { recursive: true });
        writeFileSync(targetPath, formatted, 'utf8');
        console.log(`Wrote TS engine registry to ${targetPath}`);
        return;
    }

    if (!existsSync(targetPath)) {
        console.error(
            `Registry file not found: ${targetPath}. Run with --write to generate it.`,
        );
        process.exit(1);
    }

    const actualNormalized = readFileSync(targetPath, 'utf8').replace(/\r\n/g, '\n');
    if (actualNormalized === formatted) {
        console.log(`TS engine registry OK (engineVersion ${registry.engineVersion}): ${targetPath}`);
        return;
    }

    let committed;
    try {
        committed = JSON.parse(actualNormalized);
    } catch {
        console.error(`Registry file at ${targetPath} is not valid JSON.`);
        process.exit(1);
    }

    if (committed === null || typeof committed !== 'object' || Array.isArray(committed)) {
        console.error(`Registry file at ${targetPath} must be a JSON object.`);
        process.exit(1);
    }

    const diffs = [];
    const expectedKeys = ['engineVersion', ...ARRAY_KEYS];

    if (!Object.hasOwn(committed, 'engineVersion')) {
        diffs.push('  engineVersion: missing key from registry.json');
    } else if (committed.engineVersion !== registry.engineVersion) {
        diffs.push(
            `  engineVersion: TS engine is ${registry.engineVersion}, registry.json has ${String(committed.engineVersion)}`,
        );
    }

    for (const key of ARRAY_KEYS) {
        if (!Object.hasOwn(committed, key)) {
            diffs.push(`  ${key}: missing key from registry.json`);
        } else if (!Array.isArray(committed[key])) {
            diffs.push(`  ${key}: expected array, got ${typeof committed[key]}`);
        } else {
            diffs.push(...diffArrays(key, registry[key], committed[key]));
        }
    }

    for (const key of Object.keys(committed)) {
        if (!expectedKeys.includes(key)) {
            diffs.push(`  ${key}: unexpected key in registry.json`);
        }
    }

    if (diffs.length === 0) {
        diffs.push('  formatting: JSON formatting or key order differs from canonical output');
    }

    console.error('TS engine registry drift detected:');
    for (const line of diffs) {
        console.error(line);
    }
    process.exit(1);
}

try {
    main();
} catch (error) {
    console.error(error instanceof Error ? error.message : String(error));
    process.exit(1);
}
