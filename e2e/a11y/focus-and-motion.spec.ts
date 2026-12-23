import {
    assertPageLandmarksAndHeading,
    assertVisibleFocusIndicator,
    expect,
    gotoAndAssertOk,
    test,
} from './axe-fixture';

function parseMaxDurationMs(rawList: string): number {
    const parts = rawList
        .split(',')
        .map((part) => part.trim())
        .filter((part) => part.length > 0);
    let maxMs = 0;
    for (const part of parts) {
        if (part.endsWith('ms')) {
            const value = Number.parseFloat(part.slice(0, -2));
            if (Number.isFinite(value)) {
                maxMs = Math.max(maxMs, value);
            }
        } else if (part.endsWith('s')) {
            const value = Number.parseFloat(part.slice(0, -1));
            if (Number.isFinite(value)) {
                maxMs = Math.max(maxMs, value * 1000);
            }
        }
    }
    return maxMs;
}

test.describe('Reduced motion and keyboard focus accessibility', () => {
    test('collapses transition and animation durations under prefers-reduced-motion: reduce', async ({
        page,
    }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await gotoAndAssertOk(page, '/_form-builder/playground');

        const playground = page.locator('[data-slot="field-playground"]');
        await expect(playground).toHaveAttribute('data-playground-ready', 'true');
        await assertPageLandmarksAndHeading(page);

        const reducedMotionActive = await page.evaluate(
            () => window.matchMedia('(prefers-reduced-motion: reduce)').matches,
        );
        expect(reducedMotionActive).toBe(true);

        const darkToggle = playground.locator('[data-slot="playground-dark-toggle"]');
        const borderedButton = playground
            .getByRole('group', { name: 'Theme preset' })
            .getByRole('button', { name: /^bordered$/i });

        for (const control of [darkToggle, borderedButton]) {
            const durations = await control.evaluate((el) => {
                const style = window.getComputedStyle(el);
                return {
                    transitionDuration: style.transitionDuration,
                    animationDuration: style.animationDuration,
                };
            });
            expect(parseMaxDurationMs(durations.transitionDuration)).toBeLessThanOrEqual(1);
            expect(parseMaxDurationMs(durations.animationDuration)).toBeLessThanOrEqual(1);
        }

        await gotoAndAssertOk(page, '/demo/task-list');
        const submitButton = page
            .locator('section[aria-labelledby="task-list-hub-heading"]')
            .getByRole('button', { name: 'Submit application' });
        await expect(submitButton).toBeVisible();
        const taskButtonDurations = await submitButton.evaluate((el) => {
            const style = window.getComputedStyle(el);
            return {
                transitionDuration: style.transitionDuration,
                animationDuration: style.animationDuration,
            };
        });
        expect(parseMaxDurationMs(taskButtonDurations.transitionDuration)).toBeLessThanOrEqual(1);
        expect(parseMaxDurationMs(taskButtonDurations.animationDuration)).toBeLessThanOrEqual(1);
    });

    test('renders visible focus rings across Playground toolbar via keyboard Tab navigation', async ({
        page,
    }) => {
        await gotoAndAssertOk(page, '/_form-builder/playground');

        const playground = page.locator('[data-slot="field-playground"]');
        await expect(playground).toHaveAttribute('data-playground-ready', 'true');

        const searchInput = playground.locator('[data-slot="playground-search"]');
        await searchInput.focus();
        await assertVisibleFocusIndicator(searchInput);

        const categorySelect = playground.locator('[data-slot="playground-category"]');
        await page.keyboard.press('Tab');
        await assertVisibleFocusIndicator(categorySelect);

        const stateSelect = playground.locator('[data-slot="playground-state-filter"]');
        await page.keyboard.press('Tab');
        await assertVisibleFocusIndicator(stateSelect);

        const darkToggle = playground.locator('[data-slot="playground-dark-toggle"]');
        const surface = playground.locator('[data-slot="playground-preview-surface"]');

        let reachedDarkToggle = false;
        for (let step = 0; step < 12; step += 1) {
            await page.keyboard.press('Tab');
            const focused = page.locator(':focus');
            await expect(focused).toBeAttached();
            await assertVisibleFocusIndicator(focused);
            const slot = await focused.getAttribute('data-slot');
            if (slot === 'playground-dark-toggle') {
                reachedDarkToggle = true;
                break;
            }
        }
        expect(reachedDarkToggle).toBe(true);

        await expect(darkToggle).toHaveAttribute('aria-pressed', 'false');
        await page.keyboard.press('Enter');
        await expect(darkToggle).toHaveAttribute('aria-pressed', 'true');
        await expect(surface).toHaveClass(/(?:^|\s)dark(?:\s|$)/);
    });

    test('supports keyboard roving tabindex and visible focus across Analytics tabs', async ({
        page,
    }) => {
        await gotoAndAssertOk(page, '/demo/analytics');

        const overviewTab = page.getByRole('tab', { name: 'Overview & funnel' });
        const experimentTab = page.getByRole('tab', { name: 'Experiment report' });

        await overviewTab.focus();
        await expect(overviewTab).toHaveAttribute('aria-selected', 'true');
        await expect(overviewTab).toHaveAttribute('tabindex', '0');
        await expect(experimentTab).toHaveAttribute('tabindex', '-1');

        // Press Shift+Tab then Tab to confirm keyboard focus-visible ring styling
        await page.keyboard.press('Shift+Tab');
        await page.keyboard.press('Tab');
        await assertVisibleFocusIndicator(overviewTab);

        await page.keyboard.press('ArrowRight');
        await expect(experimentTab).toHaveAttribute('aria-selected', 'true');
        await expect(experimentTab).toHaveAttribute('tabindex', '0');
        await expect(overviewTab).toHaveAttribute('tabindex', '-1');
        await assertVisibleFocusIndicator(experimentTab);

        await page.keyboard.press('Home');
        await expect(overviewTab).toHaveAttribute('aria-selected', 'true');
        await assertVisibleFocusIndicator(overviewTab);

        await page.keyboard.press('End');
        await expect(experimentTab).toHaveAttribute('aria-selected', 'true');
        await assertVisibleFocusIndicator(experimentTab);
    });

    test('keeps focus inside FormConflictResolver dialog and restores trigger focus on Escape', async ({
        page,
    }) => {
        await gotoAndAssertOk(page, '/demo/inbox');

        const trigger = page.getByRole('button', { name: 'Open conflict resolver' });
        await trigger.focus();
        await page.keyboard.press('Enter');

        const dialog = page.getByRole('dialog', { name: 'Resolve conflicting changes' });
        await expect(dialog).toBeVisible();

        for (let step = 0; step < 5; step += 1) {
            await page.keyboard.press('Tab');
            const insideDialog = await page.evaluate(() => {
                const active = document.activeElement;
                const modal = document.querySelector('[data-slot="conflict-resolver"]');
                return Boolean(active && modal && modal.contains(active));
            });
            expect(insideDialog).toBe(true);
        }

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(trigger).toBeFocused();
    });
});
