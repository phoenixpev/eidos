export type ChoiceOptionValue = string | number;

export interface ChoiceOtherSpec {
    value: ChoiceOptionValue;
    label: string;
    path: string;
    inputLabel: string;
    placeholder: string | null;
    maxLength: number;
    required: boolean;
}

export interface ExclusiveClearedEventPayload {
    path: string;
    selected: ChoiceOptionValue;
    cleared: ChoiceOptionValue[];
}

export type CapacityState = 'available' | 'low' | 'full' | 'waitlist';

export type CapacityWhenFull = 'disable' | 'waitlist' | 'hide';

export interface OptionCapacity {
    state: CapacityState;
    remaining: number | null;
}

export interface CapacityHoldOnSelectSpec {
    minutes: number;
}

export interface CapacityFieldSpec {
    poll: boolean;
    pollSeconds: number;
    broadcastChannel: string | null;
    holdOnSelect: CapacityHoldOnSelectSpec | null;
    whenFull: CapacityWhenFull;
    options: Record<string, OptionCapacity>;
    endpoint?: string | null;
}

export interface CapacityHold {
    field: string;
    value: ChoiceOptionValue;
    holdToken: string;
    expiresAt: string;
}

export interface CapacityResponsePayload {
    fields: Record<string, Record<string, OptionCapacity>>;
    serverNow?: string;
}

export interface CapacityHoldResponsePayload {
    holdToken: string;
    expiresAt: string;
    field: string;
    value: ChoiceOptionValue;
    state: CapacityState;
    remaining: number | null;
}

export interface CapacityUpdatedEventPayload {
    path: string;
    options: Record<string, OptionCapacity>;
}

export interface CapacityHoldChangedEventPayload {
    path: string;
    hold: CapacityHold | null;
}

export type ReportingKind = 'nps' | 'likert' | 'csat' | 'ces';

export interface ReportingMeta {
    kind: ReportingKind;
    scale: { min: number; max: number };
    categories?: Record<string, [number, number]>;
    reverseScored: boolean;
    construct: string | null;
    exclude: ChoiceOptionValue[];
}

export type ScaleStackBreakpoint = 'sm' | 'md' | null;

export type RadioScaleLayout = 'vertical' | 'horizontal' | 'cards' | 'scale';

export interface ChoiceFieldSchemaAdditions {
    other?: ChoiceOtherSpec | null;
    exclusive?: ChoiceOptionValue[];
    capacity?: CapacityFieldSpec | null;
    reporting?: ReportingMeta | null;
    scaleStackOn?: ScaleStackBreakpoint;
    showMidpointLabel?: boolean;
    colorize?: boolean;
}
