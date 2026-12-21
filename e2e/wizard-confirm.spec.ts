import { expect, test } from '@playwright/test';

const WIZARD_VALIDATE_PATH = '/_form-builder/onboarding-wizard-form/validate';

test.describe('Multi-step wizard and confirmation dialog', () => {
    test('blocks invalid step advance, toggles conditional company step, cancels/confirms modal, and resets', async ({
        page,
    }) => {
        await page.goto('/demo/wizard');

        const form = page.locator('form[data-form-id="onboarding-wizard-form"]');
        const accountStepBtn = form.locator('button[data-form-step="account"]');
        const companyStepBtn = form.locator('button[data-form-step="company"]');
        const preferencesStepBtn = form.locator('button[data-form-step="preferences"]');
        const reviewStepBtn = form.locator('button[data-form-step="review"]');

        // Personal is default, so conditional company step is hidden
        await expect(accountStepBtn).toHaveAttribute('aria-current', 'step');
        await expect(companyStepBtn).toHaveCount(0);
        await expect(preferencesStepBtn).toBeVisible();
        await expect(reviewStepBtn).toBeVisible();

        // Attempt to continue with empty required fields -> Precognition 422 blocks advance
        const blockedPromise = page.waitForResponse(
            (res) =>
                res.url().includes(WIZARD_VALIDATE_PATH) &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] === 'true',
        );
        await form.getByRole('button', { name: 'Continue' }).click();
        const blockedRes = await blockedPromise;
        expect(blockedRes.status()).toBe(422);
        expect(blockedRes.headers()['precognition']).toBe('true');
        await expect(accountStepBtn).toHaveAttribute('aria-current', 'step');
        await expect(form.locator('[data-slot="field-error"]').first()).toBeVisible();

        // Toggle Business to show conditional company step, then back to Personal to skip it
        await form.getByRole('radio', { name: 'Business' }).click();
        await expect(companyStepBtn).toBeVisible();

        await form.getByRole('radio', { name: 'Personal (skips Company step)' }).click();
        await expect(companyStepBtn).toHaveCount(0);

        // Fill step 1 and advance straight to Preferences (skipping Company)
        await form.getByLabel('Full Name').fill('Jane Doe');
        await form.getByLabel('Work Email').fill('jane@company.com');

        const stepOnePassPromise = page.waitForResponse(
            (res) =>
                res.url().includes(WIZARD_VALIDATE_PATH) &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] === 'true',
        );
        await form.getByRole('button', { name: 'Continue' }).click();
        const stepOnePassRes = await stepOnePassPromise;
        expect(stepOnePassRes.status()).toBe(204);
        expect(stepOnePassRes.headers()['precognition-success']).toBe('true');
        await expect(preferencesStepBtn).toHaveAttribute('aria-current', 'step');

        // Advance past optional Preferences step to Review
        const stepThreePassPromise = page.waitForResponse(
            (res) =>
                res.url().includes(WIZARD_VALIDATE_PATH) &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] === 'true',
        );
        await form.getByRole('button', { name: 'Continue' }).click();
        const stepThreePassRes = await stepThreePassPromise;
        expect(stepThreePassRes.status()).toBe(204);
        await expect(reviewStepBtn).toHaveAttribute('aria-current', 'step');

        // Accept confirmation checkbox
        const termsCheckbox = form.getByRole('checkbox', {
            name: 'I confirm these onboarding details are accurate.',
        });
        await termsCheckbox.check();
        await expect(termsCheckbox).toBeChecked();

        // Track non-Precognition submits to verify cancel sends none
        let submitCount = 0;
        page.on('request', (req) => {
            if (
                req.url().endsWith('/demo/wizard') &&
                req.method() === 'POST' &&
                req.headers()['precognition'] !== 'true'
            ) {
                submitCount += 1;
            }
        });

        // Open ConfirmModal and cancel
        await form.getByRole('button', { name: 'Complete Onboarding' }).click();
        const confirmDialog = page.getByRole('dialog', { name: 'Submit onboarding?' });
        await expect(confirmDialog).toBeVisible();
        await confirmDialog.getByRole('button', { name: 'Review Again' }).click();
        await expect(confirmDialog).toBeHidden();
        expect(submitCount).toBe(0);
        await expect(reviewStepBtn).toHaveAttribute('aria-current', 'step');
        await expect(termsCheckbox).toBeChecked();

        // Re-open ConfirmModal and confirm -> ResetAndStay clears form and returns to step 1
        await form.getByRole('button', { name: 'Complete Onboarding' }).click();
        await expect(confirmDialog).toBeVisible();

        const finalSubmitPromise = page.waitForResponse(
            (res) =>
                res.url().endsWith('/demo/wizard') &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] !== 'true',
        );
        await confirmDialog.getByRole('button', { name: 'Submit' }).click();
        await finalSubmitPromise;

        expect(submitCount).toBe(1);
        await expect(confirmDialog).toBeHidden();
        await expect(accountStepBtn).toHaveAttribute('aria-current', 'step');
        await expect(form.getByLabel('Full Name')).toHaveValue('');
        await expect(form.getByLabel('Work Email')).toHaveValue('');
    });
});
