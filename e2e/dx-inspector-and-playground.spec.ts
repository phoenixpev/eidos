import { expect, test, type Locator, type Page } from '@playwright/test';

const DB_FORM_ID = 'drafts-autosave-database-form';
const PLAYGROUND_URL = '/_form-builder/playground';
const PLAYGROUND_JSON_URL = '/_form-builder/playground?format=json';

const INITIAL_TITLE = 'Q1 Redaction Check';
const INITIAL_RECOVERY_NOTE = 'top-secret-recovery-note-42';
const INITIAL_API_SECRET = 'sk-redacted-secret-999';
const AUTOFILL_SEED = 42;
const REDACTED_MASK = '[REDACTED]';

const EXPECTED_BUILT_IN_KEYS = [
    'text',
    'password',
    'textarea',
    'number',
    'currency',
    'hidden',
    'select',
    'multi-select',
    'combobox',
    'checkbox',
    'checkbox-group',
    'radio-group',
    'toggle',
    'segmented-control',
    'tag-input',
    'date',
    'time',
    'datetime',
    'date-range',
    'file',
    'image',
] as const;

interface PlaygroundFieldApiEntry {
    key: string;
    label: string;
    className: string;
    category: 'built_in' | 'custom';
    isSensitive: boolean;
    schema: Record<string, unknown>;
    sampleValue: unknown;
    states: string[];
}

interface PlaygroundApiResponse {
    environment: string;
    themes: string[];
    densities: string[];
    states: string[];
    fields: PlaygroundFieldApiEntry[];
    registeredForms: Array<{
        key: string;
        id: string;
        version: number;
        fieldCount: number;
        deprecatedCount: number;
    }>;
}

interface FakeDataApiResponse {
    seed: number;
    values: Record<string, unknown>;
    redactedPaths: string[];
}

function trackBrowserErrors(page: Page): { pageErrors: string[]; consoleErrors: string[] } {
    const pageErrors: string[] = [];
    const consoleErrors: string[] = [];

    page.on('pageerror', (err) => {
        pageErrors.push(err.message);
    });
    page.on('console', (msg) => {
        if (msg.type() === 'error') {
            consoleErrors.push(msg.text());
        }
    });

    return { pageErrors, consoleErrors };
}

function diffRow(diffPanel: Locator, fieldPath: string): Locator {
    return diffPanel.getByRole('row').filter({
        has: diffPanel.page().getByRole('cell', { name: fieldPath, exact: true }),
    });
}

async function readContextTokenForForm(page: Page, formId: string): Promise<string> {
    const token = await page.evaluate((targetFormId) => {
        const pageEl = document.querySelector('[data-page]');
        const raw = pageEl?.getAttribute('data-page');
        if (!raw) {
            return null;
        }
        const parsed = JSON.parse(raw) as {
            props?: Record<string, { id?: string; contextToken?: string }>;
        };
        for (const value of Object.values(parsed.props ?? {})) {
            if (
                value &&
                typeof value === 'object' &&
                value.id === targetFormId &&
                typeof value.contextToken === 'string' &&
                value.contextToken.length > 0
            ) {
                return value.contextToken;
            }
        }
        return null;
    }, formId);

    expect(token).toBeTruthy();
    expect(token!.length).toBeGreaterThanOrEqual(16);
    return token!;
}

async function resolveInspectorToggle(
    page: Page,
    section: Locator,
    formId: string,
): Promise<Locator> {
    const allToggles = page.locator('[data-slot="debug-inspector-toggle"]');
    await expect(allToggles).toHaveCount(2);

    const labelledToggle = page.locator(
        `[data-slot="debug-inspector-toggle"][aria-label*="${formId}"]`,
    );
    if ((await labelledToggle.count()) > 0) {
        return labelledToggle.first();
    }

    const sectionToggle = section.locator('[data-slot="debug-inspector-toggle"]').first();
    if ((await sectionToggle.count()) > 0) {
        return sectionToggle;
    }

    return allToggles.first();
}

async function assertStateJsonRedaction(
    stateJson: Locator,
    expected: {
        title: string;
        sensitiveValues: string[];
    },
): Promise<void> {
    await expect
        .poll(async () => {
            const text = await stateJson.textContent();
            if (!text) {
                return null;
            }
            return JSON.parse(text) as Record<string, unknown>;
        })
        .toMatchObject({
            title: expected.title,
            recovery_note: REDACTED_MASK,
            api_secret: REDACTED_MASK,
        });

    for (const secret of expected.sensitiveValues) {
        await expect(stateJson).not.toContainText(secret);
    }
}

async function assertDiffTabRedaction(
    panel: Locator,
    expected: {
        title: string;
        sensitiveValues: string[];
    },
): Promise<void> {
    await panel.getByRole('tab', { name: /^Diff\b/ }).click();
    const diffPanel = panel.getByRole('tabpanel', { name: /^Diff\b/ });
    await expect(diffPanel).toBeVisible();

    await expect(diffRow(diffPanel, 'title').getByRole('cell').nth(2)).toHaveText(expected.title);
    await expect(diffRow(diffPanel, 'recovery_note').getByRole('cell').nth(1)).toHaveText(
        REDACTED_MASK,
    );
    await expect(diffRow(diffPanel, 'recovery_note').getByRole('cell').nth(2)).toHaveText(
        REDACTED_MASK,
    );
    await expect(diffRow(diffPanel, 'api_secret').getByRole('cell').nth(1)).toHaveText(
        REDACTED_MASK,
    );
    await expect(diffRow(diffPanel, 'api_secret').getByRole('cell').nth(2)).toHaveText(
        REDACTED_MASK,
    );

    for (const secret of expected.sensitiveValues) {
        await expect(panel).not.toContainText(secret);
    }
}

test.describe('DX FormDebugInspector and FieldPlayground', () => {
    test('redacts sensitive fields across state/diff tabs, hides raw contextToken, autofills, and restores focus on Escape', async ({
        page,
    }) => {
        const { pageErrors, consoleErrors } = trackBrowserErrors(page);

        await page.goto('/demo/drafts-and-autosave');

        const rawContextToken = await readContextTokenForForm(page, DB_FORM_ID);
        const dbSection = page.locator('section[aria-labelledby="database-autosave-heading"]');
        const dbForm = dbSection.locator(`form[data-form-id="${DB_FORM_ID}"]`);

        await dbForm.getByLabel('Document Title').fill(INITIAL_TITLE);
        await dbForm.getByLabel('Recovery Note (Encrypted)').fill(INITIAL_RECOVERY_NOTE);
        await dbForm.getByLabel('API Secret (Never Persisted)').fill(INITIAL_API_SECRET);

        const toggleButton = await resolveInspectorToggle(page, dbSection, DB_FORM_ID);
        await expect(toggleButton).toBeVisible();
        await expect(toggleButton).toHaveAttribute('aria-expanded', 'false');

        await toggleButton.click();
        await expect(toggleButton).toHaveAttribute('aria-expanded', 'true');

        const panel = page.locator('[data-slot="debug-inspector-panel"]');
        await expect(panel).toBeVisible();
        await expect(panel).toContainText(DB_FORM_ID);
        await expect(panel).not.toContainText(rawContextToken);

        // State tab shows plaintext title and masks sensitive fields
        const stateTab = panel.getByRole('tab', { name: /^State\b/ });
        await expect(stateTab).toHaveAttribute('aria-selected', 'true');
        const stateJson = panel.locator('[data-slot="inspector-state-json"]');
        await assertStateJsonRedaction(stateJson, {
            title: INITIAL_TITLE,
            sensitiveValues: [INITIAL_RECOVERY_NOTE, INITIAL_API_SECRET, rawContextToken],
        });
        await expect(panel).not.toContainText(rawContextToken);

        // Diff tab shows plaintext title and masks both before/after for sensitive fields
        await assertDiffTabRedaction(panel, {
            title: INITIAL_TITLE,
            sensitiveValues: [INITIAL_RECOVERY_NOTE, INITIAL_API_SECRET, rawContextToken],
        });

        // Autofill sample data with deterministic seed and verify masking holds
        const autofillToolbar = panel.locator('[data-slot="inspector-autofill"]');
        await autofillToolbar.getByLabel('Autofill seed (optional)').fill(String(AUTOFILL_SEED));

        const fakeDataResponsePromise = page.waitForResponse(
            (res) =>
                res.url().includes(`/_form-builder/${DB_FORM_ID}/dev/fake-data`) &&
                res.request().method() === 'POST',
        );
        await autofillToolbar.getByRole('button', { name: 'Autofill Sample Data' }).click();
        const fakeDataResponse = await fakeDataResponsePromise;
        expect(fakeDataResponse.status()).toBe(200);

        const fakeData = (await fakeDataResponse.json()) as FakeDataApiResponse;
        expect(fakeData.seed).toBe(AUTOFILL_SEED);
        expect(fakeData.redactedPaths).toEqual(
            expect.arrayContaining(['recovery_note', 'api_secret']),
        );

        const filledTitle = String(fakeData.values.title ?? '');
        const filledRecoveryNote = String(fakeData.values.recovery_note ?? '');
        const filledApiSecret = String(fakeData.values.api_secret ?? '');
        const filledBody = String(fakeData.values.body ?? '');

        expect(filledTitle.length).toBeGreaterThan(0);
        expect(filledRecoveryNote.length).toBeGreaterThan(0);
        expect(filledApiSecret.length).toBeGreaterThan(0);
        expect(filledBody.length).toBeGreaterThan(0);

        await expect(autofillToolbar.getByRole('status')).toContainText(`seed ${AUTOFILL_SEED}`);
        await expect(dbForm.getByLabel('Document Title')).toHaveValue(filledTitle);
        await expect(dbForm.getByLabel('Recovery Note (Encrypted)')).toHaveValue(filledRecoveryNote);
        await expect(dbForm.getByLabel('API Secret (Never Persisted)')).toHaveValue(filledApiSecret);
        await expect(dbForm.getByLabel('Proposal Body')).toHaveValue(filledBody);

        // Diff tab remains redacted after autofill
        await assertDiffTabRedaction(panel, {
            title: filledTitle,
            sensitiveValues: [
                INITIAL_RECOVERY_NOTE,
                INITIAL_API_SECRET,
                filledRecoveryNote,
                filledApiSecret,
                rawContextToken,
            ],
        });

        // State tab remains redacted after autofill
        await stateTab.click();
        await assertStateJsonRedaction(stateJson, {
            title: filledTitle,
            sensitiveValues: [
                INITIAL_RECOVERY_NOTE,
                INITIAL_API_SECRET,
                filledRecoveryNote,
                filledApiSecret,
                rawContextToken,
            ],
        });
        await expect(panel).not.toContainText(rawContextToken);

        // Escape closes drawer and restores focus to the toggle button
        await page.keyboard.press('Escape');
        await expect(panel).toBeHidden();
        await expect(toggleButton).toHaveAttribute('aria-expanded', 'false');
        await expect(toggleButton).toBeFocused();

        expect(pageErrors).toEqual([]);
        expect(consoleErrors).toEqual([]);
    });

    test('renders all 21 built-in fields in playground and switches theme, density, dark preview, and error state', async ({
        page,
    }) => {
        const { pageErrors, consoleErrors } = trackBrowserErrors(page);

        await page.goto(PLAYGROUND_URL);

        const playground = page.locator('[data-slot="field-playground"]');
        await expect(playground).toBeVisible();
        await expect(playground.locator('[data-slot="playground-unregistered-badge"]')).toHaveCount(
            0,
        );

        await playground.getByLabel('Category').selectOption('built_in');
        await expect(playground.locator('[data-playground-field]')).toHaveCount(
            EXPECTED_BUILT_IN_KEYS.length,
        );
        for (const key of EXPECTED_BUILT_IN_KEYS) {
            await expect(playground.locator(`[data-playground-field="${key}"]`)).toBeVisible();
        }

        // Sensitive field sample JSON preview is masked
        const passwordCard = playground.locator('[data-playground-field="password"]');
        await passwordCard.getByText('Sample JSON').click();
        await expect(passwordCard.locator('[data-slot="playground-sample-json"]')).toHaveText(
            REDACTED_MASK,
        );

        const previewSurface = playground.locator('[data-slot="playground-preview-surface"]');

        // Switch theme preset to bordered
        const borderedButton = playground
            .getByRole('group', { name: 'Theme preset' })
            .getByRole('button', { name: /^bordered$/i });
        await borderedButton.click();
        await expect(borderedButton).toHaveAttribute('aria-pressed', 'true');
        await expect(previewSurface).toHaveAttribute('data-theme-preset', 'bordered');

        // Switch density to compact
        const compactButton = playground
            .getByRole('group', { name: 'Field density' })
            .getByRole('button', { name: /^compact$/i });
        await compactButton.click();
        await expect(compactButton).toHaveAttribute('aria-pressed', 'true');
        await expect(previewSurface).toHaveAttribute('data-density', 'compact');

        // Toggle scoped dark-mode preview
        const darkToggle = playground.getByRole('button', { name: /dark preview/i });
        await expect(darkToggle).toHaveAttribute('aria-pressed', 'false');
        await darkToggle.click();
        await expect(darkToggle).toHaveAttribute('aria-pressed', 'true');
        await expect(previewSurface).toHaveClass(/(?:^|\s)dark(?:\s|$)/);

        // Filter visual states to error
        await playground.getByLabel('State').selectOption('error');
        await expect(playground.locator('[data-playground-state]')).toHaveCount(
            EXPECTED_BUILT_IN_KEYS.length,
        );
        await expect(playground.locator('[data-playground-state="error"]')).toHaveCount(
            EXPECTED_BUILT_IN_KEYS.length,
        );
        await expect(playground.locator('[data-playground-state="default"]')).toHaveCount(0);
        await expect(
            playground
                .locator('[data-playground-field="text"]')
                .getByText('Sample validation error message.'),
        ).toBeVisible();

        expect(pageErrors).toEqual([]);
        expect(consoleErrors).toEqual([]);
    });

    test('serves playground JSON API with no-store, noindex, 21 built-in fields, and masked sensitive previews', async ({
        request,
    }) => {
        const response = await request.get(PLAYGROUND_JSON_URL);
        expect(response.status()).toBe(200);
        expect(response.headers()['cache-control']).toContain('no-store');
        expect(response.headers()['x-robots-tag']).toContain('noindex');
        expect(response.headers()['content-type']).toContain('application/json');

        const body = (await response.json()) as PlaygroundApiResponse;
        expect(['local', 'testing']).toContain(body.environment);
        expect(body.themes).toEqual(expect.arrayContaining(['default', 'minimal', 'bordered']));
        expect(body.densities).toEqual(
            expect.arrayContaining(['compact', 'comfortable', 'spacious']),
        );
        expect(body.states).toEqual(
            expect.arrayContaining([
                'default',
                'filled',
                'disabled',
                'readonly',
                'loading',
                'warning',
                'error',
            ]),
        );

        const builtInFields = body.fields.filter((field) => field.category === 'built_in');
        expect(builtInFields).toHaveLength(EXPECTED_BUILT_IN_KEYS.length);
        const builtInKeys = builtInFields.map((field) => field.key);
        expect(builtInKeys).toEqual(expect.arrayContaining([...EXPECTED_BUILT_IN_KEYS]));

        const sensitiveFields = body.fields.filter(
            (field) => field.isSensitive || field.key === 'password',
        );
        expect(sensitiveFields.length).toBeGreaterThan(0);
        for (const sensitiveField of sensitiveFields) {
            expect(sensitiveField.isSensitive).toBe(true);
            expect(sensitiveField.sampleValue).toBe(REDACTED_MASK);
        }

        expect(body.registeredForms.map((form) => form.id)).toContain(DB_FORM_ID);
    });
});
