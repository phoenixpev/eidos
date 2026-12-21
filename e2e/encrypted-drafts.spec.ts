import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const currentDir = path.dirname(fileURLToPath(import.meta.url));
const rootDir = path.resolve(currentDir, '..');
const e2eDbPath = path.resolve(
    process.env.E2E_DB_PATH ?? path.join(rootDir, 'demo', 'database', 'e2e.sqlite'),
);

const FORM_ID = 'drafts-autosave-database-form';
const PLAINTEXT_NOTE = 'top-secret-recovery-987';
const EXCLUDED_SECRET = 'sk-never-persist-xyz';

interface SqliteRow {
    id: string;
    form_key: string;
    owner_key: string;
    payload: string;
}

function querySqliteRows(table: 'form_drafts' | 'form_autosaves'): SqliteRow[] {
    const php = `
        $pdo = new PDO('sqlite:' . $argv[1]);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $stmt = $pdo->query('SELECT id, form_key, owner_key, payload FROM ${table} ORDER BY created_at DESC');
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
    `;
    const output = execFileSync('php', ['-r', php, e2eDbPath], { encoding: 'utf8' });
    return JSON.parse(output) as SqliteRow[];
}

function assertEncryptedPayload(rawPayload: string): void {
    expect(rawPayload).not.toContain(PLAINTEXT_NOTE);
    expect(rawPayload).not.toContain(EXCLUDED_SECRET);

    const parsed = JSON.parse(rawPayload) as Record<string, unknown>;
    expect(parsed.title).toBe('Q1 Encrypted Plan');
    expect('api_secret' in parsed).toBe(false);

    const note = parsed.recovery_note as Record<string, unknown> | undefined;
    expect(note).toBeTruthy();
    expect(typeof note).toBe('object');
    expect(typeof note?.__fb_enc).toBe('string');
    expect((note?.__fb_enc as string).length).toBeGreaterThan(0);
}

test.describe('Encrypted drafts and database autosave round-trip', () => {
    test('encrypts recovery_note at rest, excludes api_secret, restores decrypted values, and purges on submit', async ({
        page,
    }) => {
        await page.goto('/demo/drafts-and-autosave');

        const dbForm = page.locator(`form[data-form-id="${FORM_ID}"]`);

        // Prepare autosave listener BEFORE typing and require the final persisted values so slow CI
        // (>800ms between fills) cannot resolve early on an intermediate debounced autosave.
        const autosavePromise = page.waitForResponse((res) => {
            if (
                !res.url().includes(`/_form-builder/${FORM_ID}/autosave`) ||
                res.request().method() !== 'POST'
            ) {
                return false;
            }
            let payload: unknown;
            try {
                payload = res.request().postDataJSON();
            } catch {
                return false;
            }
            if (!payload || typeof payload !== 'object') {
                return false;
            }
            const values = (payload as { values?: unknown }).values;
            if (!values || typeof values !== 'object') {
                return false;
            }
            const record = values as Record<string, unknown>;
            return (
                record.title === 'Q1 Encrypted Plan' &&
                record.recovery_note === PLAINTEXT_NOTE &&
                record.body === 'Draft body content'
            );
        });

        await dbForm.getByLabel('Document Title').fill('Q1 Encrypted Plan');
        await dbForm.getByLabel('Recovery Note (Encrypted)').fill(PLAINTEXT_NOTE);
        await dbForm.getByLabel('API Secret (Never Persisted)').fill(EXCLUDED_SECRET);
        await dbForm.getByLabel('Proposal Body').fill('Draft body content');

        const autosaveRes = await autosavePromise;
        expect(autosaveRes.status()).toBe(200);

        // Save explicit named draft
        const draftPromise = page.waitForResponse(
            (res) =>
                res.url().includes(`/_form-builder/${FORM_ID}/drafts`) &&
                res.request().method() === 'POST',
        );
        await dbForm.getByRole('button', { name: 'Save Draft' }).click();
        const draftRes = await draftPromise;
        expect(draftRes.status()).toBe(201);

        // Verify raw SQLite ciphertext and PasswordInput exclusion in both tables
        await expect
            .poll(() => querySqliteRows('form_drafts').filter((row) => row.form_key === FORM_ID).length)
            .toBeGreaterThan(0);
        const draftRow = querySqliteRows('form_drafts').find((row) => row.form_key === FORM_ID);
        expect(draftRow).toBeDefined();
        assertEncryptedPayload(draftRow!.payload);

        await expect
            .poll(() => querySqliteRows('form_autosaves').filter((row) => row.form_key === FORM_ID).length)
            .toBe(1);
        const autosaveRow = querySqliteRows('form_autosaves').find((row) => row.form_key === FORM_ID);
        expect(autosaveRow).toBeDefined();
        assertEncryptedPayload(autosaveRow!.payload);

        // Reload and restore via <AutosaveBanner>
        await page.reload();
        const reloadedForm = page.locator(`form[data-form-id="${FORM_ID}"]`);
        const banner = reloadedForm.locator('[data-slot="autosave-banner"]');
        await expect(banner).toBeVisible();
        await banner.getByRole('button', { name: 'Restore' }).click();

        await expect(reloadedForm.getByLabel('Document Title')).toHaveValue('Q1 Encrypted Plan');
        await expect(reloadedForm.getByLabel('Recovery Note (Encrypted)')).toHaveValue(PLAINTEXT_NOTE);
        await expect(reloadedForm.getByLabel('Proposal Body')).toHaveValue('Draft body content');
        await expect(reloadedForm.getByLabel('API Secret (Never Persisted)')).toHaveValue('');

        // Submit and verify server purges both draft and autosave rows
        const publishPromise = page.waitForResponse(
            (res) =>
                res.url().endsWith('/demo/drafts-and-autosave') &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] !== 'true',
        );
        await reloadedForm.getByRole('button', { name: 'Publish Document' }).click();
        await publishPromise;

        await expect
            .poll(() => querySqliteRows('form_drafts').filter((row) => row.form_key === FORM_ID).length)
            .toBe(0);
        await expect
            .poll(() => querySqliteRows('form_autosaves').filter((row) => row.form_key === FORM_ID).length)
            .toBe(0);
    });
});
