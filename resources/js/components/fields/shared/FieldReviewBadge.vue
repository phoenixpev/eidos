<script lang="ts">
export type ReviewCommentStatus = 'comment' | 'changes_requested' | 'approved' | 'resolved';

export interface ReviewCommentItem {
    id: string;
    fieldPath: string;
    authorName: string | null;
    status: ReviewCommentStatus;
    body: string;
    createdAt: string;
    resolvedAt: string | null;
}

export interface FieldReviewBadgeProps {
    fieldPath: string;
    comments: ReviewCommentItem[];
    canReview?: boolean;
    locked?: boolean;
}

type BadgeKind = 'locked' | ReviewCommentStatus | 'empty';

interface StatusMeta {
    label: string;
    badgeClass: string;
    iconClass: string;
}

const COMMENT_STATUS_META: Record<ReviewCommentStatus, StatusMeta> = {
    comment: {
        label: 'Comment',
        badgeClass: 'border-fb-border bg-fb-surface-muted text-fb-foreground',
        iconClass: 'text-fb-muted',
    },
    changes_requested: {
        label: 'Changes requested',
        badgeClass: 'border-fb-warning/50 bg-fb-warning/10 text-fb-foreground',
        iconClass: 'text-fb-warning',
    },
    approved: {
        label: 'Approved',
        badgeClass: 'border-fb-success/50 bg-fb-success/10 text-fb-foreground',
        iconClass: 'text-fb-success',
    },
    resolved: {
        label: 'Resolved',
        badgeClass: 'border-fb-primary/50 bg-fb-primary/10 text-fb-foreground',
        iconClass: 'text-fb-primary',
    },
};

const LOCKED_META: StatusMeta = {
    label: 'Approved — locked',
    badgeClass: 'border-fb-success/50 bg-fb-success/10 text-fb-foreground',
    iconClass: 'text-fb-success',
};

const EMPTY_META: StatusMeta = {
    label: 'Review',
    badgeClass: 'border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted',
    iconClass: 'text-fb-muted',
};

interface FormattedTime {
    text: string;
    datetime: string | undefined;
}

function formatTimestamp(raw: string | null): FormattedTime | null {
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
    try {
        const formatted = new Intl.DateTimeFormat(undefined, {
            dateStyle: 'short',
            timeStyle: 'short',
        }).format(parsed);
        return { text: formatted, datetime: trimmed };
    } catch {
        return { text: trimmed, datetime: trimmed };
    }
}

function parseComparableTime(raw: string): number {
    const ms = Date.parse(raw);
    return Number.isNaN(ms) ? 0 : ms;
}
</script>

<script setup lang="ts">
import {
    computed,
    onBeforeUnmount,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue';
import { cn } from '../../../engine/cn';

const props = withDefaults(defineProps<FieldReviewBadgeProps>(), {
    canReview: false,
    locked: false,
});

const emit = defineEmits<{
    'add-comment': [payload: { fieldPath: string; body: string; status: ReviewCommentStatus }];
    'update-status': [payload: { fieldPath: string; commentId: string | null; status: ReviewCommentStatus }];
}>();

const rootEl = useTemplateRef<HTMLElement>('rootEl');
const triggerEl = useTemplateRef<HTMLButtonElement>('triggerEl');
const popoverId = useId();
const headingId = useId();
const composerId = useId();

const isOpen = shallowRef(false);
const draftBody = shallowRef('');

const shouldRender = computed<boolean>(
    () => props.locked || props.comments.length > 0 || props.canReview,
);

const orderedComments = computed<ReviewCommentItem[]>(() =>
    props.comments
        .map((item, index) => ({ item, index, ms: parseComparableTime(item.createdAt) }))
        .sort((a, b) => (a.ms === b.ms ? a.index - b.index : a.ms - b.ms))
        .map((entry) => entry.item),
);

const displayComments = computed(() =>
    orderedComments.value.map((comment) => ({
        comment,
        authorLabel: comment.authorName?.trim() || 'Reviewer',
        createdTime: formatTimestamp(comment.createdAt),
        resolvedTime: formatTimestamp(comment.resolvedAt),
    })),
);

const latestStatusComment = computed<ReviewCommentItem | null>(() => {
    for (let i = orderedComments.value.length - 1; i >= 0; i -= 1) {
        const candidate = orderedComments.value[i];
        if (candidate && candidate.status !== 'comment') {
            return candidate;
        }
    }
    return null;
});

const unresolvedTargetComment = computed<ReviewCommentItem | null>(() => {
    for (let i = orderedComments.value.length - 1; i >= 0; i -= 1) {
        const candidate = orderedComments.value[i];
        if (
            candidate &&
            (candidate.status === 'changes_requested' || candidate.status === 'comment')
        ) {
            return candidate;
        }
    }
    return null;
});

const badgeKind = computed<BadgeKind>(() => {
    if (props.locked) {
        return 'locked';
    }
    if (latestStatusComment.value) {
        return latestStatusComment.value.status;
    }
    if (props.comments.length > 0) {
        return 'comment';
    }
    return 'empty';
});

const badgeMeta = computed<StatusMeta>(() => {
    if (badgeKind.value === 'locked') {
        return LOCKED_META;
    }
    if (badgeKind.value === 'empty') {
        return EMPTY_META;
    }
    return COMMENT_STATUS_META[badgeKind.value];
});

const badgeLabel = computed<string>(() => {
    if (badgeKind.value === 'comment') {
        const count = props.comments.length;
        return count === 1 ? '1 comment' : `${count} comments`;
    }
    return badgeMeta.value.label;
});

const canResolve = computed<boolean>(() => unresolvedTargetComment.value !== null);
const canSubmitComment = computed<boolean>(() => draftBody.value.trim().length > 0);

const triggerAriaLabel = computed<string>(() => {
    const count = props.comments.length;
    const countSuffix =
        count > 0 && badgeKind.value !== 'comment'
            ? ` (${count} ${count === 1 ? 'comment' : 'comments'})`
            : '';
    return `${badgeLabel.value}${countSuffix} for ${props.fieldPath}`;
});

function closePopover(restoreFocus = false): void {
    if (!isOpen.value) {
        return;
    }
    isOpen.value = false;
    if (restoreFocus) {
        triggerEl.value?.focus();
    }
}

function togglePopover(): void {
    isOpen.value = !isOpen.value;
}

function handleDocumentPointerDown(event: PointerEvent): void {
    const target = event.target as Node | null;
    if (target && rootEl.value?.contains(target)) {
        return;
    }
    closePopover(false);
}

function handleStatusAction(status: ReviewCommentStatus): void {
    if (!props.canReview || props.locked) {
        return;
    }
    if (status === 'resolved' && !unresolvedTargetComment.value) {
        return;
    }
    const commentId =
        status === 'resolved' ? (unresolvedTargetComment.value?.id ?? null) : null;
    emit('update-status', {
        fieldPath: props.fieldPath,
        commentId,
        status,
    });
}

function handleSubmitComment(): void {
    if (!props.canReview || props.locked) {
        return;
    }
    const body = draftBody.value.trim();
    if (body.length === 0) {
        return;
    }
    emit('add-comment', {
        fieldPath: props.fieldPath,
        body,
        status: 'comment',
    });
    draftBody.value = '';
}

watch(
    () => props.locked,
    (locked) => {
        if (locked) {
            draftBody.value = '';
        }
    },
);

watch(isOpen, (open, _prev, onCleanup) => {
    if (!open || typeof document === 'undefined') {
        return;
    }
    document.addEventListener('pointerdown', handleDocumentPointerDown);
    onCleanup(() => {
        document.removeEventListener('pointerdown', handleDocumentPointerDown);
    });
});

onBeforeUnmount(() => {
    if (typeof document !== 'undefined') {
        document.removeEventListener('pointerdown', handleDocumentPointerDown);
    }
});
</script>

<template>
    <div
        v-if="shouldRender"
        ref="rootEl"
        data-slot="field-review-badge"
        :data-review-state="badgeKind"
        :data-locked="props.locked ? 'true' : undefined"
        class="relative inline-flex"
        @keydown.escape.stop="closePopover(true)"
    >
        <button
            ref="triggerEl"
            type="button"
            data-slot="field-review-trigger"
            :aria-expanded="isOpen ? 'true' : 'false'"
            :aria-controls="popoverId"
            :aria-label="triggerAriaLabel"
            :class="
                cn(
                    'fb-touch-target inline-flex cursor-pointer items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                    badgeMeta.badgeClass,
                )
            "
            @click="togglePopover"
        >
            <svg
                v-if="badgeKind === 'locked'"
                :class="cn('size-3.5 shrink-0', badgeMeta.iconClass)"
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
            <svg
                v-else-if="badgeKind === 'changes_requested'"
                :class="cn('size-3.5 shrink-0', badgeMeta.iconClass)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
            >
                <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
                <path d="M12 9v4" />
                <path d="M12 17h.01" />
            </svg>
            <svg
                v-else-if="badgeKind === 'approved'"
                :class="cn('size-3.5 shrink-0', badgeMeta.iconClass)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9" />
                <path d="m8.5 12 2.5 2.5 4.5-5" />
            </svg>
            <svg
                v-else-if="badgeKind === 'resolved'"
                :class="cn('size-3.5 shrink-0', badgeMeta.iconClass)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
            >
                <path d="M20 6 9 17l-5-5" />
            </svg>
            <svg
                v-else
                :class="cn('size-3.5 shrink-0', badgeMeta.iconClass)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
            >
                <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
            </svg>
            <span>{{ badgeLabel }}</span>
        </button>

        <div
            v-if="isOpen"
            :id="popoverId"
            data-slot="field-review-popover"
            role="region"
            :aria-labelledby="headingId"
            class="absolute start-0 top-full z-40 mt-1.5 w-80 max-w-[calc(100vw-2rem)] space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-3 text-start text-fb-foreground shadow-lg"
        >
            <div class="flex items-center justify-between gap-2 border-b border-fb-border-subtle pb-2">
                <p :id="headingId" class="truncate text-xs font-semibold text-fb-foreground">
                    Review: {{ props.fieldPath }}
                </p>
                <button
                    type="button"
                    data-review-close
                    aria-label="Close review panel"
                    class="fb-touch-target inline-flex cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] text-fb-muted hover:bg-fb-surface-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @click="closePopover(true)"
                >
                    <svg
                        class="size-4"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true"
                    >
                        <path d="M18 6 6 18" />
                        <path d="m6 6 12 12" />
                    </svg>
                </button>
            </div>

            <div
                v-if="props.locked"
                data-review-locked-banner
                class="flex items-center gap-1.5 rounded-[var(--radius-fb-input)] border border-fb-success/50 bg-fb-success/10 px-2.5 py-2 text-xs font-medium text-fb-foreground"
            >
                <svg
                    class="size-3.5 shrink-0 text-fb-success"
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
                <span>Approved — locked</span>
            </div>

            <ul
                v-if="displayComments.length > 0"
                class="max-h-60 space-y-2 overflow-y-auto"
                aria-label="Review comments"
            >
                <li
                    v-for="entry in displayComments"
                    :key="entry.comment.id"
                    :data-review-comment="entry.comment.id"
                    class="space-y-1.5 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/40 p-2.5 text-xs"
                >
                    <div class="flex flex-wrap items-center justify-between gap-1.5">
                        <span class="font-semibold text-fb-foreground">
                            {{ entry.authorLabel }}
                        </span>
                        <span
                            :class="
                                cn(
                                    'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium',
                                    COMMENT_STATUS_META[entry.comment.status].badgeClass,
                                )
                            "
                        >
                            <svg
                                v-if="entry.comment.status === 'changes_requested'"
                                :class="cn('size-3 shrink-0', COMMENT_STATUS_META.changes_requested.iconClass)"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >
                                <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
                                <path d="M12 9v4" />
                                <path d="M12 17h.01" />
                            </svg>
                            <svg
                                v-else-if="entry.comment.status === 'approved'"
                                :class="cn('size-3 shrink-0', COMMENT_STATUS_META.approved.iconClass)"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >
                                <circle cx="12" cy="12" r="9" />
                                <path d="m8.5 12 2.5 2.5 4.5-5" />
                            </svg>
                            <svg
                                v-else-if="entry.comment.status === 'resolved'"
                                :class="cn('size-3 shrink-0', COMMENT_STATUS_META.resolved.iconClass)"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >
                                <path d="M20 6 9 17l-5-5" />
                            </svg>
                            <svg
                                v-else
                                :class="cn('size-3 shrink-0', COMMENT_STATUS_META.comment.iconClass)"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >
                                <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                            </svg>
                            <span>{{ COMMENT_STATUS_META[entry.comment.status].label }}</span>
                        </span>
                    </div>

                    <p class="whitespace-pre-wrap break-words text-sm text-fb-foreground">
                        {{ entry.comment.body }}
                    </p>

                    <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] text-fb-muted">
                        <template v-if="entry.createdTime">
                            <time
                                v-if="entry.createdTime.datetime"
                                :datetime="entry.createdTime.datetime"
                            >
                                {{ entry.createdTime.text }}
                            </time>
                            <span v-else>{{ entry.createdTime.text }}</span>
                        </template>
                        <template v-if="entry.resolvedTime">
                            <span>
                                Resolved
                                <time
                                    v-if="entry.resolvedTime.datetime"
                                    :datetime="entry.resolvedTime.datetime"
                                >
                                    {{ entry.resolvedTime.text }}
                                </time>
                                <span v-else>{{ entry.resolvedTime.text }}</span>
                            </span>
                        </template>
                    </div>
                </li>
            </ul>

            <p v-else class="text-xs text-fb-muted">
                No review comments yet.
            </p>

            <div
                v-if="props.canReview && !props.locked"
                class="space-y-3 border-t border-fb-border-subtle pt-3"
            >
                <div
                    role="group"
                    aria-label="Review actions"
                    class="flex flex-wrap items-center gap-1.5"
                >
                    <button
                        type="button"
                        data-review-action="approve"
                        class="fb-touch-target inline-flex cursor-pointer items-center gap-1 rounded-[var(--radius-fb-input)] border border-fb-success/50 bg-fb-success/10 px-2.5 py-1 text-xs font-medium text-fb-foreground hover:bg-fb-success/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="handleStatusAction('approved')"
                    >
                        <svg
                            class="size-3.5 shrink-0 text-fb-success"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <circle cx="12" cy="12" r="9" />
                            <path d="m8.5 12 2.5 2.5 4.5-5" />
                        </svg>
                        <span>Approve</span>
                    </button>

                    <button
                        type="button"
                        data-review-action="request-changes"
                        class="fb-touch-target inline-flex cursor-pointer items-center gap-1 rounded-[var(--radius-fb-input)] border border-fb-warning/50 bg-fb-warning/10 px-2.5 py-1 text-xs font-medium text-fb-foreground hover:bg-fb-warning/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="handleStatusAction('changes_requested')"
                    >
                        <svg
                            class="size-3.5 shrink-0 text-fb-warning"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
                            <path d="M12 9v4" />
                            <path d="M12 17h.01" />
                        </svg>
                        <span>Request changes</span>
                    </button>

                    <button
                        type="button"
                        data-review-action="resolve"
                        :disabled="!canResolve"
                        class="fb-touch-target inline-flex cursor-pointer items-center gap-1 rounded-[var(--radius-fb-input)] border border-fb-primary/50 bg-fb-primary/10 px-2.5 py-1 text-xs font-medium text-fb-foreground hover:bg-fb-primary/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50"
                        @click="handleStatusAction('resolved')"
                    >
                        <svg
                            class="size-3.5 shrink-0 text-fb-primary"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >
                            <path d="M20 6 9 17l-5-5" />
                        </svg>
                        <span>Resolve</span>
                    </button>
                </div>

                <form class="space-y-2" @submit.prevent="handleSubmitComment">
                    <label :for="composerId" class="block text-xs font-medium text-fb-foreground">
                        Add a review comment
                    </label>
                    <textarea
                        :id="composerId"
                        v-model="draftBody"
                        rows="2"
                        data-review-composer
                        placeholder="Write a review comment..."
                        class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1.5 text-sm text-fb-foreground placeholder:text-fb-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    />
                    <div class="flex justify-end">
                        <button
                            type="submit"
                            data-review-submit
                            :disabled="!canSubmitComment"
                            class="fb-touch-target inline-flex cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] bg-fb-primary px-3 py-1 text-xs font-medium text-fb-primary-foreground hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            Post comment
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
