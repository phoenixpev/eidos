import type { FormSchema } from './schema';

export type QuizOutcome = 'correct' | 'incorrect' | 'partial' | 'unanswered';

export type QuizFeedbackMode = 'immediate' | 'after_submit' | 'none';

export type QuizResultView = 'score_only' | 'summary' | 'detailed';

export interface QuizCheckResult {
    question: string;
    outcome: QuizOutcome;
    awarded: number | null;
    feedback: string | null;
    explanation: string | null;
    correctAnswer?: unknown;
    correctAnswerLabels?: readonly string[];
}

export interface QuizFormSpec {
    attemptId: string;
    attemptNumber: number;
    attemptsAllowed: number | null;
    feedback: QuizFeedbackMode;
    passMark: number | null;
    showPoints: boolean;
    locked: Record<string, QuizCheckResult>;
    startEndpoint?: string | null;
    checkEndpoint?: string | null;
    resultEndpoint?: string | null;
}

export interface QuizQuestionSpec {
    points: number | null;
    graded: boolean;
}

export interface QuizQuestionResult extends QuizCheckResult {
    label: string;
    yourAnswerLabels: readonly string[];
    max: number | null;
}

export interface QuizSectionScore {
    name: string;
    label: string;
    raw: number;
    max: number;
}

export interface QuizResult {
    attemptId: string;
    attemptNumber: number;
    attemptsRemaining: number | null;
    retryAvailableAt: string | null;
    scoreRaw: number;
    scoreMax: number;
    scorePercent: number;
    passMark: number | null;
    passed: boolean | null;
    revealed: boolean;
    view: QuizResultView;
    sections: readonly QuizSectionScore[];
    questions: readonly QuizQuestionResult[];
    retryUrl?: string | null;
}

export interface QuizStartAttemptResponse {
    attemptId: string;
    attemptNumber: number;
    contextToken: string;
    schema: FormSchema;
}

export interface QuizGradedEventPayload {
    attemptId: string;
    scorePercent: number;
    passed: boolean | null;
}
