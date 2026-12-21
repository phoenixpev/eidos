import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptDir = path.dirname(fileURLToPath(import.meta.url));
const rootDir = path.resolve(scriptDir, '..');
const demoDir = path.join(rootDir, 'demo');
const defaultDbPath = path.join(demoDir, 'database', 'database.sqlite');
const e2eDbPath = path.resolve(process.env.E2E_DB_PATH ?? path.join(demoDir, 'database', 'e2e.sqlite'));

function normalizeForComparison(filePath) {
    const resolved = path.resolve(filePath);
    return process.platform === 'win32' ? resolved.toLowerCase() : resolved;
}

function isSamePath(candidatePath, protectedPath) {
    if (normalizeForComparison(candidatePath) === normalizeForComparison(protectedPath)) {
        return true;
    }
    if (fs.existsSync(candidatePath) && fs.existsSync(protectedPath)) {
        return (
            normalizeForComparison(fs.realpathSync.native(candidatePath)) ===
            normalizeForComparison(fs.realpathSync.native(protectedPath))
        );
    }
    return false;
}

if (isSamePath(e2eDbPath, defaultDbPath)) {
    throw new Error('Refusing to reset demo/database/database.sqlite; set E2E_DB_PATH to an isolated SQLite file.');
}

const manifestPath = path.join(demoDir, 'public', 'build', 'manifest.json');
if (!fs.existsSync(manifestPath)) {
    throw new Error('Demo frontend assets are not built. Run "pnpm --dir demo run build" before running E2E tests.');
}

const envPath = path.join(demoDir, '.env');
const envExamplePath = path.join(demoDir, '.env.example');
if (!fs.existsSync(envPath)) {
    if (!fs.existsSync(envExamplePath)) {
        throw new Error('Missing demo/.env and demo/.env.example.');
    }
    fs.copyFileSync(envExamplePath, envPath);
}

const env = {
    ...process.env,
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: e2eDbPath,
    DB_FOREIGN_KEYS: 'true',
    CACHE_STORE: 'database',
    SESSION_DRIVER: 'database',
};

const envContents = fs.readFileSync(envPath, 'utf8');
const hasAppKey = /^APP_KEY=\S+/m.test(envContents);
if (!hasAppKey) {
    execFileSync('php', ['artisan', 'key:generate', '--force'], {
        cwd: demoDir,
        env,
        stdio: 'inherit',
    });
}

fs.mkdirSync(path.dirname(e2eDbPath), { recursive: true });
for (const suffix of ['', '-wal', '-shm', '-journal']) {
    const candidate = `${e2eDbPath}${suffix}`;
    if (fs.existsSync(candidate)) {
        fs.rmSync(candidate, { force: true });
    }
}
fs.closeSync(fs.openSync(e2eDbPath, 'w'));

execFileSync('php', ['artisan', 'migrate:fresh', '--seed', '--force'], {
    cwd: demoDir,
    env,
    stdio: 'inherit',
});
