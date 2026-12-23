/**
 * Playwright helpers for @eidos/laravel-forms.
 * Uses minimal structural types so `vue-tsc` passes even when optional peer packages
 * (`@playwright/test`, `@axe-core/playwright`) are not installed.
 */
import {
    AmbiguousFormError,
    FieldNotFillableError,
    FieldNotFoundError,
    FormSelectors,
    OptionNotFoundError,
    RepeaterLimitError,
    actionSelector,
    fieldSelector,
    flattenFillData,
    formSelector,
    isFillDateRange,
    isFillFile,
    isFillOptionRef,
    optionValueSelector,
    repeaterItemSelector,
    repeaterSelector,
    stepSelector,
    type FieldDriver,
    type FillData,
    type FillFile,
    type FillOptions,
    type FillPrimitive,
    type FillValue,
    type FormLocateOptions,
    type SubmitOptions,
    type SubmitOutcome,
} from '../index';

export interface PlaywrightLocatorLike {
    locator(selector: string): PlaywrightLocatorLike;
    getByRole(role: string, options?: { name?: string | RegExp; exact?: boolean }): PlaywrightLocatorLike;
    first(): PlaywrightLocatorLike;
    nth(index: number): PlaywrightLocatorLike;
    count(): Promise<number>;
    isVisible(): Promise<boolean>;
    isChecked(): Promise<boolean>;
    getAttribute(name: string): Promise<string | null>;
    textContent(): Promise<string | null>;
    click(options?: { timeout?: number }): Promise<void>;
    fill(value: string, options?: { timeout?: number }): Promise<void>;
    press(key: string, options?: { timeout?: number }): Promise<void>;
    focus(options?: { timeout?: number }): Promise<void>;
    setChecked(checked: boolean, options?: { timeout?: number }): Promise<void>;
    setInputFiles(
        files: string | string[] | FillFile | FillFile[],
        options?: { timeout?: number },
    ): Promise<void>;
    waitFor(options?: { state?: 'attached' | 'detached' | 'visible' | 'hidden'; timeout?: number }): Promise<void>;
    evaluate<TResult, TArg = undefined>(
        fn: (el: Element, arg: TArg) => TResult,
        arg?: TArg,
    ): Promise<TResult>;
}

export interface PlaywrightKeyboardLike {
    type(text: string): Promise<void>;
    press(key: string): Promise<void>;
}

export interface PlaywrightPageLike {
    url(): string;
    locator(selector: string): PlaywrightLocatorLike;
    getByRole(role: string, options?: { name?: string | RegExp; exact?: boolean }): PlaywrightLocatorLike;
    keyboard: PlaywrightKeyboardLike;
    waitForFunction<TArg = undefined>(
        fn: (arg: TArg) => boolean | Promise<boolean>,
        arg?: TArg,
        options?: { timeout?: number },
    ): Promise<unknown>;
}

export interface PlaywrightExpectAssertions {
    toBeVisible(options?: { timeout?: number }): Promise<void>;
    toBeHidden(options?: { timeout?: number }): Promise<void>;
    toContainText(expected: string | RegExp, options?: { timeout?: number }): Promise<void>;
    toHaveAttribute(name: string, value: string | RegExp, options?: { timeout?: number }): Promise<void>;
}

export type PlaywrightExpectFn = (target: PlaywrightLocatorLike) => PlaywrightExpectAssertions;

export interface PlaywrightAxeResults {
    violations: Array<{ id: string; help?: string; nodes?: Array<{ target: string[] }> }>;
}

export interface PlaywrightAxeBuilderLike {
    withTags(tags: string[]): PlaywrightAxeBuilderLike;
    disableRules(rules: string[]): PlaywrightAxeBuilderLike;
    analyze(): Promise<PlaywrightAxeResults>;
}

export type PlaywrightAxeBuilderConstructor = new (options: {
    page: PlaywrightPageLike;
}) => PlaywrightAxeBuilderLike;

export interface PlaywrightTestLike {
    extend<TFixtures extends Record<string, unknown>>(
        fixtures: Record<string, unknown>,
    ): unknown;
}

export interface FormRepeaterHandle {
    count(): Promise<number>;
    add(): Promise<void>;
    remove(index: number): Promise<void>;
    item(index: number): PlaywrightLocatorLike;
}

export interface FormHandle {
    readonly root: PlaywrightLocatorLike;
    field(path: string): PlaywrightLocatorLike;
    input(path: string): PlaywrightLocatorLike;
    fill(data: FillData, options?: FillOptions): Promise<void>;
    submit(options?: SubmitOptions): Promise<SubmitOutcome>;
    next(): Promise<void>;
    back(): Promise<void>;
    goToStep(name: string): Promise<void>;
    currentStep(): Promise<string | null>;
    readValue(path: string): Promise<unknown>;
    repeater(path: string): FormRepeaterHandle;
}

export type PlaywrightFieldDriver = FieldDriver<PlaywrightPageLike, PlaywrightLocatorLike>;

export const WCAG_TAGS = [
    'wcag2a',
    'wcag2aa',
    'wcag21a',
    'wcag21aa',
    'wcag22aa',
] as const;

const PLAYWRIGHT_PKG = '@playwright/test';
const AXE_PKG = '@axe-core/playwright';

const customDrivers = new Map<string, PlaywrightFieldDriver>();

export function registerFieldDriver(component: string, driver: PlaywrightFieldDriver): void {
    customDrivers.set(component, driver);
}

export function clearCustomFieldDrivers(): void {
    customDrivers.clear();
}

async function loadPlaywrightExpect(): Promise<PlaywrightExpectFn> {
    const mod = (await import(/* @vite-ignore */ PLAYWRIGHT_PKG)) as {
        expect?: PlaywrightExpectFn;
    };
    if (typeof mod.expect !== 'function') {
        throw new Error('[@eidos/laravel-forms/testing/playwright] @playwright/test is required.');
    }
    return mod.expect;
}

async function loadAxeBuilder(): Promise<PlaywrightAxeBuilderConstructor> {
    const mod = (await import(/* @vite-ignore */ AXE_PKG)) as {
        default?: PlaywrightAxeBuilderConstructor;
        AxeBuilder?: PlaywrightAxeBuilderConstructor;
    };
    const Ctor = mod.default ?? mod.AxeBuilder;
    if (typeof Ctor !== 'function') {
        throw new Error(
            '[@eidos/laravel-forms/testing/playwright] @axe-core/playwright is required for expectFormAccessible().',
        );
    }
    return Ctor;
}

async function resolveFormRoot(
    page: PlaywrightPageLike,
    options?: FormLocateOptions,
): Promise<PlaywrightLocatorLike> {
    // Scope to an open dialog if present (Playwright >=1.65 actions wait for non-inert targets).
    const openDialog = page.getByRole('dialog');
    const dialogCount = await openDialog.count();
    const baseScope: PlaywrightPageLike | PlaywrightLocatorLike =
        dialogCount > 0 && (await openDialog.first().isVisible())
            ? openDialog.first()
            : page;

    const selector = formSelector(options?.formId);
    const matching = baseScope.locator(selector);
    const count = await matching.count();

    if (options?.formId) {
        return matching.first();
    }

    if (count > 1) {
        const ids: string[] = [];
        for (let i = 0; i < count; i += 1) {
            const id = await matching.nth(i).getAttribute(FormSelectors.formIdAttr);
            ids.push(id ?? `<unnamed-${i}>`);
        }
        throw new AmbiguousFormError(ids);
    }

    return matching.first();
}

function getFormRootLocator(
    page: PlaywrightPageLike,
    options?: FormLocateOptions,
): PlaywrightLocatorLike {
    const selector = formSelector(options?.formId);
    return page.locator(selector).first();
}

async function waitForFormSettled(
    page: PlaywrightPageLike,
    root: PlaywrightLocatorLike,
    timeout?: number,
): Promise<void> {
    const loadingCount = await root.locator(FormSelectors.loadingState).count();
    if (loadingCount > 0) {
        await root.locator(FormSelectors.loadingState).first().waitFor({
            state: 'hidden',
            ...(timeout !== undefined ? { timeout } : {}),
        });
    }

    const formId = await root.getAttribute(FormSelectors.formIdAttr);
    if (!formId) {
        return;
    }
    await page.waitForFunction(
        (id) => {
            const el = document.querySelector(`[data-form-id="${id.replace(/\\/g, '\\\\').replace(/"/g, '\\"')}"]`);
            if (!el) {
                return true;
            }
            const state = el.getAttribute('data-form-state');
            return state !== 'saving' && state !== 'submitting';
        },
        formId,
        timeout !== undefined ? { timeout } : undefined,
    );
}

async function expandCollapsedParentSection(
    root: PlaywrightLocatorLike,
    path: string,
    timeout?: number,
): Promise<void> {
    const selector = fieldSelector(path);
    const field = root.locator(selector).first();
    if ((await field.count()) === 0) {
        return;
    }
    if (await field.isVisible()) {
        return;
    }

    const triggers = root.locator(FormSelectors.sectionTrigger);
    const triggerCount = await triggers.count();
    for (let i = 0; i < triggerCount; i += 1) {
        const trigger = triggers.nth(i);
        const expanded = await trigger.getAttribute('aria-expanded');
        if (expanded === 'false') {
            await trigger.click(timeout !== undefined ? { timeout } : undefined);
            if (await field.isVisible()) {
                return;
            }
        }
    }
}

function isoDigitsForOrder(iso: string, order: string | null): string {
    const datePart = iso.slice(0, 10);
    const parts = datePart.split('-');
    const year = parts[0] ?? '';
    const month = parts[1] ?? '';
    const day = parts[2] ?? '';
    switch (order) {
        case 'dmy':
            return `${day}${month}${year}`;
        case 'mdy':
            return `${month}${day}${year}`;
        case 'ymd':
        default:
            return `${year}${month}${day}`;
    }
}

function timeDigits(iso: string): string {
    const timeMatch = iso.match(/(\d{2}):(\d{2})/);
    if (!timeMatch) {
        return '';
    }
    return `${timeMatch[1] ?? ''}${timeMatch[2] ?? ''}`;
}

async function selectChoiceOption(
    page: PlaywrightPageLike,
    field: PlaywrightLocatorLike,
    rawItem: FillValue,
    path: string,
    timeout?: number,
): Promise<void> {
    if (isFillOptionRef(rawItem)) {
        if (rawItem.$search !== undefined) {
            const searchInput = field.getByRole('combobox').first();
            await searchInput.fill(rawItem.$search, timeout !== undefined ? { timeout } : undefined);
            await waitForRemoteOptions(page, path, timeout !== undefined ? { timeout } : undefined);
        }
        if (rawItem.$label !== undefined) {
            await page
                .getByRole('option', { name: rawItem.$label })
                .first()
                .click(timeout !== undefined ? { timeout } : undefined);
            return;
        }
        if (rawItem.$value !== undefined) {
            const opt = page.locator(optionValueSelector(rawItem.$value)).first();
            if ((await opt.count()) === 0) {
                throw new OptionNotFoundError(
                    path,
                    rawItem,
                    'Pass { $search, $label } for remote option sources.',
                );
            }
            await opt.click(timeout !== undefined ? { timeout } : undefined);
            return;
        }
        throw new OptionNotFoundError(path, rawItem);
    }

    const opt = page.locator(optionValueSelector(rawItem as FillPrimitive)).first();
    if ((await opt.count()) === 0) {
        throw new OptionNotFoundError(
            path,
            rawItem,
            'For remote selects, pass { $search, $label } to fetch matching options first.',
        );
    }
    await opt.click(timeout !== undefined ? { timeout } : undefined);
}

async function fillByBuiltInDriver(
    page: PlaywrightPageLike,
    field: PlaywrightLocatorLike,
    value: FillValue,
    path: string,
    component: string,
    timeout?: number,
): Promise<void> {
    const custom = customDrivers.get(component);
    if (custom) {
        await custom.fill(field, value, { page, path, component, timeout });
        return;
    }

    const actionOpts = timeout !== undefined ? { timeout } : undefined;

    switch (component) {
        case 'hidden':
            throw new FieldNotFillableError(path, component);

        case 'text':
        case 'password':
        case 'textarea':
        case 'number':
        case 'currency': {
            const input = field.locator(FormSelectors.fieldInput).first();
            await input.fill(value === null ? '' : String(value), actionOpts);
            return;
        }

        case 'select':
        case 'multi-select':
        case 'combobox': {
            const trigger = field.getByRole('combobox').first();
            await trigger.click(actionOpts);
            if (Array.isArray(value)) {
                for (const entry of value) {
                    await selectChoiceOption(page, field, entry, path, timeout);
                }
                await page.keyboard.press('Escape');
                return;
            }
            await selectChoiceOption(page, field, value, path, timeout);
            return;
        }

        case 'checkbox': {
            await field.getByRole('checkbox').first().setChecked(Boolean(value), actionOpts);
            return;
        }

        case 'toggle': {
            await field.getByRole('switch').first().setChecked(Boolean(value), actionOpts);
            return;
        }

        case 'checkbox-group': {
            const desired = new Set(
                (Array.isArray(value) ? value : [value]).map((item) => String(item)),
            );
            const items = field.locator(`[${FormSelectors.optionValueAttr}]`);
            const count = await items.count();
            for (let i = 0; i < count; i += 1) {
                const item = items.nth(i);
                const optVal = (await item.getAttribute(FormSelectors.optionValueAttr)) ?? '';
                const shouldCheck = desired.has(optVal);
                const isChecked = await item.isChecked();
                if (shouldCheck !== isChecked) {
                    await item.click(actionOpts);
                }
            }
            return;
        }

        case 'radio-group':
        case 'segmented-control': {
            const opt = field.locator(optionValueSelector(value as FillPrimitive)).first();
            if ((await opt.count()) === 0) {
                throw new OptionNotFoundError(path, value);
            }
            await opt.click(actionOpts);
            return;
        }

        case 'tag-input': {
            const input = field.locator(FormSelectors.fieldInput).first();
            const tags = Array.isArray(value) ? value : [value];
            for (const tag of tags) {
                await input.fill(String(tag), actionOpts);
                await input.press('Enter', actionOpts);
            }
            return;
        }

        case 'date':
        case 'time':
        case 'datetime': {
            const order = await field.getAttribute(FormSelectors.dateOrderAttr);
            const firstInput = field.locator(FormSelectors.fieldInput).first();
            await firstInput.focus(actionOpts);
            const iso = String(value);
            const digits =
                component === 'time'
                    ? timeDigits(iso)
                    : component === 'datetime'
                      ? `${isoDigitsForOrder(iso, order)}${timeDigits(iso)}`
                      : isoDigitsForOrder(iso, order);
            await page.keyboard.type(digits);
            return;
        }

        case 'date-range': {
            if (!isFillDateRange(value)) {
                throw new Error(`Expected { start, end } ISO object for date-range "${path}".`);
            }
            const order = await field.getAttribute(FormSelectors.dateOrderAttr);
            const inputs = field.locator(FormSelectors.fieldInput);
            await inputs.nth(0).focus(actionOpts);
            await page.keyboard.type(isoDigitsForOrder(value.start, order));
            await inputs.nth(1).focus(actionOpts);
            await page.keyboard.type(isoDigitsForOrder(value.end, order));
            return;
        }

        case 'file':
        case 'image': {
            const fileInput = field.locator('input[type="file"]').first();
            const files: string | string[] | FillFile | FillFile[] = Array.isArray(value)
                ? (value as FillFile[])
                : isFillFile(value)
                  ? value
                  : String(value);
            await fileInput.setInputFiles(files, actionOpts);
            const loading = field.locator(FormSelectors.loadingState);
            if ((await loading.count()) > 0) {
                await loading.first().waitFor({
                    state: 'hidden',
                    ...(timeout !== undefined ? { timeout } : {}),
                });
            }
            return;
        }

        case 'repeater':
        case 'table-repeater':
        case 'table_repeater': {
            const rows = Array.isArray(value) ? value : [];
            const maxRaw = await field.getAttribute('data-form-max-items');
            if (maxRaw !== null && /^\d+$/.test(maxRaw)) {
                const maxItems = Number(maxRaw);
                if (rows.length > maxItems) {
                    throw new RepeaterLimitError(path, rows.length, maxItems);
                }
            }
            const repeaterEl = field.locator(repeaterSelector(path)).first();
            const scope = (await repeaterEl.count()) > 0 ? repeaterEl : field;
            const addBtn = scope.locator(actionSelector('repeater-add')).first();

            while ((await scope.locator(`[${FormSelectors.repeaterItemAttr}]`).count()) < rows.length) {
                await addBtn.click(actionOpts);
            }
            while ((await scope.locator(`[${FormSelectors.repeaterItemAttr}]`).count()) > rows.length) {
                const currentCount = await scope.locator(`[${FormSelectors.repeaterItemAttr}]`).count();
                const lastItem = scope.locator(repeaterItemSelector(currentCount - 1)).first();
                await lastItem.locator(actionSelector('repeater-remove')).first().click(actionOpts);
            }

            for (let i = 0; i < rows.length; i += 1) {
                const rowData = rows[i];
                if (typeof rowData !== 'object' || rowData === null || Array.isArray(rowData)) {
                    continue;
                }
                const rowEntries = flattenFillData(rowData as FillData, `${path}.${i}`);
                const itemScope = scope.locator(repeaterItemSelector(i)).first();
                for (const [childPath, childVal] of rowEntries.entries()) {
                    const childField = itemScope.locator(fieldSelector(childPath)).first();
                    const childComp = (await childField.getAttribute(FormSelectors.componentAttr)) ?? 'text';
                    await fillByBuiltInDriver(page, childField, childVal, childPath, childComp, timeout);
                }
            }
            return;
        }

        default: {
            const fallbackInput = field.locator(FormSelectors.fieldInput).first();
            await fallbackInput.fill(value === null ? '' : String(value), actionOpts);
        }
    }
}

export function form(page: PlaywrightPageLike, options?: FormLocateOptions): FormHandle {
    const root = getFormRootLocator(page, options);

    const field = (path: string): PlaywrightLocatorLike =>
        root.locator(fieldSelector(path)).first();

    const input = (path: string): PlaywrightLocatorLike =>
        field(path).locator(FormSelectors.fieldInput).first();

    const currentStep = async (): Promise<string | null> => {
        const activeRoot = await resolveFormRoot(page, options);
        const stepEl = activeRoot.locator(FormSelectors.currentStep).first();
        if ((await stepEl.count()) === 0) {
            return null;
        }
        return stepEl.getAttribute(FormSelectors.stepAttr);
    };

    const next = async (): Promise<void> => {
        const activeRoot = await resolveFormRoot(page, options);
        const before = await currentStep();
        await activeRoot.locator(actionSelector('next')).first().click(
            options?.timeout !== undefined ? { timeout: options.timeout } : undefined,
        );
        await waitForFormSettled(page, activeRoot, options?.timeout);
        if (before !== null) {
            await page.waitForFunction(
                (prev) => {
                    const el = document.querySelector('[data-form-step-state="current"]');
                    return el?.getAttribute('data-form-step') !== prev;
                },
                before,
                options?.timeout !== undefined ? { timeout: options.timeout } : undefined,
            );
        }
    };

    const back = async (): Promise<void> => {
        const activeRoot = await resolveFormRoot(page, options);
        await activeRoot.locator(actionSelector('previous')).first().click(
            options?.timeout !== undefined ? { timeout: options.timeout } : undefined,
        );
        await waitForFormSettled(page, activeRoot, options?.timeout);
    };

    const goToStep = async (name: string): Promise<void> => {
        const activeRoot = await resolveFormRoot(page, options);
        const pill = activeRoot.locator(stepSelector(name)).first();
        if ((await pill.count()) === 0) {
            throw new Error(`Step "${name}" was not found or is not navigable.`);
        }
        await pill.click(options?.timeout !== undefined ? { timeout: options.timeout } : undefined);
        await waitForFormSettled(page, activeRoot, options?.timeout);
    };

    const fill = async (data: FillData, fillOptions?: FillOptions): Promise<void> => {
        const mergedOptions = { ...options, ...fillOptions };
        const strict = mergedOptions.strict ?? true;
        const settle = mergedOptions.settle ?? true;
        const acrossSteps = mergedOptions.acrossSteps ?? false;
        const activeRoot = await resolveFormRoot(page, mergedOptions);
        const pending = flattenFillData(data);

        const maxStepAdvances = acrossSteps
            ? Math.max(1, await activeRoot.locator(`[${FormSelectors.stepAttr}]`).count())
            : 0;

        for (let stepPass = 0; stepPass <= maxStepAdvances && pending.size > 0; stepPass += 1) {
            // Fill in DOM order so conditional reveals settle deterministically.
            const domOrder = await activeRoot.evaluate((el) =>
                Array.from(el.querySelectorAll('[data-form-field]')).map(
                    (node) => node.getAttribute('data-form-field') ?? '',
                ),
            );

            let filledInPass = false;
            for (const path of domOrder) {
                if (!pending.has(path)) {
                    continue;
                }
                await expandCollapsedParentSection(activeRoot, path, mergedOptions.timeout);
                const fieldEl = activeRoot.locator(fieldSelector(path)).first();
                if (!(await fieldEl.isVisible())) {
                    continue;
                }
                const value = pending.get(path) as FillValue;
                const component = (await fieldEl.getAttribute(FormSelectors.componentAttr)) ?? 'text';
                await fillByBuiltInDriver(page, fieldEl, value, path, component, mergedOptions.timeout);
                pending.delete(path);
                filledInPass = true;
                if (settle) {
                    await waitForFormSettled(page, activeRoot, mergedOptions.timeout);
                }
            }

            if (pending.size === 0) {
                return;
            }

            if (!acrossSteps || stepPass === maxStepAdvances) {
                break;
            }

            const nextBtn = activeRoot.locator(actionSelector('next')).first();
            if ((await nextBtn.count()) === 0) {
                if (!filledInPass) {
                    break;
                }
                continue;
            }
            await next();
        }

        if (strict && pending.size > 0) {
            const missingPath = Array.from(pending.keys())[0] ?? '';
            const existsInDom = (await activeRoot.locator(fieldSelector(missingPath)).count()) > 0;
            const stepName = await currentStep();
            throw new FieldNotFoundError(
                missingPath,
                stepName,
                existsInDom ? 'field exists but is hidden' : undefined,
            );
        }
    };

    const submit = async (submitOptions?: SubmitOptions): Promise<SubmitOutcome> => {
        const merged = { ...options, ...submitOptions };
        const activeRoot = await resolveFormRoot(page, merged);
        await activeRoot.locator(actionSelector('submit')).first().click(
            merged.timeout !== undefined ? { timeout: merged.timeout } : undefined,
        );
        await waitForFormSettled(page, activeRoot, merged.timeout);

        const rawState = await activeRoot.getAttribute(FormSelectors.formStateAttr);
        const state: 'idle' | 'invalid' = rawState === 'invalid' ? 'invalid' : 'idle';
        const errorCount = await activeRoot.locator(FormSelectors.fieldError).count();

        if (merged.expect === 'success' && (state !== 'idle' || errorCount > 0)) {
            throw new Error(
                `Expected form submit to succeed, but state was "${state}" with ${errorCount} error(s).`,
            );
        }
        if (merged.expect === 'invalid' && state !== 'invalid') {
            throw new Error(`Expected form submit to be invalid, but final state was "${state}".`);
        }

        return { state, url: page.url() };
    };

    const readValue = async (path: string): Promise<unknown> => {
        const activeRoot = await resolveFormRoot(page, options);
        const raw = await activeRoot.locator(fieldSelector(path)).first().getAttribute(
            FormSelectors.valueAttr,
        );
        if (raw === null) {
            throw new Error(
                `Attribute ${FormSelectors.valueAttr} is missing for "${path}". Enable createFormBuilder({ testing: { exposeValues: true } }) and ensure the field is not sensitive.`,
            );
        }
        return JSON.parse(raw) as unknown;
    };

    const repeater = (path: string): FormRepeaterHandle => {
        const scope = root.locator(repeaterSelector(path)).first();
        return {
            count: () => scope.locator(`[${FormSelectors.repeaterItemAttr}]`).count(),
            add: async () => {
                await scope.locator(actionSelector('repeater-add')).first().click(
                    options?.timeout !== undefined ? { timeout: options.timeout } : undefined,
                );
            },
            remove: async (index: number) => {
                await scope
                    .locator(repeaterItemSelector(index))
                    .first()
                    .locator(actionSelector('repeater-remove'))
                    .first()
                    .click(options?.timeout !== undefined ? { timeout: options.timeout } : undefined);
            },
            item: (index: number) => scope.locator(repeaterItemSelector(index)).first(),
        };
    };

    return {
        root,
        field,
        input,
        fill,
        submit,
        next,
        back,
        goToStep,
        currentStep,
        readValue,
        repeater,
    };
}

export async function fillForm(
    page: PlaywrightPageLike,
    data: FillData,
    options?: FillOptions,
): Promise<void> {
    await form(page, options).fill(data, options);
}

export async function submitForm(
    page: PlaywrightPageLike,
    options?: SubmitOptions,
): Promise<SubmitOutcome> {
    return form(page, options).submit(options);
}

export async function expectFieldError(
    page: PlaywrightPageLike,
    path: string,
    message?: string | RegExp,
    options?: FormLocateOptions & { expectFn?: PlaywrightExpectFn },
): Promise<void> {
    const expect = options?.expectFn ?? (await loadPlaywrightExpect());
    const handle = form(page, options);
    const errorEl = handle.field(path).locator(FormSelectors.fieldError).first();
    const timeoutOpt = options?.timeout !== undefined ? { timeout: options.timeout } : undefined;
    await expect(errorEl).toBeVisible(timeoutOpt);
    if (message !== undefined) {
        await expect(errorEl).toContainText(message, timeoutOpt);
    }
    await expect(handle.input(path)).toHaveAttribute('aria-invalid', 'true', timeoutOpt);
}

export async function expectNoFieldErrors(
    page: PlaywrightPageLike,
    options?: FormLocateOptions & { expectFn?: PlaywrightExpectFn },
): Promise<void> {
    const expect = options?.expectFn ?? (await loadPlaywrightExpect());
    const activeRoot = await resolveFormRoot(page, options);
    await expect(activeRoot.locator(FormSelectors.fieldError).first()).toBeHidden(
        options?.timeout !== undefined ? { timeout: options.timeout } : undefined,
    );
}

export async function expectFieldVisible(
    page: PlaywrightPageLike,
    path: string,
    options?: FormLocateOptions & { expectFn?: PlaywrightExpectFn },
): Promise<void> {
    const expect = options?.expectFn ?? (await loadPlaywrightExpect());
    await expect(form(page, options).field(path)).toBeVisible(
        options?.timeout !== undefined ? { timeout: options.timeout } : undefined,
    );
}

export async function expectFieldHidden(
    page: PlaywrightPageLike,
    path: string,
    options?: FormLocateOptions & { expectFn?: PlaywrightExpectFn },
): Promise<void> {
    const expect = options?.expectFn ?? (await loadPlaywrightExpect());
    await expect(form(page, options).field(path)).toBeHidden(
        options?.timeout !== undefined ? { timeout: options.timeout } : undefined,
    );
}

export async function goToNextStep(
    page: PlaywrightPageLike,
    options?: FormLocateOptions,
): Promise<void> {
    await form(page, options).next();
}

export async function goToPreviousStep(
    page: PlaywrightPageLike,
    options?: FormLocateOptions,
): Promise<void> {
    await form(page, options).back();
}

export async function goToStep(
    page: PlaywrightPageLike,
    name: string,
    options?: FormLocateOptions,
): Promise<void> {
    await form(page, options).goToStep(name);
}

export async function expectCurrentStep(
    page: PlaywrightPageLike,
    name: string,
    options?: FormLocateOptions & { expectFn?: PlaywrightExpectFn },
): Promise<void> {
    const expect = options?.expectFn ?? (await loadPlaywrightExpect());
    const activeRoot = await resolveFormRoot(page, options);
    await expect(activeRoot.locator(stepSelector(name)).first()).toHaveAttribute(
        FormSelectors.stepStateAttr,
        'current',
        options?.timeout !== undefined ? { timeout: options.timeout } : undefined,
    );
}

export async function waitForRemoteOptions(
    page: PlaywrightPageLike,
    path: string,
    options?: FormLocateOptions,
): Promise<void> {
    const activeRoot = await resolveFormRoot(page, options);
    const loading = activeRoot.locator(fieldSelector(path)).locator(FormSelectors.loadingState);
    if ((await loading.count()) > 0) {
        await loading.first().waitFor({
            state: 'hidden',
            ...(options?.timeout !== undefined ? { timeout: options.timeout } : {}),
        });
    }
    const listboxLoading = page.getByRole('listbox').locator(FormSelectors.loadingState);
    if ((await listboxLoading.count()) > 0) {
        await listboxLoading.first().waitFor({
            state: 'hidden',
            ...(options?.timeout !== undefined ? { timeout: options.timeout } : {}),
        });
    }
}

export interface ExpectFormAccessibleOptions {
    formId?: string;
    tags?: readonly string[];
    disableRules?: readonly string[];
    axeBuilder?: PlaywrightAxeBuilderConstructor;
}

export async function expectFormAccessible(
    page: PlaywrightPageLike,
    options?: ExpectFormAccessibleOptions,
): Promise<PlaywrightAxeResults> {
    const AxeBuilderCtor = options?.axeBuilder ?? (await loadAxeBuilder());
    const builder = new AxeBuilderCtor({ page }).withTags([
        ...(options?.tags ?? WCAG_TAGS),
    ]);
    if (options?.disableRules && options.disableRules.length > 0) {
        builder.disableRules([...options.disableRules]);
    }
    const results = await builder.analyze();
    if (results.violations.length > 0) {
        const summary = results.violations
            .map((v) => `${v.id}${v.help ? ` (${v.help})` : ''}`)
            .join('; ');
        throw new Error(`Accessibility violations detected: ${summary}`);
    }
    return results;
}

export function createFormTest<TTest extends PlaywrightTestLike>(baseTest: TTest): unknown {
    return baseTest.extend<{ form: FormHandle }>({
        form: async (
            { page }: { page: PlaywrightPageLike },
            use: (handle: FormHandle) => Promise<void>,
        ) => {
            await use(form(page));
        },
    });
}
