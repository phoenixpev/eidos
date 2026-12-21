<script setup lang="ts">
import { computed, shallowRef } from 'vue';
import {
    useFormBuilderRegistry,
    useOptionalFormRuntime,
    useRepeaterRow,
} from '../../../composables/context';
import { cn } from '../../../engine/cn';
import type { DisplaySchema } from '../../../types';

type AlertVariant = 'info' | 'success' | 'warning' | 'danger' | 'neutral';

const props = defineProps<{
    node: DisplaySchema;
}>();

const registry = useFormBuilderRegistry();
const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();
const dismissed = shallowRef(false);

const VARIANT_CLASSES: Record<AlertVariant, string> = {
    info: 'border-fb-primary/30 bg-fb-primary/5 text-fb-foreground',
    success: 'border-fb-success/35 bg-fb-success/10 text-fb-foreground',
    warning: 'border-fb-warning/45 bg-fb-warning/10 text-fb-foreground',
    danger: 'border-fb-danger/40 bg-fb-danger/10 text-fb-danger',
    neutral: 'border-fb-border bg-fb-surface-muted/60 text-fb-foreground',
};

const ICON_COLOR_CLASSES: Record<AlertVariant, string> = {
    info: 'text-fb-primary',
    success: 'text-fb-success',
    warning: 'text-fb-warning',
    danger: 'text-fb-danger',
    neutral: 'text-fb-muted',
};

const variant = computed<AlertVariant>(() => {
    const raw = props.node.props.variant;
    if (raw === 'error' || raw === 'danger') {
        return 'danger';
    }
    if (raw === 'success' || raw === 'warning' || raw === 'neutral' || raw === 'info') {
        return raw;
    }
    return 'info';
});

const title = computed<string | null>(() => {
    const raw = props.node.props.title;
    if (typeof raw !== 'string' || raw.length === 0) {
        return null;
    }
    const interpolated = runtime ? runtime.interpolate(raw, rowScope.value) : raw;
    return interpolated.trim().length > 0 ? interpolated : null;
});

const body = computed<string | null>(() => {
    const p = props.node.props;
    const raw = p.body ?? p.content ?? p.message ?? p.text;
    if (typeof raw !== 'string' || raw.length === 0) {
        return null;
    }
    const interpolated = runtime ? runtime.interpolate(raw, rowScope.value) : raw;
    return interpolated.trim().length > 0 ? interpolated : null;
});

const dismissible = computed(() => props.node.props.dismissible === true);
const customIcon = computed(() => {
    const raw = props.node.props.icon;
    return typeof raw === 'string' ? registry.resolveIcon(raw) : null;
});

const ariaRole = computed(() =>
    variant.value === 'danger' || variant.value === 'warning' ? 'alert' : 'status',
);
</script>

<template>
    <div
        v-if="!dismissed && (title !== null || body !== null)"
        :role="ariaRole"
        :data-form-field="node.path"
        :class="
            cn(
                'flex items-start gap-3 rounded-[var(--radius-fb-card)] border px-4 py-3 text-start text-sm',
                VARIANT_CLASSES[variant],
            )
        "
    >
        <span
            aria-hidden="true"
            :class="cn('mt-0.5 shrink-0', ICON_COLOR_CLASSES[variant])"
        >
            <component :is="customIcon" v-if="customIcon" class="size-4" />
            <svg
                v-else-if="variant === 'success'"
                class="size-4"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <circle cx="12" cy="12" r="10" />
                <path d="m9 12 2 2 4-4" />
            </svg>
            <svg
                v-else-if="variant === 'warning'"
                class="size-4"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
                <path d="M12 9v4" />
                <path d="M12 17h.01" />
            </svg>
            <svg
                v-else-if="variant === 'danger'"
                class="size-4"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <circle cx="12" cy="12" r="10" />
                <path d="m15 9-6 6" />
                <path d="m9 9 6 6" />
            </svg>
            <svg
                v-else
                class="size-4"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <circle cx="12" cy="12" r="10" />
                <path d="M12 16v-4" />
                <path d="M12 8h.01" />
            </svg>
        </span>

        <div class="min-w-0 flex-1 space-y-0.5">
            <p v-if="title" class="font-semibold leading-snug">
                {{ title }}
            </p>
            <p v-if="body" class="max-w-[72ch] leading-relaxed">
                {{ body }}
            </p>
        </div>

        <button
            v-if="dismissible"
            type="button"
            class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring -me-1 -mt-1 inline-flex shrink-0 items-center justify-center rounded-[var(--radius-fb-input)] focus-visible:outline-none focus-visible:ring-2"
            aria-label="Dismiss alert"
            @click="dismissed = true"
        >
            <svg
                aria-hidden="true"
                class="size-4"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <path d="M18 6 6 18" />
                <path d="m6 6 12 12" />
            </svg>
        </button>
    </div>
</template>
