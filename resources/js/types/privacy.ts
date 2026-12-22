import type {
    MaskedFieldConfig,
    MaskedFieldError,
    MaskedFieldState,
    MaskedFileReveal,
    MaskedRemaskCause,
    MaskedRemaskEventPayload,
    MaskedRevealEventPayload,
    MaskedValue,
    MaskedWarningEventPayload,
    RevealFieldResponse,
    Sensitivity,
    UseMaskedFieldOptions,
    UseMaskedFieldReturn,
} from '../composables/useMaskedField';

export type {
    MaskedFieldConfig,
    MaskedFieldError,
    MaskedFieldState,
    MaskedFileReveal,
    MaskedRemaskCause,
    MaskedRemaskEventPayload,
    MaskedRevealEventPayload,
    MaskedValue,
    MaskedWarningEventPayload,
    RevealFieldResponse,
    Sensitivity,
    UseMaskedFieldOptions,
    UseMaskedFieldReturn,
};

export type PiiCategoryKey =
    | 'name'
    | 'email'
    | 'phone'
    | 'postal_address'
    | 'precise_location'
    | 'government_id'
    | 'financial'
    | 'health'
    | 'biometric'
    | 'credential'
    | 'free_text'
    | 'other'
    | 'online_identifier'
    | 'demographic'
    | 'date_of_birth'
    | 'criminal_record'
    | 'genetic'
    | 'racial_ethnic_origin'
    | 'political_opinion'
    | 'religious_belief'
    | 'trade_union'
    | 'sex_life_orientation'
    | (string & {});

export interface MaskedFieldSchema extends MaskedFieldConfig {
    revealEndpoint?: string | null;
}

export interface FieldRevealedEventPayload {
    path: string;
    accessLogId: string | null;
}

export interface FieldRemaskedEventPayload {
    path: string;
    cause: MaskedRemaskCause;
}
