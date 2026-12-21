import { expect, test } from '@playwright/test';

const PRIMARY_TAG_OPTIONS_PATH = '/_form-builder/conditions-and-remote-form/fields/primary_tag_id/options';

test.describe('Non-searchable remote SelectField ARIA and touch targets', () => {
    test('places footer outside listbox, reaches Load more via Tab, and restores focus on last page', async ({
        page,
    }) => {
        await page.goto('/demo/conditions-and-remote');

        const form = page.locator('form[data-form-id="conditions-and-remote-form"]');
        const trigger = form.getByRole('combobox', { name: 'Primary Tag' });
        await expect(trigger).toHaveAttribute('aria-haspopup', 'listbox');
        await expect(trigger).toHaveAttribute('aria-expanded', 'false');

        // Open and wait for page 1 (4 items, hasMore: true)
        const page1Promise = page.waitForResponse(
            (res) => res.url().includes(PRIMARY_TAG_OPTIONS_PATH) && res.request().method() === 'POST',
        );
        await trigger.click();
        const page1Res = await page1Promise;
        expect(page1Res.status()).toBe(200);
        await expect(trigger).toHaveAttribute('aria-expanded', 'true');

        const listbox = page.getByRole('listbox', { name: 'Primary Tag' });
        await expect(listbox).toBeVisible();
        await expect(listbox.getByRole('option')).toHaveCount(4);

        // <RemoteOptionsFooter> (Load more) must sit strictly outside [role="listbox"]
        const loadMore = page.getByRole('button', { name: 'Load more' });
        await expect(loadMore).toBeVisible();
        await expect(listbox.getByRole('button', { name: 'Load more' })).toHaveCount(0);
        const footerInsideListbox = await page.evaluate(() => {
            const lb = document.querySelector('[role="listbox"][aria-label="Primary Tag"]');
            const buttons = Array.from(document.querySelectorAll('button'));
            const btn = buttons.find((el) => el.textContent?.trim() === 'Load more');
            return Boolean(lb && btn && lb.contains(btn));
        });
        expect(footerInsideListbox).toBe(false);

        // Roving tabindex option receives focus, and Tab lands directly on Load more
        const firstOption = listbox.getByRole('option').first();
        await expect(firstOption).toBeFocused();
        await page.keyboard.press('Tab');
        await expect(loadMore).toBeFocused();

        // Activating Load more on final page (4 -> 8 tags, hasMore: false) restores focus inside listbox
        const page2Promise = page.waitForResponse(
            (res) => res.url().includes(PRIMARY_TAG_OPTIONS_PATH) && res.request().method() === 'POST',
        );
        await loadMore.click();
        const page2Res = await page2Promise;
        expect(page2Res.status()).toBe(200);

        await expect(listbox.getByRole('option')).toHaveCount(8);
        await expect(loadMore).toHaveCount(0);

        await expect(listbox.getByRole('option').nth(4)).toBeFocused();
        const focusStateAfterLastPage = await page.evaluate(() => {
            const active = document.activeElement;
            return {
                isBody: active === document.body || active === null,
                role: active?.getAttribute('role') ?? null,
                insideListbox: Boolean(
                    active?.closest('[role="listbox"][aria-label="Primary Tag"]'),
                ),
            };
        });
        expect(focusStateAfterLastPage.isBody).toBe(false);
        expect(focusStateAfterLastPage.role).toBe('option');
        expect(focusStateAfterLastPage.insideListbox).toBe(true);

        // Enter selects focused option and closes popover
        await page.keyboard.press('Enter');
        await expect(listbox).toBeHidden();
        await expect(form.getByRole('button', { name: 'Clear selection' })).toBeVisible();
    });

    test('places Retry outside listbox and keeps it keyboard-accessible on network error', async ({
        page,
    }) => {
        let shouldFail = true;
        await page.route(`**${PRIMARY_TAG_OPTIONS_PATH}`, async (route) => {
            if (shouldFail) {
                await route.fulfill({
                    status: 500,
                    contentType: 'application/json',
                    body: JSON.stringify({ message: 'Simulated failure' }),
                });
                return;
            }
            await route.continue();
        });

        await page.goto('/demo/conditions-and-remote');

        const form = page.locator('form[data-form-id="conditions-and-remote-form"]');
        const trigger = form.getByRole('combobox', { name: 'Primary Tag' });
        await trigger.click();

        const retryBtn = page.getByRole('button', { name: 'Retry' });
        await expect(retryBtn).toBeVisible();
        await expect(retryBtn).toBeFocused();

        const listbox = page.getByRole('listbox', { name: 'Primary Tag' });
        await expect(listbox.getByRole('button', { name: 'Retry' })).toHaveCount(0);

        // Retry succeeds once error clears
        shouldFail = false;
        const recoveryPromise = page.waitForResponse(
            (res) => res.url().includes(PRIMARY_TAG_OPTIONS_PATH) && res.request().method() === 'POST',
        );
        await retryBtn.click();
        expect((await recoveryPromise).status()).toBe(200);
        await expect(listbox.getByRole('option')).toHaveCount(4);
    });

    test('enforces >= 44x44px fb-touch-target on clear and chip-remove buttons under coarse pointer', async ({
        browser,
        browserName,
        baseURL,
    }) => {
        const context = await browser.newContext({
            baseURL,
            hasTouch: true,
            isMobile: browserName !== 'firefox',
            viewport: { width: 390, height: 844 },
        });
        const page = await context.newPage();

        try {
            await page.goto('/demo/conditions-and-remote');

            const isCoarsePointer = await page.evaluate(
                () => window.matchMedia('(pointer: coarse)').matches,
            );
            // Desktop Linux Firefox (isMobile: false) and some WebKit builds do not report (pointer: coarse).
            if (browserName === 'chromium') {
                expect(isCoarsePointer).toBe(true);
            }

            const form = page.locator('form[data-form-id="conditions-and-remote-form"]');

            // MultiSelectField chip remove buttons (default [1, 2] renders chips immediately)
            const removeChipBtn = form.locator('button[aria-label^="Remove "]').first();
            await expect(removeChipBtn).toBeVisible();
            await expect(removeChipBtn).toHaveClass(/(?:^|\s)fb-touch-target(?:\s|$)/);
            if (isCoarsePointer) {
                const chipBox = await removeChipBtn.boundingBox();
                expect(chipBox).not.toBeNull();
                expect(chipBox!.width).toBeGreaterThanOrEqual(44);
                expect(chipBox!.height).toBeGreaterThanOrEqual(44);
            }

            // SelectField clear button (select first option in Primary Tag to reveal clear button)
            const trigger = form.getByRole('combobox', { name: 'Primary Tag' });
            const page1Promise = page.waitForResponse(
                (res) =>
                    res.url().includes(PRIMARY_TAG_OPTIONS_PATH) && res.request().method() === 'POST',
            );
            await trigger.click();
            expect((await page1Promise).status()).toBe(200);
            await page.getByRole('listbox', { name: 'Primary Tag' }).getByRole('option').first().click();

            const clearBtn = form.getByRole('button', { name: 'Clear selection' });
            await expect(clearBtn).toBeVisible();
            await expect(clearBtn).toHaveClass(/(?:^|\s)fb-touch-target(?:\s|$)/);
            if (isCoarsePointer) {
                const clearBox = await clearBtn.boundingBox();
                expect(clearBox).not.toBeNull();
                expect(clearBox!.width).toBeGreaterThanOrEqual(44);
                expect(clearBox!.height).toBeGreaterThanOrEqual(44);
            }
        } finally {
            await context.close();
        }
    });
});
