import { expect, test, type Page } from '@playwright/test';

const WIZARD_VALIDATE_PATH = '/_form-builder/onboarding-wizard-form/validate';
const PRIMARY_VALIDATION_PATH = '/demo/validation-modes';
const SECONDARY_VALIDATION_PATH = '/demo/validation-modes/secondary';
const DB_DRAFTS_PATH = '/_form-builder/drafts-autosave-database-form/drafts';
const LOCAL_DRAFTS_PATH = '/_form-builder/drafts-autosave-local-form/drafts';

interface RecordedKeyEvent {
    key: string;
    ctrlKey: boolean;
    metaKey: boolean;
    shiftKey: boolean;
    defaultPrevented: boolean;
}

type ShortcutWindow = Window & {
    __fbShortcutEvents?: RecordedKeyEvent[];
    __fbShortcutCleanup?: () => void;
};

async function installModSObserver(page: Page): Promise<void> {
    await page.evaluate(() => {
        const win = window as ShortcutWindow;
        win.__fbShortcutCleanup?.();
        const events: RecordedKeyEvent[] = [];
        const onKeydown = (event: KeyboardEvent): void => {
            if (event.key.toLowerCase() !== 's' || !(event.ctrlKey || event.metaKey)) {
                return;
            }
            // Capture defaultPrevented strictly after <form> handles the event,
            // then suppress the native Save dialog in headed browser runs.
            events.push({
                key: event.key,
                ctrlKey: event.ctrlKey,
                metaKey: event.metaKey,
                shiftKey: event.shiftKey,
                defaultPrevented: event.defaultPrevented,
            });
            event.preventDefault();
        };
        window.addEventListener('keydown', onKeydown);
        win.__fbShortcutEvents = events;
        win.__fbShortcutCleanup = () => {
            window.removeEventListener('keydown', onKeydown);
            delete win.__fbShortcutCleanup;
        };
    });
}

async function readAndCleanupModSObserver(page: Page): Promise<RecordedKeyEvent[]> {
    return page.evaluate(async () => {
        await new Promise<void>((resolve) => {
            requestAnimationFrame(() => {
                requestAnimationFrame(() => resolve());
            });
        });
        const win = window as ShortcutWindow;
        const events = [...(win.__fbShortcutEvents ?? [])];
        win.__fbShortcutCleanup?.();
        delete win.__fbShortcutEvents;
        return events;
    });
}

function requestPathname(url: string): string {
    return new URL(url).pathname;
}

test.describe('Keyboard shortcuts and overlay Escape precedence', () => {
    test('submits from inside a textarea on Mod+Enter without inserting a newline while keeping plain Enter as newline', async ({
        page,
    }) => {
        await page.goto('/demo/validation-modes?mode=on_submit');

        const primaryForm = page.locator('form[data-form-id="validation-modes-form"]');
        const primarySection = page.getByRole('region', { name: 'Primary form' });
        const bio = primaryForm.getByLabel('Short Bio');

        let submitCount = 0;
        page.on('request', (req) => {
            if (
                requestPathname(req.url()) === PRIMARY_VALIDATION_PATH &&
                req.method() === 'POST' &&
                req.headers()['precognition'] !== 'true'
            ) {
                submitCount += 1;
            }
        });

        await primaryForm.getByLabel('Username').fill('alex_dev');
        await primaryForm.getByLabel('Email').fill('alex@eidos.dev');

        // Plain Enter inside <textarea> must insert a newline and never submit
        await bio.fill('First line');
        await bio.press('Enter');
        await expect(bio).toHaveValue('First line\n');
        expect(submitCount).toBe(0);

        // Mod+Enter inside <textarea> submits cleanly without appending a newline
        const bioText = 'Keyboard shortcut bio';
        await bio.fill(bioText);

        const submitPromise = page.waitForResponse(
            (res) =>
                requestPathname(res.url()) === PRIMARY_VALIDATION_PATH &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] !== 'true',
        );
        await bio.press('ControlOrMeta+Enter');
        const submitRes = await submitPromise;

        const submitPayload = submitRes.request().postDataJSON() as Record<string, unknown> | null;
        expect(submitPayload?.bio).toBe(bioText);
        expect(submitCount).toBe(1);
        await expect(bio).toHaveValue(bioText);
        await expect(primarySection.getByText('Submitted successfully.')).toBeVisible();
    });

    test('advances wizard steps on Mod+Enter and opens ConfirmModal on the final step without bypassing confirmation', async ({
        page,
    }) => {
        await page.goto('/demo/wizard');

        const form = page.locator('form[data-form-id="onboarding-wizard-form"]');
        const accountStepBtn = form.locator('button[data-form-step="account"]');
        const companyStepBtn = form.locator('button[data-form-step="company"]');
        const preferencesStepBtn = form.locator('button[data-form-step="preferences"]');
        const reviewStepBtn = form.locator('button[data-form-step="review"]');

        await expect(accountStepBtn).toHaveAttribute('aria-current', 'step');
        await expect(companyStepBtn).toHaveCount(0);

        let submitCount = 0;
        page.on('request', (req) => {
            if (
                requestPathname(req.url()) === '/demo/wizard' &&
                req.method() === 'POST' &&
                req.headers()['precognition'] !== 'true'
            ) {
                submitCount += 1;
            }
        });

        // Step 1 (Account): Mod+Enter validates via Precognition and advances to Preferences (skipping Company)
        await form.getByLabel('Full Name').fill('Jane Doe');
        const workEmail = form.getByLabel('Work Email');
        await workEmail.fill('jane@company.com');

        const stepOnePassPromise = page.waitForResponse(
            (res) =>
                res.url().includes(WIZARD_VALIDATE_PATH) &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] === 'true',
        );
        await workEmail.press('ControlOrMeta+Enter');
        const stepOnePassRes = await stepOnePassPromise;
        expect(stepOnePassRes.status()).toBe(204);
        expect(stepOnePassRes.headers()['precognition-success']).toBe('true');
        await expect(preferencesStepBtn).toHaveAttribute('aria-current', 'step');
        await expect(form.getByRole('switch', { name: 'Subscribe to newsletter' })).toBeVisible();
        expect(submitCount).toBe(0);

        // Step 2 (Preferences): focus a form control (step button avoids Reka UI Enter handling) and advance to Review
        await preferencesStepBtn.focus();
        const stepTwoPassPromise = page.waitForResponse(
            (res) =>
                res.url().includes(WIZARD_VALIDATE_PATH) &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] === 'true',
        );
        await preferencesStepBtn.press('ControlOrMeta+Enter');
        const stepTwoPassRes = await stepTwoPassPromise;
        expect(stepTwoPassRes.status()).toBe(204);
        await expect(reviewStepBtn).toHaveAttribute('aria-current', 'step');
        expect(submitCount).toBe(0);

        // Step 3 (Review): check confirmation box, then Mod+Enter must open ConfirmModal without submitting
        const termsCheckbox = form.getByRole('checkbox', {
            name: 'I confirm these onboarding details are accurate.',
        });
        await termsCheckbox.check();
        await expect(termsCheckbox).toBeChecked();

        await reviewStepBtn.focus();
        await reviewStepBtn.press('ControlOrMeta+Enter');

        const confirmDialog = page.getByRole('dialog', { name: 'Submit onboarding?' });
        await expect(confirmDialog).toBeVisible();
        expect(submitCount).toBe(0);

        // Cancelling keeps user on the final step with checkbox state intact
        await confirmDialog.getByRole('button', { name: 'Review Again' }).click();
        await expect(confirmDialog).toBeHidden();
        expect(submitCount).toBe(0);
        await expect(reviewStepBtn).toHaveAttribute('aria-current', 'step');
        await expect(termsCheckbox).toBeChecked();

        // Re-open ConfirmModal via Mod+Enter and confirm submission
        await reviewStepBtn.focus();
        await reviewStepBtn.press('ControlOrMeta+Enter');
        await expect(confirmDialog).toBeVisible();
        expect(submitCount).toBe(0);

        const finalSubmitPromise = page.waitForResponse(
            (res) =>
                requestPathname(res.url()) === '/demo/wizard' &&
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

    test('isolates Mod+Enter to the focused form when multiple forms share a page', async ({
        page,
    }) => {
        await page.goto('/demo/validation-modes?mode=on_submit');

        const primaryForm = page.locator('form[data-form-id="validation-modes-form"]');
        const secondaryForm = page.locator('form[data-form-id="secondary-validation-form"]');
        const primarySection = page.getByRole('region', { name: 'Primary form' });
        const secondarySection = page.getByRole('region', { name: 'Secondary form' });

        let primarySubmits = 0;
        let secondarySubmits = 0;
        page.on('request', (req) => {
            if (req.method() !== 'POST' || req.headers()['precognition'] === 'true') {
                return;
            }
            const pathname = requestPathname(req.url());
            if (pathname === PRIMARY_VALIDATION_PATH) {
                primarySubmits += 1;
            } else if (pathname === SECONDARY_VALIDATION_PATH) {
                secondarySubmits += 1;
            }
        });

        const primaryUsername = primaryForm.getByLabel('Username');
        await primaryUsername.fill('alex_dev');
        await primaryForm.getByLabel('Email').fill('alex@eidos.dev');

        const secondaryUsername = secondaryForm.getByLabel('Secondary Username');
        await secondaryUsername.fill('untouched_team');

        // Mod+Enter inside primary form submits ONLY primary
        const primarySubmitPromise = page.waitForResponse(
            (res) =>
                requestPathname(res.url()) === PRIMARY_VALIDATION_PATH &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] !== 'true',
        );
        await primaryUsername.press('ControlOrMeta+Enter');
        await primarySubmitPromise;

        expect(primarySubmits).toBe(1);
        expect(secondarySubmits).toBe(0);
        await expect(primarySection.getByText('Submitted successfully.')).toBeVisible();
        await expect(secondarySection.getByText('No validation events yet.')).toBeVisible();
        await expect(secondaryForm.locator('[data-slot="field-error"]')).toHaveCount(0);
        await expect(secondaryUsername).toHaveValue('untouched_team');

        // Mod+Enter inside secondary form submits ONLY secondary (producing secondary-only error)
        const secondarySubmitPromise = page.waitForResponse(
            (res) =>
                requestPathname(res.url()) === SECONDARY_VALIDATION_PATH &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] !== 'true',
        );
        await secondaryUsername.press('ControlOrMeta+Enter');
        await secondarySubmitPromise;

        expect(primarySubmits).toBe(1);
        expect(secondarySubmits).toBe(1);
        await expect(
            secondaryForm.locator('[data-slot="field-error"]').getByText('Secondary email is required.'),
        ).toBeVisible();
        await expect(primaryForm.locator('[data-slot="field-error"]')).toHaveCount(0);
        await expect(primarySection.getByText('Submitted successfully.')).toBeVisible();
    });

    test('saves a draft on Mod+S with preventDefault() on a draft-enabled form', async ({
        page,
    }) => {
        await page.goto('/demo/drafts-and-autosave');

        const dbForm = page.locator('form[data-form-id="drafts-autosave-database-form"]');
        const titleInput = dbForm.getByLabel('Document Title');
        const draftTitle = 'Shortcut Draft Proposal';

        let localDraftRequests = 0;
        page.on('request', (req) => {
            if (req.url().includes(LOCAL_DRAFTS_PATH) && req.method() === 'POST') {
                localDraftRequests += 1;
            }
        });

        await installModSObserver(page);
        await titleInput.fill(draftTitle);

        const draftPromise = page.waitForResponse(
            (res) => res.url().includes(DB_DRAFTS_PATH) && res.request().method() === 'POST',
        );
        await titleInput.press('ControlOrMeta+s');
        const draftRes = await draftPromise;

        expect(draftRes.status()).toBe(201);
        const draftReqBody = draftRes.request().postDataJSON() as {
            values?: Record<string, unknown>;
        } | null;
        expect(draftReqBody?.values?.title).toBe(draftTitle);

        const draftJson = (await draftRes.json()) as {
            draft?: { id?: unknown; values?: Record<string, unknown> };
        };
        expect(typeof draftJson.draft?.id).toBe('string');
        expect((draftJson.draft?.id as string).length).toBeGreaterThan(0);
        expect(draftJson.draft?.values?.title).toBe(draftTitle);

        const keyEvents = await readAndCleanupModSObserver(page);
        expect(keyEvents).toHaveLength(1);
        const keyEvent = keyEvents[0];
        expect(keyEvent).toBeDefined();
        expect(keyEvent!.key.toLowerCase()).toBe('s');
        expect(keyEvent!.ctrlKey || keyEvent!.metaKey).toBe(true);
        expect(keyEvent!.shiftKey).toBe(false);
        expect(keyEvent!.defaultPrevented).toBe(true);
        expect(localDraftRequests).toBe(0);

        // Publish document to purge draft/autosave records for test isolation
        await expect(dbForm.getByRole('button', { name: 'Save Draft' })).toBeEnabled();
        const publishPromise = page.waitForResponse(
            (res) =>
                requestPathname(res.url()) === '/demo/drafts-and-autosave' &&
                res.request().method() === 'POST' &&
                res.request().headers()['precognition'] !== 'true',
        );
        await dbForm.getByRole('button', { name: 'Publish Document' }).click();
        await publishPromise;
    });

    test('leaves Mod+S unprevented and sends no draft or submit request on a non-draft form', async ({
        page,
    }) => {
        await page.goto('/demo/validation-modes?mode=on_submit');

        const primaryForm = page.locator('form[data-form-id="validation-modes-form"]');
        const primarySection = page.getByRole('region', { name: 'Primary form' });
        const username = primaryForm.getByLabel('Username');

        let unexpectedRequests = 0;
        page.on('request', (req) => {
            if (req.method() !== 'POST') {
                return;
            }
            const pathname = requestPathname(req.url());
            if (
                pathname.includes('/drafts') ||
                pathname.includes('/autosave') ||
                pathname === PRIMARY_VALIDATION_PATH ||
                pathname === SECONDARY_VALIDATION_PATH
            ) {
                unexpectedRequests += 1;
            }
        });

        await installModSObserver(page);
        await username.fill('alex_dev');
        await username.press('ControlOrMeta+s');

        const keyEvents = await readAndCleanupModSObserver(page);
        expect(keyEvents).toHaveLength(1);
        const keyEvent = keyEvents[0];
        expect(keyEvent).toBeDefined();
        expect(keyEvent!.key.toLowerCase()).toBe('s');
        expect(keyEvent!.ctrlKey || keyEvent!.metaKey).toBe(true);
        expect(keyEvent!.shiftKey).toBe(false);
        expect(keyEvent!.defaultPrevented).toBe(false);
        expect(unexpectedRequests).toBe(0);
        await expect(primarySection.getByText('No validation events yet.')).toBeVisible();
    });

    test('closes only the open SelectField popover on first Escape and triggers dirty guard on second Escape inside FormModal', async ({
        page,
    }) => {
        await page.goto('/demo/modals');

        await page.locator('button[data-demo-trigger="preloaded-modal"]').click();
        const modalDialog = page.getByRole('dialog', { name: 'Edit item' });
        const discardDialog = page.getByRole('dialog', { name: 'Unsaved changes' });
        await expect(modalDialog).toBeVisible();

        const projectName = modalDialog.getByLabel('Project Name');
        await projectName.fill('Apollo Shortcut Edit');

        const priorityTrigger = modalDialog.getByRole('combobox', { name: 'Priority' });
        await expect(priorityTrigger).toContainText('Medium');
        await priorityTrigger.click();

        const listbox = page.getByRole('listbox');
        await expect(listbox).toBeVisible();
        // Reka UI SelectContent marks sibling dialog content aria-hidden="true" while open.
        await expect(
            modalDialog.locator('button[role="combobox"]').filter({ hasText: 'Medium' }),
        ).toHaveAttribute('aria-expanded', 'true');
        await expect(listbox.getByRole('option', { name: 'High' })).toBeVisible();

        // First Escape closes only the SelectField popover; dirty modal and values remain intact
        await page.keyboard.press('Escape');
        await expect(listbox).toBeHidden();
        await expect(priorityTrigger).toHaveAttribute('aria-expanded', 'false');
        await expect(priorityTrigger).toContainText('Medium');
        await expect(priorityTrigger).toBeFocused();
        await expect(modalDialog).toBeVisible();
        await expect(discardDialog).toBeHidden();
        await expect(projectName).toHaveValue('Apollo Shortcut Edit');

        // Second Escape triggers the modal dirty guard instead of closing immediately
        await page.keyboard.press('Escape');
        await expect(discardDialog).toBeVisible();
        await expect(modalDialog).toBeVisible();

        await discardDialog.getByRole('button', { name: 'Keep editing' }).click();
        await expect(discardDialog).toBeHidden();
        await expect(modalDialog).toBeVisible();
        await expect(projectName).toHaveValue('Apollo Shortcut Edit');

        await projectName.press('Escape');
        await expect(discardDialog).toBeVisible();
        await discardDialog.getByRole('button', { name: 'Discard and close' }).click();
        await expect(discardDialog).toBeHidden();
        await expect(modalDialog).toBeHidden();
    });
});
