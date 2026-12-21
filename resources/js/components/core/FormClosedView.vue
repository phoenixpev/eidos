<script lang="ts">
import type { FormAvailabilityState } from '../../types';

export type { FormAvailabilityState };

export interface FormClosedViewProps {
    availability: FormAvailabilityState;
    baseHeadingLevel?: number;
}

interface FormattedTimestamp {
    text: string;
    datetime: string | undefined;
}

interface StatusPresentation {
    badgeLabel: string;
    defaultTitle: string;
    defaultMessage: string;
    borderClass: string;
    badgeClass: string;
    iconClass: string;
}

const STATUS_PRESENTATION: Record<FormAvailabilityState['status'], StatusPresentation> = {
    not_yet_open: {
        badgeLabel: 'Not yet open',
        defaultTitle: 'This form is not open yet',
        defaultMessage: 'Submissions are not currently accepted. Please check back when the form opens.',
        borderClass: 'border-fb-warning/50',
        badgeClass: 'border-fb-warning/50 bg-fb-warning/10 text-fb-foreground',
        iconClass: 'text-fb-warning',
    },
    closed: {
        badgeLabel: 'Closed',
        defaultTitle: 'This form is closed',
        defaultMessage: 'This form is no longer accepting new submissions.',
        borderClass: 'border-fb-border',
        badgeClass: 'border-fb-border bg-fb-surface-muted text-fb-foreground',
        iconClass: 'text-fb-muted',
    },
    quota_reached: {
        badgeLabel: 'Limit reached',
        defaultTitle: 'Submission limit reached',
        defaultMessage: 'This form has reached the maximum number of accepted submissions.',
        borderClass: 'border-fb-danger/50',
        badgeClass: 'border-fb-danger/50 bg-fb-danger/10 text-fb-foreground',
        iconClass: 'text-fb-danger',
    },
    open: {
        badgeLabel: 'Unavailable',
        defaultTitle: 'Form unavailable',
        defaultMessage: 'This form is not currently accepting submissions.',
        borderClass: 'border-fb-border',
        badgeClass: 'border-fb-border bg-fb-surface-muted text-fb-foreground',
        iconClass: 'text-fb-muted',
    },
};

const CLOSED_TIMESTAMP_FORMATTER = (() => {
    try {
        return new Intl.DateTimeFormat(undefined, {
            year: 'numeric',
            month: 'short',
            day: 'numeric',
            hour: 'numeric',
            minute: '2-digit',
            timeZoneName: 'short',
        });
    } catch {
        return null;
    }
})();

function formatIsoTimestamp(
    raw: string | null,
    useLocaleFormat: boolean,
): FormattedTimestamp | null {
    if (typeof raw !== 'string') {
        return null;
    }
    const trimmed = raw.trim();
    if (trimmed.length === 0) {
        return null;
    }

    const parsed = new Date(trimmed);
    if (Number.isNaN(parsed.getTime())) {
        return { text: trimmed, datetime: undefined };
    }

    if (!useLocaleFormat || !CLOSED_TIMESTAMP_FORMATTER) {
        return { text: trimmed, datetime: trimmed };
    }

    try {
        return { text: CLOSED_TIMESTAMP_FORMATTER.format(parsed), datetime: trimmed };
    } catch {
        return { text: trimmed, datetime: trimmed };
    }
}
</script>

<script setup lang="ts">
import { computed, onMounted, shallowRef, useId } from 'vue';
import { clampHeadingLevel, useHeadingLevel } from '../../composables/context';
import { cn } from '../../engine/cn';

const props = defineProps<FormClosedViewProps>();

const isMounted = shallowRef(false);
onMounted(() => {
    isMounted.value = true;
});

const inheritedHeadingLevel = useHeadingLevel();
const headingId = useId();

const resolvedHeadingLevel = computed<number>(() =>
    props.baseHeadingLevel !== undefined
        ? clampHeadingLevel(props.baseHeadingLevel)
        : inheritedHeadingLevel.value,
);

const headingTag = computed<string>(() => `h${resolvedHeadingLevel.value}`);

const presentation = computed<StatusPresentation>(
    () => STATUS_PRESENTATION[props.availability.status] ?? STATUS_PRESENTATION.closed,
);

const resolvedTitle = computed<string>(() => {
    const custom = props.availability.closedView?.title;
    return typeof custom === 'string' && custom.trim().length > 0
        ? custom
        : presentation.value.defaultTitle;
});

const resolvedMessage = computed<string>(() => {
    const custom = props.availability.closedView?.message;
    return typeof custom === 'string' && custom.trim().length > 0
        ? custom
        : presentation.value.defaultMessage;
});

const formattedOpensAt = computed<FormattedTimestamp | null>(() =>
    formatIsoTimestamp(props.availability.opensAt, isMounted.value),
);

const formattedClosesAt = computed<FormattedTimestamp | null>(() =>
    formatIsoTimestamp(props.availability.closesAt, isMounted.value),
);

const hasScheduleMeta = computed<boolean>(
    () => formattedOpensAt.value !== null || formattedClosesAt.value !== null,
);

const closesLabel = computed<string>(() =>
    props.availability.status === 'closed' ? 'Closed' : 'Closes',
);
</script>

<template>
    <div
        data-slot="form-closed-view"
        :data-status="props.availability.status"
        role="status"
        aria-live="polite"
        :aria-labelledby="headingId"
        :class="
            cn(
                'space-y-4 rounded-[var(--radius-fb-card)] border bg-fb-surface p-6 text-start text-fb-foreground shadow-xs',
                presentation.borderClass,
            )
        "
    >
        <div class="flex items-start gap-3">
            <span :class="cn('mt-0.5 shrink-0', presentation.iconClass)">
                <svg
                    v-if="props.availability.status === 'not_yet_open'"
                    class="size-6"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true"
                >
                    <circle cx="12" cy="12" r="9" />
                    <path d="M12 7v5l3 2" />
                </svg>
                <svg
                    v-else-if="props.availability.status === 'quota_reached'"
                    class="size-6"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true"
                >
                    <circle cx="12" cy="12" r="9" />
                    <path d="M12 8v4" />
                    <path d="M12 16h.01" />
                </svg>
                <svg
                    v-else
                    class="size-6"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true"
                >
                    <rect x="5" y="11" width="14" height="10" rx="2" />
                    <path d="M8 11V7a4 4 0 0 1 8 0v4" />
                </svg>
            </span>

            <div class="min-w-0 flex-1 space-y-2">
                <span
                    data-slot="form-closed-status-badge"
                    :class="
                        cn(
                            'inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-medium',
                            presentation.badgeClass,
                        )
                    "
                >
                    <svg
                        v-if="props.availability.status === 'not_yet_open'"
                        :class="cn('size-3.5 shrink-0', presentation.iconClass)"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true"
                    >
                        <circle cx="12" cy="12" r="9" />
                        <path d="M12 7v5l3 2" />
                    </svg>
                    <svg
                        v-else-if="props.availability.status === 'quota_reached'"
                        :class="cn('size-3.5 shrink-0', presentation.iconClass)"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true"
                    >
                        <circle cx="12" cy="12" r="9" />
                        <path d="M12 8v4" />
                        <path d="M12 16h.01" />
                    </svg>
                    <svg
                        v-else
                        :class="cn('size-3.5 shrink-0', presentation.iconClass)"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true"
                    >
                        <rect x="5" y="11" width="14" height="10" rx="2" />
                        <path d="M8 11V7a4 4 0 0 1 8 0v4" />
                    </svg>
                    <span>{{ presentation.badgeLabel }}</span>
                </span>

                <component
                    :is="headingTag"
                    :id="headingId"
                    class="text-lg font-semibold text-fb-foreground"
                >
                    {{ resolvedTitle }}
                </component>

                <p class="text-sm text-fb-muted">
                    {{ resolvedMessage }}
                </p>
            </div>
        </div>

        <dl
            v-if="hasScheduleMeta"
            class="flex flex-wrap gap-x-6 gap-y-2 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted px-4 py-3 text-xs text-fb-muted"
        >
            <div v-if="formattedOpensAt" data-closed-meta="opens-at" class="space-y-0.5">
                <dt class="font-medium text-fb-foreground">Opens</dt>
                <dd class="text-sm text-fb-foreground">
                    <time v-if="formattedOpensAt.datetime" :datetime="formattedOpensAt.datetime">
                        {{ formattedOpensAt.text }}
                    </time>
                    <span v-else>{{ formattedOpensAt.text }}</span>
                </dd>
            </div>
            <div v-if="formattedClosesAt" data-closed-meta="closes-at" class="space-y-0.5">
                <dt class="font-medium text-fb-foreground">{{ closesLabel }}</dt>
                <dd class="text-sm text-fb-foreground">
                    <time v-if="formattedClosesAt.datetime" :datetime="formattedClosesAt.datetime">
                        {{ formattedClosesAt.text }}
                    </time>
                    <span v-else>{{ formattedClosesAt.text }}</span>
                </dd>
            </div>
        </dl>
    </div>
</template>
