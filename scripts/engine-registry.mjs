#!/usr/bin/env node
import { mkdirSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const repoRoot = resolve(__dirname, '..');

const VERSION_FILE = resolve(repoRoot, 'resources/js/engine/version.ts');
const REGISTRY_FILE = resolve(repoRoot, 'resources/js/engine/engineRegistry.ts');
const DEFAULT_OUTPUT = resolve(repoRoot, 'tests/parity/registry.json');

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

    return {
        version: readEngineVersion(versionSource),
        operators: readStringArray(registrySource, 'CONDITION_AST_OPERATORS'),
        leafOperators: readStringArray(registrySource, 'CONDITION_LEAF_OPERATORS'),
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
        } else if (arg === '--file' && argv[i + 1]) {
            targetPath = resolve(process.cwd(), argv[i + 1]);
            i += 1;
        } else if (arg === '--help' || arg === '-h') {
            console.log(
                'Usage: node scripts/engine-registry.mjs [--check | --write | --stdout] [--file <path>]',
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
    const formatted = `${JSON.stringify(registry, null, 2)}\n`;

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

    const committed = JSON.parse(readFileSync(targetPath, 'utf8'));
    const diffs = [];

    if (committed.version !== registry.version) {
        diffs.push(
            `  version: TS engine is ${registry.version}, registry.json has ${committed.version}`,
        );
    }
    diffs.push(
        ...diffArrays('operators', registry.operators, Array.isArray(committed.operators) ? committed.operators : []),
    );
    if (Array.isArray(committed.leafOperators)) {
        diffs.push(...diffArrays('leafOperators', registry.leafOperators, committed.leafOperators));
    }
    diffs.push(
        ...diffArrays('functions', registry.functions, Array.isArray(committed.functions) ? committed.functions : []),
    );
    diffs.push(
        ...diffArrays('errorCodes', registry.errorCodes, Array.isArray(committed.errorCodes) ? committed.errorCodes : []),
    );

    if (diffs.length > 0) {
        console.error('TS engine registry drift detected:');
        for (const line of diffs) {
            console.error(line);
        }
        process.exit(1);
    }

    console.log(`TS engine registry OK (version ${registry.version}): ${targetPath}`);
}

try {
    main();
} catch (error) {
    console.error(error instanceof Error ? error.message : String(error));
    process.exit(1);
}
