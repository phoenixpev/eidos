import type { FormSchema } from './schema';

export type SignerStatus =
    | 'waiting'
    | 'notified'
    | 'viewed'
    | 'signed'
    | 'declined'
    | 'skipped'
    | 'expired';

export type EnvelopeStatus =
    | 'pending'
    | 'in_progress'
    | 'completed'
    | 'declined'
    | 'voided'
    | 'expired';

export interface EnvelopeSignerSummary {
    id: string;
    role: string;
    label: string;
    order: number;
    status: SignerStatus;
    signedAt: string | null;
    recipient: string;
}

export interface EnvelopePermissions {
    void: boolean;
    resend: boolean;
    reassign: boolean;
}

export interface EnvelopeSummary {
    id: string;
    key: string;
    label: string;
    status: EnvelopeStatus;
    currentOrder: number;
    expiresAt: string;
    signers: EnvelopeSignerSummary[];
    certificateUrl: string | null;
    finalDocumentUrl: string | null;
    can: EnvelopePermissions;
}

export interface SigningEnvelopeMeta {
    label: string;
    expiresAt: string;
    contentHash: string;
}

export interface SigningSignerMeta {
    role: string;
    label: string;
    name: string;
}

export interface SigningFormDescriptor {
    contextToken?: string | null;
    role?: string;
}

export interface SigningSessionProps {
    envelope: SigningEnvelopeMeta;
    signer: SigningSignerMeta;
    documentUrl: string | null;
    submissionView: FormSchema | Record<string, unknown> | null;
    signerForm: FormSchema | SigningFormDescriptor | null;
    contextToken?: string | null;
    consentText: string;
    declineReasonRequired: boolean;
    signUrl?: string | null;
    declineUrl?: string | null;
}

export interface SigningStartPageProps {
    formKey: string;
    envelopeLabel: string;
    senderLabel: string;
    actionUrl?: string;
}

export interface SigningDonePageProps {
    formKey: string;
    envelopeKey: string;
}

export interface SigningDeclinedPageProps {
    formKey: string;
    envelopeKey: string;
}

export type SigningUnavailableReason =
    | 'expired'
    | 'signed'
    | 'voided'
    | 'declined'
    | 'not_your_turn'
    | 'invalid'
    | (string & {});

export interface SigningUnavailablePageProps {
    reason: SigningUnavailableReason;
}
