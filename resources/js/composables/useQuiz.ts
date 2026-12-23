import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import {
    FormHttpError,
    SERVER_TIME_HEADER,
    formFetch,
    isAbortError,
    readResponseHeader,
} from '../engine/http';
import { isPlainObject, isSafeKey } from '../engine/path';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type { BotPayload } from '../types/bot-detection';
import type {
    QuizCheckResult,
    QuizFormSpec,
    QuizGradedEventPayload,
    QuizOutcome,
    QuizResult,
    QuizStartAttemptResponse,
} from '../types/quiz';
import type { FormSchema } from '../types/schema';

export interface UseQuizOptions {
    spec: MaybeRefOrGetter<QuizFormSpec | null | undefined>;
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    checkEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    startEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    resultEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    locale?: MaybeRefOrGetter<string | null | undefined>;
    getAnswer?: (question: string) => unknown;
    getBotPayload?: (endpoint: 'quiz_attempt') => Promise<BotPayload | null>;
    getBotClearance?: () => Promise<string | null | undefined>;
    onContextTokenUpdate?: (nextToken: string, schema: FormSchema) => void;
    onAnswerChecked?: (result: QuizCheckResult) => void;
    onGraded?: (payload: QuizGradedEventPayload) => void;
    onServerTime?: (rawHeader: string | null, rttMs?: number) => void;
    fetchImpl?: typeof fetch;
    now?: () => number;
}

export interface UseQuizReturn {
    spec: ComputedRef<QuizFormSpec | null>;
    results: Readonly<Ref<Record<string, QuizCheckResult>>>;
    checking: Readonly<Ref<Record<string, boolean>>>;
    starting: Readonly<Ref<boolean>>;
    loadingResult: Readonly<Ref<boolean>>;
    attemptResult: Readonly<Ref<QuizResult | null>>;
    error: Readonly<Ref<string | null>>;
    errorCode: Readonly<Ref<string | null>>;
    retryAvailableAt: Readonly<Ref<string | null>>;
    liveAnnouncement: Readonly<Ref<string>>;
    isChecking: (question: string) => boolean;
    isLocked: (question: string) => boolean;
    canCheck: (question: string, explicitAnswer?: unknown) => boolean;
    check: (question: string, explicitAnswer?: unknown) => Promise<QuizCheckResult | null>;
    startAttempt: () => Promise<QuizStartAttemptResponse | null>;
    fetchResult: (attemptId?: string) => Promise<QuizResult | null>;
    dispose: () => void;
}

const VALID_OUTCOMES = new Set<string>(['correct', 'incorrect', 'partial', 'unanswered']);

export function isBlankAnswer(answer: unknown): boolean {
    if (answer === null || answer === undefined) {
        return true;
    }
    if (typeof answer === 'string') {
        return answer.trim().length === 0;
    }
    if (Array.isArray(answer)) {
        return answer.length === 0 || answer.every((item) => isBlankAnswer(item));
    }
    if (isPlainObject(answer)) {
        const values = Object.values(answer);
        return values.length === 0 || values.every((item) => isBlankAnswer(item));
    }
    return false;
}

function isQuizOutcome(value: unknown): value is QuizOutcome {
    return typeof value === 'string' && VALID_OUTCOMES.has(value);
}

function parseCheckResult(raw: unknown): QuizCheckResult | null {
    if (!isPlainObject(raw) || typeof raw.question !== 'string' || !isQuizOutcome(raw.outcome)) {
        return null;
    }
    const result: QuizCheckResult = {
        question: raw.question,
        outcome: raw.outcome,
        awarded:
            typeof raw.awarded === 'number' && Number.isFinite(raw.awarded) ? raw.awarded : null,
        feedback: typeof raw.feedback === 'string' ? raw.feedback : null,
        explanation: typeof raw.explanation === 'string' ? raw.explanation : null,
    };
    if (Object.hasOwn(raw, 'correctAnswer')) {
        result.correctAnswer = raw.correctAnswer;
    }
    if (Array.isArray(raw.correctAnswerLabels)) {
        result.correctAnswerLabels = raw.correctAnswerLabels.filter(
            (item): item is string => typeof item === 'string',
        );
    }
    return result;
}

function seedLockedResults(locked: Record<string, QuizCheckResult> | undefined): Record<string, QuizCheckResult> {
    if (!locked) {
        return {};
    }
    const out: Record<string, QuizCheckResult> = {};
    for (const [key, value] of Object.entries(locked)) {
        if (!isSafeKey(key)) {
            continue;
        }
        const parsed = parseCheckResult(value);
        if (parsed) {
            out[key] = parsed;
        }
    }
    return out;
}

export function formatQuizOutcomeLabel(outcome: QuizOutcome): string {
    switch (outcome) {
        case 'correct':
            return 'Correct';
        case 'incorrect':
            return 'Incorrect';
        case 'partial':
            return 'Partially correct';
        case 'unanswered':
            return 'Unanswered';
    }
}

export function formatQuizFeedbackAnnouncement(result: QuizCheckResult): string {
    const parts: string[] = [`${formatQuizOutcomeLabel(result.outcome)}.`];
    if (result.awarded !== null) {
        const unit = Math.abs(result.awarded) === 1 ? 'point' : 'points';
        parts.push(`${result.awarded} ${unit}.`);
    }
    if (result.feedback && result.feedback.trim().length > 0) {
        parts.push(result.feedback.trim());
    }
    return parts.join(' ');
}

export function useQuiz(options: UseQuizOptions): UseQuizReturn {
    const getNow = options.now ?? Date.now;

    const specRef = computed<QuizFormSpec | null>(() => toValue(options.spec) ?? null);
    const results = shallowRef<Record<string, QuizCheckResult>>(
        seedLockedResults(specRef.value?.locked),
    );
    const checking = shallowRef<Record<string, boolean>>({});
    const starting = shallowRef<boolean>(false);
    const loadingResult = shallowRef<boolean>(false);
    const attemptResult = shallowRef<QuizResult | null>(null);
    const error = shallowRef<string | null>(null);
    const errorCode = shallowRef<string | null>(null);
    const retryAvailableAt = shallowRef<string | null>(null);
    const liveAnnouncement = shallowRef<string>('');

    const activeControllers = new Set<AbortController>();
    let lastAttemptId: string | null = specRef.value?.attemptId ?? null;
    let disposed = false;

    watch(
        () => [specRef.value?.attemptId ?? null, specRef.value?.locked] as const,
        ([nextAttemptId, nextLocked]) => {
            if (nextAttemptId !== lastAttemptId) {
                lastAttemptId = nextAttemptId;
                results.value = seedLockedResults(nextLocked);
                attemptResult.value = null;
                return;
            }
            if (nextLocked) {
                const seeded = seedLockedResults(nextLocked);
                results.value = { ...seeded, ...results.value };
            }
        },
    );

    function createServerTimeHook(): (response: Response) => void {
        const startedAt = getNow();
        return (response: Response) => {
            const rawHeader = readResponseHeader(response.headers, SERVER_TIME_HEADER);
            if (rawHeader !== null) {
                options.onServerTime?.(rawHeader, Math.max(0, getNow() - startedAt));
            }
        };
    }

    function registerController(): AbortController {
        const controller = new AbortController();
        activeControllers.add(controller);
        return controller;
    }

    function releaseController(controller: AbortController): void {
        activeControllers.delete(controller);
    }

    function isChecking(question: string): boolean {
        return checking.value[question] === true;
    }

    function isLocked(question: string): boolean {
        return Object.hasOwn(results.value, question);
    }

    function setChecking(question: string, value: boolean): void {
        if (value) {
            checking.value = { ...checking.value, [question]: true };
            return;
        }
        const next: Record<string, boolean> = {};
        for (const [k, v] of Object.entries(checking.value)) {
            if (k !== question && v) {
                next[k] = true;
            }
        }
        checking.value = next;
    }

    function lockQuestionResult(question: string, result: QuizCheckResult): void {
        if (!isSafeKey(question)) {
            return;
        }
        results.value = { ...results.value, [question]: result };
        liveAnnouncement.value = formatQuizFeedbackAnnouncement(result);
        options.onAnswerChecked?.(result);
    }

    function canCheck(question: string, explicitAnswer?: unknown): boolean {
        const spec = specRef.value;
        if (!spec || spec.feedback !== 'immediate') {
            return false;
        }
        if (isLocked(question) || isChecking(question)) {
            return false;
        }
        const answer = explicitAnswer !== undefined ? explicitAnswer : options.getAnswer?.(question);
        return !isBlankAnswer(answer);
    }

    function resolveCheckUrl(): string | null {
        const raw =
            options.checkEndpoint !== undefined
                ? toValue(options.checkEndpoint)
                : specRef.value?.checkEndpoint ?? null;
        return sanitizeSameOriginUrl(raw);
    }

    function resolveStartUrl(): string | null {
        const raw =
            options.startEndpoint !== undefined
                ? toValue(options.startEndpoint)
                : specRef.value?.startEndpoint ?? null;
        return sanitizeSameOriginUrl(raw);
    }

    function resolveResultUrl(attemptId?: string): string | null {
        const raw =
            options.resultEndpoint !== undefined
                ? toValue(options.resultEndpoint)
                : specRef.value?.resultEndpoint ?? null;
        if (!raw) {
            return null;
        }
        const targetId = attemptId ?? specRef.value?.attemptId ?? '';
        const interpolated =
            targetId && raw.includes('{attemptId}')
                ? raw.replace('{attemptId}', encodeURIComponent(targetId))
                : raw;
        return sanitizeSameOriginUrl(interpolated);
    }

    async function check(
        question: string,
        explicitAnswer?: unknown,
    ): Promise<QuizCheckResult | null> {
        if (disposed || !isSafeKey(question)) {
            return null;
        }
        if (isLocked(question)) {
            return results.value[question] ?? null;
        }
        const spec = specRef.value;
        if (!spec || spec.feedback !== 'immediate' || isChecking(question)) {
            return null;
        }
        const answer = explicitAnswer !== undefined ? explicitAnswer : options.getAnswer?.(question);
        if (isBlankAnswer(answer)) {
            return null;
        }
        const url = resolveCheckUrl();
        if (!url) {
            return null;
        }

        const controller = registerController();
        setChecking(question, true);
        error.value = null;
        errorCode.value = null;

        try {
            const contextToken = toValue(options.contextToken) ?? null;
            const rawResult = await formFetch<unknown>(url, {
                method: 'POST',
                body: { contextToken, question, answer },
                contextToken,
                locale: toValue(options.locale) ?? null,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
                onResponse: createServerTimeHook(),
            });

            if (disposed || controller.signal.aborted) {
                return null;
            }
            const parsed = parseCheckResult(rawResult);
            if (!parsed) {
                return null;
            }
            lockQuestionResult(question, parsed);
            return parsed;
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return null;
            }
            if (err instanceof FormHttpError) {
                const payload = isPlainObject(err.payload) ? err.payload : null;
                if (err.status === 409 && err.code === 'already_checked') {
                    const existing = parseCheckResult(payload?.result);
                    if (existing) {
                        lockQuestionResult(question, existing);
                        return existing;
                    }
                }
                errorCode.value = err.code;
                error.value = err.message;
            } else {
                error.value = 'Unable to check answer.';
            }
            return null;
        } finally {
            releaseController(controller);
            if (!disposed) {
                setChecking(question, false);
            }
        }
    }

    async function startAttempt(): Promise<QuizStartAttemptResponse | null> {
        const url = resolveStartUrl();
        if (disposed || !url || starting.value) {
            return null;
        }

        const controller = registerController();
        starting.value = true;
        error.value = null;
        errorCode.value = null;
        retryAvailableAt.value = null;

        try {
            const [botPayload, rawClearance] = await Promise.all([
                options.getBotPayload ? options.getBotPayload('quiz_attempt') : Promise.resolve(null),
                options.getBotClearance ? options.getBotClearance() : Promise.resolve(null),
            ]);

            if (disposed || controller.signal.aborted) {
                return null;
            }

            const botClearance =
                typeof rawClearance === 'string' && rawClearance.length > 0 ? rawClearance : null;
            const contextToken = toValue(options.contextToken) ?? null;
            const body: Record<string, unknown> = { contextToken };
            if (botPayload) {
                body._fb_bot = botPayload;
            }

            const res = await formFetch<QuizStartAttemptResponse | undefined>(url, {
                method: 'POST',
                body,
                contextToken,
                botClearance,
                locale: toValue(options.locale) ?? null,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
                onResponse: createServerTimeHook(),
            });

            if (disposed || controller.signal.aborted || !res) {
                return null;
            }
            if (typeof res.contextToken === 'string' && res.schema) {
                options.onContextTokenUpdate?.(res.contextToken, res.schema);
            }
            return res;
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return null;
            }
            if (err instanceof FormHttpError) {
                errorCode.value = err.code;
                error.value = err.message;
                const payload = isPlainObject(err.payload) ? err.payload : null;
                if (typeof payload?.retryAvailableAt === 'string') {
                    retryAvailableAt.value = payload.retryAvailableAt;
                }
            } else {
                error.value = 'Unable to start quiz attempt.';
            }
            return null;
        } finally {
            releaseController(controller);
            if (!disposed) {
                starting.value = false;
            }
        }
    }

    async function fetchResult(attemptId?: string): Promise<QuizResult | null> {
        const url = resolveResultUrl(attemptId);
        if (disposed || !url) {
            return null;
        }

        const controller = registerController();
        loadingResult.value = true;
        error.value = null;
        errorCode.value = null;

        try {
            const res = await formFetch<QuizResult | undefined>(url, {
                method: 'GET',
                contextToken: toValue(options.contextToken) ?? null,
                locale: toValue(options.locale) ?? null,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
                onResponse: createServerTimeHook(),
            });

            if (disposed || controller.signal.aborted || !res) {
                return null;
            }
            attemptResult.value = res;
            options.onGraded?.({
                attemptId: res.attemptId,
                scorePercent: res.scorePercent,
                passed: res.passed,
            });
            return res;
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return null;
            }
            if (err instanceof FormHttpError) {
                errorCode.value = err.code;
                error.value = err.message;
            } else {
                error.value = 'Unable to load quiz result.';
            }
            return null;
        } finally {
            releaseController(controller);
            if (!disposed) {
                loadingResult.value = false;
            }
        }
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        for (const controller of activeControllers) {
            controller.abort();
        }
        activeControllers.clear();
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        spec: specRef,
        results: readonly(results),
        checking: readonly(checking),
        starting: readonly(starting),
        loadingResult: readonly(loadingResult),
        attemptResult: readonly(attemptResult),
        error: readonly(error),
        errorCode: readonly(errorCode),
        retryAvailableAt: readonly(retryAvailableAt),
        liveAnnouncement: readonly(liveAnnouncement),
        isChecking,
        isLocked,
        canCheck,
        check,
        startAttempt,
        fetchResult,
        dispose,
    };
}
