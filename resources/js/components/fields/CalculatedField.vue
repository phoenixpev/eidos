<script lang="ts">
import type { FieldComponentProps } from '../../types';

export type CalculatedDisplayFormat =
    | {
          kind: 'number';
          decimals: number;
          prefix?: string | null;
          suffix?: string | null;
          locale?: string | null;
      }
    | {
          kind: 'percent';
          decimals: number;
          locale?: string | null;
      }
    | {
          kind: 'date';
          pattern: string;
          locale?: string | null;
      }
    | {
          kind: 'text';
      };

export interface CalculatedFieldProps
    extends FieldComponentProps<string | number | boolean | null> {
    display?: string | null;
    dependsOn?: string[];
    forIds?: string[];
    format?: CalculatedDisplayFormat;
    emptyDisplay?: string;
    announce?: 'polite' | 'off';
    formId?: string;
    pending?: boolean;
}

const ANNOUNCE_DEBOUNCE_MS = 750;
const SCIENTIFIC_RE = /^(\d+)(?:\.(\d+))?[eE]([+-]?\d+)$/;

function expandPlainDecimal(absValue: number): string {
    const raw = String(absValue);
    const match = SCIENTIFIC_RE.exec(raw);
    if (!match) {
        return raw;
    }
    const intPart = match[1] ?? '0';
    const fracPart = match[2] ?? '';
    const exp = Number(match[3] ?? '0');
    const digits = intPart + fracPart;
    const decimalPos = intPart.length + exp;

    if (decimalPos <= 0) {
        return `0.${'0'.repeat(-decimalPos)}${digits}`;
    }
    if (decimalPos >= digits.length) {
        return `${digits}${'0'.repeat(decimalPos - digits.length)}`;
    }
    return `${digits.slice(0, decimalPos)}.${digits.slice(decimalPos)}`;
}

function addOneToDigitString(digits: string): string {
    const chars = digits.split('');
    let carry = 1;
    for (let i = chars.length - 1; i >= 0 && carry > 0; i -= 1) {
        const digit = Number(chars[i] ?? '0') + carry;
        if (digit >= 10) {
            chars[i] = '0';
            carry = 1;
        } else {
            chars[i] = String(digit);
            carry = 0;
        }
    }
    return carry > 0 ? `1${chars.join('')}` : chars.join('');
}

function formatGroupedInteger(intDigits: string): string {
    let out = '';
    let count = 0;
    for (let i = intDigits.length - 1; i >= 0; i -= 1) {
        if (count > 0 && count % 3 === 0) {
            out = `,${out}`;
        }
        out = `${intDigits[i] ?? ''}${out}`;
        count += 1;
    }
    return out;
}

/**
 * Formats a finite number using decimal-string half-away-from-zero rounding
 * without relying on `Intl.NumberFormat` (canonical fallback when pre-formatted
 * Engine v2 `display` is not supplied).
 */
function formatNumberHalfAwayFromZero(value: number, rawDecimals: number): string {
    if (!Number.isFinite(value)) {
        return '';
    }
    const decimals = Math.min(15, Math.max(0, Math.trunc(rawDecimals)));
    const negative = value < 0;
    const plain = expandPlainDecimal(Math.abs(value));
    const [rawInt = '0', rawFrac = ''] = plain.split('.');

    const paddedFrac = rawFrac.padEnd(decimals + 1, '0');
    const keptFrac = paddedFrac.slice(0, decimals);
    const nextDigit = Number(paddedFrac[decimals] ?? '0');

    let combined = `${rawInt}${keptFrac}`;
    if (nextDigit >= 5) {
        combined = addOneToDigitString(combined);
    }

    const totalLen = Math.max(combined.length, decimals + 1);
    const normalized = combined.padStart(totalLen, '0');
    const intDigits = decimals > 0 ? normalized.slice(0, -decimals) : normalized;
    const fracDigits = decimals > 0 ? normalized.slice(-decimals) : '';

    const isZero = /^0+$/.test(intDigits) && (fracDigits.length === 0 || /^0+$/.test(fracDigits));
    const grouped = formatGroupedInteger(intDigits);
    const sign = negative && !isZero ? '-' : '';
    return decimals > 0 ? `${sign}${grouped}.${fracDigits}` : `${sign}${grouped}`;
}

function formatCanonicalScalar(value: unknown): string | null {
    if (value === null || value === undefined) {
        return null;
    }
    if (typeof value === 'string') {
        return value.length === 0 ? null : value;
    }
    if (typeof value === 'number') {
        if (!Number.isFinite(value)) {
            return null;
        }
        return Object.is(value, -0) ? '0' : String(value);
    }
    if (typeof value === 'boolean') {
        return value ? 'true' : 'false';
    }
    return String(value);
}

function formatDateFallback(raw: string, pattern: string): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(raw.trim());
    if (!match) {
        return raw;
    }
    const yyyy = match[1] ?? '';
    const yy = yyyy.slice(-2);
    const MM = match[2] ?? '';
    const M = String(Number(MM));
    const dd = match[3] ?? '';
    const d = String(Number(dd));
    return pattern
        .replace(/yyyy/g, yyyy)
        .replace(/yy/g, yy)
        .replace(/MM/g, MM)
        .replace(/M/g, M)
        .replace(/dd/g, dd)
        .replace(/d/g, d);
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function resolveSchemaFormat(
    explicit: CalculatedDisplayFormat | undefined,
    fieldProps: Record<string, unknown>,
    fieldRecord: Record<string, unknown>,
): CalculatedDisplayFormat {
    if (explicit) {
        return explicit;
    }
    const candidate = fieldRecord.format ?? fieldProps.format;
    if (isRecord(candidate) && typeof candidate.kind === 'string') {
        if (candidate.kind === 'number') {
            return {
                kind: 'number',
                decimals: typeof candidate.decimals === 'number' ? candidate.decimals : 0,
                prefix: typeof candidate.prefix === 'string' ? candidate.prefix : null,
                suffix: typeof candidate.suffix === 'string' ? candidate.suffix : null,
                locale: typeof candidate.locale === 'string' ? candidate.locale : null,
            };
        }
        if (candidate.kind === 'percent') {
            return {
                kind: 'percent',
                decimals: typeof candidate.decimals === 'number' ? candidate.decimals : 0,
                locale: typeof candidate.locale === 'string' ? candidate.locale : null,
            };
        }
        if (candidate.kind === 'date') {
            return {
                kind: 'date',
                pattern: typeof candidate.pattern === 'string' ? candidate.pattern : 'yyyy-MM-dd',
                locale: typeof candidate.locale === 'string' ? candidate.locale : null,
            };
        }
    }
    return { kind: 'text' };
}
</script>

<script setup lang="ts">
import { computed, onBeforeUnmount, shallowRef, watch } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import { buildFieldId } from '../../engine/id';
import { DATA_SLOT } from '../../registry/constants';
import FieldWrapper from './shared/FieldWrapper.vue';

const props = withDefaults(defineProps<CalculatedFieldProps>(), {
    display: undefined,
    dependsOn: undefined,
    forIds: undefined,
    format: undefined,
    emptyDisplay: undefined,
    announce: undefined,
    formId: undefined,
    pending: false,
});

const runtime = useOptionalFormRuntime();

const fieldRecord = computed<Record<string, unknown>>(
    () => props.field as unknown as Record<string, unknown>,
);

const outputId = computed<string>(() => props.id);
const labelId = computed<string>(() => `${props.id}-label`);

const resolvedEmptyDisplay = computed<string>(() => {
    if (typeof props.emptyDisplay === 'string') {
        return props.emptyDisplay;
    }
    const fromSchema = fieldRecord.value.emptyDisplay ?? props.field.props.emptyDisplay;
    return typeof fromSchema === 'string' ? fromSchema : '—';
});

const resolvedAnnounce = computed<'polite' | 'off'>(() => {
    if (props.announce === 'polite' || props.announce === 'off') {
        return props.announce;
    }
    const fromSchema = fieldRecord.value.announce ?? props.field.props.announce;
    return fromSchema === 'off' ? 'off' : 'polite';
});

const resolvedFormat = computed<CalculatedDisplayFormat>(() =>
    resolveSchemaFormat(props.format, props.field.props, fieldRecord.value),
);

const resolvedDependsOn = computed<string[]>(() => {
    const raw =
        props.dependsOn ??
        (Array.isArray(fieldRecord.value.dependsOn)
            ? fieldRecord.value.dependsOn
            : props.field.props.dependsOn);
    if (!Array.isArray(raw)) {
        return [];
    }
    return raw.filter((item): item is string => typeof item === 'string' && item.length > 0);
});

const resolvedFormId = computed<string | null>(() => {
    if (props.formId && props.formId.length > 0) {
        return props.formId;
    }
    const runtimeId = runtime?.schema?.value?.id;
    return typeof runtimeId === 'string' && runtimeId.length > 0 ? runtimeId : null;
});

const forAttr = computed<string | undefined>(() => {
    if (props.forIds && props.forIds.length > 0) {
        const cleaned = props.forIds.filter((item) => item.trim().length > 0);
        return cleaned.length > 0 ? cleaned.join(' ') : undefined;
    }
    const formId = resolvedFormId.value;
    if (!formId || resolvedDependsOn.value.length === 0) {
        return undefined;
    }
    const ids: string[] = [];
    const seen = new Set<string>();
    for (const dep of resolvedDependsOn.value) {
        // Wildcard template paths do not map to a single DOM control ID.
        if (dep.includes('*') || dep.startsWith('$')) {
            continue;
        }
        const targetId = buildFieldId(formId, dep);
        if (!seen.has(targetId)) {
            seen.add(targetId);
            ids.push(targetId);
        }
    }
    return ids.length > 0 ? ids.join(' ') : undefined;
});

const isPending = computed<boolean>(() => props.pending === true || props.loading === true);

const formattedValue = computed<string | null>(() => {
    if (props.display !== undefined) {
        if (props.display === null || props.display.length === 0) {
            return null;
        }
        return props.display;
    }

    const raw = props.modelValue;
    if (raw === null || raw === undefined || raw === '') {
        return null;
    }

    const fmt = resolvedFormat.value;
    if (fmt.kind === 'number') {
        const numeric = typeof raw === 'number' ? raw : Number(raw);
        if (!Number.isFinite(numeric) || typeof raw === 'boolean') {
            return null;
        }
        const core = formatNumberHalfAwayFromZero(numeric, fmt.decimals);
        const prefix = fmt.prefix ?? props.field.prefix ?? '';
        const suffix = fmt.suffix ?? props.field.suffix ?? '';
        return `${prefix}${core}${suffix}`;
    }

    if (fmt.kind === 'percent') {
        const numeric = typeof raw === 'number' ? raw : Number(raw);
        if (!Number.isFinite(numeric) || typeof raw === 'boolean') {
            return null;
        }
        const core = formatNumberHalfAwayFromZero(numeric * 100, fmt.decimals);
        return `${core}%`;
    }

    if (fmt.kind === 'date') {
        if (typeof raw !== 'string') {
            return null;
        }
        return formatDateFallback(raw, fmt.pattern);
    }

    const scalar = formatCanonicalScalar(raw);
    if (scalar === null) {
        return null;
    }
    const prefix = props.field.prefix ?? '';
    const suffix = props.field.suffix ?? '';
    return `${prefix}${scalar}${suffix}`;
});

const isEmpty = computed<boolean>(() => formattedValue.value === null);

const displayedText = computed<string>(() => formattedValue.value ?? resolvedEmptyDisplay.value);

const state = computed<'idle' | 'pending' | 'empty'>(() => {
    if (isPending.value) {
        return 'pending';
    }
    return isEmpty.value ? 'empty' : 'idle';
});

const activeAriaLive = shallowRef<'polite' | 'off'>('off');
let lastSettledDisplay = displayedText.value;
let announceTimer: ReturnType<typeof setTimeout> | null = null;

function clearAnnounceTimer(): void {
    if (announceTimer !== null) {
        clearTimeout(announceTimer);
        announceTimer = null;
    }
}

watch(
    [displayedText, isPending, resolvedAnnounce],
    ([nextDisplay, pending, mode]) => {
        clearAnnounceTimer();

        if (mode === 'off' || pending) {
            activeAriaLive.value = 'off';
            return;
        }

        if (nextDisplay === lastSettledDisplay) {
            activeAriaLive.value = 'off';
            return;
        }

        activeAriaLive.value = 'off';
        announceTimer = setTimeout(() => {
            announceTimer = null;
            if (resolvedAnnounce.value === 'off' || isPending.value) {
                activeAriaLive.value = 'off';
                return;
            }
            if (displayedText.value !== lastSettledDisplay) {
                lastSettledDisplay = displayedText.value;
                activeAriaLive.value = 'polite';
            }
        }, ANNOUNCE_DEBOUNCE_MS);
    },
);

onBeforeUnmount(() => {
    clearAnnounceTimer();
});

const outputClasses = computed(() =>
    cn(
        'border-fb-border bg-fb-surface-muted/40 text-fb-foreground block w-full min-w-0 rounded-[var(--radius-fb-input)] border px-3 py-2 text-end text-sm font-medium tabular-nums',
        state.value === 'empty' && 'text-fb-muted font-normal',
        state.value === 'pending' && 'opacity-70',
        props.field.inputClass,
    ),
);
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="outputId"
        :errors="errors"
        :warnings="warnings"
        :positive="positiveMessage"
        :info="infoMessage"
        :actionable-errors="actionableErrors"
        :disabled="disabled"
        :readonly="true"
        :required="false"
        :loading="isPending"
        :hide-chrome="true"
    >
        <template #label="{ label: resolvedLabel }">
            <span
                :id="labelId"
                :data-slot="DATA_SLOT.fieldLabel"
                class="text-fb-foreground inline-flex items-center gap-1.5 text-start text-sm font-medium"
            >
                {{ resolvedLabel }}
            </span>
        </template>

        <template #default="{ describedBy }">
            <output
                :id="outputId"
                :for="forAttr"
                :aria-labelledby="field.label.trim().length > 0 ? labelId : undefined"
                :aria-describedby="describedBy"
                :aria-live="resolvedAnnounce === 'off' ? 'off' : activeAriaLive"
                :aria-atomic="resolvedAnnounce === 'polite' ? 'true' : undefined"
                :aria-busy="state === 'pending' ? 'true' : undefined"
                data-slot="calculated-value"
                :data-state="state"
                :class="outputClasses"
            >
                {{ displayedText }}
            </output>
        </template>
    </FieldWrapper>
</template>
