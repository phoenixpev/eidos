<script lang="ts">
import type { DisplayFormat, FieldComponentProps } from '../../types';

export type CalculatedDisplayFormat = DisplayFormat;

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
const VAR_REF_RE = /^\$[A-Za-z_]/;

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function resolveSchemaFormat(
    explicit: CalculatedDisplayFormat | undefined,
    fieldProps: Record<string, unknown> | undefined,
    fieldRecord: Record<string, unknown>,
): CalculatedDisplayFormat {
    if (explicit) {
        return explicit;
    }
    const candidate = fieldRecord.format ?? fieldProps?.format;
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
import { useOptionalFormRuntime, useRepeaterRow } from '../../composables/context';
import { cn } from '../../engine/cn';
import { buildFieldId } from '../../engine/id';
import { formatDisplayValue } from '../../engine/numbers';
import { resolveFieldModelPath, resolveFieldPath } from '../../engine/path';
import { DATA_SLOT } from '../../registry/constants';
import type { EngineValue } from '../../types/engine';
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
const rowScope = useRepeaterRow();

const fieldRecord = computed<Record<string, unknown>>(
    () => props.field as unknown as Record<string, unknown>,
);

const outputId = computed<string>(() => props.id);
const labelId = computed<string>(() => `${props.id}-label`);

const resolvedEmptyDisplay = computed<string>(() => {
    if (typeof props.emptyDisplay === 'string') {
        return props.emptyDisplay;
    }
    const fromSchema = fieldRecord.value.emptyDisplay ?? props.field.props?.emptyDisplay;
    return typeof fromSchema === 'string' ? fromSchema : '—';
});

const resolvedAnnounce = computed<'polite' | 'off'>(() => {
    if (props.announce === 'polite' || props.announce === 'off') {
        return props.announce;
    }
    const fromSchema = fieldRecord.value.announce ?? props.field.props?.announce;
    return fromSchema === 'off' ? 'off' : 'polite';
});

const resolvedFormat = computed<CalculatedDisplayFormat>(() =>
    resolveSchemaFormat(props.format, props.field.props, fieldRecord.value),
);

const resolvedLocale = computed<string>(() => runtime?.schema.value.engine?.locale ?? 'en');
const resolvedTimezone = computed<string>(
    () =>
        runtime?.schema.value.engine?.timezone ??
        runtime?.schema.value.ui.timezone ??
        'UTC',
);

const resolvedDependsOn = computed<string[]>(() => {
    const raw =
        props.dependsOn ??
        (Array.isArray(fieldRecord.value.dependsOn)
            ? fieldRecord.value.dependsOn
            : props.field.props?.dependsOn);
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
        if (dep.includes('*') || VAR_REF_RE.test(dep)) {
            continue;
        }
        const resolvedPath = dep.startsWith('../')
            ? resolveFieldPath(dep, rowScope.value)
            : resolveFieldModelPath(dep, rowScope.value);
        if (
            resolvedPath.length === 0 ||
            resolvedPath.includes('*') ||
            resolvedPath.startsWith('$')
        ) {
            continue;
        }
        const targetId = buildFieldId(formId, resolvedPath);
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

    const engineVal: EngineValue =
        typeof raw === 'string' || typeof raw === 'number' || typeof raw === 'boolean'
            ? raw
            : String(raw);
    const fmt = resolvedFormat.value;
    const effectiveFormat: DisplayFormat =
        fmt.kind === 'number'
            ? {
                  ...fmt,
                  prefix: fmt.prefix ?? props.field.prefix ?? null,
                  suffix: fmt.suffix ?? props.field.suffix ?? null,
              }
            : fmt;

    const formatted = formatDisplayValue(
        engineVal,
        effectiveFormat,
        resolvedLocale.value,
        resolvedTimezone.value,
        '',
    );
    if (formatted.length === 0) {
        return null;
    }
    if (fmt.kind === 'text') {
        const prefix = props.field.prefix ?? '';
        const suffix = props.field.suffix ?? '';
        return `${prefix}${formatted}${suffix}`;
    }
    return formatted;
});

const isEmpty = computed<boolean>(() => formattedValue.value === null);

const displayedText = computed<string>(() => formattedValue.value ?? resolvedEmptyDisplay.value);

const state = computed<'idle' | 'pending' | 'empty'>(() => {
    if (isPending.value) {
        return 'pending';
    }
    return isEmpty.value ? 'empty' : 'idle';
});

const announcedText = shallowRef('');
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

        if (mode === 'off') {
            announcedText.value = '';
            return;
        }

        if (pending || nextDisplay === lastSettledDisplay) {
            return;
        }

        announceTimer = setTimeout(() => {
            announceTimer = null;
            if (resolvedAnnounce.value === 'off' || isPending.value) {
                return;
            }
            if (displayedText.value !== lastSettledDisplay) {
                lastSettledDisplay = displayedText.value;
                const resolvedLabel = (
                    runtime ? runtime.interpolate(props.field.label, rowScope.value) : props.field.label
                ).trim();
                announcedText.value =
                    resolvedLabel.length > 0
                        ? `${resolvedLabel}: ${lastSettledDisplay}`
                        : lastSettledDisplay;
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
                aria-live="off"
                :aria-busy="state === 'pending' ? 'true' : undefined"
                data-slot="calculated-value"
                :data-state="state"
                :class="outputClasses"
            >
                {{ displayedText }}
            </output>
            <span
                v-if="resolvedAnnounce === 'polite'"
                data-slot="calculated-announcer"
                class="sr-only"
                role="status"
                aria-live="polite"
                aria-atomic="true"
            >
                {{ announcedText }}
            </span>
        </template>
    </FieldWrapper>
</template>
