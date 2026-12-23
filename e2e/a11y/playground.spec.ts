import {
    assertPageLandmarksAndHeading,
    expect,
    gotoAndAssertOk,
    runAxeAudit,
    test,
} from './axe-fixture';

const PLAYGROUND_PATH = '/_form-builder/playground';

const PLAYGROUND_MATRIX = [
    {
        name: 'default query parameters',
        query: '',
        expectedTheme: 'default',
        expectedDensity: 'comfortable',
        expectedDark: false,
    },
    {
        name: 'bordered theme preset',
        query: '?theme=bordered',
        expectedTheme: 'bordered',
        expectedDensity: 'comfortable',
        expectedDark: false,
    },
    {
        name: 'minimal theme preset',
        query: '?theme=minimal',
        expectedTheme: 'minimal',
        expectedDensity: 'comfortable',
        expectedDark: false,
    },
    {
        name: 'compact density',
        query: '?density=compact',
        expectedTheme: 'default',
        expectedDensity: 'compact',
        expectedDark: false,
    },
    {
        name: 'spacious density',
        query: '?density=spacious',
        expectedTheme: 'default',
        expectedDensity: 'spacious',
        expectedDark: false,
    },
    {
        name: 'scoped dark mode enabled',
        query: '?dark=1',
        expectedTheme: 'default',
        expectedDensity: 'comfortable',
        expectedDark: true,
    },
    {
        name: 'combined bordered + compact + dark=1',
        query: '?theme=bordered&density=compact&dark=1',
        expectedTheme: 'bordered',
        expectedDensity: 'compact',
        expectedDark: true,
    },
    {
        name: 'combined minimal + spacious + dark=0',
        query: '?theme=minimal&density=spacious&dark=0',
        expectedTheme: 'minimal',
        expectedDensity: 'spacious',
        expectedDark: false,
    },
] as const;

test.describe('Field Playground accessibility matrix', () => {
    for (const scenario of PLAYGROUND_MATRIX) {
        test(`passes structural and axe checks with ${scenario.name}`, async ({
            page,
        }, testInfo) => {
            await gotoAndAssertOk(page, `${PLAYGROUND_PATH}${scenario.query}`);

            const playground = page.locator('[data-slot="field-playground"]');
            await expect(playground).toBeVisible();
            await expect(playground).toHaveAttribute('data-playground-ready', 'true');

            await assertPageLandmarksAndHeading(page);

            const surface = playground.locator('[data-slot="playground-preview-surface"]');
            await expect(surface).toBeVisible();
            await expect(surface).toHaveAttribute('data-theme-preset', scenario.expectedTheme);
            await expect(surface).toHaveAttribute('data-density', scenario.expectedDensity);

            const darkToggle = playground.locator('[data-slot="playground-dark-toggle"]');
            await expect(darkToggle).toHaveAttribute(
                'aria-pressed',
                scenario.expectedDark ? 'true' : 'false',
            );
            if (scenario.expectedDark) {
                await expect(surface).toHaveClass(/(?:^|\s)dark(?:\s|$)/);
            } else {
                await expect(surface).not.toHaveClass(/(?:^|\s)dark(?:\s|$)/);
            }

            await expect(
                playground
                    .getByRole('group', { name: 'Theme preset' })
                    .getByRole('button', { name: new RegExp(`^${scenario.expectedTheme}$`, 'i') }),
            ).toHaveAttribute('aria-pressed', 'true');

            await expect(
                playground
                    .getByRole('group', { name: 'Field density' })
                    .getByRole('button', { name: new RegExp(`^${scenario.expectedDensity}$`, 'i') }),
            ).toHaveAttribute('aria-pressed', 'true');

            const audit = await runAxeAudit(page, testInfo, {
                include: ['[data-slot="field-playground"]'],
            });
            expect(audit.ran).toBe(true);
        });
    }
});
