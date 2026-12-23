<script lang="ts">
import { EMPTY_SELECT_SENTINEL } from '../../../registry/constants';
import type { AllowOtherConfig, OptionItem, OtherOptionValue } from '../../../types';

export const DEFAULT_OTHER_SENTINEL = '__other__' as const;
const DEFAULT_OTHER_LABEL = 'Other';
const DEFAULT_OTHER_PLACEHOLDER = 'Please specify...';

export type ResolvedAllowOtherConfig = Required<AllowOtherConfig>;
export type OptionOtherValue = OtherOptionValue;

export interface ExclusiveApplyResult<T> {
    next: T[];
    clearedValues: Array<string | number>;
}

const CONTROL_CHAR_RE = /[\x00-\x1F\x7F]/;
const UNSAFE_COLOR_RE =
    /(?:url\s*\(|expression\s*\(|javascript:|vbscript:|data:|calc\s*\(|env\s*\(|\/\*|\*\/)/i;
// Mirrors plugins/shared/sanitizeHtml.ts SAFE_COLOR_RE and additionally permits var(--fb-*) tokens only.
const SAFE_OPTION_COLOR_RE =
    /^(?:currentcolor|transparent|[a-z]{3,24}|#[0-9a-f]{3,4}|#[0-9a-f]{6}|#[0-9a-f]{8}|var\(--fb-[a-z0-9-]+\)|rgba?\(\s*\d{1,3}(?:\.\d+)?%?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%?(?:\s*(?:,|\/)\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\)|hsla?\(\s*-?\d+(?:\.\d+)?(?:deg|rad|grad|turn)?(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%(?:\s*,\s*|\s+)\d{1,3}(?:\.\d+)?%(?:\s*(?:,|\/)\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\)|oklch\(\s*\d+(?:\.\d+)?%?\s+\d+(?:\.\d+)?%?\s+-?\d+(?:\.\d+)?(?:deg|rad|grad|turn)?(?:\s*\/\s*(?:0|1|0?\.\d+|\d{1,3}%))?\s*\))$/i;
const DISALLOWED_COLOR_KEYWORDS = new Set([
    'none',
    'inherit',
    'initial',
    'unset',
    'revert',
]);
const EMPTY_STRING_SET: ReadonlySet<string> = new Set();

function hasOwnProp<K extends string>(obj: object, key: K): obj is Record<K, unknown> {
    return Object.hasOwn(obj, key);
}

export function sanitizeOptionColor(raw: unknown): string | null {
    if (typeof raw !== 'string') {
        return null;
    }
    const trimmed = raw.trim();
    if (trimmed.length === 0 || trimmed.length > 96) {
        return null;
    }
    if (
        CONTROL_CHAR_RE.test(trimmed) ||
        trimmed.includes(';') ||
        trimmed.includes('\\') ||
        UNSAFE_COLOR_RE.test(trimmed) ||
        DISALLOWED_COLOR_KEYWORDS.has(trimmed.toLowerCase())
    ) {
        return null;
    }
    return SAFE_OPTION_COLOR_RE.test(trimmed) ? trimmed : null;
}

export function readOptionIconName(option: OptionItem): string | null {
    if (hasOwnProp(option, 'icon') && typeof option.icon === 'string') {
        const trimmed = option.icon.trim();
        return trimmed.length > 0 ? trimmed : null;
    }
    return null;
}

export function readOptionColor(option: OptionItem): string | null {
    if (hasOwnProp(option, 'color') && typeof option.color === 'string') {
        return sanitizeOptionColor(option.color);
    }
    return null;
}

export function resolveAllowOtherConfig(
    fieldProps: Record<string, unknown>,
): ResolvedAllowOtherConfig | null {
    const raw = fieldProps.allowOther;
    if (raw === true) {
        return {
            sentinel: DEFAULT_OTHER_SENTINEL,
            label: DEFAULT_OTHER_LABEL,
            placeholder: DEFAULT_OTHER_PLACEHOLDER,
        };
    }
    if (typeof raw !== 'object' || raw === null || Array.isArray(raw)) {
        return null;
    }
    const rawSentinel =
        hasOwnProp(raw, 'sentinel') && typeof raw.sentinel === 'string'
            ? raw.sentinel.trim()
            : '';
    const sentinel =
        rawSentinel.length > 0 && rawSentinel !== EMPTY_SELECT_SENTINEL
            ? rawSentinel
            : DEFAULT_OTHER_SENTINEL;
    const rawLabel =
        hasOwnProp(raw, 'label') && typeof raw.label === 'string'
            ? raw.label.trim()
            : '';
    const rawPlaceholder =
        hasOwnProp(raw, 'placeholder') && typeof raw.placeholder === 'string'
            ? raw.placeholder.trim()
            : '';
    return {
        sentinel,
        label: rawLabel.length > 0 ? rawLabel : DEFAULT_OTHER_LABEL,
        placeholder: rawPlaceholder.length > 0 ? rawPlaceholder : DEFAULT_OTHER_PLACEHOLDER,
    };
}

export function appendAllowOtherOption(
    options: OptionItem[],
    config: ResolvedAllowOtherConfig | null,
): OptionItem[] {
    if (!config || options.some((opt) => opt.value === config.sentinel)) {
        return options;
    }
    return [...options, { value: config.sentinel, label: config.label }];
}

export function isOtherValueObject(raw: unknown): raw is OtherOptionValue {
    if (typeof raw !== 'object' || raw === null || Array.isArray(raw)) {
        return false;
    }
    if (!hasOwnProp(raw, 'value') || typeof raw.value !== 'string') {
        return false;
    }
    return hasOwnProp(raw, 'other') && typeof raw.other === 'string';
}

export function extractSingleScalar(modelValue: unknown): string | number | null {
    if (typeof modelValue === 'string' || typeof modelValue === 'number') {
        return modelValue;
    }
    if (
        typeof modelValue === 'object' &&
        modelValue !== null &&
        !Array.isArray(modelValue) &&
        hasOwnProp(modelValue, 'value') &&
        typeof modelValue.value === 'string'
    ) {
        return modelValue.value;
    }
    return null;
}

export function extractSingleOtherText(modelValue: unknown, sentinel: string): string {
    if (isOtherValueObject(modelValue) && modelValue.value === sentinel) {
        return modelValue.other;
    }
    return '';
}

export function getMultiEntryValue(entry: unknown): string | number {
    if (typeof entry === 'string' || typeof entry === 'number') {
        return entry;
    }
    if (
        typeof entry === 'object' &&
        entry !== null &&
        !Array.isArray(entry) &&
        hasOwnProp(entry, 'value') &&
        typeof entry.value === 'string'
    ) {
        return entry.value;
    }
    return '';
}

export function readMultiOtherText(entries: readonly unknown[], sentinel: string): string {
    for (const entry of entries) {
        if (isOtherValueObject(entry) && entry.value === sentinel) {
            return entry.other;
        }
    }
    return '';
}

export function findOtherEntry<T extends string | number | OtherOptionValue>(
    entries: readonly T[],
    sentinel: string,
): T | null {
    for (const entry of entries) {
        if (getMultiEntryValue(entry) === sentinel) {
            return entry;
        }
    }
    return null;
}

export function resolveExclusiveOptions(
    fieldProps: Record<string, unknown>,
): ReadonlySet<string> {
    const raw = fieldProps.exclusiveOptions;
    if (!Array.isArray(raw)) {
        return EMPTY_STRING_SET;
    }
    const set = new Set<string>();
    for (const entry of raw) {
        if (typeof entry === 'string' && entry.length > 0) {
            set.add(entry);
        } else if (typeof entry === 'number' && Number.isFinite(entry)) {
            set.add(String(entry));
        }
    }
    return set;
}

export function applyExclusiveSelection<T extends string | number | OtherOptionValue>(
    currentValues: readonly T[],
    addedEntry: T,
    exclusiveSet: ReadonlySet<string>,
): ExclusiveApplyResult<T> {
    const addedValue = getMultiEntryValue(addedEntry);
    if (exclusiveSet.size === 0) {
        return {
            next: [
                ...currentValues.filter((entry) => getMultiEntryValue(entry) !== addedValue),
                addedEntry,
            ],
            clearedValues: [],
        };
    }

    const addedIsExclusive = exclusiveSet.has(String(addedValue));
    const clearedValues: Array<string | number> = [];
    const kept: T[] = [];

    for (const entry of currentValues) {
        const val = getMultiEntryValue(entry);
        const entryIsExclusive = exclusiveSet.has(String(val));
        const shouldClear = addedIsExclusive ? val !== addedValue : entryIsExclusive;
        if (shouldClear) {
            clearedValues.push(val);
        } else if (val !== addedValue) {
            kept.push(entry);
        }
    }

    kept.push(addedEntry);
    return { next: kept, clearedValues };
}

export function formatClearedAnnouncement(
    selectedLabel: string | null,
    clearedLabels: readonly string[],
): string {
    if (clearedLabels.length === 0) {
        return '';
    }
    const list = clearedLabels.join(', ');
    return selectedLabel
        ? `${selectedLabel} selected; cleared ${list}.`
        : `Cleared ${list}.`;
}
</script>

<script setup lang="ts">
import { computed } from 'vue';
import { useFormBuilderRegistry } from '../../../composables/context';
import { cn } from '../../../engine/cn';
import type { OptionTemplate } from '../../../types';

interface BadgeMeta {
    label: string;
    variant?: 'default' | 'success' | 'warning' | 'danger' | 'primary';
}

const props = withDefaults(
    defineProps<{
        option: OptionItem;
        template?: OptionTemplate;
        selected?: boolean;
        compact?: boolean;
    }>(),
    {
        template: 'simple',
        selected: false,
        compact: false,
    },
);

const registry = useFormBuilderRegistry();
const iconComponent = computed(() => registry.resolveIcon(readOptionIconName(props.option)));
const swatchColor = computed(() => readOptionColor(props.option));
const hasVisualPrefix = computed(() => Boolean(iconComponent.value || swatchColor.value));

const SAFE_IMAGE_URL_RE = /^(?:https?:\/\/|\/(?![/\\])|data:image\/(?:png|jpeg|webp|gif);base64,)/i;

const BADGE_VARIANT_CLASSES: Record<string, string> = {
    default: 'bg-fb-surface-muted text-fb-muted border-fb-border',
    primary: 'bg-fb-primary/10 text-fb-primary border-fb-primary/25',
    success: 'bg-fb-success/10 text-fb-success border-fb-success/25',
    warning: 'bg-fb-warning/15 text-fb-foreground border-fb-warning/35',
    danger: 'bg-fb-danger/15 text-fb-foreground border-fb-danger/35',
};

const avatarUrl = computed<string | null>(() => {
    const meta = props.option.meta;
    if (!meta) {
        return null;
    }
    const candidate =
        typeof meta.avatar === 'string'
            ? meta.avatar
            : typeof meta.avatarUrl === 'string'
              ? meta.avatarUrl
              : typeof meta.avatar_url === 'string'
                ? meta.avatar_url
                : null;
    const trimmed = candidate?.trim();
    if (!trimmed || trimmed.includes('\\') || !SAFE_IMAGE_URL_RE.test(trimmed)) {
        return null;
    }
    return trimmed;
});

const initials = computed(() => {
    const parts = props.option.label
        .trim()
        .split(/\s+/)
        .filter((part) => part.length > 0);
    if (parts.length === 0) {
        return '?';
    }
    const first = parts[0]?.[0] ?? '';
    const second = parts.length > 1 ? (parts[parts.length - 1]?.[0] ?? '') : '';
    return (first + second).toUpperCase();
});

const subtitle = computed<string | null>(() => {
    if (props.option.description) {
        return props.option.description;
    }
    const metaSubtitle = props.option.meta?.subtitle;
    return typeof metaSubtitle === 'string' && metaSubtitle.length > 0 ? metaSubtitle : null;
});

const badges = computed<BadgeMeta[]>(() => {
    const meta = props.option.meta;
    if (!meta) {
        return [];
    }
    if (typeof meta.badge === 'string' && meta.badge.trim().length > 0) {
        const variant =
            typeof meta.badgeVariant === 'string' ? meta.badgeVariant : 'default';
        return [
            {
                label: meta.badge,
                variant:
                    variant === 'primary' ||
                    variant === 'success' ||
                    variant === 'warning' ||
                    variant === 'danger'
                        ? variant
                        : 'default',
            },
        ];
    }
    if (!Array.isArray(meta.badges)) {
        return [];
    }
    const out: BadgeMeta[] = [];
    for (const raw of meta.badges) {
        if (typeof raw === 'string' && raw.trim().length > 0) {
            out.push({ label: raw, variant: 'default' });
        } else if (typeof raw === 'object' && raw !== null) {
            const rec = raw as Record<string, unknown>;
            if (typeof rec.label === 'string' && rec.label.trim().length > 0) {
                const v = rec.variant;
                out.push({
                    label: rec.label,
                    variant:
                        v === 'primary' || v === 'success' || v === 'warning' || v === 'danger'
                            ? v
                            : 'default',
                });
            }
        }
    }
    return out;
});

function badgeClasses(variant: string | undefined): string {
    return BADGE_VARIANT_CLASSES[variant ?? 'default'] ?? BADGE_VARIANT_CLASSES.default ?? '';
}
</script>

<template>
    <span
        v-if="template === 'avatar_with_subtitle'"
        class="flex min-w-0 items-center gap-2.5 text-start"
    >
        <img
            v-if="avatarUrl"
            :src="avatarUrl"
            :alt="''"
            class="bg-fb-surface-muted size-7 shrink-0 rounded-full object-cover"
            loading="lazy"
            referrerpolicy="no-referrer"
        />
        <span
            v-else
            aria-hidden="true"
            class="bg-fb-primary/10 text-fb-primary flex size-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold"
        >
            {{ initials }}
        </span>
        <span class="flex min-w-0 flex-col">
            <span
                v-if="hasVisualPrefix"
                class="flex min-w-0 items-center gap-1.5"
            >
                <span
                    v-if="swatchColor"
                    aria-hidden="true"
                    data-slot="option-color-swatch"
                    class="border-fb-border/40 inline-block size-2.5 shrink-0 rounded-full border"
                    :style="{ backgroundColor: swatchColor }"
                />
                <component
                    :is="iconComponent"
                    v-if="iconComponent"
                    aria-hidden="true"
                    data-slot="option-icon"
                    :class="cn('size-4 shrink-0', selected ? 'text-fb-primary' : 'text-fb-muted')"
                />
                <span :class="cn('truncate text-sm', selected && 'font-medium')">
                    {{ option.label }}
                </span>
            </span>
            <span v-else :class="cn('truncate text-sm', selected && 'font-medium')">
                {{ option.label }}
            </span>
            <span v-if="!compact && subtitle" class="text-fb-muted truncate text-xs">
                {{ subtitle }}
            </span>
        </span>
    </span>

    <span
        v-else-if="template === 'with_description'"
        class="flex min-w-0 flex-col gap-0.5 text-start"
    >
        <span
            v-if="hasVisualPrefix"
            class="flex min-w-0 items-center gap-1.5"
        >
            <span
                v-if="swatchColor"
                aria-hidden="true"
                data-slot="option-color-swatch"
                class="border-fb-border/40 inline-block size-2.5 shrink-0 rounded-full border"
                :style="{ backgroundColor: swatchColor }"
            />
            <component
                :is="iconComponent"
                v-if="iconComponent"
                aria-hidden="true"
                data-slot="option-icon"
                :class="cn('size-4 shrink-0', selected ? 'text-fb-primary' : 'text-fb-muted')"
            />
            <span :class="cn('truncate text-sm', selected && 'font-medium')">
                {{ option.label }}
            </span>
        </span>
        <span v-else :class="cn('truncate text-sm', selected && 'font-medium')">
            {{ option.label }}
        </span>
        <span v-if="!compact && subtitle" class="text-fb-muted line-clamp-2 text-xs">
            {{ subtitle }}
        </span>
    </span>

    <span
        v-else-if="template === 'badge_row'"
        class="flex min-w-0 flex-col gap-1 text-start"
    >
        <span class="flex min-w-0 flex-wrap items-center gap-1.5">
            <span
                v-if="swatchColor"
                aria-hidden="true"
                data-slot="option-color-swatch"
                class="border-fb-border/40 inline-block size-2.5 shrink-0 rounded-full border"
                :style="{ backgroundColor: swatchColor }"
            />
            <component
                :is="iconComponent"
                v-if="iconComponent"
                aria-hidden="true"
                data-slot="option-icon"
                :class="cn('size-4 shrink-0', selected ? 'text-fb-primary' : 'text-fb-muted')"
            />
            <span :class="cn('truncate text-sm', selected && 'font-medium')">
                {{ option.label }}
            </span>
            <span
                v-for="(badge, idx) in badges"
                :key="`${badge.label}-${idx}`"
                :class="
                    cn(
                        'inline-flex shrink-0 items-center rounded-full border px-2 py-0.5 text-[11px] leading-none font-medium',
                        badgeClasses(badge.variant),
                    )
                "
            >
                {{ badge.label }}
            </span>
        </span>
        <span v-if="!compact && subtitle" class="text-fb-muted truncate text-xs">
            {{ subtitle }}
        </span>
    </span>

    <span
        v-else-if="hasVisualPrefix"
        class="inline-flex min-w-0 items-center gap-1.5 text-start"
    >
        <span
            v-if="swatchColor"
            aria-hidden="true"
            data-slot="option-color-swatch"
            class="border-fb-border/40 inline-block size-2.5 shrink-0 rounded-full border"
            :style="{ backgroundColor: swatchColor }"
        />
        <component
            :is="iconComponent"
            v-if="iconComponent"
            aria-hidden="true"
            data-slot="option-icon"
            :class="cn('size-4 shrink-0', selected ? 'text-fb-primary' : 'text-fb-muted')"
        />
        <span :class="cn('truncate text-sm', selected && 'font-medium')">
            {{ option.label }}
        </span>
    </span>

    <span v-else :class="cn('truncate text-sm', selected && 'font-medium')">
        {{ option.label }}
    </span>
</template>
