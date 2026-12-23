export type FormAccessGateState = 'locked' | 'denied';
export type FormAccessGateName = 'password' | 'invitation' | (string & {});

export interface FormAccessSchema {
    state: FormAccessGateState;
    gate: FormAccessGateName;
    reason: string | null;
    title: string;
    message: string;
    unlockEndpoint?: string | null;
    lockedUntil?: string | null;
    invitationResendEndpoint?: string | null;
}

export interface UnlockResult {
    granted: boolean;
    reload?: boolean;
    schema?: Record<string, unknown>;
    csrfToken?: string;
    accessGrant?: string;
    attemptsRemaining?: number | null;
    lockedUntil?: string | null;
    retryAfterSeconds?: number | null;
    errorCode?: string | null;
    message?: string | null;
}

export interface ResendInvitationResult {
    accepted: boolean;
    message: string;
    errorCode?: string | null;
    retryAfterSeconds?: number | null;
}

export type FieldVerificationChannel = 'email' | 'sms' | (string & {});

export interface FieldVerificationPreverified {
    value: string;
    token: string;
}

export interface FieldVerificationSchema {
    channel: FieldVerificationChannel;
    required: boolean;
    codeLength: number;
    sendEndpoint: string;
    confirmEndpoint: string;
    preverified?: FieldVerificationPreverified | null;
}

export type VerificationStatus =
    | 'unverified'
    | 'sending'
    | 'code_sent'
    | 'confirming'
    | 'verified'
    | 'locked'
    | 'error';

export interface FieldModerationSchema {
    live: boolean;
}

export interface FieldDuplicateCheckSchema {
    live: boolean;
}

export type WarningActionMethod = 'get' | 'post';

export interface WarningAction {
    label: string;
    url?: string | null;
    method?: WarningActionMethod;
    event?: string | null;
    external?: boolean;
}

export interface WarningActionItem {
    message: string;
    action: WarningAction;
}

export type WarningActionMap = Record<string, WarningActionItem[]>;

export type FormSessionReauthMode = 'popup' | 'modal' | 'redirect' | 'none';

export type SessionRecoveryBannerKind =
    | 'expired'
    | 'schema-changed'
    | 'mismatch'
    | 'popup-blocked'
    | 'error';

export interface FormSessionSchema {
    expiresAt?: string | null;
    idleWarningSeconds?: number;
    idleTimeoutSeconds?: number;
    keepaliveEndpoint?: string | null;
    csrfEndpoint?: string | null;
    reauthMode?: FormSessionReauthMode;
    reauthStartUrl?: string | null;
    reauthCompleteOrigin?: string | null;
    authHash?: string | null;
    guest?: boolean;
    draftsEnabled?: boolean;
    sensitivePaths?: string[];
}
