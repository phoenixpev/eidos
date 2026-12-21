import type { AutosaveStatusState } from './runtime';
import type { DraftRecord, PostSubmitBehavior } from './schema';

export interface FormBuilderEvents {
    'field-change': [payload: { path: string; value: unknown; previousValue: unknown }];
    'step-change': [payload: { from: string | null; to: string; index: number }];
    'validation-failed': [
        payload: { errors: Record<string, string[]>; source: 'precognition' | 'submit' },
    ];
    'draft-saved': [payload: { draft: DraftRecord }];
    'autosave-status': [
        payload: { status: AutosaveStatusState; savedAt: string | null; error?: string },
    ];
    'remote-loaded': [
        payload: { path: string; count: number; page: number; hasMore: boolean },
    ];
    'submit-success': [payload: { formId: string; postSubmit: PostSubmitBehavior }];
    'submit-error': [
        payload: { formId: string; errors: Record<string, string[]>; status?: number },
    ];
    'shortcut-triggered': [
        payload: {
            combo: string;
            action: 'submit' | 'next_step' | 'save_draft' | 'cancel' | string;
        },
    ];
}

export type FormBuilderEventName = keyof FormBuilderEvents;
