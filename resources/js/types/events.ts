import type { BotClientStatus, BotFormErrorCode } from './bot-detection';
import type { FieldRemaskedEventPayload, FieldRevealedEventPayload } from './privacy';
import type { AutosaveStatusState, CrossTabMessage } from './runtime';
import type {
    DraftRecord,
    FormReceiptPayload,
    OptionItem,
    PostSubmitBehavior,
    ReviewCommentItem,
    ReviewCommentStatus,
} from './schema';

export interface FormBuilderEvents {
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
}

export type FormBuilderEventName = keyof FormBuilderEvents;
