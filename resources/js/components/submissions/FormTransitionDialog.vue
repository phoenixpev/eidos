<script setup lang="ts">
import {
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
} from 'reka-ui';
import { ref, shallowRef, useId, useTemplateRef, watch } from 'vue';
import type { TransitionFieldComment, TransitionOption } from '../../types/submissions';

const props = withDefaults(
    defineProps<{
        open: boolean;
        transition: TransitionOption | null;
        processing?: boolean;
        error?: string | null;
        availableFields?: Array<{ path: string; label: string }>;
    }>(),
    {
        processing: false,
        error: null,
        availableFields: () => [],
    },
);

const emit = defineEmits<{
    'update:open': [value: boolean];
    confirm: [payload: { comment: string; fieldComments: TransitionFieldComment[] }];
}>();

const idBase = useId();
const commentId = `${idBase}-comment`;
const commentErrorId = `${idBase}-comment-error`;
const textareaRef = useTemplateRef<HTMLTextAreaElement>('commentInput');

const comment = shallowRef('');
const localError = shallowRef<string | null>(null);
const fieldComments = ref<TransitionFieldComment[]>([]);
let lastTriggerEl: HTMLElement | null = null;

watch(
    () => props.open,
    (nextOpen, prevOpen) => {
        if (nextOpen && !prevOpen) {
            if (typeof document !== 'undefined' && document.activeElement instanceof HTMLElement) {
                lastTriggerEl = document.activeElement;
            }
            comment.value = '';
            localError.value = null;
            fieldComments.value = [];
        }
    },
);

function handleCloseAutoFocus(event: Event): void {
    if (lastTriggerEl && lastTriggerEl.isConnected) {
        event.preventDefault();
        lastTriggerEl.focus();
    }
    lastTriggerEl = null;
}

function addFieldComment(): void {
    const firstPath = props.availableFields[0]?.path ?? '';
    fieldComments.value = [
        ...fieldComments.value,
        { path: firstPath, body: '', flag: 'changes_requested' },
    ];
}

function removeFieldComment(index: number): void {
    fieldComments.value = fieldComments.value.filter((_, idx) => idx !== index);
}

function handleSubmit(): void {
    const transition = props.transition;
    if (!transition || props.processing) {
        return;
    }
    const trimmed = comment.value.trim();
    if (transition.requiresComment && trimmed.length === 0) {
        localError.value = 'A comment is required for this transition.';
        textareaRef.value?.focus();
        return;
    }
    localError.value = null;
    const validFieldComments = fieldComments.value.filter(
        (entry) => entry.path.trim().length > 0 && entry.body.trim().length > 0,
    );
    emit('confirm', { comment: trimmed, fieldComments: validFieldComments });
}
</script>

<template>
    <DialogRoot :open="props.open" @update:open="emit('update:open', $event)">
        <DialogPortal>
            <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
            <DialogContent
                data-slot="transition-dialog"
                class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-lg -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                @close-auto-focus="handleCloseAutoFocus"
            >
                <DialogTitle class="text-base font-semibold text-fb-foreground">
                    {{ props.transition?.confirm?.title ?? props.transition?.label ?? 'Confirm transition' }}
                </DialogTitle>
                <DialogDescription v-if="props.transition?.confirm?.description" class="mt-1 text-sm text-fb-muted">
                    {{ props.transition.confirm.description }}
                </DialogDescription>

                <form class="mt-4 space-y-4" novalidate @submit.prevent="handleSubmit">
                    <div
                        v-if="localError || props.error"
                        :id="commentErrorId"
                        role="alert"
                        class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-sm text-fb-danger"
                    >
                        {{ localError || props.error }}
                    </div>

                    <div class="space-y-1.5">
                        <label :for="commentId" class="block text-sm font-medium text-fb-foreground">
                            Comment
                            <span v-if="props.transition?.requiresComment" class="text-fb-danger"> (required)</span>
                        </label>
                        <textarea
                            :id="commentId"
                            ref="commentInput"
                            v-model="comment"
                            rows="4"
                            :aria-required="props.transition?.requiresComment ? 'true' : undefined"
                            :aria-invalid="localError ? 'true' : undefined"
                            :aria-describedby="localError || props.error ? commentErrorId : undefined"
                            class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        />
                    </div>

                    <div v-if="props.transition?.allowsFieldComments && props.availableFields.length > 0" class="space-y-2">
                        <div class="flex items-center justify-between">
                            <span class="text-sm font-medium text-fb-foreground">Field comments</span>
                            <button
                                type="button"
                                class="rounded-[var(--radius-fb-input)] border border-fb-border px-2.5 py-1 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                                @click="addFieldComment"
                            >
                                Add field note
                            </button>
                        </div>

                        <div
                            v-for="(item, index) in fieldComments"
                            :key="`fc-${index}`"
                            class="space-y-2 rounded-[var(--radius-fb-input)] border border-fb-border-subtle p-3"
                        >
                            <div class="flex gap-2">
                                <select
                                    v-model="item.path"
                                    :aria-label="`Field for comment ${index + 1}`"
                                    class="min-w-0 flex-1 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1.5 text-xs"
                                >
                                    <option
                                        v-for="field in props.availableFields"
                                        :key="field.path"
                                        :value="field.path"
                                    >
                                        {{ field.label }}
                                    </option>
                                </select>
                                <select
                                    v-model="item.flag"
                                    :aria-label="`Flag type for comment ${index + 1}`"
                                    class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1.5 text-xs"
                                >
                                    <option value="changes_requested">Changes requested</option>
                                    <option value="comment">Comment</option>
                                </select>
                                <button
                                    type="button"
                                    :aria-label="`Remove field comment ${index + 1}`"
                                    class="rounded-[var(--radius-fb-input)] border border-fb-border px-2 py-1 text-xs text-fb-danger fb-touch-target hover:bg-fb-danger/10"
                                    @click="removeFieldComment(index)"
                                >
                                    Remove
                                </button>
                            </div>
                            <textarea
                                v-model="item.body"
                                rows="2"
                                :aria-label="`Comment text for ${item.path}`"
                                placeholder="Describe what needs attention"
                                class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1.5 text-xs"
                            />
                        </div>
                    </div>

                    <div class="flex flex-wrap justify-end gap-2 pt-2">
                        <DialogClose as-child>
                            <button
                                type="button"
                                class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-4 py-2 text-sm font-medium text-fb-foreground fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            >
                                Cancel
                            </button>
                        </DialogClose>
                        <button
                            type="submit"
                            :disabled="props.processing"
                            class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] bg-fb-primary px-4 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:opacity-50"
                        >
                            {{ props.processing ? 'Applying…' : (props.transition?.confirm?.confirmLabel ?? props.transition?.label ?? 'Confirm') }}
                        </button>
                    </div>
                </form>
            </DialogContent>
        </DialogPortal>
    </DialogRoot>
</template>
