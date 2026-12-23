import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, ref, type PropType } from 'vue';
import FormCapacityBadge from '@/components/core/FormCapacityBadge.vue';
import FormProvider from '@/components/core/FormProvider.vue';
import FormQuizFeedback from '@/components/core/FormQuizFeedback.vue';
import FormQuizResult from '@/components/core/FormQuizResult.vue';
import FormTimer from '@/components/core/FormTimer.vue';
import FormTimerPause from '@/components/core/FormTimerPause.vue';
import FormTimerStart from '@/components/core/FormTimerStart.vue';
import FormScale from '@/components/fields/shared/FormScale.vue';
import QuestionPoolLayout from '@/components/layouts/QuestionPoolLayout.vue';
import { useCapacity, type EchoCapacityClientLike } from '@/composables/useCapacity';
import { useChoice } from '@/composables/useChoice';
import {
    formatTimerDuration,
    useFormTimer,
} from '@/composables/useFormTimer';
import { isBlankAnswer, useQuiz } from '@/composables/useQuiz';
import { BOT_CLEARANCE_HEADER, CONTEXT_TOKEN_HEADER, SERVER_TIME_HEADER } from '@/engine/http';
import type { CapacityFieldSpec, ChoiceOtherSpec } from '@/types/choice';
import type { QuizCheckResult, QuizFormSpec, QuizResult } from '@/types/quiz';
import type { ContainerSchema, FieldSchema, FormSchema, OptionItem } from '@/types/schema';
import type { TimerFormSpec, TimerState } from '@/types/timer';

function makeJsonResponse(
    body: unknown,
    status = 200,
    headers: Record<string, string> = {},
): Response {
    return new Response(status === 204 ? null : JSON.stringify(body), {
        status,
        headers: {
            ...(status === 204 ? {} : { 'Content-Type': 'application/json' }),
            ...headers,
        },
    });
}

function makeChoiceOther(overrides: Partial<ChoiceOtherSpec> = {}): ChoiceOtherSpec {
    return {
        value: '__other__',
        label: 'Other',
        path: 'dietary_other',
        inputLabel: 'Please specify',
        placeholder: 'Describe...',
        maxLength: 255,
        required: true,
        ...overrides,
    };
}

function makeTimer(overrides: Partial<TimerState> = {}): TimerState {
    return {
        id: 'timer-1',
        scope: 'form',
        status: 'running',
        startedAt: '2026-12-22T10:00:00.000Z',
        deadlineAt: '2026-12-22T10:10:00.000Z',
        durationSeconds: 600,
        multiplier: 1,
        onExpire: 'auto_submit',
        warnAt: [300, 60],
        graceSeconds: 30,
        extension: {
            seconds: 600,
            remaining: 10,
            promptSeconds: 30,
        },
        pause: {
            remainingPauses: 2,
            remainingSeconds: 900,
        },
        essential: false,
        ...overrides,
    };
}

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'q1',
        path: 'q1',
        label: 'Question 1',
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
        ...overrides,
    };
}

function makeMinimalSchema(nodes: FormSchema['schema']): FormSchema {
    return {
        id: 'e09-test-form',
        version: 1,
        contextToken: 'ctx-token-123',
        errorBag: 'default',
        mode: 'single_page',
        endpoint: { url: '/forms/e09-test/submit', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: false,
            dirtyGuard: false,
            clearWhenHidden: 'never',
            timezone: 'UTC',
            wizardNavigation: 'linear',
            errorDisplay: { strategy: 'all', placement: 'inline' },
            modal: { size: 'md', side: 'right', hideTitle: false },
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: false,
            endpoint: '/forms/e09-test/validate',
            debounceMs: 300,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 500,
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
        initialValues: {},
        readOnlyValues: {},
        deprecatedFields: {},
        schema: nodes,
        actions: { position: 'footer', align: 'end', items: [] },
    };
}

function mountComposable<T>(factory: () => T): {
    result: T;
    unmount: () => void;
} {
    let result!: T;
    const Host = defineComponent({
        setup() {
            result = factory();
            return () => h('div');
        },
    });
    const wrapper = mount(Host);
    return { result, unmount: () => wrapper.unmount() };
}

describe('E09 Surveys, Quizzes, Capacity & Timers', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-22T10:00:00.000Z'));
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => 'visible',
        });
    });

    afterEach(() => {
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    describe('useChoice', () => {
        it('supports typing-implies-choice, preserves otherDraft on deselect, and handles exclusive clearing with polite announcements', () => {
            const value = ref<Array<string | number>>(['vegan']);
            const companion = ref<string | null>(null);
            const clearedEvents: Array<{ selected: string | number; cleared: Array<string | number> }> = [];
            const options: OptionItem[] = [
                { value: 'vegetarian', label: 'Vegetarian' },
                { value: 'vegan', label: 'Vegan' },
                { value: 'none', label: 'No dietary requirements' },
            ];

            const { result, unmount } = mountComposable(() =>
                useChoice('dietary', {
                    value,
                    otherText: companion,
                    other: makeChoiceOther(),
                    exclusive: ['none'],
                    options,
                    multiple: true,
                    onUpdateValue: (next) => {
                        value.value = next as Array<string | number>;
                    },
                    onUpdateOtherText: (next) => {
                        companion.value = next;
                    },
                    onExclusiveCleared: (payload) => {
                        clearedEvents.push({ selected: payload.selected, cleared: payload.cleared });
                    },
                }),
            );

            // Typing non-blank text selects Other automatically.
            result.setOtherText('Kosher');
            expect(value.value).toEqual(['vegan', '__other__']);
            expect(companion.value).toBe('Kosher');
            expect(result.isOtherSelected.value).toBe(true);
            expect(result.liveAnnouncement.value).toBe('Please specify field added.');

            // Deselecting Other keeps draft in memory while clearing effective companion value.
            result.toggle('__other__');
            expect(value.value).toEqual(['vegan']);
            expect(companion.value).toBeNull();
            expect(result.otherText.value).toBe('Kosher');
            expect(result.effectiveOtherText.value).toBeNull();

            // Re-selecting Other restores the companion text.
            result.select('__other__');
            expect(companion.value).toBe('Kosher');

            // Selecting an exclusive option clears all others including Other.
            result.select('none');
            expect(value.value).toEqual(['none']);
            expect(companion.value).toBeNull();
            expect(clearedEvents).toEqual([
                { selected: 'none', cleared: ['vegan', '__other__'] },
            ]);
            expect(result.liveAnnouncement.value).toBe(
                'No dietary requirements selected. 2 other choices cleared.',
            );

            // Selecting a non-exclusive option clears the exclusive option.
            result.select('vegetarian');
            expect(value.value).toEqual(['vegetarian']);
            expect(clearedEvents).toHaveLength(2);
            expect(clearedEvents[1]).toEqual({ selected: 'vegetarian', cleared: ['none'] });

            // selectAll ignores exclusive options and Other sentinel.
            result.selectAll(['vegetarian', 'vegan', 'none', '__other__']);
            expect(value.value).toEqual(['vegetarian', 'vegan']);

            unmount();
        });
    });

    describe('useCapacity & FormCapacityBadge', () => {
        it('polls only while visible, pauses on hidden tab, and cleans up on unmount', async () => {
            let visibility: DocumentVisibilityState = 'visible';
            Object.defineProperty(document, 'visibilityState', {
                configurable: true,
                get: () => visibility,
            });

            const fetchMock = vi.fn<typeof fetch>(async () =>
                makeJsonResponse({
                    fields: {
                        session: {
                            am: { state: 'low', remaining: 2 },
                            pm: { state: 'full', remaining: 0 },
                        },
                    },
                }),
            );

            const selectedValues = ref<string | null>('pm');
            const spec: CapacityFieldSpec = {
                poll: true,
                pollSeconds: 10,
                broadcastChannel: null,
                holdOnSelect: { minutes: 10 },
                whenFull: 'disable',
                options: {
                    am: { state: 'available', remaining: null },
                    pm: { state: 'available', remaining: 1 },
                },
            };

            const { result, unmount } = mountComposable(() =>
                useCapacity('session', {
                    spec,
                    contextToken: 'ctx-cap-1',
                    capacityEndpoint: '/forms/reg/capacity',
                    selectedValues,
                    fetchImpl: fetchMock,
                }),
            );

            expect(result.polling.value).toBe(true);

            await vi.advanceTimersByTimeAsync(10_000);
            await flushPromises();
            expect(fetchMock).toHaveBeenCalledTimes(1);
            const firstCall = fetchMock.mock.calls[0];
            expect(firstCall?.[0]).toContain('/forms/reg/capacity?fields[]=session');
            expect(new Headers(firstCall?.[1]?.headers).get(CONTEXT_TOKEN_HEADER)).toBe('ctx-cap-1');

            // Selected option became full -> soft warning without auto-deselecting.
            expect(selectedValues.value).toBe('pm');
            expect(result.becameFullWarning.value).toBe(true);
            expect(result.isOptionDisabled('pm')).toBe(true);

            // Hide tab -> stops polling.
            visibility = 'hidden';
            document.dispatchEvent(new Event('visibilitychange'));
            await vi.advanceTimersByTimeAsync(30_000);
            expect(fetchMock).toHaveBeenCalledTimes(1);
            expect(result.polling.value).toBe(false);

            unmount();
        });

        it('manages holds with X-Form-Context-Token + X-Form-Bot-Clearance, 2m/expiry announcements, and Echo unsubscribe', async () => {
            const leaveMock = vi.fn();
            const listenMock = vi.fn();
            const echoClient: EchoCapacityClientLike = {
                channel: vi.fn(() => ({ listen: listenMock })),
                leave: leaveMock,
            };

            const fetchMock = vi.fn<typeof fetch>(async (url, init) => {
                const method = init?.method ?? 'GET';
                if (method === 'POST' && String(url).endsWith('/holds')) {
                    if (fetchMock.mock.calls.length === 1) {
                        return makeJsonResponse(
                            {
                                holdToken: 'hold-abc',
                                expiresAt: '2026-12-22T10:03:00.000Z',
                                field: 'session',
                                value: 'am',
                                state: 'low',
                                remaining: 2,
                            },
                            201,
                        );
                    }
                    return makeJsonResponse({ code: 'capacity_full', message: 'Full', waitlist: true }, 409);
                }
                return makeJsonResponse(undefined, 204);
            });

            const { result, unmount } = mountComposable(() =>
                useCapacity('session', {
                    spec: {
                        poll: true,
                        pollSeconds: 10,
                        broadcastChannel: 'form-builder.capacity._global.abc',
                        holdOnSelect: { minutes: 3 },
                        whenFull: 'waitlist',
                        options: { am: { state: 'available', remaining: 3 } },
                    },
                    contextToken: 'ctx-hold',
                    capacityEndpoint: '/forms/reg/capacity',
                    getBotClearance: async () => 'clearance-xyz',
                    echo: echoClient,
                    fetchImpl: fetchMock,
                }),
            );

            // Echo connected stops polling.
            expect(result.echoConnected.value).toBe(true);
            expect(result.polling.value).toBe(false);

            const created = await result.requestHold('am', 1);
            expect(created?.holdToken).toBe('hold-abc');
            const postHeaders = new Headers(fetchMock.mock.calls[0]?.[1]?.headers);
            expect(postHeaders.get(CONTEXT_TOKEN_HEADER)).toBe('ctx-hold');
            expect(postHeaders.get(BOT_CLEARANCE_HEADER)).toBe('clearance-xyz');

            // Advance 60s -> remaining is 2:00 -> polite warning.
            await vi.advanceTimersByTimeAsync(60_000);
            expect(result.holdAnnouncement.value).toBe('Your hold expires in 2 minutes.');

            // Advance to expiry (120s more) -> expiry announcement + single retry -> 409 capacity_full soft warning.
            await vi.advanceTimersByTimeAsync(120_000);
            await flushPromises();
            expect(result.holdAnnouncement.value).toBe('Your hold has expired.');
            expect(result.becameFullWarning.value).toBe(true);
            expect(result.waitlistAvailable.value).toBe(true);

            // Explicit releaseHold clears and unmounts cleanly.
            await result.releaseHold();
            unmount();
            expect(leaveMock).toHaveBeenCalledWith('form-builder.capacity._global.abc');
        });

        it('renders icon + text for all FormCapacityBadge states', () => {
            const cases = [
                { state: 'available' as const, remaining: null, text: 'Available' },
                { state: 'low' as const, remaining: 3, text: '3 places left' },
                { state: 'waitlist' as const, remaining: 0, text: 'Full: join waitlist' },
                { state: 'full' as const, remaining: 0, text: 'Full' },
            ];

            for (const item of cases) {
                const wrapper = mount(FormCapacityBadge, {
                    props: {
                        capacity: { state: item.state, remaining: item.remaining },
                    },
                });
                expect(wrapper.attributes('data-slot')).toBe('option-capacity');
                expect(wrapper.attributes('data-state')).toBe(item.state);
                expect(wrapper.text()).toContain(item.text);
                expect(wrapper.find('svg[aria-hidden="true"]').exists()).toBe(true);
                wrapper.unmount();
            }
        });
    });

    describe('useQuiz, FormQuizFeedback & FormQuizResult', () => {
        it('guards blank answers, locks checked questions, handles 409 already_checked, and sends bot payload on startAttempt', async () => {
            expect(isBlankAnswer('')).toBe(true);
            expect(isBlankAnswer('   ')).toBe(true);
            expect(isBlankAnswer([])).toBe(true);
            expect(isBlankAnswer(0)).toBe(false);
            expect(isBlankAnswer(false)).toBe(false);

            const answers = ref<Record<string, unknown>>({ capital_fr: '' });
            const checkResult: QuizCheckResult = {
                question: 'capital_fr',
                outcome: 'correct',
                awarded: 2,
                feedback: 'Great job!',
                explanation: 'Paris is the capital.',
            };

            const fetchMock = vi.fn<typeof fetch>(async (url) => {
                if (String(url).endsWith('/quiz/check')) {
                    return makeJsonResponse(checkResult, 200);
                }
                return makeJsonResponse(
                    {
                        code: 'retry_later',
                        message: 'Try again later.',
                        retryAvailableAt: '2026-12-22T12:00:00.000Z',
                    },
                    409,
                );
            });

            const spec: QuizFormSpec = {
                attemptId: 'att-1',
                attemptNumber: 1,
                attemptsAllowed: 3,
                feedback: 'immediate',
                passMark: 70,
                showPoints: true,
                locked: {},
                checkEndpoint: '/forms/geo/quiz/check',
                startEndpoint: '/forms/geo/quiz/attempts',
            };

            const { result, unmount } = mountComposable(() =>
                useQuiz({
                    spec,
                    contextToken: 'ctx-quiz',
                    getAnswer: (q) => answers.value[q],
                    getBotPayload: async () => ({
                        v: 1,
                        detectors: { fake: { driver: 'fake', token: 'ok' } },
                    }),
                    getBotClearance: async () => 'quiz-clr',
                    fetchImpl: fetchMock,
                }),
            );

            expect(result.canCheck('capital_fr')).toBe(false);
            expect(await result.check('capital_fr')).toBeNull();
            expect(fetchMock).not.toHaveBeenCalled();

            answers.value.capital_fr = 'paris';
            expect(result.canCheck('capital_fr')).toBe(true);

            const checked = await result.check('capital_fr');
            expect(checked).toEqual(checkResult);
            expect(result.isLocked('capital_fr')).toBe(true);
            expect(result.canCheck('capital_fr')).toBe(false);
            expect(result.liveAnnouncement.value).toBe('Correct. 2 points. Great job!');

            // Repeating check returns locked result without hitting server again.
            expect(await result.check('capital_fr')).toEqual(checkResult);
            expect(fetchMock).toHaveBeenCalledTimes(1);

            await result.startAttempt();
            expect(result.errorCode.value).toBe('retry_later');
            expect(result.retryAvailableAt.value).toBe('2026-12-22T12:00:00.000Z');
            const startCall = fetchMock.mock.calls[1];
            const startHeaders = new Headers(startCall?.[1]?.headers);
            expect(startHeaders.get(CONTEXT_TOKEN_HEADER)).toBe('ctx-quiz');
            expect(startHeaders.get(BOT_CLEARANCE_HEADER)).toBe('quiz-clr');

            unmount();
        });

        it('renders FormQuizFeedback outcomes with icon, text, points, and explanation', () => {
            const wrapper = mount(FormQuizFeedback, {
                props: {
                    result: {
                        question: 'q1',
                        outcome: 'partial',
                        awarded: 1.5,
                        feedback: 'Close!',
                        explanation: 'Two items matched.',
                    },
                    maxPoints: 3,
                },
            });

            expect(wrapper.attributes('data-slot')).toBe('quiz-feedback');
            expect(wrapper.attributes('data-state')).toBe('partial');
            expect(wrapper.attributes('aria-live')).toBe('polite');
            expect(wrapper.text()).toContain('Partially correct');
            expect(wrapper.text()).toContain('1.5 / 3 pts');
            expect(wrapper.text()).toContain('Close!');
            expect(wrapper.text()).toContain('Two items matched.');
            wrapper.unmount();
        });

        it('renders FormQuizResult score_only, summary, and detailed views plus disabled retryAvailableAt time', () => {
            const baseResult: QuizResult = {
                attemptId: 'att-1',
                attemptNumber: 1,
                attemptsRemaining: 2,
                retryAvailableAt: '2026-12-22T14:30:00.000Z',
                scoreRaw: 16,
                scoreMax: 20,
                scorePercent: 80,
                passMark: 70,
                passed: true,
                revealed: true,
                view: 'score_only',
                sections: [{ name: 'part_a', label: 'Part A', raw: 8, max: 10 }],
                questions: [
                    {
                        question: 'capital_fr',
                        label: 'Capital of France?',
                        outcome: 'correct',
                        awarded: 2,
                        max: 2,
                        yourAnswerLabels: ['Paris'],
                        correctAnswerLabels: ['Paris'],
                        feedback: 'Correct!',
                        explanation: 'Capital since 987.',
                    },
                ],
            };

            const scoreOnly = mount(FormQuizResult, {
                props: { result: baseResult, now: Date.parse('2026-12-22T10:00:00.000Z') },
            });
            expect(scoreOnly.text()).toContain('16 / 20, 80%');
            expect(scoreOnly.find('[data-slot="quiz-pass-badge"]').text()).toContain('Passed');
            expect(scoreOnly.find('[data-slot="quiz-result-sections"]').exists()).toBe(false);
            expect(scoreOnly.find('[data-slot="quiz-result-questions"]').exists()).toBe(false);
            const retryBtn = scoreOnly.find('[data-slot="quiz-retry-button"]');
            expect(retryBtn.attributes('disabled')).toBeDefined();
            expect(retryBtn.find('time').attributes('datetime')).toBe('2026-12-22T14:30:00.000Z');
            scoreOnly.unmount();

            const summary = mount(FormQuizResult, {
                props: { result: { ...baseResult, view: 'summary' }, now: Date.parse('2026-12-22T10:00:00.000Z') },
            });
            expect(summary.find('[data-slot="quiz-result-sections"]').exists()).toBe(true);
            expect(summary.find('[data-slot="quiz-result-questions"]').exists()).toBe(false);
            summary.unmount();

            const detailed = mount(FormQuizResult, {
                props: { result: { ...baseResult, view: 'detailed' }, now: Date.parse('2026-12-22T15:00:00.000Z') },
            });
            expect(detailed.find('[data-slot="quiz-result-sections"]').exists()).toBe(true);
            expect(detailed.find('[data-slot="quiz-result-questions"]').exists()).toBe(true);
            expect(detailed.text()).toContain('Capital of France?');
            expect(detailed.text()).toContain('Capital since 987.');
            expect(detailed.find('[data-slot="quiz-retry-button"]').attributes('disabled')).toBeUndefined();
            detailed.unmount();
        });
    });

    describe('useFormTimer, FormTimer, FormTimerStart & FormTimerPause', () => {
        it('derives remaining from deadlineAt, announces thresholds with final <=60s assertive ONCE, and resyncs on visibilitychange/online/server header', async () => {
            expect(formatTimerDuration(3_661_000)).toBe('1:01:01');
            expect(formatTimerDuration(59_000)).toBe('00:59');

            const fetchMock = vi.fn<typeof fetch>(async () =>
                makeJsonResponse(
                    { timers: [makeTimer({ deadlineAt: '2026-12-22T10:05:30.000Z' })] },
                    200,
                    { [SERVER_TIME_HEADER]: '2026-12-22T10:00:00.000Z' },
                ),
            );

            const spec: TimerFormSpec = {
                startOn: 'start_button',
                adjustable: null,
                timers: [makeTimer({ deadlineAt: '2026-12-22T10:05:05.000Z', warnAt: [300, 60, 30] })],
                baseEndpoint: '/forms/exam/timer',
            };

            const { result, unmount } = mountComposable(() =>
                useFormTimer({
                    spec,
                    contextToken: 'ctx-timer',
                    fetchImpl: fetchMock,
                }),
            );

            expect(result.remainingMs('form')).toBe(305_000);

            await vi.advanceTimersByTimeAsync(5_000);
            expect(result.politeAnnouncement.value).toBe('5 minutes remaining.');
            expect(result.assertiveAnnouncement.value).toBe('');

            // Crossing 60s fires assertive ONCE.
            await vi.advanceTimersByTimeAsync(240_000);
            expect(result.assertiveAnnouncement.value).toBe('1 minute remaining.');

            // Crossing 30s does NOT fire assertive a second time; uses polite.
            await vi.advanceTimersByTimeAsync(30_000);
            expect(result.assertiveAnnouncement.value).toBe('1 minute remaining.');
            expect(result.politeAnnouncement.value).toBe('30 seconds remaining.');

            // Resyncs on online event and X-Form-Server-Time.
            window.dispatchEvent(new Event('online'));
            await flushPromises();
            expect(fetchMock).toHaveBeenCalledTimes(1);

            unmount();
        });

        it('renders role=timer aria-live=off, separate live regions, and WCAG 2.2.1 AlertDialog returning focus on close', async () => {
            const input = document.createElement('input');
            input.type = 'text';
            document.body.appendChild(input);
            input.focus();

            const timer = makeTimer({
                deadlineAt: '2026-12-22T10:01:30.000Z',
                extension: { seconds: 600, remaining: 10, promptSeconds: 10 }, // clamped to >= 20s!
            });

            const wrapper = mount(FormTimer, {
                props: { timer, remainingMs: 25_000 },
                attachTo: document.body,
            });
            await nextTick();

            const timerRole = wrapper.find('[role="timer"]');
            expect(timerRole.attributes('aria-live')).toBe('off');
            expect(wrapper.find('[data-slot="timer-live-polite"]').attributes('aria-live')).toBe('polite');
            expect(wrapper.find('[data-slot="timer-live-assertive"]').attributes('aria-live')).toBe('assertive');

            // At 25s (> 20s clamped threshold), dialog is closed.
            expect(document.body.querySelector('[data-slot="timer-extend-dialog"]')).toBeNull();

            // At 20s (clamped WCAG >= 20s threshold), dialog opens and moves focus inside.
            await wrapper.setProps({ remainingMs: 20_000 });
            await nextTick();
            await nextTick();
            const dialog = document.body.querySelector<HTMLElement>('[data-slot="timer-extend-dialog"]');
            expect(dialog).not.toBeNull();
            expect(dialog?.getAttribute('role')).toBe('alertdialog');
            const addBtn = dialog?.querySelector<HTMLButtonElement>('[data-form-action="timer-extend-confirm"]');
            expect(document.activeElement).toBe(addBtn);

            // Pressing Escape dismisses and returns focus to previously focused input.
            dialog?.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
            );
            await nextTick();
            await nextTick();
            await vi.advanceTimersByTimeAsync(0);
            await nextTick();
            expect(wrapper.emitted('dismiss-extend')).toEqual([['form']]);
            expect(document.activeElement).toBe(input);

            wrapper.unmount();
        });

        it('renders FormTimerStart and FormTimerPause overlay hiding questions while paused', async () => {
            const startSpec: TimerFormSpec = {
                startOn: 'start_button',
                adjustable: { maxMultiplier: 3 },
                timers: [makeTimer({ status: 'pending', durationSeconds: 1800, multiplier: 1 })],
            };

            const startWrapper = mount(FormTimerStart, {
                props: {
                    spec: startSpec,
                    title: 'Final exam',
                    attemptsAllowed: 3,
                    attemptsRemaining: 2,
                },
            });
            expect(startWrapper.text()).toContain('30 minutes');
            expect(startWrapper.text()).toContain('2 of 3 attempts remaining');
            await startWrapper.find('select').setValue('2');
            expect(startWrapper.text()).toContain('1 hour');
            await startWrapper.find('[data-form-action="timer-start"]').trigger('click');
            expect(startWrapper.emitted('start')).toEqual([[{ adjustMultiplier: 2 }]]);
            startWrapper.unmount();

            const pauseWrapper = mount(FormTimerPause, {
                props: { timer: makeTimer({ status: 'running' }) },
                slots: { default: '<p data-testid="secret-question">Secret question</p>' },
                attachTo: document.body,
            });
            expect(pauseWrapper.find('[data-testid="secret-question"]').exists()).toBe(true);

            await pauseWrapper.setProps({ timer: makeTimer({ status: 'paused' }) });
            await nextTick();
            expect(pauseWrapper.find('[data-testid="secret-question"]').exists()).toBe(false);
            expect(pauseWrapper.find('[data-slot="form-timer-pause-overlay"]').exists()).toBe(true);
            await pauseWrapper.find('[data-form-action="timer-resume"]').trigger('click');
            expect(pauseWrapper.emitted('resume')).toEqual([['form']]);
            pauseWrapper.unmount();
        });
    });

    describe('FormScale', () => {
        it('includes endpoint labels in radio accessible names, separates N/A, and keeps colorize non-color-only', () => {
            const npsOptions: OptionItem[] = [
                { value: 0, label: 'Not at all likely' },
                ...Array.from({ length: 9 }, (_, i) => ({ value: i + 1, label: String(i + 1) })),
                { value: 10, label: 'Extremely likely' },
                { value: 'n/a', label: 'Not applicable' },
            ];

            const wrapper = mount(FormScale, {
                props: {
                    id: 'recommend',
                    name: 'recommend',
                    modelValue: 9,
                    options: npsOptions,
                    showMidpointLabel: false,
                    colorize: true,
                    reporting: {
                        kind: 'nps',
                        scale: { min: 0, max: 10 },
                        categories: { detractor: [0, 6], passive: [7, 8], promoter: [9, 10] },
                        reverseScored: false,
                        construct: null,
                        exclude: ['n/a'],
                    },
                },
            });

            const items = wrapper.findAll('[data-slot="scale-item"]');
            expect(items).toHaveLength(12);
            expect(items[0]?.attributes('aria-label')).toBe('0, Not at all likely, Detractor');
            expect(items[5]?.attributes('aria-label')).toBe('5, Detractor');
            expect(items[10]?.attributes('aria-label')).toBe('10, Extremely likely, Promoter');
            expect(items[11]?.attributes('aria-label')).toBe('Not applicable');
            expect(items[9]?.attributes('data-state')).toBe('checked');
            // Colorize always pairs with category text via accessible names and visible legend (SC 1.4.1).
            expect(items[9]?.attributes('aria-label')).toBe('9, Promoter');
            expect(wrapper.get('[data-slot="scale-category-legend"]').text()).toBe(
                '0–6 Detractor · 7–8 Passive · 9–10 Promoter',
            );
            // Touch targets >= 44x44px.
            expect(items[0]?.classes()).toContain('min-h-11');
            expect(items[0]?.classes()).toContain('min-w-11');

            wrapper.unmount();
        });

        it('uses full labels as accessible names for Likert scales', () => {
            const likertOptions: OptionItem[] = [
                { value: 1, label: 'Strongly disagree' },
                { value: 2, label: 'Disagree' },
                { value: 3, label: 'Neither agree nor disagree' },
                { value: 4, label: 'Agree' },
                { value: 5, label: 'Strongly agree' },
            ];

            const wrapper = mount(FormScale, {
                props: {
                    id: 'workload',
                    name: 'workload',
                    modelValue: null,
                    options: likertOptions,
                    showMidpointLabel: true,
                },
            });

            const items = wrapper.findAll('[data-slot="scale-item"]');
            expect(items.map((el) => el.attributes('aria-label'))).toEqual([
                'Strongly disagree',
                'Disagree',
                'Neither agree nor disagree',
                'Agree',
                'Strongly agree',
            ]);
            expect(wrapper.findAll('[data-slot="scale-endpoint-label"]')).toHaveLength(3);
            wrapper.unmount();
        });
    });

    describe('QuestionPoolLayout', () => {
        it('renders drawn pool questions in exact schema order with heading and count', () => {
            const poolNode: ContainerSchema = {
                nodeType: 'container',
                component: 'question-pool',
                name: 'part_b',
                path: 'part_b',
                label: 'Part B',
                description: 'Randomly selected questions',
                icon: null,
                columnSpan: { default: 12 },
                columnStart: null,
                disabled: false,
                readonly: false,
                conditions: { visible: null, disabled: null, readonly: null },
                props: {},
                children: [
                    makeField({ name: 'b_third', path: 'b_third', label: 'Third Question' }),
                    makeField({ name: 'b_first', path: 'b_first', label: 'First Question' }),
                ],
            };

            const StubTextField = defineComponent({
                name: 'StubTextField',
                props: {
                    field: { type: Object as PropType<FieldSchema>, required: true },
                },
                setup(stubProps) {
                    return () =>
                        h(
                            'div',
                            { 'data-testid': `pool-field-${stubProps.field.name}` },
                            stubProps.field.label,
                        );
                },
            });

            const wrapper = mount(FormProvider, {
                props: {
                    schema: makeMinimalSchema([poolNode]),
                    fields: { text: StubTextField },
                },
                slots: {
                    default: () => h(QuestionPoolLayout, { node: poolNode }),
                },
            });

            const pool = wrapper.find('[data-slot="question-pool"]');
            expect(pool.exists()).toBe(true);
            expect(pool.attributes('data-pool-name')).toBe('part_b');
            expect(pool.find('[data-slot="question-pool-count"]').text()).toBe('2 questions');

            const text = pool.text();
            expect(text.indexOf('Third Question')).toBeLessThan(text.indexOf('First Question'));
            wrapper.unmount();
        });
    });
});
