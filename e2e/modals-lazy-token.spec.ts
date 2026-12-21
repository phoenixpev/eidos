import { expect, test } from '@playwright/test';

test.describe('Modals, lazy header-only context tokens, dirty guard, and parent refresh', () => {
    test('sends lazy token strictly via header, rejects query tokens, guards Escape, and refreshes parent', async ({
        page,
    }) => {
        await page.goto('/demo/modals');

        const refreshCounter = page.getByTestId('refresh-counter');
        await expect(refreshCounter).toHaveText('0');

        // Open lazy modal and inspect the GET /schema request
        const schemaResponsePromise = page.waitForResponse(
            (res) =>
                res.url().includes('/_form-builder/modal-project-form/schema') &&
                res.request().method() === 'GET',
        );
        await page.locator('button[data-demo-trigger="lazy-modal"]').click();
        const schemaResponse = await schemaResponsePromise;

        expect(schemaResponse.status()).toBe(200);
        const schemaReqUrl = new URL(schemaResponse.request().url());
        expect(schemaReqUrl.searchParams.has('contextToken')).toBe(false);
        expect(schemaReqUrl.searchParams.has('_contextToken')).toBe(false);

        const headerToken = schemaResponse.request().headers()['x-form-context-token'] ?? '';
        expect(headerToken.length).toBeGreaterThan(20);

        const modalDialog = page.getByRole('dialog', { name: 'Lazy form' });
        const projectName = modalDialog.getByLabel('Project Name');
        await expect(projectName).toBeVisible();

        // Raw ?contextToken= / ?_contextToken= without header must return 403 invalid_context_token
        const queryTokenRes = await page.request.get(
            `/_form-builder/modal-project-form/schema?contextToken=${encodeURIComponent(headerToken)}`,
        );
        expect(queryTokenRes.status()).toBe(403);
        const queryTokenJson = (await queryTokenRes.json()) as { error?: string };
        expect(queryTokenJson.error).toBe('invalid_context_token');

        const legacyQueryTokenRes = await page.request.get(
            `/_form-builder/modal-project-form/schema?_contextToken=${encodeURIComponent(headerToken)}`,
        );
        expect(legacyQueryTokenRes.status()).toBe(403);
        const legacyQueryTokenJson = (await legacyQueryTokenRes.json()) as { error?: string };
        expect(legacyQueryTokenJson.error).toBe('invalid_context_token');

        // Dirty guard via Escape -> Keep editing retains state, Discard closes modal
        await projectName.fill('Apollo Refresh');
        await projectName.press('Escape');

        const discardDialog = page.getByRole('dialog', { name: 'Unsaved changes' });
        await expect(discardDialog).toBeVisible();
        await discardDialog.getByRole('button', { name: 'Keep editing' }).click();
        await expect(discardDialog).toBeHidden();
        await expect(modalDialog).toBeVisible();
        await expect(projectName).toHaveValue('Apollo Refresh');

        await projectName.press('Escape');
        await expect(discardDialog).toBeVisible();
        await discardDialog.getByRole('button', { name: 'Discard and close' }).click();
        await expect(discardDialog).toBeHidden();
        await expect(modalDialog).toBeHidden();
        await expect(refreshCounter).toHaveText('0');

        // Re-open lazy modal, save project -> CloseAndRefreshParent increments refresh counter
        const secondSchemaPromise = page.waitForResponse(
            (res) =>
                res.url().includes('/_form-builder/modal-project-form/schema') &&
                res.request().method() === 'GET',
        );
        await page.locator('button[data-demo-trigger="lazy-modal"]').click();
        expect((await secondSchemaPromise).status()).toBe(200);

        await expect(projectName).toBeVisible();
        await projectName.fill('Apollo Launch');

        const submitPromise = page.waitForResponse(
            (res) =>
                res.url().endsWith('/demo/modals') &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] !== 'true',
        );
        await modalDialog.getByRole('button', { name: 'Save Project' }).click();
        await submitPromise;

        await expect(modalDialog).toBeHidden();
        await expect(refreshCounter).toHaveText('1');
    });
});
