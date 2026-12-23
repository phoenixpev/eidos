import { expect, gotoAndAssertOk, test } from './a11y/axe-fixture';

test.describe('Wave 4F inbox, conflict resolution, and blank print links', () => {
    test('renders FormSubmissionInbox, manages filter presets, and resolves 3-way field conflicts', async ({
        page,
    }) => {
        await gotoAndAssertOk(page, '/demo/inbox');

        await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);

        const inbox = page.locator('[data-slot="inbox"]');
        await expect(inbox).toBeVisible();
        await expect(inbox.getByRole('table')).toBeVisible();

        // Filter status tabs trigger a scoped Inertia reload against /demo/inbox
        const statusNav = inbox.getByRole('navigation', { name: 'Filter by status' });
        await expect(statusNav).toBeVisible();
        const allTab = statusNav.getByRole('button', { name: 'All', exact: true });
        const submittedTab = statusNav.getByRole('button', { name: /^Submitted\b/i });
        const reloadPromise = page.waitForResponse(
            (res) => res.url().includes('/demo/inbox') && res.request().method() === 'GET',
        );
        await submittedTab.click();
        const reloadRes = await reloadPromise;
        expect(reloadRes.status()).toBeLessThan(400);
        await reloadRes.finished();
        // Wait for Inertia props reconciliation and confirm Submitted stays sticky (no snap-back to All)
        await expect(page).toHaveURL(/[?&]status/);
        await page.evaluate(
            () =>
                new Promise<void>((resolve) => {
                    requestAnimationFrame(() => requestAnimationFrame(() => resolve()));
                }),
        );
        await expect(submittedTab).toHaveAttribute('aria-pressed', 'true');
        await expect(allTab).toHaveAttribute('aria-pressed', 'false');

        // Saved filter presets: apply system preset and save a new custom preset
        const presetsSection = page.locator('section[aria-labelledby="filter-presets-heading"]');
        const presetsWidget = presetsSection.locator('[data-slot="filter-presets"]');
        await expect(presetsWidget).toBeVisible();

        await presetsWidget.getByRole('combobox', { name: 'Saved filters' }).click();
        const overdueOption = page.getByRole('option', { name: 'Overdue reviews' });
        await expect(overdueOption).toBeVisible();
        await overdueOption.click();
        await expect(
            presetsWidget.locator('span[role="status"]'),
        ).toContainText('sys-overdue');
        await expect(
            presetsSection.locator('p').filter({ hasText: 'Applied filter preset' }),
        ).toContainText('sys-overdue');
        await expect(
            presetsWidget.getByRole('button', { name: 'Manage active filter preset' }),
        ).toBeVisible();

        await presetsWidget.getByRole('button', { name: /Save current filters/i }).click();
        const saveDialog = page.getByRole('dialog', { name: 'Save current filters' });
        await expect(saveDialog).toBeVisible();
        await saveDialog.getByLabel('Preset name').fill('Urgent queue');
        await saveDialog.getByRole('button', { name: 'Save' }).click();
        await expect(saveDialog).toBeHidden();
        await expect(
            presetsWidget.locator('span[role="status"]'),
        ).toContainText('Urgent queue');
        await expect(
            presetsSection.locator('p').filter({ hasText: 'Saved preset' }),
        ).toContainText('Urgent queue');

        // Conflict resolution dialog: validation gate, masked safety, auto-merged summary, and 3-way apply
        const conflictSection = page.locator('section[aria-labelledby="conflict-resolution-heading"]');
        await conflictSection.getByRole('button', { name: 'Open conflict resolver' }).click();

        const dialog = page.getByRole('dialog', { name: 'Resolve conflicting changes' });
        await expect(dialog).toBeVisible();

        // Submitting while conflicts remain unresolved keeps dialog open and announces alert
        await dialog.getByRole('button', { name: 'Apply and resubmit' }).click();
        await expect(dialog.getByRole('alert')).toContainText(
            'Resolve all conflicts before resubmitting',
        );
        await expect(dialog).toBeVisible();

        // Masked conflicting field hides theirs value and disallows direct editing
        const maskedRow = dialog.locator('[data-conflict-row="bank_account"]');
        await expect(maskedRow).toContainText('••••');
        await expect(maskedRow).toContainText('Changed (hidden)');
        await expect(maskedRow.getByRole('radio', { name: 'Edit' })).toHaveCount(0);

        // Auto-merged summary expands cleanly
        await dialog.getByText('Merged automatically (1)').click();
        await expect(dialog.getByText('Department')).toBeVisible();

        // Resolve both conflicts (edit budget_amount, keep mine for bank_account)
        const budgetRow = dialog.locator('[data-conflict-row="budget_amount"]');
        await budgetRow.getByRole('radio', { name: 'Edit' }).click();
        await budgetRow.getByLabel('Edited value for Approved budget').fill('118000');
        await maskedRow.getByRole('radio', { name: 'Keep mine' }).click();

        await dialog.getByRole('button', { name: 'Apply and resubmit' }).click();
        await expect(dialog).toBeHidden();
        await expect(conflictSection.getByRole('status')).toContainText(
            'Resolved 2 conflicting field(s)',
        );
    });

    test('renders blank printable link on /demo/wizard', async ({ page }) => {
        await gotoAndAssertOk(page, '/demo/wizard');

        const printLink = page.locator('[data-slot="blank-print-button"]');
        await expect(printLink).toBeVisible();
        await expect(printLink).toHaveAttribute('target', '_blank');
        await expect(printLink).toHaveAttribute('rel', 'noopener noreferrer');
        await expect(printLink).toHaveAttribute(
            'href',
            /\/_form-builder\/onboarding-wizard-form\/print\/blank/,
        );
    });

    test('renders blank printable link on /demo/kitchen-sink', async ({ page }) => {
        await gotoAndAssertOk(page, '/demo/kitchen-sink');

        const printLink = page.locator('[data-slot="blank-print-button"]');
        await expect(printLink).toBeVisible();
        await expect(printLink).toHaveAttribute('target', '_blank');
        await expect(printLink).toHaveAttribute('rel', 'noopener noreferrer');
        await expect(printLink).toHaveAttribute(
            'href',
            /\/_form-builder\/kitchen-sink-form\/print\/blank/,
        );
    });
});
