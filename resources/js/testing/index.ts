export type FillPrimitive = string | number | boolean | null;

export interface FillFile {
    name: string;
    mimeType: string;
    buffer: Uint8Array;
}

export interface FillOptionRef {
    $value?: FillPrimitive;
    $label?: string;
    $search?: string;
}

export interface FillDateRange {
    start: string;
    end: string;
}

export type FillValue =
    | FillPrimitive
    | FillOptionRef
    | FillFile
    | FillDateRange
    | FillValue[]
    | { [key: string]: FillValue };

export type FillData = Record<string, FillValue>;

export interface FormLocateOptions {
    formId?: string;
    timeout?: number;
}

export interface FillOptions extends FormLocateOptions {
    acrossSteps?: boolean;
    strict?: boolean;
    settle?: boolean;
}

export interface SubmitOptions extends FormLocateOptions {
    expect?: 'success' | 'invalid' | 'any';
}

export interface SubmitOutcome {
    state: 'idle' | 'invalid';
    url: string;
}

export interface FieldDriverContext<TPage = unknown> {
    page: TPage;
    path: string;
    component: string;
    timeout?: number;
}

export interface FieldDriver<TPage = unknown, TLocator = unknown> {
    fill(field: TLocator, value: FillValue, ctx: FieldDriverContext<TPage>): Promise<void>;
}

export const FormSelectors = {
    formRoot: '[data-form-id]',
    formIdAttr: 'data-form-id',
    formStateAttr: 'data-form-state',
    fieldAttr: 'data-form-field',
    componentAttr: 'data-form-component',
    valueAttr: 'data-form-value',
    repeaterAttr: 'data-form-repeater',
    repeaterItemAttr: 'data-form-repeater-item',
    optionValueAttr: 'data-form-option-value',
    stepAttr: 'data-form-step',
    stepStateAttr: 'data-form-step-state',
    dateOrderAttr: 'data-form-date-order',
    aiStateAttr: 'data-form-ai-state',
    actionAttr: 'data-form-action',
    fieldInput: '[data-slot="field-input"]',
    fieldError: '[data-slot="field-error"]',
    fieldWrapper: '[data-slot="field-wrapper"]',
    sectionTrigger: '[data-slot="section-trigger"]',
    loadingState: '[data-state="loading"]',
    currentStep: '[data-form-step-state="current"]',
} as const;

export function escapeCssAttrValue(value: string): string {
    return value.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
}

export function formSelector(formId?: string): string {
    if (formId === undefined || formId === '') {
        return FormSelectors.formRoot;
    }
    return `[${FormSelectors.formIdAttr}="${escapeCssAttrValue(formId)}"]`;
}

export function fieldSelector(path: string): string {
    return `[${FormSelectors.fieldAttr}="${escapeCssAttrValue(path)}"]`;
}

export function repeaterSelector(path: string): string {
    return `[${FormSelectors.repeaterAttr}="${escapeCssAttrValue(path)}"]`;
}

export function repeaterItemSelector(index: number): string {
    return `[${FormSelectors.repeaterItemAttr}="${Math.max(0, Math.floor(index))}"]`;
}

export function optionValueSelector(value: FillPrimitive): string {
    return `[${FormSelectors.optionValueAttr}="${escapeCssAttrValue(String(value))}"]`;
}

export function stepSelector(name: string): string {
    return `[${FormSelectors.stepAttr}="${escapeCssAttrValue(name)}"]`;
}

export type FormActionName =
    | 'submit'
    | 'next'
    | 'previous'
    | 'repeater-add'
    | 'repeater-remove'
    | 'ai-suggest'
    | (string & {});

export function actionSelector(action: FormActionName): string {
    return `[${FormSelectors.actionAttr}="${escapeCssAttrValue(action)}"]`;
}

function isPlainRecord(value: unknown): value is Record<string, FillValue> {
    if (typeof value !== 'object' || value === null || Array.isArray(value)) {
        return false;
    }
    const proto: unknown = Object.getPrototypeOf(value);
    return proto === Object.prototype || proto === null;
}

export function isFillOptionRef(value: unknown): value is FillOptionRef {
    if (!isPlainRecord(value)) {
        return false;
    }
    const keys = Object.keys(value);
    return (
        keys.length > 0 &&
        keys.every((k) => k === '$value' || k === '$label' || k === '$search')
    );
}

export function isFillFile(value: unknown): value is FillFile {
    return (
        isPlainRecord(value) &&
        typeof value.name === 'string' &&
        typeof value.mimeType === 'string' &&
        value.buffer instanceof Uint8Array
    );
}

export function isFillDateRange(value: unknown): value is FillDateRange {
    if (!isPlainRecord(value)) {
        return false;
    }
    const keys = Object.keys(value);
    return (
        keys.length === 2 &&
        typeof value.start === 'string' &&
        typeof value.end === 'string'
    );
}

/**
 * Flattens nested plain objects in `FillData` to dot-delimited field paths while
 * preserving leaf values (`FillOptionRef`, `FillFile`, `FillDateRange`, arrays, primitives).
 */
export function flattenFillData(data: FillData, prefix = ''): Map<string, FillValue> {
    const out = new Map<string, FillValue>();

    const visit = (record: Record<string, FillValue>, currentPrefix: string): void => {
        for (const [key, value] of Object.entries(record)) {
            if (!key || key === '__proto__' || key === 'constructor' || key === 'prototype') {
                continue;
            }
            const nextPath = currentPrefix ? `${currentPrefix}.${key}` : key;
            if (
                isPlainRecord(value) &&
                !isFillOptionRef(value) &&
                !isFillFile(value) &&
                !isFillDateRange(value) &&
                Object.keys(value).length > 0
            ) {
                visit(value, nextPath);
                continue;
            }
            out.set(nextPath, value);
        }
    };

    visit(data, prefix);
    return out;
}

export class FieldNotFoundError extends Error {
    public readonly path: string;
    public readonly step: string | null;

    constructor(path: string, step: string | null = null, reason?: string) {
        const suffix = reason ? ` (${reason})` : '';
        const stepPart = step ? ` on step "${step}"` : '';
        super(`Field "${path}" was not found${stepPart}${suffix}.`);
        this.name = 'FieldNotFoundError';
        this.path = path;
        this.step = step;
    }
}

export class OptionNotFoundError extends Error {
    public readonly path: string;
    public readonly value: FillValue;

    constructor(path: string, value: FillValue, suggestion?: string) {
        const hint = suggestion ? ` ${suggestion}` : '';
        super(`Option matching ${JSON.stringify(value)} was not found for field "${path}".${hint}`);
        this.name = 'OptionNotFoundError';
        this.path = path;
        this.value = value;
    }
}

export class FieldNotFillableError extends Error {
    public readonly path: string;
    public readonly component: string;

    constructor(path: string, component: string) {
        super(`Field "${path}" (component "${component}") is not fillable via UI drivers.`);
        this.name = 'FieldNotFillableError';
        this.path = path;
        this.component = component;
    }
}

export class AmbiguousFormError extends Error {
    public readonly formIds: readonly string[];

    constructor(formIds: readonly string[]) {
        super(
            `Multiple forms found (${formIds.join(', ')}). Pass { formId } to disambiguate.`,
        );
        this.name = 'AmbiguousFormError';
        this.formIds = [...formIds];
    }
}

export class RepeaterLimitError extends Error {
    public readonly path: string;
    public readonly requested: number;
    public readonly maxItems: number;

    constructor(path: string, requested: number, maxItems: number) {
        super(
            `Repeater "${path}" allows at most ${maxItems} item(s), cannot fill ${requested}.`,
        );
        this.name = 'RepeaterLimitError';
        this.path = path;
        this.requested = requested;
        this.maxItems = maxItems;
    }
}

export class StrayFormRequestError extends Error {
    public readonly route: string;
    public readonly field?: string;

    constructor(route: string, field?: string) {
        const fieldClause = field ? ` (field "${field}")` : '';
        super(`Unexpected unmocked form request to "${route}"${fieldClause}.`);
        this.name = 'StrayFormRequestError';
        this.route = route;
        this.field = field;
    }
}
