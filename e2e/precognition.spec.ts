import { expect, test } from '@playwright/test';

const PRIMARY_VALIDATE_PATH = '/_form-builder/validation-modes-form/validate';

test.describe('Precognition validation modes and errorBag isolation', () => {
    test('validates on_blur with 422 -> 204 headers and preserves sibling errors', async ({ page }) => {
        await page.goto('/demo/validation-modes?mode=on_blur');

        const primaryForm = page.locator('form[data-form-id="validation-modes-form"]');
        const username = primaryForm.getByLabel('Username');
        const email = primaryForm.getByLabel('Email');

        // Trigger 422 on username blur
        const usernameInvalidPromise = page.waitForResponse(
            (res) =>
                res.url().includes(PRIMARY_VALIDATE_PATH) &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] === 'true',
        );
        await username.fill('ab');
        await username.blur();
        const usernameInvalidRes = await usernameInvalidPromise;
        expect(usernameInvalidRes.status()).toBe(422);
        expect(usernameInvalidRes.headers()['precognition']).toBe('true');
        expect(usernameInvalidRes.request().headers()['precognition-validate-only']).toContain('username');
        expect(usernameInvalidRes.request().headers()['x-inertia-error-bag']).toBe('validation-modes-form');

        await expect(
            primaryForm.locator('[data-slot="field-error"]').getByText('Primary username must be at least 4 characters.'),
        ).toBeVisible();

        // Trigger 422 on sibling email blur and confirm username error is preserved
        const emailInvalidPromise = page.waitForResponse(
            (res) =>
                res.url().includes(PRIMARY_VALIDATE_PATH) &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] === 'true',
        );
        await email.fill('not-an-email');
        await email.blur();
        const emailInvalidRes = await emailInvalidPromise;
        expect(emailInvalidRes.status()).toBe(422);
        expect(emailInvalidRes.headers()['precognition']).toBe('true');
        expect(emailInvalidRes.request().headers()['precognition-validate-only']).toContain('email');

        await expect(
            primaryForm.locator('[data-slot="field-error"]').getByText('Enter a valid primary email address.'),
        ).toBeVisible();
        await expect(
            primaryForm.locator('[data-slot="field-error"]').getByText('Primary username must be at least 4 characters.'),
        ).toBeVisible();

        // Fix username -> 204 clears username error while keeping sibling email error visible
        const usernameValidPromise = page.waitForResponse(
            (res) =>
                res.url().includes(PRIMARY_VALIDATE_PATH) &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] === 'true',
        );
        await username.fill('alex_dev');
        await username.blur();
        const usernameValidRes = await usernameValidPromise;
        expect(usernameValidRes.status()).toBe(204);
        expect(usernameValidRes.headers()['precognition']).toBe('true');
        expect(usernameValidRes.headers()['precognition-success']).toBe('true');

        await expect(
            primaryForm.locator('[data-slot="field-error"]').getByText('Primary username must be at least 4 characters.'),
        ).toBeHidden();
        await expect(
            primaryForm.locator('[data-slot="field-error"]').getByText('Enter a valid primary email address.'),
        ).toBeVisible();
    });

    test('validates blur_then_live after initial blur and clears error live on 204', async ({ page }) => {
        await page.goto('/demo/validation-modes?mode=blur_then_live');

        const primaryForm = page.locator('form[data-form-id="validation-modes-form"]');
        const username = primaryForm.getByLabel('Username');

        let precogRequests = 0;
        page.on('request', (req) => {
            if (
                req.url().includes(PRIMARY_VALIDATE_PATH) &&
                req.method() === 'POST' &&
                req.headers()['precognition'] === 'true'
            ) {
                precogRequests += 1;
            }
        });

        // Typing before first blur should not fire validation
        await username.fill('ab');
        expect(precogRequests).toBe(0);

        // First blur triggers 422
        const blurInvalidPromise = page.waitForResponse(
            (res) =>
                res.url().includes(PRIMARY_VALIDATE_PATH) &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] === 'true',
        );
        await username.blur();
        const blurInvalidRes = await blurInvalidPromise;
        expect(blurInvalidRes.status()).toBe(422);
        await expect(
            primaryForm.locator('[data-slot="field-error"]').getByText('Primary username must be at least 4 characters.'),
        ).toBeVisible();

        // Now live validation fires while typing without blurring again
        const liveInvalidPromise = page.waitForResponse(
            (res) =>
                res.url().includes(PRIMARY_VALIDATE_PATH) &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] === 'true',
        );
        await username.fill('abc');
        const liveInvalidRes = await liveInvalidPromise;
        expect(liveInvalidRes.status()).toBe(422);
        await expect(
            primaryForm.locator('[data-slot="field-error"]').getByText('Primary username must be at least 4 characters.'),
        ).toBeVisible();

        const liveValidPromise = page.waitForResponse(
            (res) =>
                res.url().includes(PRIMARY_VALIDATE_PATH) &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] === 'true',
        );
        await username.fill('abcd');
        const liveValidRes = await liveValidPromise;
        expect(liveValidRes.status()).toBe(204);
        expect(liveValidRes.headers()['precognition-success']).toBe('true');

        await expect(
            primaryForm.locator('[data-slot="field-error"]').getByText('Primary username must be at least 4 characters.'),
        ).toBeHidden();
    });

    test('isolates primary and secondary form errorBags on overlapping field names', async ({ page }) => {
        await page.goto('/demo/validation-modes?mode=on_blur');

        const primaryForm = page.locator('form[data-form-id="validation-modes-form"]');
        const secondaryForm = page.locator('form[data-form-id="secondary-validation-form"]');

        // Create an error on primary username
        const primaryInvalidPromise = page.waitForResponse(
            (res) =>
                res.url().includes(PRIMARY_VALIDATE_PATH) &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] === 'true',
        );
        await primaryForm.getByLabel('Username').fill('ab');
        await primaryForm.getByLabel('Username').blur();
        expect((await primaryInvalidPromise).status()).toBe(422);
        await expect(
            primaryForm.locator('[data-slot="field-error"]').getByText('Primary username must be at least 4 characters.'),
        ).toBeVisible();
        await expect(
            secondaryForm.locator('[data-slot="field-error"]').getByText('Primary username must be at least 4 characters.'),
        ).toBeHidden();

        // Submit empty secondary form -> secondary errors only, primary error untouched
        const secondarySubmitErrPromise = page.waitForResponse(
            (res) =>
                res.url().endsWith('/demo/validation-modes/secondary') &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] !== 'true',
        );
        await secondaryForm.getByRole('button', { name: 'Submit Secondary Form' }).click();
        const secondarySubmitErrRes = await secondarySubmitErrPromise;
        expect(secondarySubmitErrRes.request().headers()['x-inertia-error-bag']).toBe('secondary-validation-form');

        await expect(
            secondaryForm.locator('[data-slot="field-error"]').getByText('Secondary username is required.'),
        ).toBeVisible();
        await expect(
            primaryForm.locator('[data-slot="field-error"]').getByText('Secondary username is required.'),
        ).toBeHidden();
        await expect(
            primaryForm.locator('[data-slot="field-error"]').getByText('Primary username must be at least 4 characters.'),
        ).toBeVisible();

        // Submit valid secondary form -> secondary clears and succeeds, primary error remains intact
        await secondaryForm.getByLabel('Secondary Username').fill('teammate');
        await secondaryForm.getByLabel('Secondary Email').fill('team@eidos.dev');

        const secondarySuccessPromise = page.waitForResponse(
            (res) =>
                res.url().endsWith('/demo/validation-modes/secondary') &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] !== 'true',
        );
        await secondaryForm.getByRole('button', { name: 'Submit Secondary Form' }).click();
        await secondarySuccessPromise;

        const secondarySection = page.getByRole('region', { name: 'Secondary form' });
        await expect(secondarySection.getByText('Submitted successfully.')).toBeVisible();
        await expect(
            secondaryForm.locator('[data-slot="field-error"]').getByText('Secondary username is required.'),
        ).toBeHidden();
        await expect(
            primaryForm.locator('[data-slot="field-error"]').getByText('Primary username must be at least 4 characters.'),
        ).toBeVisible();
    });
});
