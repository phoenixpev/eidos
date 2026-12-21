import { expect, test, type Page } from '@playwright/test';

const REVIEW_FORM_ID = 'workflow-review-form';
const EXTENSIBILITY_FORM_ID = 'custom-extensibility-form';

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

async function readFieldConsentText(
    page: Page,
    propKey: string,
    fieldPath: string,
): Promise<string | null> {
    return page.evaluate(
        ({ targetPropKey, targetFieldPath }) => {
            const pageEl = document.querySelector('[data-page]');
            const raw = pageEl?.getAttribute('data-page');
            if (!raw) {
                return null;
            }
            const parsed = JSON.parse(raw) as {
                props?: Record<string, { schema?: unknown[] }>;
            };
            const form = parsed.props?.[targetPropKey];
            if (!form || !Array.isArray(form.schema)) {
                return null;
            }

            const queue: unknown[] = [...form.schema];
            while (queue.length > 0) {
                const node = queue.shift();
                if (!node || typeof node !== 'object') {
                    continue;
                }
                const record = node as {
                    path?: string;
                    props?: { consentText?: string | null };
                    children?: unknown[];
                    schema?: unknown[];
                };
                if (record.path === targetFieldPath) {
                    return typeof record.props?.consentText === 'string'
                        ? record.props.consentText
                        : null;
                }
                if (Array.isArray(record.children)) {
                    queue.push(...record.children);
                }
                if (Array.isArray(record.schema)) {
                    queue.push(...record.schema);
                }
            }
            return null;
        },
        { targetPropKey: propKey, targetFieldPath: fieldPath },
    );
}

test.describe('Workflows, comparison diffs, reviews, and extensibility', () => {
    test('renders FormComparisonView with icon+text status badges and filters changes accurately', async ({
        page,
    }) => {
        const { pageErrors, consoleErrors } = trackBrowserErrors(page);

        await page.goto('/demo/workflows');

        const comparison = page.locator('[data-slot="form-comparison-view"]');
        await expect(comparison).toBeVisible();

        const table = comparison.getByRole('table');
        await expect(table).toBeVisible();
        await expect(table.getByRole('columnheader', { name: 'Field' })).toBeVisible();
        await expect(table.getByRole('columnheader', { name: 'Status' })).toBeVisible();
        await expect(table.getByRole('columnheader', { name: 'Original' })).toBeVisible();
        await expect(table.getByRole('columnheader', { name: 'Proposed' })).toBeVisible();

        const bodyRows = table.locator('tbody tr[data-comparison-row]');
        await expect(bodyRows).toHaveCount(6);
        await expect(comparison.getByRole('status')).toHaveText('3 changes of 6 fields');

        // Changed rows render icon + text badges and original vs proposed values
        const budgetRow = comparison.locator('tr[data-comparison-row="budget_amount"]');
        await expect(budgetRow).toHaveAttribute('data-status', 'changed');
        const budgetBadge = budgetRow.locator('[data-slot="comparison-status-badge"]');
        await expect(budgetBadge.locator('svg[aria-hidden="true"]')).toHaveCount(1);
        await expect(budgetBadge).toContainText('Changed');
        await expect(budgetRow.locator('[data-comparison-col="original"]')).toContainText('95000');
        await expect(budgetRow.locator('[data-comparison-col="proposed"]')).toContainText('120000');

        const priorityRow = comparison.locator('tr[data-comparison-row="priority"]');
        await expect(priorityRow).toHaveAttribute('data-status', 'changed');
        await expect(priorityRow.locator('[data-slot="comparison-status-badge"]')).toContainText(
            'Changed',
        );

        const scopeRow = comparison.locator('tr[data-comparison-row="scope_summary"]');
        await expect(scopeRow).toHaveAttribute('data-status', 'changed');

        // Unchanged rows also carry icon + text badges
        for (const path of ['project_name', 'department', 'consent_terms']) {
            const row = comparison.locator(`tr[data-comparison-row="${path}"]`);
            await expect(row).toHaveAttribute('data-status', 'unchanged');
            const badge = row.locator('[data-slot="comparison-status-badge"]');
            await expect(badge.locator('svg[aria-hidden="true"]')).toHaveCount(1);
            await expect(badge).toContainText('Unchanged');
        }

        // Toggle "Show changes only"
        const filterToggle = comparison.getByLabel('Show changes only');
        await expect(filterToggle).not.toBeChecked();
        await filterToggle.check();

        await expect(bodyRows).toHaveCount(3);
        await expect(comparison.getByRole('status')).toHaveText('Showing 3 changes of 6 fields');
        await expect(comparison.locator('tr[data-status="unchanged"]')).toHaveCount(0);
        await expect(comparison.locator('tr[data-status="changed"]')).toHaveCount(3);

        // Toggle off restores unchanged rows
        await filterToggle.uncheck();
        await expect(bodyRows).toHaveCount(6);
        await expect(comparison.getByRole('status')).toHaveText('3 changes of 6 fields');

        expect(pageErrors).toEqual([]);
        expect(consoleErrors).toEqual([]);
    });

    test('renders WorkflowReviewForm consent metadata, workflow badges, and Escape-dismissible review popover with no nested forms', async ({
        page,
    }) => {
        const { pageErrors, consoleErrors } = trackBrowserErrors(page);

        await page.goto('/demo/workflows');

        // No nested <form> anywhere on the page
        await expect(page.locator('form form')).toHaveCount(0);

        const statusBadges = page.getByRole('list', { name: 'Workflow status badges' });
        await expect(statusBadges).toContainText('Reviewer mode');
        await expect(statusBadges).toContainText('Handoff enabled');

        const reviewForm = page.locator(`form[data-form-id="${REVIEW_FORM_ID}"]`);
        await expect(reviewForm).toBeVisible();

        // Consent checkbox renders label, description, and interpolated consent text; serialized schema carries template
        const consentCheckbox = reviewForm.getByRole('checkbox', { name: 'Review Terms Consent' });
        await expect(consentCheckbox).toBeVisible();
        await expect(
            reviewForm.getByText(
                'Captures an immutable server-side consent snapshot with the interpolated project name.',
            ),
        ).toBeVisible();
        const renderedConsentText = reviewForm.locator('[data-slot="checkbox-consent-text"]');
        await expect(renderedConsentText).toBeVisible();
        await expect(renderedConsentText).toContainText(
            'I agree to the review terms for Q1 Platform Modernization.',
        );
        await consentCheckbox.check();
        await expect(consentCheckbox).toBeChecked();

        const consentTextTemplate = await readFieldConsentText(
            page,
            'reviewForm',
            'consent_terms',
        );
        expect(consentTextTemplate).toBe('I agree to the review terms for {{ project_name }}.');

        // Review badge/popover UX: opens cleanly, has no nested <form>, Escape dismisses & restores focus
        const reviewTrigger = reviewForm
            .locator('[data-slot="field-review-trigger"][aria-label$="for Proposed Budget"]')
            .first();
        await expect(reviewTrigger).toBeVisible();
        await expect(reviewTrigger).toHaveAttribute('aria-expanded', 'false');

        await reviewTrigger.click();
        await expect(reviewTrigger).toHaveAttribute('aria-expanded', 'true');

        const popover = page.locator('[data-slot="field-review-popover"]');
        await expect(popover).toBeVisible();
        await expect(popover).toContainText('Review: Proposed Budget');
        await expect(popover.locator('form')).toHaveCount(0);
        await expect(page.locator('form form')).toHaveCount(0);

        await page.keyboard.press('Escape');
        await expect(popover).toBeHidden();
        await expect(reviewTrigger).toHaveAttribute('aria-expanded', 'false');
        await expect(reviewTrigger).toBeFocused();

        expect(pageErrors).toEqual([]);
        expect(consoleErrors).toEqual([]);
    });

    test('exercises custom StarRatingField, beta_notes feature flag, hidden honeypot, and telemetry summary on /demo/extensibility', async ({
        page,
    }) => {
        const { pageErrors, consoleErrors } = trackBrowserErrors(page);

        // Feature flag enabled
        await page.goto('/demo/extensibility?beta_notes=1');

        const form = page.locator(`form[data-form-id="${EXTENSIBILITY_FORM_ID}"]`);
        await expect(form).toBeVisible();

        const flagsSection = page.locator('section[aria-labelledby="feature-flags-heading"]');
        await expect(flagsSection).toContainText('Beta notes');
        await expect(flagsSection).toContainText('Enabled');
        await expect(form.getByLabel('Beta Notes (Feature-Flagged)')).toBeVisible();

        // Custom StarRatingField keyboard interaction
        const starGroup = form.getByRole('radiogroup', { name: 'Custom Plugin Rating' });
        await expect(starGroup).toBeVisible();
        const star4 = starGroup.getByRole('radio', { name: '4 of 5 stars' });
        await expect(star4).toHaveAttribute('aria-checked', 'true');
        const starReadout = form.locator('[data-slot="star-rating-readout"]');
        await expect(starReadout).toHaveText('4 / 5');

        await star4.focus();
        await page.keyboard.press('ArrowRight');
        await expect(starGroup.getByRole('radio', { name: '5 of 5 stars' })).toHaveAttribute(
            'aria-checked',
            'true',
        );
        await expect(starReadout).toHaveText('5 / 5');

        await page.keyboard.press('ArrowLeft');
        await page.keyboard.press('ArrowLeft');
        await expect(starGroup.getByRole('radio', { name: '3 of 5 stars' })).toHaveAttribute(
            'aria-checked',
            'true',
        );
        await expect(starReadout).toHaveText('3 / 5');

        await page.keyboard.press('Home');
        await expect(starGroup.getByRole('radio', { name: '1 of 5 stars' })).toHaveAttribute(
            'aria-checked',
            'true',
        );
        await expect(starReadout).toHaveText('1 / 5');

        await page.keyboard.press('End');
        await expect(starGroup.getByRole('radio', { name: '5 of 5 stars' })).toHaveAttribute(
            'aria-checked',
            'true',
        );
        await expect(starReadout).toHaveText('5 / 5');

        // Honeypot stays visually hidden with aria-hidden="true"
        const honeypot = form.locator('[data-slot="spam-honeypot"]');
        await expect(honeypot).toHaveAttribute('aria-hidden', 'true');
        const honeypotInput = honeypot.locator('input[type="text"]');
        await expect(honeypotInput).toHaveAttribute('aria-hidden', 'true');
        await expect(honeypotInput).toHaveAttribute('tabindex', '-1');
        const honeypotBox = await honeypot.boundingBox();
        expect(honeypotBox).not.toBeNull();
        expect(honeypotBox!.width).toBeLessThanOrEqual(1);
        expect(honeypotBox!.height).toBeLessThanOrEqual(1);
        expect(honeypotBox!.x).toBeLessThan(0);

        // Telemetry summary panel renders cleanly
        const telemetrySection = page.locator('section[aria-labelledby="telemetry-status-heading"]');
        await expect(telemetrySection).toContainText('Active');
        await expect(telemetrySection).toContainText(
            `/_form-builder/${EXTENSIBILITY_FORM_ID}/telemetry`,
        );
        await expect(telemetrySection.locator('pre')).toContainText('counts');
        await expect(telemetrySection).not.toContainText('NaN');

        // Feature flag disabled hides beta_notes
        await page.goto('/demo/extensibility?beta_notes=0');
        await expect(flagsSection).toContainText('Disabled');
        await expect(form.getByLabel('Beta Notes (Feature-Flagged)')).toHaveCount(0);

        expect(pageErrors).toEqual([]);
        expect(consoleErrors).toEqual([]);
    });

    test('surfaces a friendly JSON error alert when clicking Export PDF with null PDF driver', async ({
        page,
    }) => {
        const { pageErrors, consoleErrors } = trackBrowserErrors(page);

        await page.goto('/demo/extensibility');
        expect(pageErrors).toEqual([]);
        expect(consoleErrors).toEqual([]);

        const pdfSection = page.locator('section[aria-labelledby="pdf-export-heading"]');
        const exportButton = pdfSection.getByRole('button', { name: 'Export PDF' });
        await expect(exportButton).toBeEnabled();

        const pdfResponsePromise = page.waitForResponse(
            (res) =>
                res.url().includes(`/_form-builder/${EXTENSIBILITY_FORM_ID}/pdf`) &&
                res.request().method() === 'POST',
        );
        await exportButton.click();
        const pdfResponse = await pdfResponsePromise;

        // PdfDriverNotConfiguredException returns client-safe HTTP 500 JSON (locked by PdfExportTest).
        expect(pdfResponse.headers()['content-type']).toContain('application/json');
        expect(pdfResponse.status()).toBe(500);
        const payload = (await pdfResponse.json()) as { error?: string; message?: string };
        expect(payload.error).toBe('pdf_driver_not_configured');
        expect(payload.message).toBe('PDF export driver is not configured.');

        const rawBody = JSON.stringify(payload);
        expect(rawBody).not.toContain('config/form-builder.php');
        expect(rawBody).not.toContain('dompdf/dompdf');

        await expect(pdfSection.getByRole('alert')).toHaveText(
            'PDF export driver is not configured.',
        );
        expect(pageErrors).toEqual([]);
    });
});
