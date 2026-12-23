export interface GuestResumeBoundState {
    maskedEmail: string;
    expiresAt: string;
}

export interface GuestResumeConfig {
    enabled: boolean;
    endpoint: string;
    resendEndpoint: string;
    bound: GuestResumeBoundState | null;
    askReminderConsent: boolean;
    privacyHint?: string | null;
}

export interface GuestResumeIssuePayload {
    contextToken?: string;
    email?: string;
    values: Record<string, unknown>;
    lastActiveStep?: string | null;
    returnUrl: string;
    timezone?: string | null;
    reminderConsent?: boolean;
    [key: string]: unknown;
}

export interface GuestResumeIssueResponse {
    message: string;
    maskedEmail: string;
    expiresAt: string;
    resumeUrl?: string;
}

export interface GuestResumeResendPayload {
    contextToken?: string;
    email: string;
    [key: string]: unknown;
}

export interface GuestResumeResendResponse {
    message: string;
}

export type GuestResumeStatus = 'idle' | 'sending' | 'sent' | 'error';

export interface ReceiptEmailMeta {
    reference: string;
    emailedTo: string | null;
    pdfAvailable: boolean;
}
