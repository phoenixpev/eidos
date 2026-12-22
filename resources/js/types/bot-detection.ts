export type BotEndpoint =
    | 'submit'
    | 'verify'
    | 'drafts'
    | 'autosave'
    | 'uploads'
    | 'options'
    | 'submission_lookup'
    | 'guest_resume'
    | 'otp_send'
    | 'access_unlock'
    | 'invitation_resend'
    | 'address'
    | 'payments'
    | 'capacity_hold'
    | 'quiz_attempt'
    | (string & {});

export type BotProtectionMode = 'token' | 'clearance' | 'off';

export type BotClientStatus =
    | 'idle'
    | 'consent-required'
    | 'loading'
    | 'ready'
    | 'executing'
    | 'challenge'
    | 'verified'
    | 'expired'
    | 'error';

export type BotClientError =
    | 'script_blocked'
    | 'timeout'
    | 'network'
    | 'consent_denied'
    | 'expired'
    | 'unknown';

export type BotFormErrorCode =
    | 'bot_check_failed'
    | 'bot_challenge_required'
    | 'bot_clearance_required'
    | 'bot_unavailable'
    | 'bot_unavailable_client';

export type BotDetectorPayload =
    | {
          driver: 'recaptcha' | 'turnstile' | 'hcaptcha';
          token: string | null;
          action?: string;
          error?: BotClientError;
      }
    | {
          driver: 'honeypot';
          value: string;
          nonce: string;
          proof: string | null;
      }
    | {
          driver: 'fake';
          token: string;
      }
    | {
          driver: string;
          [key: string]: unknown;
      };

export interface BotPayload {
    v: 1;
    detectors: Record<string, BotDetectorPayload>;
    stepUp?: BotDetectorPayload & { name: string };
}

export interface BotDisclosureLink {
    label: string;
    url: string;
}

export interface BotDisclosure {
    key: string;
    text: string;
    links: BotDisclosureLink[];
}

export interface BotConsentDescriptor {
    required: true;
    category: string;
    provider: string;
}

export interface BotConsentAdapter {
    granted: (category: string) => boolean | Promise<boolean>;
    request: (category: string, provider: string) => Promise<boolean>;
    subscribe?: (cb: () => void) => () => void;
}

interface BotDescriptorBase {
    name: string;
    driver: string;
    headless?: boolean;
}

export interface HoneypotDescriptor extends BotDescriptorBase {
    driver: 'honeypot';
    fieldName: string;
    nonce: string;
    jsProof: { enabled: boolean; difficulty: number };
}

export interface RecaptchaDescriptor extends BotDescriptorBase {
    driver: 'recaptcha';
    version: 'v3' | 'v2_checkbox' | 'v2_invisible' | 'enterprise';
    enterpriseKeyType?: 'score' | 'checkbox';
    siteKey: string;
    scriptSrc: string;
    actions?: Partial<Record<BotEndpoint, string>>;
    render: {
        badge: 'bottomright' | 'bottomleft' | 'inline' | 'hidden';
        theme: 'light' | 'dark' | 'auto';
        size: 'normal' | 'compact' | 'invisible';
        isolated: boolean;
    };
}

export interface TurnstileDescriptor extends BotDescriptorBase {
    driver: 'turnstile';
    siteKey: string;
    scriptSrc: string;
    actions?: Partial<Record<BotEndpoint, string>>;
    render: {
        theme: 'light' | 'dark' | 'auto';
        appearance: 'always' | 'execute' | 'interaction-only';
    };
}

export interface HcaptchaDescriptor extends BotDescriptorBase {
    driver: 'hcaptcha';
    siteKey: string;
    scriptSrc: string;
    render: {
        theme: 'light' | 'dark' | 'auto';
        size: 'normal' | 'compact' | 'invisible';
    };
}

export interface FakeDescriptor extends BotDescriptorBase {
    driver: 'fake';
    token: string;
}

export type BotDetectorDescriptor =
    | HoneypotDescriptor
    | RecaptchaDescriptor
    | TurnstileDescriptor
    | HcaptchaDescriptor
    | FakeDescriptor
    | (BotDescriptorBase & Record<string, unknown>);

export type BotStepUpDescriptor = BotDetectorDescriptor & { autoResubmit: boolean };

export interface BotDetectionSchema {
    version: 1;
    endpoints: Partial<Record<BotEndpoint, BotProtectionMode>>;
    verifyEndpoint: string | null;
    load: 'eager' | 'interaction' | 'submit';
    clientTimeoutMs: number;
    detectors: BotDetectorDescriptor[];
    stepUp: BotStepUpDescriptor | null;
    disclosure: BotDisclosure | null;
    consent: BotConsentDescriptor | null;
}

export interface BotDriverContext {
    formId: string;
    nonce: string | null;
    locale: string;
    colorScheme: 'light' | 'dark';
    onStatus: (status: BotClientStatus) => void;
    onToken: (token: string | null) => void;
}

export interface BotClientDriver {
    load: (descriptor: BotDetectorDescriptor, ctx: BotDriverContext) => Promise<void>;
    payload: (endpoint: BotEndpoint) => Promise<BotDetectorPayload>;
    render?: (el: HTMLElement) => Promise<void>;
    reset?: () => void;
    destroy?: () => void;
}

export type BotDriverLoader = () => Promise<BotClientDriver>;

export interface BotErrorDetails {
    reason?: string;
    message?: string;
}
