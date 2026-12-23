<script setup lang="ts">
import { shallowRef } from 'vue';
import { useSubmissionTransitions } from '../../composables/useSubmissionTransitions';
import { cn } from '../../engine/cn';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type {
    SubmissionDetail,
    TransitionFieldComment,
    TransitionOption,
    TransitionVariant,
} from '../../types/submissions';
import FormTransitionDialog from './FormTransitionDialog.vue';

const props = withDefaults(
    defineProps<{
        detail: SubmissionDetail;
        transitions: TransitionOption[];
        formKey?: string;
        endpoint?: string;
        availableFields?: Array<{ path: string; label: string }>;
    }>(),
    {
        formKey: undefined,
        endpoint: undefined,
        availableFields: () => [],
    },
);

const emit = defineEmits<{
    transitioned: [payload: { transition: string; status?: string; lockVersion?: number }];
    reload: [];
}>();

const state = useSubmissionTransitions(
    () => props.detail,
    () => props.transitions,
    {
        formKey: props.formKey,
        endpoint: props.endpoint,
        onSuccess: (result) => {
            dialogOpen.value = false;
            pendingOption.value = null;
            emit('transitioned', result);
        },
    },
);

const dialogOpen = shallowRef(false);
const pendingOption = shallowRef<TransitionOption | null>(null);

function buttonClass(variant: TransitionVariant): string {
    const mapped = variant === 'danger' ? 'destructive' : variant;
    return cn(
        'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3.5 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:opacity-50',
        ACTION_VARIANT_CLASSES[mapped],
    );
}

function handleClick(option: TransitionOption): void {
    state.clearError();
    if (option.requiresComment || option.allowsFieldComments || option.confirm) {
        pendingOption.value = option;
        dialogOpen.value = true;
        return;
    }
    void state.apply(option.name);
}

function handleConfirm(payload: { comment: string; fieldComments: TransitionFieldComment[] }): void {
    if (!pendingOption.value) {
        return;
    }
    void state.apply(pendingOption.value.name, payload);
}
</script>

<template>
    <div v-if="props.transitions.length > 0" data-slot="submission-transitions" class="space-y-3">
        <div class="flex flex-wrap items-center gap-2">
            <button
                v-for="option in props.transitions"
                :key="option.name"
                type="button"
                :data-transition="option.name"
                :disabled="state.processing.value"
                :class="buttonClass(option.variant)"
                @click="handleClick(option)"
            >
                {{
                    state.processing.value && state.activeTransition.value === option.name
                        ? 'Working…'
                        : option.label
                }}
            </button>
        </div>

        <div
            v-if="state.error.value"
            role="alert"
            class="flex flex-wrap items-center justify-between gap-2 rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3.5 py-2.5 text-sm text-fb-danger"
        >
            <span>{{ state.error.value }}</span>
            <button
                v-if="state.conflict.value"
                type="button"
                class="rounded-[var(--radius-fb-input)] border border-fb-danger bg-fb-surface px-3 py-1 text-xs font-medium text-fb-danger fb-touch-target hover:bg-fb-danger/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-danger"
                @click="emit('reload')"
            >
                Reload
            </button>
        </div>

        <FormTransitionDialog
            v-model:open="dialogOpen"
            :transition="pendingOption"
            :processing="state.processing.value"
            :error="state.error.value"
            :available-fields="props.availableFields"
            @confirm="handleConfirm"
        />
    </div>
</template>
