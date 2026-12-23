import type { AiEventMap } from './ai';
import type { BotClientStatus, BotFormErrorCode } from './bot-detection';
import type {
    CapacityHoldChangedEventPayload,
    CapacityUpdatedEventPayload,
    ExclusiveClearedEventPayload,
} from './choice';
import type { DevToolingEventMap } from './dev-tooling';
import type { FieldRemaskedEventPayload, FieldRevealedEventPayload } from './privacy';
import type { QuizCheckResult, QuizGradedEventPayload } from './quiz';
import type { AutosaveStatusState, CrossTabMessage } from './runtime';
import type {
    DraftRecord,
    FormReceiptPayload,
    OptionItem,
    PostSubmitBehavior,
    ReviewCommentItem,
    ReviewCommentStatus,
} from './schema';
import type {
    TimerExpiredEventPayload,
    TimerExtendedEventPayload,
    TimerPausedEventPayload,
    TimerResumedEventPayload,
    TimerStartedEventPayload,
    TimerWarningEventPayload,
} from './timer';
import type { UxEventMap } from './ux';

export interface FormBuilderEvents extends UxEventMap, DevToolingEventMap, AiEventMap {
    'field-change': [payload: { path: string; value: unknown; previousValue: unknown }];
    'step-change': [payload: { from: string | null; to: string; index: number }];
    'step-early-end': [payload: { from: string; outcome: string | null; message: string | null }];
    'validation-failed': [
        payload: { errors: Record<string, string[]>; source: 'precognition' | 'submit' },
    ];
    'warnings-received': [
        payload: {
            warnings: Record<string, string[]>;
            requiredWarnings: string[];
            requiresAcknowledgement: boolean;
            source: 'precognition' | 'submit';
        },
    ];
    'error-action': [
        payload: {
            path: string;
            event: string;
            label: string;
        },
    ];
    'draft-saved': [payload: { draft: DraftRecord }];
    'autosave-status': [
        payload: { status: AutosaveStatusState; savedAt: string | null; error?: string },
    ];
    'remote-loaded': [
        payload: { path: string; count: number; page: number; hasMore: boolean },
    ];
    'submit-success': [
        payload: {
            formId: string;
            postSubmit: PostSubmitBehavior;
            createdOption?: OptionItem | null;
        },
    ];
    'lookup-completed': [
        payload: {
            path: string;
            found: boolean;
            appliedFields: string[];
            message: string | null;
        },
    ];
    'option-created': [payload: { path: string; option: OptionItem }];
    'submit-error': [
        payload: { formId: string; errors: Record<string, string[]>; status?: number },
    ];
    'shortcut-triggered': [
        payload: {
            combo: string;
            action: 'submit' | 'next_step' | 'save_draft' | 'cancel' | string;
        },
    ];
    'cross-tab-update': [payload: { message: CrossTabMessage }];
    'receipt-shown': [payload: { formId: string; receipt: FormReceiptPayload }];
    'review-comment': [payload: { fieldPath: string; comment: ReviewCommentItem }];
    'review-status': [
        payload: {
            fieldPath: string;
            commentId: string;
            status: ReviewCommentStatus;
            comment: ReviewCommentItem;
        },
    ];
    'field-revealed': [payload: FieldRevealedEventPayload];
    'field-remasked': [payload: FieldRemaskedEventPayload];
    'bot-status': [payload: { formId: string; detector: string; status: BotClientStatus }];
    'bot-challenge': [payload: { formId: string; detector: string }];
    'bot-blocked': [payload: { formId: string; code: BotFormErrorCode }];
    'session-expired': [payload: { formId: string; reason: 'idle' | 'unauthorized' | 'mismatch' }];
    'engine-mismatch': [payload: { formId: string; expectedVersion: number; schemaVersion: number }];
    'resume-link-sent': [payload: { formId: string; maskedEmail: string; expiresAt: string }];
    'resume-superseded': [payload: { formId: string }];
    'payment-status': [
        payload: {
            path: string;
            status: string;
            paymentId?: string | null;
            amount?: number | null;
            currency?: string | null;
        },
    ];
    'capture-state': [payload: { path: string; state: string }];
    'capture-error': [payload: { path: string; error: string; code?: string | null }];
    'annotation-saved': [payload: { path: string; token: string; layerHash?: string | null }];
    'upload-status': [
        payload: { path: string; token: string; status: string; progress?: number },
    ];
    'exclusive-cleared': [payload: ExclusiveClearedEventPayload];
    'capacity-updated': [payload: CapacityUpdatedEventPayload];
    'capacity-hold-changed': [payload: CapacityHoldChangedEventPayload];
    'quiz-answer-checked': [payload: QuizCheckResult];
    'quiz-graded': [payload: QuizGradedEventPayload];
    'timer-started': [payload: TimerStartedEventPayload];
    'timer-warning': [payload: TimerWarningEventPayload];
    'timer-extended': [payload: TimerExtendedEventPayload];
    'timer-paused': [payload: TimerPausedEventPayload];
    'timer-resumed': [payload: TimerResumedEventPayload];
    'timer-expired': [payload: TimerExpiredEventPayload];
}

export type FormBuilderEventName = keyof FormBuilderEvents;
export type FormEventMap = FormBuilderEvents;
