import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { defineConfig, devices } from '@playwright/test';

const rootDir = path.dirname(fileURLToPath(import.meta.url));
const rawPort = process.env.E2E_PORT ?? '8099';
if (!/^\d+$/.test(rawPort)) {
    throw new Error(`Invalid E2E_PORT "${rawPort}": expected an integer between 1 and 65535.`);
}
const portNumber = Number(rawPort);
if (!Number.isInteger(portNumber) || portNumber < 1 || portNumber > 65535) {
    throw new Error(`Invalid E2E_PORT "${rawPort}": expected an integer between 1 and 65535.`);
}
const port = String(portNumber);
const baseURL = process.env.E2E_BASE_URL ?? `http://127.0.0.1:${port}`;
const e2eDbPath = path.resolve(process.env.E2E_DB_PATH ?? path.join(rootDir, 'demo', 'database', 'e2e.sqlite'));

const webServerEnv: Record<string, string> = {};
for (const [key, value] of Object.entries(process.env)) {
    if (value !== undefined) {
        webServerEnv[key] = value;
    }
}
webServerEnv.DB_CONNECTION = 'sqlite';
webServerEnv.DB_DATABASE = e2eDbPath;
webServerEnv.DB_FOREIGN_KEYS = 'true';
webServerEnv.CACHE_STORE = 'database';
webServerEnv.SESSION_DRIVER = 'database';
webServerEnv.APP_URL = baseURL;

export default defineConfig({
    testDir: './e2e',
    testMatch: '**/*.spec.ts',
    fullyParallel: false,
    workers: 1,
    forbidOnly: Boolean(process.env.CI),
    retries: process.env.CI ? 1 : 0,
    reporter: process.env.CI
        ? [['github'], ['html', { open: 'never' }]]
        : [['list'], ['html', { open: 'never' }]],
    timeout: 30_000,
    expect: {
        timeout: 5_000,
    },
    use: {
        baseURL,
        actionTimeout: 10_000,
        navigationTimeout: 15_000,
        trace: 'on-first-retry',
        screenshot: 'only-on-failure',
        video: 'off',
    },
    projects: [
        {
            name: 'chromium',
            use: { ...devices['Desktop Chrome'] },
        },
        {
            name: 'firefox',
            use: { ...devices['Desktop Firefox'] },
        },
        {
            name: 'webkit',
            use: { ...devices['Desktop Safari'] },
        },
    ],
    webServer: {
        command: `node scripts/e2e-setup.mjs && php demo/artisan serve --host=127.0.0.1 --port=${port} --no-reload`,
        url: baseURL,
        reuseExistingServer: false,
        timeout: 60_000,
        stdout: 'pipe',
        stderr: 'pipe',
        env: webServerEnv,
    },
});
