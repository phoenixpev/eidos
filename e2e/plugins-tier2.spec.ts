import { expect, test, type Locator, type Page } from '@playwright/test';

const FORM_ID = 'plugin-showcase-form';

const EXPECTED_PLUGIN_BADGES = [
    'slider',
    'rating',
    'color',
    'otp',
    'key-value',
    'ranking',
    'matrix',
    'markdown',
    'signature',
    'rich-text',
    'image-upload (16:9 cropper)',
] as const;

const PHASE_3_ROUTES = ['/demo/plugins', '/demo/workflows', '/demo/extensibility'] as const;

function trackBrowserErrors(page: Page): { pageErrors: string[]; consoleErrors: string[] } {
    const pageErrors: string[] = [];
    const consoleErrors: string[] = [];

    page.on('pageerror', (err) => {
        pageErrors.push(err.message);
    });
    page.on('console', (msg) => {
        if (msg.type() === 'error') {
            consoleErrors.push(msg.text());
        }
    });

    return { pageErrors, consoleErrors };
}

async function dispatchSyntheticPaste(
    locator: Locator,
    mime: string,
    payload: string,
): Promise<void> {
    await locator.evaluate(
        (el, { type, data }) => {
            const dt = new DataTransfer();
            dt.setData(type, data);
            const clipboardEvent = new ClipboardEvent('paste', {
                clipboardData: dt,
                bubbles: true,
                cancelable: true,
            });
            if (clipboardEvent.clipboardData?.getData(type) === data) {
                el.dispatchEvent(clipboardEvent);
                return;
            }
            // Firefox 162 Gecko ignores ClipboardEventInit.clipboardData on synthetic ClipboardEvent.
            const fallbackEvent = new Event('paste', { bubbles: true, cancelable: true });
            Object.defineProperty(fallbackEvent, 'clipboardData', { value: dt });
            el.dispatchEvent(fallbackEvent);
        },
        { type: mime, data: payload },
    );
}

test.describe('Tier 2 plugin fields showcase and Phase 3 home navigation', () => {
    test('links to Phase 3 showcases on Home with unique sidebar entries and no duplicate cards', async ({
        page,
    }) => {
        const { pageErrors, consoleErrors } = trackBrowserErrors(page);

        await page.goto('/');

        const main = page.getByRole('main');
        const sidebarNav = page.locator('aside nav[aria-label="Showcases"]');

        for (const href of PHASE_3_ROUTES) {
            await expect(main.locator(`a[href="${href}"]`)).toHaveCount(1);
            await expect(sidebarNav.locator(`a[href="${href}"]`)).toHaveCount(1);
        }

        // Controller supplies all Phase 3 routes, so Home.vue must not render a duplicate fallback grid.
        await expect(
            main.getByRole('heading', { name: 'Phase 3 showcases' }),
        ).toHaveCount(0);

        expect(pageErrors).toEqual([]);
        expect(consoleErrors).toEqual([]);
    });

    test('renders all 10 Tier 2 plugin fields and 16:9 ImageUpload cropper cleanly', async ({
        page,
    }) => {
        const { pageErrors, consoleErrors } = trackBrowserErrors(page);

        await page.goto('/demo/plugins');

        await expect(page.getByRole('heading', { name: 'Plugins', level: 1 })).toBeVisible();

        const badgeList = page.getByRole('list', { name: 'Registered plugin fields' });
        for (const badge of EXPECTED_PLUGIN_BADGES) {
            await expect(badgeList.getByText(badge, { exact: true })).toBeVisible();
        }

        const form = page.locator(`form[data-form-id="${FORM_ID}"]`);
        await expect(form).toBeVisible();

        // 1. Slider
        await expect(form.getByRole('slider', { name: 'Confidence Level' })).toBeVisible();
        await expect(form.locator('[data-slot="slider-value"]')).toHaveText('75');

        // 2. Rating
        await expect(form.getByRole('radiogroup', { name: 'Overall Rating' })).toBeVisible();
        await expect(form.locator('[data-slot="rating-readout"]')).toHaveText('4.5 / 5');

        // 3. ColorPicker
        await expect(form.getByLabel('Brand Color')).toHaveValue('#3b82f6');
        await expect(form.locator('[data-slot="color-native-input"]')).toBeVisible();
        await expect(form.getByRole('group', { name: 'Color swatches' })).toBeVisible();

        // 4. OtpInput
        for (let i = 1; i <= 6; i += 1) {
            await expect(form.getByLabel(`Digit ${i} of 6`)).toBeVisible();
        }

        // 5. KeyValue
        await expect(form.locator('[data-slot="key-value-row"]')).toHaveCount(2);
        await expect(form.getByRole('button', { name: 'Add pair' })).toBeVisible();

        // 6. RankingField
        await expect(form.locator('[data-slot="ranking-item"]')).toHaveCount(4);

        // 7. MatrixField
        const matrix = form.locator('[data-slot="matrix-field"]');
        await expect(matrix.getByRole('table')).toBeVisible();
        await expect(matrix.locator('tbody tr[data-matrix-row]')).toHaveCount(2);
        await expect(
            matrix.locator('[data-matrix-summary="hours"] [data-matrix-summary-value]'),
        ).toHaveText('78');
        await expect(
            matrix.locator('[data-matrix-summary="score"] [data-matrix-summary-value]'),
        ).toHaveText('4.5');

        // 8. MarkdownEditor (split preview mode)
        await expect(form.getByLabel('Release Notes (Markdown)')).toBeVisible();
        await expect(form.locator('[data-slot="markdown-preview"]')).toBeVisible();

        // 9. SignatureField
        await expect(
            form.getByRole('tablist', { name: 'Signature input method' }),
        ).toBeVisible();
        await expect(form.locator('[data-slot="signature-canvas"]')).toBeVisible();

        // 10. RichText
        await expect(
            form.getByRole('textbox', { name: 'Formatted Brief (Rich Text)' }),
        ).toBeVisible();

        // 11. ImageUpload (16:9 cropper)
        await expect(form.getByLabel('Hero Image (16:9 Cropper)', { exact: true })).toBeAttached();
        await expect(
            form.getByRole('button', { name: 'Browse image for Hero Image (16:9 Cropper)' }),
        ).toBeVisible();
        await expect(
            form.getByText('Enforces 16:9 aspect ratio with interactive cropper.'),
        ).toBeVisible();

        expect(pageErrors).toEqual([]);
        expect(consoleErrors).toEqual([]);
    });

    test('supports plugin field interactions and prevents XSS in Markdown and RichText', async ({
        page,
    }) => {
        const { pageErrors, consoleErrors } = trackBrowserErrors(page);

        await page.goto('/demo/plugins');

        const form = page.locator(`form[data-form-id="${FORM_ID}"]`);
        await expect(form).toBeVisible();

        // Rating selection
        const ratingGroup = form.getByRole('radiogroup', { name: 'Overall Rating' });
        await ratingGroup.getByRole('radio', { name: '3 of 5 stars' }).click();
        await expect(form.locator('[data-slot="rating-readout"]')).toHaveText('3 / 5');

        // OTP digit entry + paste distribution
        const digit1 = form.getByLabel('Digit 1 of 6');
        const digit2 = form.getByLabel('Digit 2 of 6');
        await digit1.focus();
        await digit1.fill('1');
        await expect(digit2).toBeFocused();

        await digit1.focus();
        await dispatchSyntheticPaste(digit1, 'text/plain', '482913');
        for (const [idx, expected] of ['4', '8', '2', '9', '1', '3'].entries()) {
            await expect(form.getByLabel(`Digit ${idx + 1} of 6`)).toHaveValue(expected);
        }

        // KeyValue add row
        await form.getByRole('button', { name: 'Add pair' }).click();
        const kvRows = form.locator('[data-slot="key-value-row"]');
        await expect(kvRows).toHaveCount(3);
        await kvRows.nth(2).getByLabel('Key 3').fill('env');
        await kvRows.nth(2).getByLabel('Value 3').fill('e2e');

        // Ranking keyboard Move Up / Move Down buttons
        const rankingItems = form.locator('[data-slot="ranking-item"]');
        await expect(rankingItems.nth(0)).toContainText('Security');
        await expect(rankingItems.nth(1)).toContainText('Developer Experience');

        await form.getByRole('button', { name: 'Move Developer Experience up' }).click();
        await expect(rankingItems.nth(0)).toContainText('Developer Experience');
        await expect(rankingItems.nth(1)).toContainText('Security');

        await form.getByRole('button', { name: 'Move Developer Experience down' }).click();
        await expect(rankingItems.nth(0)).toContainText('Security');
        await expect(rankingItems.nth(1)).toContainText('Developer Experience');

        // Matrix add row, edit cells, and verify reactive sum/avg summaries without NaN
        const matrix = form.locator('[data-slot="matrix-field"]');
        const hoursSummary = matrix.locator('[data-matrix-summary="hours"] [data-matrix-summary-value]');
        const scoreSummary = matrix.locator('[data-matrix-summary="score"] [data-matrix-summary-value]');
        await expect(hoursSummary).toHaveText('78');
        await expect(scoreSummary).toHaveText('4.5');

        await matrix.locator('button[data-matrix-action="add"]').click();
        await expect(matrix.locator('tbody tr[data-matrix-row]')).toHaveCount(3);

        const addedRow = matrix.locator('tbody tr[data-matrix-row="2"]');
        await addedRow.getByLabel(/Category$/).selectOption('velocity');
        await addedRow.getByLabel(/Hours$/).fill('22');
        await addedRow.getByLabel(/Score \(1–5\)$/).fill('3');

        await expect(hoursSummary).toHaveText('100');
        await expect(scoreSummary).toHaveText('4');
        await expect(matrix.locator('tfoot')).not.toContainText('NaN');

        // Clearing numeric cells keeps summaries finite (never NaN)
        await addedRow.getByLabel(/Hours$/).fill('');
        await addedRow.getByLabel(/Score \(1–5\)$/).fill('');
        await expect(hoursSummary).toHaveText('78');
        await expect(scoreSummary).toHaveText('4.5');
        await expect(matrix.locator('tfoot')).not.toContainText('NaN');

        // Restore valid row values
        await addedRow.getByLabel(/Hours$/).fill('22');
        await addedRow.getByLabel(/Score \(1–5\)$/).fill('3');
        await expect(hoursSummary).toHaveText('100');
        await expect(scoreSummary).toHaveText('4');

        // Signature typed-signature keyboard fallback tab
        const drawTab = form.getByRole('tab', { name: 'Draw' });
        const typeTab = form.getByRole('tab', { name: 'Type signature' });
        await drawTab.focus();
        await drawTab.press('ArrowRight');
        await expect(typeTab).toHaveAttribute('aria-selected', 'true');
        await expect(typeTab).toBeFocused();

        await form.getByLabel('Type your signature').fill('Taylor Morgan');
        await expect(form.locator('[data-slot="signature-typed-preview"]')).toContainText(
            'Taylor Morgan',
        );

        // Markdown preview renders safe content and neutralizes <script> payloads (split preview mode)
        const markdownInput = form.getByLabel('Release Notes (Markdown)');
        await markdownInput.fill(
            '## Safe Heading\n\n**Safe bold** content\n\n<script>window.__xss = true</script>',
        );
        const markdownPreview = form.locator('[data-slot="markdown-preview"]');
        await expect(markdownPreview.getByRole('heading', { name: 'Safe Heading', level: 2 })).toBeVisible();
        await expect(markdownPreview.locator('strong')).toHaveText('Safe bold');
        await expect(markdownPreview.locator('script')).toHaveCount(0);

        // RichText rejects <img src=x onerror="window.__xss=true">
        const richTextEditor = form.getByRole('textbox', { name: 'Formatted Brief (Rich Text)' });
        await richTextEditor.click();
        await dispatchSyntheticPaste(
            richTextEditor,
            'text/html',
            '<p>Safe rich content</p><img src=x onerror="window.__xss=true">',
        );
        await richTextEditor.blur();

        await expect(richTextEditor).toContainText('Safe rich content');
        await expect(richTextEditor.locator('img[onerror]')).toHaveCount(0);

        const xssFlag = await page.evaluate(
            () => (window as unknown as { __xss?: unknown }).__xss,
        );
        expect(xssFlag).toBeUndefined();

        // Live JSON preview reflects updated state without NaN
        await page
            .getByRole('group', { name: 'Preview source' })
            .getByRole('button', { name: 'Live' })
            .click();

        const previewPre = page.locator('aside[aria-labelledby="json-preview-heading"] pre');
        await expect(previewPre).toBeVisible();
        await expect(previewPre).not.toContainText('NaN');
        await expect
            .poll(async () => {
                const text = await previewPre.textContent();
                if (!text) {
                    return null;
                }
                return JSON.parse(text) as Record<string, unknown>;
            })
            .toMatchObject({
                overall_rating: 3,
                verification_code: '482913',
                approval_signature: {
                    typedName: 'Taylor Morgan',
                },
            });

        expect(pageErrors).toEqual([]);
        expect(consoleErrors).toEqual([]);
    });
});
