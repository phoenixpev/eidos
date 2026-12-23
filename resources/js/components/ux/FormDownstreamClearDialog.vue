<script setup lang="ts">
import {
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogOverlay,
    AlertDialogPortal,
    AlertDialogRoot,
    AlertDialogTitle,
} from 'reka-ui';
import {
    computed,
    getCurrentInstance,
    inject,
    useTemplateRef,
    type InjectionKey,
} from 'vue';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type { DownstreamImpact, DownstreamImpactItem } from '../../types/ux';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const {
    open,
    impact,
    message = null,
    title = 'Change your answer?',
    keepLabel = 'Keep my answer',
    continueLabel = 'Continue and clear answers',
    maxListed = 10,
    announcement = '',
    teleportTo = undefined,
} = defineProps<{
    open: boolean;
    impact: DownstreamImpact | null;
    message?: string | null;
    title?: string;
    keepLabel?: string;
    continueLabel?: string;
    maxListed?: number;
    announcement?: string;
    teleportTo?: string | HTMLElement;
}>();

const emit = defineEmits<{
    confirm: [];
    cancel: [];
}>();

const keepButtonRef = useTemplateRef<HTMLButtonElement>('keepButton');
const parentModalDepth = getCurrentInstance() ? inject(FORM_MODAL_DEPTH_KEY, 0) : 0;
const modalZIndexStyle = computed(() => ({ zIndex: 60 + parentModalDepth * 10 }));

const allItems = computed<DownstreamImpactItem[]>(() => impact?.items ?? []);
const visibleItems = computed<DownstreamImpactItem[]>(() =>
    allItems.value.slice(0, Math.max(1, maxListed)),
);
const hiddenCount = computed<number>(() =>
    Math.max(0, allItems.value.length - visibleItems.value.length),
);

const groupedVisible = computed<Array<{ step: string; items: DownstreamImpactItem[] }>>(() => {
    const groups = new Map<string, DownstreamImpactItem[]>();
    for (const item of visibleItems.value) {
        const key = item.step ?? 'Later questions';
        const bucket = groups.get(key) ?? [];
        bucket.push(item);
        groups.set(key, bucket);
    }
    return Array.from(groups.entries()).map(([step, items]) => ({ step, items }));
});

const bodyMessage = computed<string>(() => {
    if (message) {
        return message;
    }
    const count = allItems.value.length;
    return `Changing this will clear ${count} ${count === 1 ? 'answer' : 'answers'} in later steps.`;
});

function handleOpenAutoFocus(event: Event): void {
    // Move initial focus to the safe cancel action ("Keep my answer").
    event.preventDefault();
    keepButtonRef.value?.focus();
}

function handleOpenChange(nextOpen: boolean): void {
    if (!nextOpen) {
        emit('cancel');
    }
}

function handleEscapeKeyDown(event: KeyboardEvent): void {
    event.preventDefault();
    emit('cancel');
}
</script>

<template>
    <span role="status" aria-live="polite" aria-atomic="true" class="sr-only">
        {{ announcement }}
    </span>

    <AlertDialogRoot :open="open" @update:open="handleOpenChange">
        <AlertDialogPortal :to="teleportTo">
            <AlertDialogOverlay
                :style="modalZIndexStyle"
                class="fixed inset-0 bg-black/50 backdrop-blur-[1px] motion-safe:transition-opacity"
            />
            <AlertDialogContent
                data-slot="downstream-dialog"
                :data-state="open ? 'open' : 'closed'"
                :style="modalZIndexStyle"
                class="fixed start-1/2 top-1/2 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xl focus:outline-none sm:p-6 rtl:translate-x-1/2"
                @open-auto-focus="handleOpenAutoFocus"
                @escape-key-down="handleEscapeKeyDown"
            >
                <div class="space-y-3">
                    <AlertDialogTitle class="text-base font-semibold text-fb-foreground">
                        {{ title }}
                    </AlertDialogTitle>

                    <AlertDialogDescription class="text-sm text-fb-muted">
                        {{ bodyMessage }}
                    </AlertDialogDescription>

                    <p
                        v-if="impact?.serverDependent"
                        class="text-xs font-medium text-fb-muted"
                    >
                        Other answers may also be affected.
                    </p>

                    <details
                        v-if="groupedVisible.length > 0"
                        class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/40 p-3 text-sm"
                    >
                        <summary class="cursor-pointer font-medium text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring">
                            View affected questions ({{ allItems.length }})
                        </summary>
                        <div class="mt-2 space-y-2">
                            <div
                                v-for="group in groupedVisible"
                                :key="group.step"
                                class="space-y-1"
                            >
                                <p class="text-xs font-semibold text-fb-muted">
                                    {{ group.step }}
                                </p>
                                <ul class="list-disc space-y-0.5 ps-5 text-xs text-fb-foreground">
                                    <li v-for="item in group.items" :key="item.path">
                                        {{ item.label }}
                                    </li>
                                </ul>
                            </div>
                            <p v-if="hiddenCount > 0" class="text-xs text-fb-muted">
                                and {{ hiddenCount }} more
                            </p>
                        </div>
                    </details>
                </div>

                <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button
                        ref="keepButton"
                        type="button"
                        data-downstream-action="keep"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                        @click="emit('cancel')"
                    >
                        {{ keepLabel }}
                    </button>
                    <button
                        type="button"
                        data-downstream-action="confirm"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                ACTION_VARIANT_CLASSES.destructive,
                            )
                        "
                        @click="emit('confirm')"
                    >
                        {{ continueLabel }}
                    </button>
                </div>
            </AlertDialogContent>
        </AlertDialogPortal>
    </AlertDialogRoot>
</template>
