export type SignatureFormat = 'png' | 'svg';

export interface SignatureValue {
    format: SignatureFormat;
    dataUrl: string;
    strokesCount: number;
    signedAt: string;
    typedName?: string | null;
    consentText?: string | null;
}

export { default as SignatureField } from './fields/SignatureField.vue';
export { sanitizeSignatureSvg } from './shared/sanitizeHtml';
