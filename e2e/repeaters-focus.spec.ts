import { expect, test } from '@playwright/test';

test.describe('Repeaters, focus restoration, relative conditions, and composite errors', () => {
    test('focuses newly added rows, evaluates $. and ../ conditions, and enforces 100% allocation rule', async ({
        page,
    }) => {
        await page.goto('/demo/repeaters');

        const form = page.locator('form[data-form-id="repeaters-form"]');
        const deliverables = form.locator('[data-form-field="deliverables"]');
        const allocations = form.locator('[data-form-field="allocations"]');

        // RepeaterLayout: Add moves focus to newly appended row's first [data-slot="field-input"]
        await deliverables.locator('button[data-repeater-action="add"]').click();
        const delivRow0 = deliverables.locator('[data-repeater-index="0"]');
        await expect(delivRow0).toBeVisible();
        await expect(delivRow0.locator('[data-slot="field-input"]').first()).toBeFocused();

        // $.billable row-relative visibility on Hourly Rate
        const row0HourlyRate = delivRow0.getByLabel('Hourly Rate');
        const row0Billable = delivRow0.getByRole('switch', { name: 'Billable' });
        await expect(row0HourlyRate).toBeVisible();
        await row0Billable.click();
        await expect(row0HourlyRate).toBeHidden();
        await row0Billable.click();
        await expect(row0HourlyRate).toBeVisible();

        // Add second deliverable row and verify focus moves to row 1's first input
        await deliverables.locator('button[data-repeater-action="add"]').click();
        const delivRow1 = deliverables.locator('[data-repeater-index="1"]');
        await expect(delivRow1).toBeVisible();
        await expect(delivRow1.locator('[data-slot="field-input"]').first()).toBeFocused();

        // ../requires_tax_breakdown parent-relative visibility across all deliverable rows
        const row0TaxCode = delivRow0.getByLabel('Tax Code');
        const row1TaxCode = delivRow1.getByLabel('Tax Code');
        await expect(row0TaxCode).toBeHidden();
        await expect(row1TaxCode).toBeHidden();

        const taxToggle = form.getByRole('switch', { name: 'Require Tax Code on Deliverables' });
        await taxToggle.click();
        await expect(row0TaxCode).toBeVisible();
        await expect(row1TaxCode).toBeVisible();
        await taxToggle.click();
        await expect(row0TaxCode).toBeHidden();
        await expect(row1TaxCode).toBeHidden();

        // Fill valid deliverable fields
        await delivRow0.getByLabel('Deliverable Title').fill('API Integration');
        await delivRow0.getByLabel('Hourly Rate').fill('150');
        await delivRow1.getByLabel('Deliverable Title').fill('QA Review');
        await delivRow1.getByLabel('Hourly Rate').fill('120');

        // TableRepeaterLayout: Add moves focus to newly appended row's first [data-slot="field-input"]
        await allocations.locator('button[data-repeater-action="add"]').click();
        const allocRow0 = allocations.locator('[data-repeater-index="0"]');
        await expect(allocRow0).toBeVisible();
        await expect(allocRow0.locator('[data-slot="field-input"]').first()).toBeFocused();
        await allocRow0.getByLabel('Member').fill('Alex Rivera');
        await allocRow0.getByLabel('Allocation %').fill('60');

        await allocations.locator('button[data-repeater-action="add"]').click();
        const allocRow1 = allocations.locator('[data-repeater-index="1"]');
        await expect(allocRow1).toBeVisible();
        await expect(allocRow1.locator('[data-slot="field-input"]').first()).toBeFocused();
        await allocRow1.getByLabel('Member').fill('Jamie Chen');
        await allocRow1.getByLabel('Allocation %').fill('30');

        // Submit with 90% total -> composite error displayed on allocations repeater
        const invalidSubmitPromise = page.waitForResponse(
            (res) =>
                res.url().endsWith('/demo/repeaters') &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] !== 'true',
        );
        await form.getByRole('button', { name: 'Validate Allocations' }).click();
        await invalidSubmitPromise;

        const compositeError = allocations.locator('[data-slot="field-error"]');
        await expect(compositeError).toContainText('Total allocation must equal 100% (currently 90%).');

        // Adjust row 1 to 40% (100% total) -> submit succeeds and composite error clears
        await allocRow1.getByLabel('Allocation %').fill('40');
        const validSubmitPromise = page.waitForResponse(
            (res) =>
                res.url().endsWith('/demo/repeaters') &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] !== 'true',
        );
        await form.getByRole('button', { name: 'Validate Allocations' }).click();
        await validSubmitPromise;

        await expect(compositeError).toHaveCount(0);
    });
});
