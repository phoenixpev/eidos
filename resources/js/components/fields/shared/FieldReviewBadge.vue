<script lang="ts">
import type { InjectionKey } from 'vue';
import type { ReviewCommentItem, ReviewCommentStatus } from '../../../types';

export type { ReviewCommentItem, ReviewCommentStatus };

export interface FieldReviewBadgeProps {
    fieldPath: string;
    fieldLabel?: string;
    comments: ReviewCommentItem[];
    canReview?: boolean;
    locked?: boolean;
    submitComment?: (payload: {
        fieldPath: string;
        body: string;
        status: ReviewCommentStatus;
    }) => Promise<boolean>;
    updateStatus?: (payload: {
        fieldPath: string;
        commentId: string | null;
        status: ReviewCommentStatus;
        body?: string;
    }) => Promise<boolean>;
}

type BadgeKind = 'locked' | ReviewCommentStatus | 'empty';

interface StatusMeta {
    label: string;
    badgeClass: string;
    iconClass: string;
}

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const ALLOWED_STATUS_TRANSITIONS: Record<ReviewCommentStatus, readonly ReviewCommentStatus[]> = {
    comment: ['resolved'],
    changes_requested: ['resolved', 'approved'],
    approved: ['changes_requested', 'resolved'],
    resolved: ['changes_requested', 'approved'],
};

const DEFAULT_STATUS_BODIES: Record<ReviewCommentStatus, string> = {
    comment: 'Review comment',
    approved: 'Approved',
    changes_requested: 'Changes requested',
    resolved: 'Resolved',
};

const STATUS_ANNOUNCEMENTS: Record<ReviewCommentStatus, string> = {
    comment: 'Comment posted',
    approved: 'Field approved',
    changes_requested: 'Changes requested',
    resolved: 'Review comment resolved',
};

const COMMENT_STATUS_META: Record<ReviewCommentStatus, StatusMeta> = {
    comment: {
        label: 'Comment',
        badgeClass: 'border-fb-border bg-fb-surface-muted text-fb-foreground',
        iconClass: 'text-fb-muted',
    },
    changes_requested: {
        label: 'Changes requested',
        badgeClass: 'border-fb-warning/80 bg-fb-warning/10 text-fb-foreground',
        iconClass: 'text-fb-warning',
    },
    approved: {
        label: 'Approved',
        badgeClass: 'border-fb-success/80 bg-fb-success/10 text-fb-foreground',
        iconClass: 'text-fb-success',
    },
    resolved: {
        label: 'Resolved',
        badgeClass: 'border-fb-primary/80 bg-fb-primary/10 text-fb-foreground',
        iconClass: 'text-fb-primary',
    },
};

const LOCKED_META: StatusMeta = {
    label: 'Approved — locked',
    badgeClass: 'border-fb-success/80 bg-fb-success/10 text-fb-foreground',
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

const REVIEW_TIMESTAMP_FORMATTER = (() => {
    try {
        return new Intl.DateTimeFormat(undefined, {
            dateStyle: 'short',
            timeStyle: 'short',
        });
    } catch {
        return null;
    }
})();

function formatTimestamp(raw: string | null, useLocaleFormat: boolean): FormattedTime | null {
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
    if (!useLocaleFormat || !REVIEW_TIMESTAMP_FORMATTER) {
        return { text: trimmed, datetime: trimmed };
    }
    try {
        return { text: REVIEW_TIMESTAMP_FORMATTER.format(parsed), datetime: trimmed };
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
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import {
    computed,
    inject,
    nextTick,
    onBeforeUnmount,
    onMounted,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue';
import { cn } from '../../../engine/cn';

const props = withDefaults(defineProps<FieldReviewBadgeProps>(), {
    fieldLabel: undefined,
    canReview: false,
    locked: false,
    submitComment: undefined,
    updateStatus: undefined,
});

const emit = defineEmits<{
    'add-comment': [payload: { fieldPath: string; body: string; status: ReviewCommentStatus }];
    'update-status': [
        payload: {
            fieldPath: string;
            commentId: string | null;
            status: ReviewCommentStatus;
            body?: string;
        },
    ];
}>();

const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);
const popoverContentStyle = computed(() => ({
    zIndex: 48 + Math.max(0, modalDepth - 1) * 10,
}));

const triggerEl = useTemplateRef<HTMLButtonElement>('triggerEl');
const closeBtnEl = useTemplateRef<HTMLButtonElement>('closeBtnEl');
const composerEl = useTemplateRef<HTMLTextAreaElement>('composerEl');
const popoverId = useId();
const headingId = useId();
const composerId = useId();

const isMounted = shallowRef(false);
const isOpen = shallowRef(false);
const draftBody = shallowRef('');
const isPending = shallowRef(false);
const errorMessage = shallowRef<string | null>(null);
const liveAnnouncement = shallowRef('');
let isUnmounted = false;

onMounted(() => {
    isMounted.value = true;
});

onBeforeUnmount(() => {
    isUnmounted = true;
});

const displayFieldName = computed<string>(
    () => props.fieldLabel?.trim() || props.fieldPath,
);

const shouldRender = computed<boolean>(
    () => props.locked || props.comments.length > 0 || props.canReview,
);

const orderedComments = computed<ReviewCommentItem[]>(() =>
    props.comments
        .map((item, index) => ({ item, index, ms: parseComparableTime(item.createdAt) }))
        .sort((a, b) => (a.ms === b.ms ? a.index - b.index : a.ms - b.ms))
        .map((entry) => entry.item),
);

const displayComments = computed(() => {
    if (!isOpen.value) {
        return [];
    }
    return orderedComments.value.map((comment) => ({
        comment,
        authorLabel: comment.authorName?.trim() || 'Reviewer',
        createdTime: formatTimestamp(comment.createdAt, isMounted.value),
        resolvedTime: formatTimestamp(comment.resolvedAt, isMounted.value),
    }));
});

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
    let latestPlainComment: ReviewCommentItem | null = null;
    for (let i = orderedComments.value.length - 1; i >= 0; i -= 1) {
        const candidate = orderedComments.value[i];
        if (!candidate) {
            continue;
        }
        if (candidate.status === 'changes_requested') {
            return candidate;
        }
        if (candidate.status === 'approved' || candidate.status === 'resolved') {
            return latestPlainComment;
        }
        if (latestPlainComment === null) {
            latestPlainComment = candidate;
        }
    }
    return latestPlainComment;
});

function findTransitionableComment(targetStatus: ReviewCommentStatus): ReviewCommentItem | null {
    if (targetStatus === 'resolved') {
        return unresolvedTargetComment.value;
    }
    if (targetStatus === 'comment') {
        return null;
    }
    const latestDecision = latestStatusComment.value;
    if (
        latestDecision &&
        ALLOWED_STATUS_TRANSITIONS[latestDecision.status].includes(targetStatus)
    ) {
        return latestDecision;
    }
    return null;
}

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
const canSubmitComment = computed<boolean>(
    () => !isPending.value && draftBody.value.trim().length > 0,
);

const triggerAriaLabel = computed<string>(() => {
    const count = props.comments.length;
    const countSuffix =
        count > 0 && badgeKind.value !== 'comment'
            ? ` (${count} ${count === 1 ? 'comment' : 'comments'})`
            : '';
    return `${badgeLabel.value}${countSuffix} for ${displayFieldName.value}`;
});

function announce(message: string): void {
    if (isUnmounted) {
        return;
    }
    if (liveAnnouncement.value === message) {
        liveAnnouncement.value = '';
        void nextTick(() => {
            if (!isUnmounted) {
                liveAnnouncement.value = message;
            }
        });
        return;
    }
    liveAnnouncement.value = message;
}

function restoreFocus(target: 'composer' | 'safe-control' | 'trigger'): void {
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        if (target === 'composer') {
            if (isOpen.value && !props.locked && composerEl.value) {
                composerEl.value.focus();
                return;
            }
            if (isOpen.value && closeBtnEl.value) {
                closeBtnEl.value.focus();
                return;
            }
            triggerEl.value?.focus();
            return;
        }
        if (target === 'safe-control') {
            if (isOpen.value && closeBtnEl.value) {
                closeBtnEl.value.focus();
                return;
            }
            triggerEl.value?.focus();
            return;
        }
        triggerEl.value?.focus();
    });
}

function closePopover(restoreTriggerFocus = false): void {
    if (!isOpen.value) {
        return;
    }
    isOpen.value = false;
    if (restoreTriggerFocus) {
        restoreFocus('trigger');
    }
}

function handleOpenChange(nextOpen: boolean): void {
    isOpen.value = nextOpen;
    if (nextOpen) {
        errorMessage.value = null;
    }
}

function handleRootKeydown(event: KeyboardEvent): void {
    if (event.key !== 'Escape' || !isOpen.value) {
        return;
    }
    event.preventDefault();
    event.stopPropagation();
    closePopover(true);
}

function handlePopoverEscape(event: KeyboardEvent): void {
    if (!isOpen.value) {
        return;
    }
    event.preventDefault();
    event.stopPropagation();
    closePopover(true);
}

function handleComposerKeydown(event: KeyboardEvent): void {
    if (!event.isComposing && (event.metaKey || event.ctrlKey) && event.key === 'Enter') {
        event.preventDefault();
        event.stopPropagation();
        void handleSubmitComment();
    }
}

async function handleStatusAction(status: ReviewCommentStatus): Promise<void> {
    if (!props.canReview || props.locked || isPending.value) {
        return;
    }
    if (status === 'resolved' && !unresolvedTargetComment.value) {
        return;
    }
    const targetComment = findTransitionableComment(status);
    const commentId = targetComment?.id ?? null;
    const trimmedDraft = draftBody.value.trim();
    const usedDraftBody = commentId === null && status !== 'comment' && trimmedDraft.length > 0;
    const payload =
        commentId === null
            ? {
                  fieldPath: props.fieldPath,
                  commentId,
                  status,
                  body: trimmedDraft || DEFAULT_STATUS_BODIES[status],
              }
            : {
                  fieldPath: props.fieldPath,
                  commentId,
                  status,
              };

    errorMessage.value = null;

    if (props.updateStatus) {
        isPending.value = true;
        try {
            const ok = await props.updateStatus(payload);
            if (isUnmounted) {
                return;
            }
            if (!ok) {
                errorMessage.value = 'Unable to update review status. Please try again.';
                return;
            }
            if (usedDraftBody) {
                draftBody.value = '';
            }
            announce(STATUS_ANNOUNCEMENTS[status]);
            restoreFocus('safe-control');
        } catch {
            if (!isUnmounted) {
                errorMessage.value = 'Unable to update review status. Please try again.';
            }
        } finally {
            if (!isUnmounted) {
                isPending.value = false;
            }
        }
        return;
    }

    emit('update-status', payload);
    if (usedDraftBody) {
        draftBody.value = '';
    }
    announce(STATUS_ANNOUNCEMENTS[status]);
    restoreFocus('safe-control');
}

async function handleSubmitComment(): Promise<void> {
    if (!props.canReview || props.locked || isPending.value) {
        return;
    }
    const body = draftBody.value.trim();
    if (body.length === 0) {
        return;
    }
    const payload = {
        fieldPath: props.fieldPath,
        body,
        status: 'comment' as const,
    };

    errorMessage.value = null;

    if (props.submitComment) {
        isPending.value = true;
        try {
            const ok = await props.submitComment(payload);
            if (isUnmounted) {
                return;
            }
            if (!ok) {
                errorMessage.value = 'Unable to post review comment. Please try again.';
                return;
            }
            draftBody.value = '';
            announce(STATUS_ANNOUNCEMENTS.comment);
            restoreFocus('composer');
        } catch {
            if (!isUnmounted) {
                errorMessage.value = 'Unable to post review comment. Please try again.';
            }
        } finally {
            if (!isUnmounted) {
                isPending.value = false;
            }
        }
        return;
    }

    emit('add-comment', payload);
    draftBody.value = '';
    announce(STATUS_ANNOUNCEMENTS.comment);
    restoreFocus('composer');
}

watch(
    () => props.locked,
    (locked) => {
        if (locked) {
            draftBody.value = '';
            errorMessage.value = null;
            if (isOpen.value) {
                restoreFocus('safe-control');
            }
        }
    },
);

watch(draftBody, () => {
    if (errorMessage.value !== null) {
        errorMessage.value = null;
    }
});
</script>

<template>
    <div
        v-if="shouldRender"
        data-slot="field-review-badge"
        :data-review-state="badgeKind"
        :data-locked="props.locked ? 'true' : undefined"
        class="relative inline-flex"
        @keydown="handleRootKeydown"
    >
        <span role="status" aria-live="polite" aria-atomic="true" class="sr-only">
            {{ liveAnnouncement }}
        </span>

        <PopoverRoot :open="isOpen" @update:open="handleOpenChange">
            <PopoverTrigger as-child>
                <button
                    ref="triggerEl"
                    type="button"
                    data-slot="field-review-trigger"
                    :aria-expanded="isOpen ? 'true' : 'false'"
                    :aria-controls="isOpen ? popoverId : undefined"
                    :aria-label="triggerAriaLabel"
                    :class="
                        cn(
                            'fb-touch-target inline-flex cursor-pointer items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                            badgeMeta.badgeClass,
                        )
                    "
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
            </PopoverTrigger>

            <PopoverPortal>
                <PopoverContent
                    :id="popoverId"
                    align="end"
                    :side-offset="6"
                    :collision-padding="12"
                    :style="popoverContentStyle"
                    data-slot="field-review-popover"
                    :aria-labelledby="headingId"
                    class="w-80 max-w-[calc(100vw-2rem)] space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-3 text-start text-fb-foreground shadow-lg focus:outline-none"
                    @escape-key-down="handlePopoverEscape"
                    @keydown.escape="handlePopoverEscape"
                >
                    <div class="flex items-center justify-between gap-2 border-b border-fb-border-subtle pb-2">
                        <p :id="headingId" class="truncate text-xs font-semibold text-fb-foreground">
                            Review: {{ displayFieldName }}
                        </p>
                        <button
                            ref="closeBtnEl"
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
                        class="flex items-center gap-1.5 rounded-[var(--radius-fb-input)] border border-fb-success/80 bg-fb-success/10 px-2.5 py-2 text-xs font-medium text-fb-foreground"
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
                        :aria-busy="isPending ? 'true' : undefined"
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
                                :disabled="isPending"
                                class="fb-touch-target inline-flex cursor-pointer items-center gap-1 rounded-[var(--radius-fb-input)] border border-fb-success/80 bg-fb-success/10 px-2.5 py-1 text-xs font-medium text-fb-foreground hover:bg-fb-success/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50"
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
                                :disabled="isPending"
                                class="fb-touch-target inline-flex cursor-pointer items-center gap-1 rounded-[var(--radius-fb-input)] border border-fb-warning/80 bg-fb-warning/10 px-2.5 py-1 text-xs font-medium text-fb-foreground hover:bg-fb-warning/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50"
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
                                :disabled="!canResolve || isPending"
                                class="fb-touch-target inline-flex cursor-pointer items-center gap-1 rounded-[var(--radius-fb-input)] border border-fb-primary/80 bg-fb-primary/10 px-2.5 py-1 text-xs font-medium text-fb-foreground hover:bg-fb-primary/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50"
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

                        <p
                            v-if="errorMessage"
                            role="alert"
                            data-review-error
                            class="rounded-[var(--radius-fb-input)] border border-fb-danger/80 bg-fb-danger/10 px-2.5 py-1.5 text-xs text-fb-danger"
                        >
                            {{ errorMessage }}
                        </p>

                        <div class="space-y-2">
                            <label :for="composerId" class="block text-xs font-medium text-fb-foreground">
                                Add a review comment
                            </label>
                            <textarea
                                :id="composerId"
                                ref="composerEl"
                                v-model="draftBody"
                                rows="2"
                                data-review-composer
                                placeholder="Write a review comment..."
                                class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1.5 text-sm text-fb-foreground placeholder:text-fb-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                @keydown="handleComposerKeydown"
                            />
                            <div class="flex justify-end">
                                <button
                                    type="button"
                                    data-review-submit
                                    :disabled="!canSubmitComment"
                                    class="fb-touch-target inline-flex cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] bg-fb-primary px-3 py-1 text-xs font-medium text-fb-primary-foreground hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50"
                                    @click="handleSubmitComment"
                                >
                                    Post comment
                                </button>
                            </div>
                        </div>
                    </div>
                </PopoverContent>
            </PopoverPortal>
        </PopoverRoot>
    </div>
</template>
