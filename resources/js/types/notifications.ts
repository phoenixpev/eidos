export type NotificationCategory = 'transactional' | 'reminder';

export type NotificationLogStatus = 'queued' | 'sent' | 'failed' | 'skipped';

export interface NotificationLogEntry {
    id: string;
    ruleKey: string;
    ruleLabel: string;
    trigger: string;
    channel: string;
    recipient: string;
    category: NotificationCategory;
    status: NotificationLogStatus;
    skipReason: string | null;
    attempts: number;
    sentAt: string | null;
    createdAt: string;
    canResend: boolean;
}

export type GeneratedDocumentFormat = 'pdf' | 'docx';

export type GeneratedDocumentStatus = 'pending' | 'generating' | 'completed' | 'failed';

export interface GeneratedDocumentSummary {
    id: string;
    templateKey: string;
    label: string;
    revision: number;
    format: GeneratedDocumentFormat;
    status: GeneratedDocumentStatus;
    sizeBytes: number | null;
    generatedAt: string | null;
    downloadUrl: string | null;
}
