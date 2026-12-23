import { expect, gotoAndAssertOk, test } from './a11y/axe-fixture';

const EXPECTED_INSPECTOR_TABS = [
    /^State\b/,
    /^Diff\b/,
    /^Conditions\b/,
    /^Formulas\b/,
    /^Network\b/,
    /^Deprecations\b/,
    /^Preview as\b/,
    /^Graph\b/,
] as const;

test.describe('Wave 4F headless core, analytics, dev tooling, and AI assist', () => {
    test('evaluates pure v2 formulas and conditions live on /demo/headless', async ({ page }) => {
        await gotoAndAssertOk(page, '/demo/headless');

        await expect(page.getByRole('heading', { level: 1, name: 'Headless core' })).toBeVisible();

        const inputs = page.locator('section[aria-labelledby="headless-inputs-heading"]');
        const evaluator = page.locator('section[aria-labelledby="headless-evaluator-heading"]');
        const resultStatus = evaluator.getByRole('status');

        // Default: round(240 * (1 - 15 / 100) * (1 + 8.5 / 100), 2) = 221.34
        await expect(resultStatus).toContainText('221.34');

        // Change inputs: round(200 * (1 - 0 / 100) * (1 + 10 / 100), 2) = 220
        await inputs.getByLabel('subtotal').fill('200');
        await inputs.getByLabel('discountPct').fill('0');
        await inputs.getByLabel('taxRate').fill('10');
        await expect(resultStatus).toContainText('220');

        // Toggle condition inputs and verify live AST evaluation
        const vipRule = evaluator.getByRole('listitem').filter({ hasText: 'VIP and subtotal >= 100' });
        const naRule = evaluator.getByRole('listitem').filter({ hasText: 'Country in [US, CA]' });
        const highValueRule = evaluator
            .getByRole('listitem')
            .filter({ hasText: 'Subtotal > 500 or VIP' });

        await expect(vipRule).toContainText('true');
        await expect(naRule).toContainText('true');
        await expect(highValueRule).toContainText('true');

        await inputs.getByLabel('isVip').uncheck();
        await expect(vipRule).toContainText('false');
        await expect(highValueRule).toContainText('false');

        await inputs.getByLabel('country').selectOption('GB');
        await expect(naRule).toContainText('false');

        // Syntax error renders accessible alert without crashing the page
        await evaluator.getByLabel(/Expression/i).fill('round(');
        await expect(evaluator.getByRole('alert')).toBeVisible();

        await expect(
            page.locator('section[aria-labelledby="headless-limits-heading"]'),
        ).toBeVisible();
        await expect(page.locator('section[aria-labelledby="headless-ops-heading"]')).toBeVisible();
        await expect(page.locator('section[aria-labelledby="headless-fns-heading"]')).toBeVisible();
    });

    test('switches Analytics tabs with ArrowRight and suppresses low-volume cells on /demo/analytics', async ({
        page,
    }) => {
        await gotoAndAssertOk(page, '/demo/analytics');

        await expect(page.getByRole('heading', { level: 1, name: 'Analytics' })).toBeVisible();

        const dashboard = page.locator('[data-slot="analytics-dashboard"]');
        await expect(dashboard).toBeVisible();

        // Low-volume rows must be k-anonymity suppressed ("—" with .sr-only "Not enough data" + legend)
        await expect(dashboard.locator('[title="Not enough data"]')).toHaveCount(0);
        await expect(dashboard.locator('[aria-label="Not enough data"]')).toHaveCount(0);
        const suppressedLabels = dashboard.locator('span.sr-only', {
            hasText: 'Not enough data',
        });
        expect(await suppressedLabels.count()).toBeGreaterThanOrEqual(1);
        const firstSuppressedCell = suppressedLabels.first().locator('..');
        await expect(firstSuppressedCell).toContainText('—');
        await expect(firstSuppressedCell).toContainText('Not enough data');
        await expect(dashboard).toContainText('indicates suppressed data');

        // Keyboard roving tab navigation switches to Experiment report
        const overviewTab = page.getByRole('tab', { name: 'Overview & funnel' });
        const experimentTab = page.getByRole('tab', { name: 'Experiment report' });

        await overviewTab.focus();
        await expect(overviewTab).toHaveAttribute('aria-selected', 'true');
        await page.keyboard.press('ArrowRight');

        await expect(experimentTab).toBeFocused();
        await expect(experimentTab).toHaveAttribute('aria-selected', 'true');
        const experimentReport = page.locator('[data-slot="experiment-report"]');
        await expect(experimentReport).toBeVisible();
        await expect(
            experimentReport.getByRole('note', { name: 'Statistical caveats' }),
        ).toBeVisible();

        // ArrowLeft returns cleanly to Overview & funnel
        await page.keyboard.press('ArrowLeft');
        await expect(overviewTab).toBeFocused();
        await expect(overviewTab).toHaveAttribute('aria-selected', 'true');
        await expect(dashboard).toBeVisible();
    });

    test('exercises FormDependencyGraph, FieldPlayground readiness, and 8-tab FormDebugInspector on /demo/dev-tooling', async ({
        page,
    }) => {
        await gotoAndAssertOk(page, '/demo/dev-tooling');

        await expect(page.getByRole('heading', { level: 1, name: 'Dev tooling' })).toBeVisible();

        // Tab 1: FormDependencyGraph
        const graph = page.locator('[data-slot="dependency-graph"]');
        await expect(graph).toBeVisible();

        const viewModeGroup = graph.getByRole('group', { name: 'Graph view mode' });
        const listBtn = viewModeGroup.getByRole('button', { name: 'List' });
        const diagramBtn = viewModeGroup.getByRole('button', { name: 'Diagram' });
        await listBtn.click();
        await expect(listBtn).toHaveAttribute('aria-pressed', 'true');
        await diagramBtn.click();
        await expect(diagramBtn).toHaveAttribute('aria-pressed', 'true');

        // Select a dependency node row in the accessible grid to open live explain trace
        const graphGrid = graph.getByRole('grid', { name: 'Dependency graph table' });
        const firstDataRow = graphGrid.locator('tbody tr[role="row"]').first();
        await firstDataRow.click();
        await expect(graph.locator('[data-slot="graph-explain"]')).toBeVisible();

        // Tab 2: FieldPlayground readiness
        await page.getByRole('tab', { name: 'Field playground' }).click();
        const playground = page.locator('[data-slot="field-playground"]');
        await expect(playground).toBeVisible();
        await expect(playground).toHaveAttribute('data-playground-ready', 'true');

        // Tab 3: FormDebugInspector with all 8 tabs including preview-as and graph
        await page.getByRole('tab', { name: 'Debug inspector' }).click();
        const toggle = page.locator('[data-slot="debug-inspector-toggle"]');
        await expect(toggle).toBeVisible();
        await toggle.click();

        const panel = page.locator('[data-slot="debug-inspector-panel"]');
        await expect(panel).toBeVisible();

        const inspectorTabs = panel.getByRole('tab');
        await expect(inspectorTabs).toHaveCount(EXPECTED_INSPECTOR_TABS.length);
        for (let i = 0; i < EXPECTED_INSPECTOR_TABS.length; i += 1) {
            const pattern = EXPECTED_INSPECTOR_TABS[i];
            if (pattern) {
                await expect(inspectorTabs.nth(i)).toHaveText(pattern);
            }
        }

        // Lazy Preview-as tab
        await panel.getByRole('tab', { name: /^Preview as\b/ }).click();
        const previewAsPanel = panel.locator('[data-slot="preview-as-panel"]');
        await expect(previewAsPanel).toBeVisible();
        await expect(
            previewAsPanel.getByRole('combobox', { name: /Preview as persona or user/i }),
        ).toBeVisible();

        // Lazy Graph tab
        await panel.getByRole('tab', { name: /^Graph\b/ }).click();
        await expect(panel.locator('[data-slot="dependency-graph"]')).toBeVisible();

        // Escape closes inspector and restores focus to toggle button
        await page.keyboard.press('Escape');
        await expect(panel).toBeHidden();
        await expect(toggle).toBeFocused();
    });

    test('enforces consent gate, zero auto-apply, and explicit extraction review confirmation on /demo/ai-assist', async ({
        page,
    }) => {
        await gotoAndAssertOk(page, '/demo/ai-assist');

        await expect(page.getByRole('heading', { level: 1, name: 'AI assist' })).toBeVisible();

        const consentSection = page.locator('section[aria-labelledby="ai-consent-heading"]');
        const suggestSection = page.locator('section[aria-labelledby="ai-suggest-heading"]');
        const extractSection = page.locator('section[aria-labelledby="ai-extract-heading"]');

        // Consent notice is visible and blocks suggest trigger until explicitly accepted
        const consentNotice = consentSection.locator('[data-slot="ai-consent-notice"]');
        await expect(consentNotice).toBeVisible();

        const suggestBtn = suggestSection.locator('[data-form-action="ai-suggest"]');
        await expect(suggestBtn).toBeDisabled();

        const categoryInput = suggestSection.getByLabel(/Category \(applied only after/i);
        await expect(categoryInput).toHaveValue('');

        // Open review dialog BEFORE consent to confirm blocked field + disabled confirm action
        await extractSection.getByRole('button', { name: 'Open extraction review' }).click();
        const reviewDialog = page.getByRole('alertdialog');
        await expect(reviewDialog).toBeVisible();

        const confirmBtn = reviewDialog.locator('[data-form-action="ai-review-confirm"]');
        await expect(confirmBtn).toBeDisabled();
        await expect(
            reviewDialog.getByRole('checkbox', { name: 'Apply Tax registration ID' }),
        ).toBeDisabled();
        await expect(reviewDialog).toContainText('Blocked');
        await expect(reviewDialog).toContainText('Overwrites edit');

        // Accept consent inside the review dialog, verify notice/checkbox stay mounted & focused, then confirm
        const dialogConsentCheckbox = reviewDialog.getByRole('checkbox', {
            name: 'I understand and want to generate AI suggestions for review',
        });
        await dialogConsentCheckbox.click();
        // FormAiReviewDialog keeps its inline consent notice mounted once accepted so focus never drops and consent stays revocable.
        await expect(reviewDialog.locator('[data-slot="ai-consent-notice"]')).toBeVisible();
        await expect(dialogConsentCheckbox).toBeChecked();
        await expect(dialogConsentCheckbox).toBeFocused();
        await expect(confirmBtn).toBeEnabled();
        await confirmBtn.click();
        await expect(reviewDialog).toBeHidden();
        await expect(
            consentSection.getByRole('checkbox', {
                name: 'I understand and want to generate AI suggestions for review',
            }),
        ).toBeChecked();
        await expect(extractSection).toContainText(
            'Confirmed extraction review for: vendor_name, invoice_total.',
        );
        await expect(extractSection).not.toContainText(
            'Confirmed extraction review for: vendor_name, invoice_total, tax_registration_id',
        );

        // Consent is now accepted: generating suggestions must NEVER auto-apply to Category
        await expect(suggestBtn).toBeEnabled();
        await suggestBtn.click();

        const suggestionsList = suggestSection.getByRole('list', {
            name: 'Proposed AI suggestions',
        });
        await expect(suggestionsList).toBeVisible();
        await expect(categoryInput).toHaveValue('');

        // Explicit Apply click updates Category
        await suggestionsList
            .getByRole('button', { name: 'Apply suggestion Billing & PDF exports' })
            .click();
        await expect(categoryInput).toHaveValue('Billing & PDF exports');
    });
});
