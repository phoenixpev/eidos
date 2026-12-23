<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';

export type SessionBannerKind =
    | 'expired'
    | 'schema-changed'
    | 'mismatch'
    | 'popup-blocked'
    | 'error';

const props = withDefaults(
    defineProps<{
        kind: SessionBannerKind | null;
        message?: string | null;
        actionLabel?: string | null;
        dismissible?: boolean;
    }>(),
    {
        message: null,
        actionLabel: null,
        dismissible: false,
    },
);

const emit = defineEmits<{
    action: [];
    dismiss: [];
}>();

const DEFAULT_MESSAGES: Record<SessionBannerKind, string> = {
    expired:
        "Your session has expired. Your answers are still on this page — you'll be asked to sign in when you submit.",
    'schema-changed': 'Your access to this form changed. Reload to see the latest version.',
    mismatch: "You're signed in as a different user. Reload to start again.",
    'popup-blocked': 'Pop-up blocked — continue sign-in in this window.',
    error: 'We could not refresh your session. Please try again.',
};

const DEFAULT_ACTION_LABELS: Partial<Record<SessionBannerKind, string>> = {
    'schema-changed': 'Reload',
    mismatch: 'Reload',
};

const resolvedMessage = computed<string>(() => {
    if (props.message && props.message.trim().length > 0) {
        return props.message;
    }
    return props.kind ? DEFAULT_MESSAGES[props.kind] : '';
});

const resolvedActionLabel = computed<string | null>(() => {
    if (!props.kind) {
        return null;
    }
    if (props.actionLabel !== null) {
        return props.actionLabel.trim().length > 0 ? props.actionLabel : null;
    }
    return DEFAULT_ACTION_LABELS[props.kind] ?? null;
});

const isDanger = computed<boolean>(
    () => props.kind === 'mismatch' || props.kind === 'error',
);

const bannerClasses = computed<string>(() =>
    cn(
        'flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-fb-card)] border px-4 py-3 text-start text-sm text-fb-foreground motion-safe:transition-opacity print:hidden',
        isDanger.value
            ? 'border-fb-danger/40 bg-fb-danger/10'
            : 'border-fb-warning/40 bg-fb-warning/10',
    ),
);
</script>

<template>
    <span
        data-slot="session-banner-status"
        role="status"
        aria-live="polite"
        aria-atomic="true"
        class="sr-only"
    >
        {{ resolvedMessage }}
    </span>
    <div
        v-if="props.kind"
        role="region"
        aria-label="Session status"
        data-slot="session-banner"
        :data-state="props.kind"
        :class="bannerClasses"
    >
        <div class="flex min-w-0 flex-1 items-start gap-2.5">
            <svg
                v-if="isDanger"
                class="mt-0.5 size-4 shrink-0 text-fb-danger"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9" />
                <path d="M12 8v4m0 4h.01" stroke-linecap="round" />
            </svg>
            <svg
                v-else
                class="mt-0.5 size-4 shrink-0 text-fb-warning"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z" stroke-linejoin="round" />
                <path d="M12 9v4m0 4h.01" stroke-linecap="round" />
            </svg>
            <p class="min-w-0 flex-1 font-medium text-fb-foreground">
                {{ resolvedMessage }}
            </p>
        </div>

        <div
            v-if="resolvedActionLabel || props.dismissible"
            class="flex shrink-0 flex-wrap items-center gap-2"
        >
            <button
                v-if="resolvedActionLabel"
                type="button"
                :class="
                    cn(
                        'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                        ACTION_VARIANT_CLASSES.outline,
                    )
                "
                @click="emit('action')"
            >
                {{ resolvedActionLabel }}
            </button>
            <button
                v-if="props.dismissible"
                type="button"
                aria-label="Dismiss message"
                :class="
                    cn(
                        'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1.5 text-fb-muted fb-touch-target motion-safe:transition-colors hover:bg-fb-surface-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                    )
                "
                @click="emit('dismiss')"
            >
                <svg
                    class="size-4"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    aria-hidden="true"
                >
                    <path d="M18 6 6 18M6 6l12 12" stroke-linecap="round" />
                </svg>
            </button>
        </div>
    </div>
</template>
