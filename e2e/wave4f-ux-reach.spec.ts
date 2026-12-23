import { expect, gotoAndAssertOk, test } from './a11y/axe-fixture';

test.describe('Wave 4F UX reach, embed, branding, and i18n/RTL', () => {
    test('renders /demo/task-list with plain-text locked tasks, enabled submit, check-answers inline edit, and completion unlock', async ({
        page,
    }) => {
        await gotoAndAssertOk(page, '/demo/task-list');

        await expect(page.getByRole('heading', { level: 1, name: /Task list/i })).toBeVisible();

        const printLink = page.locator('[data-slot="blank-print-button"]');
        await expect(printLink).toBeVisible();
        await expect(printLink).toHaveAttribute('target', '_blank');
        await expect(printLink).toHaveAttribute('rel', 'noopener noreferrer');

        const hubSection = page.locator('section[aria-labelledby="task-list-hub-heading"]');
        const lockedItems = hubSection.locator(
            '[data-slot="task-list-item"][data-state="cannot_start_yet"]',
        );
        const lockedCount = await lockedItems.count();
        expect(lockedCount).toBeGreaterThanOrEqual(1);

        // Locked prerequisite tasks must render as plain text (never links or buttons)
        for (let i = 0; i < lockedCount; i += 1) {
            const item = lockedItems.nth(i);
            await expect(item.getByRole('link')).toHaveCount(0);
            await expect(item.getByRole('button')).toHaveCount(0);
            await expect(item.locator('[data-slot="task-status-tag"]')).toHaveText(
                'Cannot start yet',
            );
        }

        // Submit remains enabled so clicking surfaces incomplete required sections
        const submitButton = hubSection.getByRole('button', { name: 'Submit application' });
        await expect(submitButton).toBeEnabled();
        await submitButton.click();

        const errorSummary = hubSection.locator('[data-slot="task-list-error-summary"]');
        await expect(errorSummary).toBeVisible();
        await expect(errorSummary).toContainText('Complete all required sections before submitting');
        await expect(errorSummary.getByRole('link', { name: 'Incident summary' })).toHaveCount(0);
        await expect(errorSummary.getByText(/^Incident summary/)).toBeVisible();

        // Open first available task in Check your answers mode and edit inline
        const claimantTaskLink = hubSection
            .locator('[data-form-task="claimant_details"]')
            .getByRole('link', { name: 'Your details' });
        await claimantTaskLink.click();

        const checkAnswers = hubSection.locator('[data-slot="task-check-answers"]');
        await expect(checkAnswers).toBeVisible();
        await checkAnswers.locator('[data-form-change-link="full_name"]').click();

        await hubSection.getByLabel(/Update full name/i).fill('Jordan Rivera');
        await hubSection.getByRole('button', { name: 'Apply change' }).click();
        await expect(checkAnswers.locator('[data-review-row="full_name"]')).toContainText(
            'Jordan Rivera',
        );

        // Mark completed and verify dependent task unlocks from cannot_start_yet
        await checkAnswers
            .locator('[data-slot="task-completion-question"]')
            .getByRole('radio', { name: /Yes, I've completed this section/i })
            .click();
        await checkAnswers.getByRole('button', { name: 'Save and return to task list' }).click();

        await expect(hubSection.locator('[data-form-task="claimant_details"]')).toHaveAttribute(
            'data-state',
            'completed',
        );
        const unlockedIncidentTask = hubSection.locator('[data-form-task="incident_summary"]');
        await expect(unlockedIncidentTask).not.toHaveAttribute('data-state', 'cannot_start_yet');
        await expect(
            unlockedIncidentTask.getByRole('link', { name: 'Incident summary' }),
        ).toBeVisible();

        // Downstream clear warning dialog opens and safely cancels
        await hubSection.getByRole('button', { name: 'Preview downstream clear warning' }).click();
        const downstreamDialog = page.getByRole('alertdialog', {
            name: 'Change operating region?',
        });
        await expect(downstreamDialog).toBeVisible();
        await downstreamDialog.getByRole('button', { name: 'Keep my answer' }).click();
        await expect(downstreamDialog).toBeHidden();
    });

    test('validates origins/redirects, toggles embed snippets, and logs envelopes on /demo/embed', async ({
        page,
    }) => {
        await gotoAndAssertOk(page, '/demo/embed');

        await expect(page.getByRole('heading', { level: 1, name: 'Embeddable forms' })).toBeVisible();

        const validators = page.locator('section[aria-labelledby="embed-validators-heading"]');
        const originInput = validators.getByLabel('Allowed parent origin');
        const redirectInput = validators.getByLabel('Candidate redirect URL');

        await expect(validators).toContainText('Valid exact origin');
        await validators.getByRole('button', { name: 'Test wildcard (*)' }).click();
        await expect(originInput).toHaveValue('*');
        await expect(validators).toContainText('Rejected:');

        await originInput.fill('https://user:pass@app.example.com');
        await expect(validators).toContainText('Rejected:');
        await originInput.fill('https://app.example.com');
        await expect(validators).toContainText('Valid exact origin');

        await expect(validators).toContainText('Safe http(s) redirect target.');
        await validators.getByRole('button', { name: 'Test javascript: URL' }).click();
        await expect(redirectInput).toHaveValue('javascript:alert(1)');
        await expect(validators).toContainText('Blocked:');

        await redirectInput.fill('https://app.example.com/done');
        await expect(validators).toContainText('Safe http(s) redirect target.');

        // Snippet toggle between iframe and custom element
        const snippetSection = page.locator('section[aria-labelledby="embed-snippet-heading"]');
        const snippetRegion = snippetSection.getByRole('region', { name: 'Generated embed code' });
        await expect(snippetRegion).toContainText('<iframe');
        await expect(snippetRegion).toContainText('sandbox=');

        const customElementBtn = snippetSection
            .getByRole('group', { name: 'Embed mode' })
            .getByRole('button', { name: '<eidos-form>' });
        await customElementBtn.click();
        await expect(customElementBtn).toHaveAttribute('aria-pressed', 'true');
        await expect(snippetRegion).toContainText('<eidos-form');

        // Message protocol simulator validates typed envelopes
        const simulator = page.locator('section[aria-labelledby="embed-simulator-heading"]');
        await expect(simulator).toContainText('No protocol messages recorded yet.');

        const msgTypes = ['ready', 'resize', 'step-change', 'submit-success', 'set-locale'] as const;
        for (const msgType of msgTypes) {
            await simulator.getByRole('button', { name: msgType, exact: true }).click();
        }

        const logEntries = simulator.getByRole('listitem');
        await expect(logEntries).toHaveCount(msgTypes.length);
        for (let i = 0; i < msgTypes.length; i += 1) {
            const entry = logEntries.nth(i);
            await expect(entry).toContainText('Valid');
            await expect(entry).toContainText('outbound');
            await expect(entry).toContainText('"source":"vendor-form-builder","version":1');
        }
    });

    test('switches OKLCH brand presets and renders <img>-only logos on /demo/branding', async ({
        page,
    }) => {
        await gotoAndAssertOk(page, '/demo/branding');

        await expect(page.getByRole('heading', { level: 1, name: 'Branding' })).toBeVisible();

        const preview = page.locator('section[aria-labelledby="branding-preview-heading"]');
        const tokensSection = page.locator('section[aria-labelledby="branding-tokens-heading"]');
        const contrastSection = page.locator('section[aria-labelledby="branding-contrast-heading"]');

        const initialLogo = preview.locator('img[data-slot="brand-logo"]');
        await expect(initialLogo).toBeVisible();
        // Brand header bar must render <img> only (never an inline <svg> logo)
        await expect(preview.locator(':scope > div').first().locator('svg')).toHaveCount(0);
        const initialSrc = await initialLogo.getAttribute('src');
        expect(initialSrc).toBeTruthy();

        const initialPrimaryToken = await preview.evaluate((el) =>
            el.style.getPropertyValue('--color-fb-primary').trim(),
        );
        expect(initialPrimaryToken).toMatch(/^oklch\(/i);
        await expect(tokensSection).toContainText('--color-fb-primary');
        await expect(tokensSection).toContainText(initialPrimaryToken);
        await expect(contrastSection.getByRole('table')).toBeVisible();
        await expect(contrastSection).toContainText('Pass');

        // Switch to the second preset and assert updated OKLCH token and <img> logo
        const presetButtons = page.getByRole('group', { name: 'Brand preset' }).getByRole('button');
        expect(await presetButtons.count()).toBeGreaterThanOrEqual(2);
        const secondPreset = presetButtons.nth(1);
        await secondPreset.click();
        await expect(secondPreset).toHaveAttribute('aria-pressed', 'true');

        const updatedPrimaryToken = await preview.evaluate((el) =>
            el.style.getPropertyValue('--color-fb-primary').trim(),
        );
        expect(updatedPrimaryToken).toMatch(/^oklch\(/i);
        expect(updatedPrimaryToken).not.toBe(initialPrimaryToken);

        const updatedLogo = preview.locator('img[data-slot="brand-logo"]');
        await expect(updatedLogo).toBeVisible();
        expect(await updatedLogo.getAttribute('src')).not.toBe(initialSrc);
    });

    test('switches en / es / ar locales and applies dir="rtl" on /demo/i18n', async ({ page }) => {
        await gotoAndAssertOk(page, '/demo/i18n');

        await expect(page.getByRole('heading', { level: 1, name: /i18n/i })).toBeVisible();

        const preview = page.locator('section[aria-labelledby="i18n-preview-heading"]');
        const metadata = page.locator('section[aria-label="Locale formatting metadata"]');
        const switcher = page.getByRole('combobox', { name: 'Preview locale' });

        await expect(preview).toHaveAttribute('lang', 'en');
        await expect(preview).toHaveAttribute('dir', 'ltr');
        await expect(metadata).toContainText('en · LTR');

        // Switch to Spanish (es) — LTR
        await switcher.click();
        await expect(page.getByRole('option', { name: 'English' })).toBeVisible();
        await expect(page.getByRole('option', { name: 'Español' })).toBeVisible();
        await expect(page.getByRole('option', { name: 'العربية' })).toBeVisible();
        await page.getByRole('option', { name: 'Español' }).click();

        await expect(preview).toHaveAttribute('lang', 'es');
        await expect(preview).toHaveAttribute('dir', 'ltr');
        await expect(metadata).toContainText('es · LTR');

        // Switch to Arabic (ar) — RTL
        await switcher.click();
        await page.getByRole('option', { name: 'العربية' }).click();

        await expect(preview).toHaveAttribute('lang', 'ar');
        await expect(preview).toHaveAttribute('dir', 'rtl');
        await expect(metadata).toContainText('ar · RTL');

        // Switch back to English (en) — LTR
        await switcher.click();
        await page.getByRole('option', { name: 'English' }).click();

        await expect(preview).toHaveAttribute('lang', 'en');
        await expect(preview).toHaveAttribute('dir', 'ltr');
    });
});
