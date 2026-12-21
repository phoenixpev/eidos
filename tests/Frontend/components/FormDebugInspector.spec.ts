import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { computed, nextTick, reactive, readonly, shallowRef } from 'vue';
import FormDebugInspector, {
    type FormBuilderRuntimeWithDebug,
    type FormDebugLogEntry,
    type FormSchemaWithDev,
} from '@/components/dev/FormDebugInspector.vue';
import { FormHttpError } from '@/engine/http';
import { getByPath, setByPathMutable } from '@/engine/path';
import type {
    ActionableErrorPayload,
    ContainerSchema,
    CrossTabMessage,
    FieldSchema,
    FormReceiptPayload,
} from '@/types';

const SECRET_CONTEXT_TOKEN = 'ctx_super_secret_token_never_render';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'field',
        path: 'field',
        label: 'Field',
        placeholder: null,
        hint: null,
        tooltip: null,
        prefix: null,
        suffix: null,
        icon: null,
        copyable: false,
        columnSpan: null,
        columnStart: null,
        labelPosition: null,
        wrapperClass: null,
        inputClass: null,
        default: null,
        required: false,
        disabled: false,
        readonly: false,
        clearWhenHidden: null,
        validateOn: null,
        validationDebounceMs: null,
        errorDisplay: null,
        inputMask: null,
        unmaskOnSubmit: true,
        deprecated: null,
        conditions: {
            visible: null,
            disabled: null,
            readonly: null,
            required: null,
            fetch: null,
        },
        overrides: [],
        props: {},
        options: [],
        remote: null,
        ...overrides,
    };
}

function makeContainer(overrides: Partial<ContainerSchema> = {}): ContainerSchema {
    return {
        nodeType: 'container',
        component: 'repeater',
        name: 'items',
        path: 'items',
        label: 'Items',
        description: null,
        icon: null,
        columnSpan: null,
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: {
            visible: null,
            disabled: null,
            readonly: null,
        },
        props: {},
        children: [],
        ...overrides,
    };
}

function makeSchema(overrides: Partial<FormSchemaWithDev> = {}): FormSchemaWithDev {
    return {
        id: 'inspector-test-form',
        version: 2,
        contextToken: SECRET_CONTEXT_TOKEN,
        errorBag: 'default',
        mode: 'single_page',
        endpoint: { url: '/submit', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: false,
            dirtyGuard: false,
            clearWhenHidden: 'on_submit',
            timezone: 'UTC',
            wizardNavigation: 'linear',
            errorDisplay: { strategy: 'first', placement: 'inline' },
            modal: { size: 'lg', side: 'right', hideTitle: false },
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: true,
            endpoint: '/precog',
            debounceMs: 300,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1000,
            endpoint: null,
            ttlHours: 24,
            pendingRestore: null,
        },
        drafts: {
            enabled: false,
            activeDraftId: null,
            endpoint: null,
            availableDrafts: [],
        },
        initialValues: {
            title: 'Initial Title',
            password: 'old-password-plain',
            api_secret: 'old-api-secret',
            recovery_note: { __fb_enc: 'old-cipher-text' },
            items: [{ secret: 'old-row-secret', label: 'Row A' }],
        },
        readOnlyValues: {},
        deprecatedFields: {
            legacy_fax: 'Use phone_number instead.',
        },
        schema: [
            makeField({ name: 'title', path: 'title', label: 'Title' }),
            makeField({ name: 'password', path: 'password', label: 'Password', component: 'password' }),
            makeField({ name: 'api_secret', path: 'api_secret', label: 'API Secret' }),
            makeField({ name: 'recovery_note', path: 'recovery_note', label: 'Recovery Note' }),
            makeField({
                name: 'secret_gate',
                path: 'secret_gate',
                label: 'Secret Gate',
                conditions: {
                    visible: { op: 'equals', field: 'api_secret', value: 'new-api-secret' },
                    disabled: null,
                    readonly: null,
                    required: null,
                    fetch: null,
                },
            }),
            makeField({
                name: 'total',
                path: 'total',
                label: 'Total',
                component: 'number',
                formula: {
                    expression: 'qty * price',
                    ast: {
                        type: 'binary',
                        op: '*',
                        left: { type: 'ref', path: 'qty' },
                        right: { type: 'ref', path: 'price' },
                    },
                    dependencies: { fields: ['qty', 'price'], variables: [] },
                },
            }),
            makeContainer({
                children: [
                    makeField({
                        name: 'secret',
                        path: '$.secret',
                        label: 'Row Secret',
                        component: 'password',
                    }),
                    makeField({
                        name: 'label',
                        path: '$.label',
                        label: 'Row Label',
                    }),
                ],
            }),
        ],
        computedVariables: [
            {
                name: 'taxRate',
                expression: '0.2',
                ast: { type: 'literal', value: 0.2 },
                dependencies: { fields: [], variables: [] },
            },
        ],
        actions: { position: 'footer', align: 'end', items: [] },
        dev: {
            inspectorEnabled: true,
            redactedPaths: ['api_secret', 'recovery_note'],
            fakeDataEndpoint: '/_form-builder/inspector-test-form/dev/fake-data',
        },
        ...overrides,
    };
}

function createMockRuntime(
    schemaInput: FormSchemaWithDev,
    initialData?: Record<string, unknown>,
    logs: FormDebugLogEntry[] = [],
) {
    const schemaRef = shallowRef<FormSchemaWithDev>(schemaInput);
    const tokenRef = shallowRef<string>(SECRET_CONTEXT_TOKEN);
    const initialRef = shallowRef<Record<string, unknown>>({
        title: 'Initial Title',
        password: 'old-password-plain',
        api_secret: 'old-api-secret',
        recovery_note: { __fb_enc: 'old-cipher-text' },
        items: [{ secret: 'old-row-secret', label: 'Row A' }],
    });
    const values = reactive<Record<string, unknown>>({
        title: 'Updated Title',
        password: 'new-password-plain',
        api_secret: 'new-api-secret',
        recovery_note: { __fb_enc: 'new-cipher-text' },
        qty: 3,
        price: 15,
        total: 45,
        items: [{ secret: 'new-row-secret', label: 'Row A' }],
        ...(initialData ?? {}),
    });
    const dirtyFieldsRef = shallowRef<string[]>([
        'title',
        'password',
        'api_secret',
        'recovery_note',
        'items.0.secret',
    ]);
    const errorsRef = shallowRef<Record<string, string[]>>({});
    const warningsRef = shallowRef<Record<string, string[]>>({});
    const requiredWarningsRef = shallowRef<readonly string[]>([]);
    const positiveRef = shallowRef<Record<string, string>>({});
    const infoRef = shallowRef<Record<string, string>>({});
    const actionableRef = shallowRef<Record<string, ActionableErrorPayload[]>>({});
    const ackRef = shallowRef<ReadonlySet<string>>(new Set());
    const touchedRef = shallowRef<ReadonlySet<string>>(new Set());
    const touchedByUserRef = shallowRef<ReadonlySet<string>>(new Set());
    const debugLogRef = shallowRef<readonly FormDebugLogEntry[]>(logs);
    const clearDebugLog = vi.fn(() => {
        debugLogRef.value = [];
    });
    const setValue = vi.fn((path: string, val: unknown) => {
        setByPathMutable(values, path, val);
    });

    const runtime: FormBuilderRuntimeWithDebug = {
        schema: computed(() => schemaRef.value),
        contextToken: readonly(tokenRef),
        values,
        initialValues: computed(() => initialRef.value),
        isDirty: computed(() => dirtyFieldsRef.value.length > 0),
        dirtyFields: computed(() => dirtyFieldsRef.value),
        errors: computed(() => errorsRef.value),
        hasErrors: computed(() => Object.keys(errorsRef.value).length > 0),
        warnings: computed(() => warningsRef.value),
        requiredWarnings: readonly(requiredWarningsRef),
        positiveFeedback: readonly(positiveRef),
        infoFeedback: readonly(infoRef),
        actionableErrors: computed(() => actionableRef.value),
        acknowledgedWarnings: readonly(ackRef),
        hasWarnings: computed(() => false),
        hasUnacknowledgedRequiredWarnings: computed(() => false),
        warningsRequireAcknowledgement: readonly(shallowRef(false)),
        warningFocusSeq: readonly(shallowRef(0)),
        computedVariables: computed(() => ({ taxRate: 0.2 })),
        touched: readonly(touchedRef),
        touchedByUser: readonly(touchedByUserRef),
        submitting: readonly(shallowRef(false)),
        validating: readonly(shallowRef(false)),
        savingDraft: readonly(shallowRef(false)),
        formState: computed(() => 'idle'),
        activeStep: readonly(shallowRef<string | null>(null)),
        stepHistory: readonly(shallowRef<readonly string[]>([])),
        earlyEnd: readonly(shallowRef(null)),
        clearEarlyEnd: vi.fn(),
        revealRequest: readonly(shallowRef(null)),
        requestRevealPath: vi.fn(),
        setPayloadTransform: vi.fn(),
        setSubmitGuard: vi.fn(),
        visibleSteps: computed(() => []),
        stepStates: computed(() => []),
        currentStepIndex: computed(() => 0),
        availableDrafts: readonly(shallowRef([])),
        activeDraftId: readonly(shallowRef(null)),
        pendingConfirmAction: readonly(shallowRef(null)),
        autosave: {
            status: readonly(shallowRef('idle' as const)),
            savedAt: readonly(shallowRef<string | null>(null)),
            error: readonly(shallowRef<string | null>(null)),
            pendingRestore: readonly(shallowRef(null)),
            scheduleSave: vi.fn(),
            saveNow: vi.fn(async () => {}),
            restore: vi.fn(),
            discard: vi.fn(async () => {}),
            clear: vi.fn(async () => {}),
            cancelPending: vi.fn(),
        },
        receipt: computed<FormReceiptPayload | null>(() => null),
        clearReceipt: vi.fn(),
        history: {
            canUndo: computed(() => false),
            canRedo: computed(() => false),
            undoCount: computed(() => 0),
            redoCount: computed(() => 0),
            undo: vi.fn(() => false),
            redo: vi.fn(() => false),
            record: vi.fn(),
            recordImmediate: vi.fn(),
            clear: vi.fn(),
        },
        remoteTabUpdate: computed<CrossTabMessage | null>(() => null),
        applyRemoteTabUpdate: vi.fn(),
        dismissRemoteTabUpdate: vi.fn(),
        emitEvent: vi.fn(),
        getValue: (path: string) => getByPath(values, path),
        setValue,
        getErrors: () => [],
        getCompositeErrors: () => [],
        getErrorCountForPath: () => 0,
        setErrors: vi.fn(),
        setSingleError: vi.fn(),
        clearErrors: vi.fn(),
        getWarnings: () => [],
        getPositiveFeedback: () => null,
        getInfoFeedback: () => null,
        getActionableErrors: () => [],
        acknowledgeWarnings: vi.fn(),
        clearWarningAcknowledgements: vi.fn(),
        clearFeedback: vi.fn(),
        markTouched: vi.fn(),
        isTouched: () => false,
        isTouchedByUser: () => false,
        markTouchedByUser: vi.fn(),
        clearTouchedByUser: vi.fn(),
        resetFieldToDefault: vi.fn(),
        interpolate: (text) => text ?? '',
        isFieldDirty: (path) => dirtyFieldsRef.value.includes(path),
        isContainerDirty: () => false,
        getFieldState: (field) => ({
            visible: true,
            disabled: false,
            readonly: false,
            required: field.required,
            fetchAllowed: true,
            label: field.label,
            placeholder: field.placeholder,
            hint: field.hint,
            tooltip: field.tooltip,
            prefix: field.prefix,
            suffix: field.suffix,
            icon: field.icon,
            options: field.options,
            wrapperClass: field.wrapperClass,
            inputClass: field.inputClass,
        }),
        getContainerState: () => ({
            visible: true,
            disabled: false,
            readonly: false,
            errorCount: 0,
            compositeErrors: [],
            isDirty: false,
        }),
        handleFieldBlur: vi.fn(),
        validateFields: vi.fn(async () => true),
        submit: vi.fn(async () => {}),
        reset: vi.fn(),
        goToStep: vi.fn(async () => true),
        nextStep: vi.fn(async () => true),
        previousStep: vi.fn(),
        saveDraft: vi.fn(async () => null),
        loadDraft: vi.fn(async () => null),
        deleteDraft: vi.fn(async () => false),
        discardDraft: vi.fn(async () => {}),
        refreshDrafts: vi.fn(async () => []),
        requestAction: vi.fn(async () => {}),
        confirmPendingAction: vi.fn(async () => {}),
        cancelPendingAction: vi.fn(),
        executeAction: vi.fn(async () => {}),
        bypassDirtyGuard: vi.fn(),
        snapshotValues: () => readonly(values),
        debugLog: computed(() => debugLogRef.value),
        clearDebugLog,
    };

    return { runtime, setValue, clearDebugLog, debugLogRef };
}

describe('FormDebugInspector', () => {
    enableAutoUnmount(afterEach);

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('renders nothing when schema.dev is omitted or inspectorEnabled is false', () => {
        const disabledSchema = makeSchema({ dev: undefined });
        const { runtime } = createMockRuntime(disabledSchema);
        const wrapper = mount(FormDebugInspector, { props: { runtime } });

        expect(wrapper.find('[data-slot="debug-inspector-toggle"]').exists()).toBe(false);
        expect(wrapper.find('[data-slot="debug-inspector-panel"]').exists()).toBe(false);

        const falseSchema = makeSchema({
            dev: { inspectorEnabled: false, redactedPaths: [], fakeDataEndpoint: null },
        });
        const wrapper2 = mount(FormDebugInspector, {
            props: { runtime: createMockRuntime(falseSchema).runtime },
        });

        expect(wrapper2.find('[data-slot="debug-inspector-toggle"]').exists()).toBe(false);
    });

    it('toggles open/closed and stops Escape propagation', async () => {
        const parentKeySpy = vi.fn();
        const { runtime } = createMockRuntime(makeSchema());
        const wrapper = mount(
            {
                components: { FormDebugInspector },
                setup: () => ({ runtime }),
                template: '<div @keydown="onKey"><FormDebugInspector :runtime="runtime" /></div>',
                methods: { onKey: parentKeySpy },
            },
        );

        const toggle = wrapper.find('[data-slot="debug-inspector-toggle"]');
        expect(toggle.exists()).toBe(true);
        expect(toggle.attributes('aria-expanded')).toBe('false');

        await toggle.trigger('click');
        expect(toggle.attributes('aria-expanded')).toBe('true');

        const panel = wrapper.find('[data-slot="debug-inspector-panel"]');
        expect(panel.exists()).toBe(true);
        expect(panel.attributes('role')).toBe('region');

        await panel.trigger('keydown', { key: 'Escape' });
        expect(wrapper.find('[data-slot="debug-inspector-panel"]').exists()).toBe(false);
        expect(toggle.attributes('aria-expanded')).toBe('false');
        expect(parentKeySpy).not.toHaveBeenCalled();
    });

    it('masks sensitive paths and hides raw contextToken across all tabs', async () => {
        const logs: FormDebugLogEntry[] = [
            {
                id: 1,
                timestamp: '2026-06-15T10:00:00.000Z',
                kind: 'precognition',
                url: `/precog?token=${SECRET_CONTEXT_TOKEN}`,
                status: 422,
                durationMs: 42,
                paths: ['title'],
                ok: false,
                errorCount: 1,
            },
        ];
        const { runtime, clearDebugLog } = createMockRuntime(makeSchema(), undefined, logs);
        const wrapper = mount(FormDebugInspector, {
            props: { runtime, defaultOpen: true },
        });

        // 1. State tab
        const stateText = wrapper.find('[data-slot="inspector-state-json"]').text();
        expect(stateText).toContain('Updated Title');
        expect(stateText).toContain('[REDACTED]');
        expect(stateText).not.toContain('new-password-plain');
        expect(stateText).not.toContain('new-api-secret');
        expect(stateText).not.toContain('new-cipher-text');
        expect(stateText).not.toContain('new-row-secret');
        expect(wrapper.text()).not.toContain(SECRET_CONTEXT_TOKEN);

        // Keyboard tab navigation (ArrowRight moves to Diff)
        const tabs = wrapper.findAll('[role="tab"]');
        expect(tabs).toHaveLength(6);
        await tabs[0]!.trigger('keydown', { key: 'ArrowRight' });

        // 2. Diff tab
        const diffText = wrapper.find('[role="tabpanel"]').text();
        expect(diffText).toContain('Initial Title');
        expect(diffText).toContain('Updated Title');
        expect(diffText).toContain('[REDACTED]');
        expect(diffText).not.toContain('old-password-plain');
        expect(diffText).not.toContain('new-api-secret');
        expect(diffText).not.toContain('old-cipher-text');
        expect(diffText).not.toContain('new-row-secret');

        // 3. Conditions tab
        await tabs[2]!.trigger('click');
        const condText = wrapper.find('[role="tabpanel"]').text();
        expect(condText).toContain('secret_gate');
        expect(condText).toContain('api_secret');
        expect(condText).toContain('[REDACTED]');
        expect(condText).not.toContain('new-api-secret');

        // 4. Formulas tab
        await tabs[3]!.trigger('click');
        const formulaText = wrapper.find('[role="tabpanel"]').text();
        expect(formulaText).toContain('$taxRate');
        expect(formulaText).toContain('qty * price');
        expect(formulaText).toContain('45');

        // 5. Network tab + Clear
        await tabs[4]!.trigger('click');
        const networkText = wrapper.find('[role="tabpanel"]').text();
        expect(networkText).toContain('precognition');
        expect(networkText).toContain('422');
        expect(networkText).not.toContain(SECRET_CONTEXT_TOKEN);
        await wrapper.find('[role="tabpanel"] button').trigger('click');
        expect(clearDebugLog).toHaveBeenCalledTimes(1);
        expect(wrapper.find('[role="tabpanel"]').text()).toContain('No network activity');

        // 6. Deprecations tab + badge count
        expect(wrapper.find('[data-slot="inspector-deprecation-badge"]').text()).toBe('1');
        await tabs[5]!.trigger('click');
        const depText = wrapper.find('[role="tabpanel"]').text();
        expect(depText).toContain('legacy_fax');
        expect(depText).toContain('Use phone_number instead.');
    });

    it('invokes autofillHandler with optional seed, applies values, and announces politely', async () => {
        const { runtime, setValue } = createMockRuntime(makeSchema());
        const autofillHandler = vi.fn(async () => ({
            title: 'Generated Title',
            password: 'GeneratedPassword#99',
        }));

        const wrapper = mount(FormDebugInspector, {
            props: { runtime, defaultOpen: true, autofillHandler },
        });

        await wrapper.find('[data-slot="inspector-autofill"] input').setValue('42');
        await wrapper.find('[data-slot="inspector-autofill"] button').trigger('click');
        await flushPromises();

        expect(autofillHandler).toHaveBeenCalledWith(42);
        expect(setValue).toHaveBeenCalledWith(
            'title',
            'Generated Title',
            expect.objectContaining({ path: 'title' }),
            { source: 'system' },
        );
        expect(setValue).toHaveBeenCalledWith(
            'password',
            'GeneratedPassword#99',
            expect.objectContaining({ path: 'password' }),
            { source: 'system' },
        );

        const status = wrapper.find('[data-slot="inspector-autofill"] [role="status"]');
        expect(status.attributes('aria-live')).toBe('polite');
        expect(status.text()).toContain('Filled 2 field(s) with sample data (seed 42).');
        expect(wrapper.text()).not.toContain('GeneratedPassword#99');
    });

    it('shows polite inline error when autofill rejects without corrupting runtime values', async () => {
        const { runtime } = createMockRuntime(makeSchema());
        const autofillHandler = vi.fn(async () => {
            throw new FormHttpError(`Forbidden ${SECRET_CONTEXT_TOKEN}`, 403);
        });

        const wrapper = mount(FormDebugInspector, {
            props: { runtime, defaultOpen: true, autofillHandler },
        });

        await wrapper.find('[data-slot="inspector-autofill"] button').trigger('click');
        await flushPromises();

        const status = wrapper.find('[data-slot="inspector-autofill"] [role="status"]');
        expect(status.text()).toContain('Autofill failed:');
        expect(status.text()).not.toContain(SECRET_CONTEXT_TOKEN);
        expect(runtime.values.title).toBe('Updated Title');
    });

    it('supports forceEnable for isolated harnesses', () => {
        const { runtime } = createMockRuntime(makeSchema({ dev: undefined }));
        const wrapper = mount(FormDebugInspector, {
            props: { runtime, forceEnable: true },
        });

        expect(wrapper.find('[data-slot="debug-inspector-toggle"]').exists()).toBe(true);
    });

    it('stacks multiple enabled inspector toggles vertically with form-ID-scoped labels and collapses on unmount', async () => {
        const firstRuntime = createMockRuntime(makeSchema({ id: 'form-alpha' })).runtime;
        const disabledRuntime = createMockRuntime(
            makeSchema({ id: 'form-disabled', dev: undefined }),
        ).runtime;
        const secondRuntime = createMockRuntime(makeSchema({ id: 'form-beta' })).runtime;

        const first = mount(FormDebugInspector, { props: { runtime: firstRuntime } });
        const firstToggle = first.find<HTMLButtonElement>('[data-slot="debug-inspector-toggle"]');

        expect(firstToggle.element.style.bottom).toBe('1rem');
        expect(firstToggle.text()).toBe('Inspector');
        expect(firstToggle.attributes('aria-label')).toBeUndefined();

        const disabled = mount(FormDebugInspector, { props: { runtime: disabledRuntime } });
        await nextTick();
        expect(disabled.find('[data-slot="debug-inspector-toggle"]').exists()).toBe(false);
        expect(firstToggle.element.style.bottom).toBe('1rem');
        expect(firstToggle.text()).toBe('Inspector');

        const second = mount(FormDebugInspector, { props: { runtime: secondRuntime } });
        await nextTick();
        const secondToggle = second.find<HTMLButtonElement>('[data-slot="debug-inspector-toggle"]');

        expect(firstToggle.element.style.bottom).toBe('1rem');
        expect(firstToggle.text()).toBe('Inspect (form-alpha)');
        expect(firstToggle.attributes('aria-label')).toContain('Inspect (form-alpha)');

        expect(secondToggle.element.style.bottom).toBe('4.25rem');
        expect(secondToggle.text()).toBe('Inspect (form-beta)');
        expect(secondToggle.attributes('aria-label')).toContain('Inspect (form-beta)');

        first.unmount();
        await nextTick();

        expect(secondToggle.element.style.bottom).toBe('1rem');
        expect(secondToggle.text()).toBe('Inspector');
        expect(secondToggle.attributes('aria-label')).toBeUndefined();
    });
});
