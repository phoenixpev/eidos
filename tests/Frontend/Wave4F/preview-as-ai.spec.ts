import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { computed, effectScope, nextTick, reactive, readonly, shallowRef } from 'vue';
import FormAiReviewDialog from '@/components/ai/FormAiReviewDialog.vue';
import FormAiSuggestion from '@/components/ai/FormAiSuggestion.vue';
import FormDebugInspectorPreviewAs from '@/components/dev/preview/FormDebugInspectorPreviewAs.vue';
import { useAiSuggestions } from '@/composables/useAiSuggestions';
import type { UsePreviewAsReturn } from '@/composables/usePreviewAs';
import type { AiProposedFieldValue, AiSuggestionItem } from '@/types/ai';
import type { PreviewAsDiff, PreviewSubjectOption } from '@/types/dev-tooling';
import type { FormBuilderRuntime } from '@/types/runtime';
import type { FormSchema } from '@/types/schema';

function makeJsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

function makePreviewController(overrides: {
    active?: boolean;
    targetLabel?: string | null;
    diff?: PreviewAsDiff | null;
    exit?: () => void;
}): UsePreviewAsReturn {
    const personas = computed<readonly PreviewSubjectOption[]>(() => [
        { id: 'support', label: 'Support Agent', description: 'Read-only desk view' },
    ]);
    const allowRealUsers = computed(() => false);
    const active = readonly(shallowRef(overrides.active ?? true));
    const targetLabel = readonly(shallowRef<string | null>(overrides.targetLabel ?? 'Support Agent'));
    const diff = computed<PreviewAsDiff | null>(() => overrides.diff ?? null);
    const nullRef = readonly(shallowRef<string | null>(null));
    const falseRef = readonly(shallowRef(false));

    return {
        personas,
        allowRealUsers,
        subjects: readonly(shallowRef<readonly PreviewSubjectOption[]>([])),
        searching: falseRef,
        loading: falseRef,
        active,
        isReadOnlyPreview: computed(() => active.value),
        targetKey: nullRef,
        targetLabel,
        previewToken: readonly(shallowRef<string | null>('prev_tok')),
        previewSchema: computed<FormSchema | null>(() => null),
        diff,
        error: nullRef,
        errorCode: nullRef,
        searchSubjects: async () => [],
        start: async () => null,
        exit: overrides.exit ?? (() => undefined),
    };
}

function makeMinimalRuntime(initialValues: Record<string, unknown>): {
    runtime: FormBuilderRuntime;
    setValueSpy: ReturnType<typeof vi.fn>;
} {
    const values = reactive<Record<string, unknown>>({ ...initialValues });
    const setValueSpy = vi.fn((path: string, val: unknown) => {
        values[path] = val;
    });
    const schema: FormSchema = {
        id: 'ai-form',
        version: 1,
        contextToken: 'tok_ai',
        errorBag: 'ai-form',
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
            usePrecognition: false,
            endpoint: '',
            debounceMs: 150,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1500,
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
        initialValues: { ...initialValues },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [],
        actions: { position: 'footer', align: 'end', items: [] },
    };

    const runtime = {
        schema: computed(() => schema),
        values,
        contextToken: computed(() => 'tok_ai'),
        setValue: setValueSpy,
    } as unknown as FormBuilderRuntime;

    return { runtime, setValueSpy };
}

describe('Preview-As read-only banner and AI consent/confirmation gates', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('renders read-only banner, diff chips, and exit button in FormDebugInspectorPreviewAs', async () => {
        const exitSpy = vi.fn();
        const wrapper = mount(FormDebugInspectorPreviewAs, {
            props: {
                controller: makePreviewController({
                    active: true,
                    targetLabel: 'Support Agent',
                    exit: exitSpy,
                    diff: {
                        hiddenForSubject: ['internal_margin'],
                        visibleOnlyForSubject: ['ticket_id'],
                        readonlyForSubject: ['customer_email'],
                        featureDifferences: {
                            new_checkout: { viewer: true, subject: false },
                        },
                        notes: ['Evaluated with isolated flag snapshot.'],
                    },
                }),
            },
        });

        const banner = wrapper.find('[data-slot="preview-banner"]');
        expect(banner.exists()).toBe(true);
        expect(banner.attributes('role')).toBe('status');
        expect(banner.text()).toContain(
            'Previewing as Support Agent — read-only. Submissions disabled.',
        );

        await wrapper.find('button[data-form-action="preview-exit"]').trigger('click');
        expect(exitSpy).toHaveBeenCalledTimes(1);

        const diffBtn = wrapper
            .find('[data-slot="preview-diff"]')
            .findAll('button')
            .find((btn) => btn.text().trim() === 'internal_margin');
        expect(diffBtn).toBeDefined();
        await diffBtn?.trigger('click');
        expect(wrapper.emitted('focus-field')).toEqual([['internal_margin']]);
        expect(wrapper.text()).toContain('new_checkout');

        wrapper.unmount();
    });

    it('gates FormAiSuggestion on consent and requires explicit Apply with zero auto-mutation', async () => {
        const suggestions: AiSuggestionItem[] = [
            { value: 'billing', label: 'Billing', confidence: 0.92 },
            { value: 'support', label: 'Support', confidence: 0.74 },
        ];

        const wrapper = mount(FormAiSuggestion, {
            attachTo: document.body,
            props: {
                fieldPath: 'category',
                consentRequired: true,
                consentAccepted: false,
                providerName: 'AcmeAI',
                state: 'idle',
                suggestions: [],
            },
        });

        expect(wrapper.find('[data-slot="ai-consent-notice"]').exists()).toBe(true);
        const consentCheckbox = wrapper.find('[data-slot="ai-consent-notice"] [role="checkbox"]');
        expect(consentCheckbox.exists()).toBe(true);
        expect(consentCheckbox.attributes('aria-checked')).toBe('false');
        expect(wrapper.find('[data-form-action="ai-suggest"]').attributes('disabled')).toBeDefined();

        // Granting consent enables suggest trigger while keeping notice & checked checkbox mounted for focus retention/revocation
        await wrapper.setProps({ consentAccepted: true, state: 'ready', suggestions });
        expect(wrapper.find('[data-slot="ai-consent-notice"]').exists()).toBe(true);
        expect(consentCheckbox.element.isConnected).toBe(true);
        expect(consentCheckbox.attributes('aria-checked')).toBe('true');
        expect(
            wrapper.find('[data-form-action="ai-suggest"]').attributes('disabled'),
        ).toBeUndefined();

        // Polite status reminds user nothing has been applied; zero auto-emits
        expect(wrapper.find('[role="status"]').text()).toContain('Nothing has been applied.');
        expect(wrapper.emitted('apply')).toBeUndefined();

        const applyBtn = wrapper.find('button[aria-label="Apply suggestion Billing"]');
        expect(applyBtn.exists()).toBe(true);
        await applyBtn.trigger('click');
        expect(wrapper.emitted('apply')).toEqual([[suggestions[0]]]);

        wrapper.unmount();
    });

    it('prevents auto-mutation and blocks requests without consent in useAiSuggestions', async () => {
        const { runtime, setValueSpy } = makeMinimalRuntime({
            description: 'Invoice charge duplicated on card',
            category: '',
        });
        const fetchMock = vi.fn<typeof fetch>(async () =>
            makeJsonResponse({
                runId: 'run-99',
                truncated: false,
                suggestions: [{ value: 'billing', label: 'Billing', confidence: 0.95 }],
            }),
        );

        const scope = effectScope();
        await scope.run(async () => {
            const ai = useAiSuggestions({
                path: 'category',
                config: {
                    endpoint: '/_form-builder/help/ai/classify',
                    source: 'description',
                    trigger: 'action_button',
                    consentRequired: true,
                },
                runtime,
                fetchImpl: fetchMock,
            });

            expect(ai.requiresConfirmation).toBe(true);
            const blocked = await ai.suggest();
            expect(blocked).toEqual([]);
            expect(ai.errorCode.value).toBe('ai_consent_required');
            expect(fetchMock).not.toHaveBeenCalled();

            ai.grantConsent();
            const received = await ai.suggest();
            await flushPromises();
            expect(received).toHaveLength(1);
            expect(ai.state.value).toBe('ready');
            // ZERO auto-mutation after suggest()
            expect(setValueSpy).not.toHaveBeenCalled();
            expect(runtime.values.category).toBe('');

            // Explicit human apply mutates the field
            const firstSuggestion = received[0];
            expect(firstSuggestion).toBeDefined();
            if (firstSuggestion) {
                expect(ai.applySuggestion(firstSuggestion)).toBe(true);
            }
            expect(setValueSpy).toHaveBeenCalledTimes(1);
            expect(runtime.values.category).toBe('billing');
            expect(ai.buildAiRunMeta()).toEqual({
                runId: 'run-99',
                capability: 'classify',
                fieldPath: 'category',
                appliedPaths: ['category'],
            });
        });
        scope.stop();
    });

    it('gates FormAiReviewDialog confirm button on consent and excludes blocked proposals', async () => {
        const proposals: AiProposedFieldValue[] = [
            {
                path: 'vendor',
                label: 'Vendor name',
                currentValue: '',
                proposedValue: 'Acme Ltd',
                confidence: 0.91,
            },
            {
                path: 'ssn',
                label: 'Tax ID',
                currentValue: '••••',
                proposedValue: '999-00-1111',
                confidence: 0.88,
                blocked: true,
            },
        ];

        const wrapper = mount(FormAiReviewDialog, {
            attachTo: document.body,
            props: {
                open: true,
                proposals,
                selectedPaths: new Set(['vendor', 'ssn']),
                consentRequired: true,
                consentAccepted: false,
            },
        });
        await flushPromises();
        await nextTick();

        const dialog = document.body.querySelector('[data-slot="ai-review-dialog"]');
        expect(dialog).not.toBeNull();
        expect(dialog?.querySelector('[data-slot="ai-consent-notice"]')).not.toBeNull();

        const confirmBtn = dialog?.querySelector(
            'button[data-form-action="ai-review-confirm"]',
        ) as HTMLButtonElement;
        expect(confirmBtn.disabled).toBe(true);
        expect(wrapper.emitted('confirm')).toBeUndefined();

        await wrapper.setProps({ consentAccepted: true });
        await nextTick();
        expect(confirmBtn.disabled).toBe(false);
        expect(confirmBtn.textContent?.trim()).toBe('Apply selected (1)');

        const blockedCheckbox = dialog?.querySelector(
            'input[aria-label="Apply Tax ID"]',
        ) as HTMLInputElement;
        expect(blockedCheckbox.disabled).toBe(true);

        confirmBtn.click();
        await nextTick();
        expect(wrapper.emitted('confirm')).toEqual([[['vendor']]]);

        wrapper.unmount();
    });

    it('retains focus on the consent checkbox when toggling consent in FormAiSuggestion and FormAiReviewDialog', async () => {
        const suggestWrapper = mount(FormAiSuggestion, {
            attachTo: document.body,
            props: {
                fieldPath: 'summary',
                consentRequired: true,
                consentAccepted: false,
                state: 'idle',
                suggestions: [],
                'onUpdate:consentAccepted': (next: boolean) => {
                    void suggestWrapper.setProps({ consentAccepted: next });
                },
            },
        });

        const suggestCheckbox = suggestWrapper.find(
            '[data-slot="ai-consent-notice"] [role="checkbox"]',
        );
        const suggestCheckboxEl = suggestCheckbox.element as HTMLButtonElement;
        suggestCheckboxEl.focus();
        expect(document.activeElement).toBe(suggestCheckboxEl);

        await suggestCheckbox.trigger('click');
        await nextTick();
        expect(suggestWrapper.find('[data-slot="ai-consent-notice"]').exists()).toBe(true);
        expect(suggestCheckboxEl.isConnected).toBe(true);
        expect(suggestCheckbox.attributes('aria-checked')).toBe('true');
        expect(document.activeElement).toBe(suggestCheckboxEl);
        expect(
            suggestWrapper.find('[data-form-action="ai-suggest"]').attributes('disabled'),
        ).toBeUndefined();

        // Revoking consent disables the trigger again without dropping focus
        await suggestCheckbox.trigger('click');
        await nextTick();
        expect(suggestCheckbox.attributes('aria-checked')).toBe('false');
        expect(document.activeElement).toBe(suggestCheckboxEl);
        expect(
            suggestWrapper.find('[data-form-action="ai-suggest"]').attributes('disabled'),
        ).toBeDefined();
        suggestWrapper.unmount();

        const dialogWrapper = mount(FormAiReviewDialog, {
            attachTo: document.body,
            props: {
                open: true,
                proposals: [
                    {
                        path: 'vendor',
                        label: 'Vendor name',
                        currentValue: '',
                        proposedValue: 'Acme Ltd',
                        confidence: 0.91,
                    },
                ],
                selectedPaths: new Set(['vendor']),
                consentRequired: true,
                consentAccepted: false,
                'onUpdate:consentAccepted': (next: boolean) => {
                    void dialogWrapper.setProps({ consentAccepted: next });
                },
            },
        });
        await flushPromises();
        await nextTick();

        const dialog = document.body.querySelector('[data-slot="ai-review-dialog"]');
        const dialogCheckboxEl = dialog?.querySelector(
            '[data-slot="ai-consent-notice"] [role="checkbox"]',
        ) as HTMLButtonElement | null;
        expect(dialogCheckboxEl).not.toBeNull();
        dialogCheckboxEl?.focus();
        expect(document.activeElement).toBe(dialogCheckboxEl);

        dialogCheckboxEl?.click();
        await flushPromises();
        await nextTick();

        expect(dialog?.querySelector('[data-slot="ai-consent-notice"]')).not.toBeNull();
        expect(dialogCheckboxEl?.isConnected).toBe(true);
        expect(dialogCheckboxEl?.getAttribute('aria-checked')).toBe('true');
        expect(document.activeElement).toBe(dialogCheckboxEl);
        dialogWrapper.unmount();
    });
});
