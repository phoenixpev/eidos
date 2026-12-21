import { mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';
import { describe, expect, it } from 'vitest';
import { useFormBuilder } from '@/composables/useFormBuilder';
import {
    MAX_STEP_TRANSITIONS,
    pruneStepHistory,
    resolveNextStepTransition,
    resolveStepStatus,
} from '@/engine/stepNavigation';
import type {
    ContainerSchema,
    FieldSchema,
    FormSchema,
    StepEarlyEndState,
    StepJumpRule,
} from '@/types';

function makeStep(name: string, jumpRules: StepJumpRule[] = []): ContainerSchema {
    return {
        nodeType: 'container',
        component: 'step',
        name,
        path: name,
        label: name.toUpperCase(),
        description: null,
        icon: null,
        columnSpan: { default: 12 },
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: { visible: null, disabled: null, readonly: null },
        props: { jumpRules },
        children: [],
    };
}

function makeField(name: string): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name,
        path: name,
        label: name,
        placeholder: null,
        hint: null,
        tooltip: null,
        prefix: null,
        suffix: null,
        icon: null,
        copyable: false,
        columnSpan: { default: 12 },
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
    };
}

function makeWizardSchema(
    steps: ContainerSchema[],
    initialValues: Record<string, unknown>,
): FormSchema {
    return {
        id: 'branching-wizard',
        version: 1,
        contextToken: 'tok_branch',
        errorBag: 'branching-wizard',
        mode: 'multi_step',
        endpoint: { url: '/submit', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: true,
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
            debounceMs: 350,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1500,
            endpoint: null,
            ttlHours: 72,
            pendingRestore: null,
        },
        drafts: {
            enabled: false,
            activeDraftId: null,
            endpoint: null,
            availableDrafts: [],
        },
        initialValues,
        readOnlyValues: {},
        deprecatedFields: {},
        schema: steps,
        actions: { position: 'footer', align: 'end', items: [] },
    };
}

describe('stepNavigation', () => {
    it('exports MAX_STEP_TRANSITIONS locked to 32', () => {
        expect(MAX_STEP_TRANSITIONS).toBe(32);
    });

    describe('resolveNextStepTransition', () => {
        it('advances sequentially across visible steps and completes on the final step', () => {
            const stepA = makeStep('a');
            const stepB = makeStep('b');
            const stepC = makeStep('c');
            const visible = [stepA, stepB, stepC];

            expect(resolveNextStepTransition(stepA, visible, ['a'], {})).toEqual({
                kind: 'next',
                target: 'b',
            });
            expect(resolveNextStepTransition(stepB, visible, ['a', 'b'], {})).toEqual({
                kind: 'next',
                target: 'c',
            });
            expect(resolveNextStepTransition(stepC, visible, ['a', 'b', 'c'], {})).toEqual({
                kind: 'complete',
            });
        });

        it('applies ordered first-matching jumpToStep rule', () => {
            const stepA = makeStep('a', [
                {
                    type: 'jump',
                    target: 'enterprise',
                    when: { op: 'gte', field: 'seats', value: 100 },
                },
                {
                    type: 'jump',
                    target: 'midmarket',
                    when: { op: 'gte', field: 'seats', value: 20 },
                },
            ]);
            const visible = [stepA, makeStep('starter'), makeStep('midmarket'), makeStep('enterprise')];

            expect(resolveNextStepTransition(stepA, visible, ['a'], { seats: 150 })).toEqual({
                kind: 'jump',
                target: 'enterprise',
            });
            expect(resolveNextStepTransition(stepA, visible, ['a'], { seats: 50 })).toEqual({
                kind: 'jump',
                target: 'midmarket',
            });
            expect(resolveNextStepTransition(stepA, visible, ['a'], { seats: 5 })).toEqual({
                kind: 'next',
                target: 'starter',
            });
        });

        it('evaluates 2D.1 $var computed variables inside jump and end_early conditions', () => {
            const stepA = makeStep('a', [
                {
                    type: 'jump',
                    target: 'manual_review',
                    when: { op: 'gte', field: '$risk_score', value: 80 },
                },
                {
                    type: 'end_early',
                    outcome: 'auto_declined',
                    message: 'Ineligible based on computed score.',
                    submitAction: 'decline',
                    when: { op: 'lt', field: '$eligibility_score', value: 20 },
                },
            ]);
            const visible = [stepA, makeStep('details'), makeStep('manual_review')];

            expect(
                resolveNextStepTransition(stepA, visible, ['a'], {}, { risk_score: 85 }),
            ).toEqual({
                kind: 'jump',
                target: 'manual_review',
            });

            expect(
                resolveNextStepTransition(
                    stepA,
                    visible,
                    ['a'],
                    {},
                    { risk_score: 40, eligibility_score: 12 },
                ),
            ).toEqual({
                kind: 'end_early',
                fromStep: 'a',
                outcome: 'auto_declined',
                message: 'Ineligible based on computed score.',
                submitAction: 'decline',
            });

            // Missing variable does not crash or match unexpectedly
            expect(resolveNextStepTransition(stepA, visible, ['a'], {}, {})).toEqual({
                kind: 'next',
                target: 'details',
            });
        });

        it('normalizes blank endFormEarly metadata strings to null', () => {
            const stepA = makeStep('a', [
                {
                    type: 'end_early',
                    outcome: '   ',
                    message: '',
                    submitAction: '  ',
                    when: { op: 'is_true', field: 'stop' },
                },
            ]);
            const visible = [stepA, makeStep('b')];

            expect(resolveNextStepTransition(stepA, visible, ['a'], { stop: true })).toEqual({
                kind: 'end_early',
                fromStep: 'a',
                outcome: null,
                message: null,
                submitAction: null,
            });
        });

        it('rejects direct self-loops and falls through to next matching rule or sequential step', () => {
            const stepA = makeStep('a', [
                {
                    type: 'jump',
                    target: 'a',
                    when: { op: 'is_true', field: 'loop' },
                },
                {
                    type: 'jump',
                    target: 'c',
                    when: { op: 'is_true', field: 'fallback_jump' },
                },
            ]);
            const visible = [stepA, makeStep('b'), makeStep('c')];

            expect(
                resolveNextStepTransition(stepA, visible, ['a'], { loop: true, fallback_jump: false }),
            ).toEqual({
                kind: 'next',
                target: 'b',
            });
            expect(
                resolveNextStepTransition(stepA, visible, ['a'], { loop: true, fallback_jump: true }),
            ).toEqual({
                kind: 'jump',
                target: 'c',
            });
        });

        it('ignores cyclic jump targets already present in stepHistory (A -> C -> A)', () => {
            const stepA = makeStep('a', [
                {
                    type: 'jump',
                    target: 'c',
                    when: { op: 'is_true', field: 'to_c' },
                },
            ]);
            const stepB = makeStep('b');
            const stepC = makeStep('c', [
                {
                    type: 'jump',
                    target: 'a',
                    when: { op: 'is_true', field: 'back_to_a' },
                },
            ]);
            const stepD = makeStep('d');
            const visible = [stepA, stepB, stepC, stepD];

            // First hop: A -> C
            expect(
                resolveNextStepTransition(stepA, visible, ['a'], { to_c: true, back_to_a: true }),
            ).toEqual({
                kind: 'jump',
                target: 'c',
            });

            // From C with history ['a', 'c']: cyclic jump back to 'a' is ignored, advances to 'd'
            expect(
                resolveNextStepTransition(
                    stepC,
                    visible,
                    ['a', 'c'],
                    { to_c: true, back_to_a: true },
                ),
            ).toEqual({
                kind: 'next',
                target: 'd',
            });

            // When no unvisited step remains after C, returns complete
            expect(
                resolveNextStepTransition(
                    stepC,
                    [stepA, stepB, stepC],
                    ['a', 'c'],
                    { to_c: true, back_to_a: true },
                ),
            ).toEqual({
                kind: 'complete',
            });
        });

        it('falls through when jump target is missing or currently invisible', () => {
            const stepA = makeStep('a', [
                {
                    type: 'jump',
                    target: 'nonexistent',
                    when: { op: 'equals', field: 'x', value: 1 },
                },
                {
                    type: 'jump',
                    target: 'hidden_step',
                    when: { op: 'equals', field: 'x', value: 1 },
                },
                {
                    type: 'jump',
                    target: 'c',
                    when: { op: 'equals', field: 'x', value: 1 },
                },
            ]);
            const visible = [stepA, makeStep('b'), makeStep('c')];

            expect(resolveNextStepTransition(stepA, visible, ['a'], { x: 1 })).toEqual({
                kind: 'jump',
                target: 'c',
            });
            expect(
                resolveNextStepTransition(stepA, [stepA, makeStep('b')], ['a'], { x: 1 }),
            ).toEqual({
                kind: 'next',
                target: 'b',
            });
        });

        it('skips sequential candidates already visited in stepHistory and handles unknown currentStep', () => {
            const stepA = makeStep('a');
            const stepB = makeStep('b');
            const stepC = makeStep('c');
            const visible = [stepA, stepB, stepC];

            expect(resolveNextStepTransition(stepA, visible, ['b', 'a'], {})).toEqual({
                kind: 'next',
                target: 'c',
            });
            expect(resolveNextStepTransition(makeStep('orphan'), visible, ['orphan'], {})).toEqual({
                kind: 'complete',
            });
        });

        it('safely ignores malformed jumpRules entries', () => {
            const stepA = makeStep('a');
            stepA.props.jumpRules = [
                null,
                'not-an-object',
                { type: 'jump', target: '', when: { op: 'is_true', field: 'go' } },
                { type: 'jump', target: 'c', when: null },
                { type: 'unknown', target: 'c', when: { op: 'is_true', field: 'go' } },
                { type: 'jump', target: 'c', when: { op: 'is_true', field: 'go' } },
            ];
            const visible = [stepA, makeStep('b'), makeStep('c')];

            expect(resolveNextStepTransition(stepA, visible, ['a'], { go: true })).toEqual({
                kind: 'jump',
                target: 'c',
            });
        });
    });

    describe('pruneStepHistory', () => {
        it('drops steps no longer in visibleStepNames and deduplicates while preserving order', () => {
            expect(
                pruneStepHistory(['a', 'b', 'c', 'd'], new Set(['a', 'c'])),
            ).toEqual(['a', 'c']);
            expect(
                pruneStepHistory(['a', 'b', 'a', 'c', 'b'], new Set(['a', 'b', 'c'])),
            ).toEqual(['a', 'b', 'c']);
            expect(pruneStepHistory(['a', 'b'], new Set())).toEqual([]);
            expect(pruneStepHistory([], new Set(['a', 'b']))).toEqual([]);
        });

        it('prunes abandoned branch B -> D when backing up to A and jumping to C', async () => {
            const stepA = makeStep('a', [
                {
                    type: 'jump',
                    target: 'c',
                    when: { op: 'equals', field: 'plan', value: 'c' },
                },
            ]);
            stepA.children = [makeField('plan')];

            const stepB = makeStep('b', [
                {
                    type: 'jump',
                    target: 'd',
                    when: { op: 'equals', field: 'plan', value: 'b' },
                },
            ]);
            const stepC = makeStep('c');
            const stepD = makeStep('d');

            let runtime!: ReturnType<typeof useFormBuilder>;
            const wrapper = mount(
                defineComponent({
                    setup() {
                        runtime = useFormBuilder(
                            makeWizardSchema([stepA, stepB, stepC, stepD], { plan: 'b' }),
                        );
                        return () => h('div');
                    },
                }),
            );

            try {
                expect(runtime.activeStep.value).toBe('a');
                expect(runtime.stepHistory.value).toEqual(['a']);

                // Advance A -> B -> D
                await runtime.nextStep();
                expect(runtime.activeStep.value).toBe('b');
                expect(runtime.stepHistory.value).toEqual(['a', 'b']);

                await runtime.nextStep();
                expect(runtime.activeStep.value).toBe('d');
                expect(runtime.stepHistory.value).toEqual(['a', 'b', 'd']);

                // Back up to A (D and B are popped)
                runtime.previousStep();
                expect(runtime.activeStep.value).toBe('b');
                expect(runtime.stepHistory.value).toEqual(['a', 'b']);

                runtime.previousStep();
                expect(runtime.activeStep.value).toBe('a');
                expect(runtime.stepHistory.value).toEqual(['a']);

                // Switch answer on A so A jumps to C; B and D remain absent from history
                runtime.setValue('plan', 'c');
                await runtime.nextStep();
                expect(runtime.activeStep.value).toBe('c');
                expect(runtime.stepHistory.value).toEqual(['a', 'c']);

                const statusByName = Object.fromEntries(
                    runtime.stepStates.value.map((step) => [step.name, step.status]),
                );
                expect(statusByName).toEqual({
                    a: 'complete',
                    b: 'skipped',
                    c: 'active',
                    d: 'incomplete',
                });

                // Because D was pruned from the abandoned branch, C can still advance forward to D
                await runtime.nextStep();
                expect(runtime.activeStep.value).toBe('d');
                expect(runtime.stepHistory.value).toEqual(['a', 'c', 'd']);
            } finally {
                wrapper.unmount();
            }
        });
    });

    describe('resolveStepStatus', () => {
        const steps = [makeStep('a'), makeStep('b'), makeStep('c'), makeStep('d')];

        it('resolves all 5 statuses accurately in normal and jumped flows', () => {
            // A -> C (B skipped, D incomplete)
            expect(resolveStepStatus('a', steps, 'c', ['a', 'c'], 0, null)).toBe('complete');
            expect(resolveStepStatus('b', steps, 'c', ['a', 'c'], 0, null)).toBe('skipped');
            expect(resolveStepStatus('c', steps, 'c', ['a', 'c'], 0, null)).toBe('active');
            expect(resolveStepStatus('d', steps, 'c', ['a', 'c'], 0, null)).toBe('incomplete');

            // has-errors overrides active, complete, skipped, and incomplete
            expect(resolveStepStatus('a', steps, 'c', ['a', 'c'], 1, null)).toBe('has-errors');
            expect(resolveStepStatus('b', steps, 'c', ['a', 'c'], 2, null)).toBe('has-errors');
            expect(resolveStepStatus('c', steps, 'c', ['a', 'c'], 1, null)).toBe('has-errors');
            expect(resolveStepStatus('d', steps, 'c', ['a', 'c'], 1, null)).toBe('has-errors');
        });

        it('marks visited steps complete and unvisited steps skipped when earlyEnd is active', () => {
            const earlyEnd: StepEarlyEndState = {
                fromStep: 'b',
                outcome: 'ineligible',
                message: 'Stopped early',
                submitAction: null,
            };

            expect(resolveStepStatus('a', steps, 'b', ['a', 'b'], 0, earlyEnd)).toBe('complete');
            expect(resolveStepStatus('b', steps, 'b', ['a', 'b'], 0, earlyEnd)).toBe('complete');
            expect(resolveStepStatus('c', steps, 'b', ['a', 'b'], 0, earlyEnd)).toBe('skipped');
            expect(resolveStepStatus('d', steps, 'b', ['a', 'b'], 0, earlyEnd)).toBe('skipped');
            expect(resolveStepStatus('b', steps, 'b', ['a', 'b'], 1, earlyEnd)).toBe('has-errors');
        });

        it('treats steps as incomplete when history has fewer than 2 entries and earlyEnd is null', () => {
            expect(resolveStepStatus('a', steps, 'a', ['a'], 0, null)).toBe('active');
            expect(resolveStepStatus('b', steps, 'a', ['a'], 0, null)).toBe('incomplete');
            expect(resolveStepStatus('d', steps, 'a', ['a'], 0, null)).toBe('incomplete');
        });

        it('handles stepHistory containing a step when activeStep is missing from history', () => {
            expect(resolveStepStatus('a', steps, null, ['a'], 0, null)).toBe('complete');
            expect(resolveStepStatus('a', steps, 'd', ['a'], 0, null)).toBe('complete');
        });
    });
});
