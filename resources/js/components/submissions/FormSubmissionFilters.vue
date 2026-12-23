<script setup lang="ts">
import { shallowRef, useId, watch } from 'vue';
import type { InboxFilterState } from '../../composables/useSubmissionInbox';
import type { FormSchema } from '../../types/schema';
import FormRenderer from '../core/FormRenderer.vue';

const props = withDefaults(
    defineProps<{
        filters: InboxFilterState;
        filterSchema?: FormSchema;
        disabled?: boolean;
    }>(),
    {
        filterSchema: undefined,
        disabled: false,
    },
);

const emit = defineEmits<{
    search: [query: string];
    'date-range': [from: string, to: string];
    overdue: [overdue: boolean];
    assigned: [assigned: 'me' | ''];
    reset: [];
}>();

const idBase = useId();
const searchId = `${idBase}-q`;
const fromId = `${idBase}-from`;
const toId = `${idBase}-to`;
const overdueId = `${idBase}-overdue`;
const assignedId = `${idBase}-assigned`;

const localSearch = shallowRef(props.filters.q);
const localFrom = shallowRef(props.filters.from);
const localTo = shallowRef(props.filters.to);

watch(
    () => props.filters,
    (next) => {
        localSearch.value = next.q;
        localFrom.value = next.from;
        localTo.value = next.to;
    },
    { deep: true },
);

function handleApply(): void {
    if (localSearch.value !== props.filters.q) {
        emit('search', localSearch.value);
    }
    if (localFrom.value !== props.filters.from || localTo.value !== props.filters.to) {
        emit('date-range', localFrom.value, localTo.value);
    }
}

function handleReset(): void {
    localSearch.value = '';
    localFrom.value = '';
    localTo.value = '';
    emit('reset');
}

function handleOverdueToggle(event: Event): void {
    const target = event.target;
    if (target instanceof HTMLInputElement) {
        emit('overdue', target.checked);
    }
}

function handleAssignedToggle(event: Event): void {
    const target = event.target;
    if (target instanceof HTMLInputElement) {
        emit('assigned', target.checked ? 'me' : '');
    }
}
</script>

<template>
    <div
        data-slot="submission-filters"
        class="space-y-4 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4"
    >
        <form
            class="flex flex-wrap items-end gap-3"
            role="search"
            aria-label="Filter submissions"
            @submit.prevent="handleApply"
        >
            <div class="min-w-[14rem] flex-1 space-y-1">
                <label :for="searchId" class="block text-xs font-medium text-fb-foreground">
                    Search
                </label>
                <input
                    :id="searchId"
                    v-model="localSearch"
                    type="search"
                    placeholder="Reference or keyword"
                    :disabled="props.disabled"
                    class="w-full rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:opacity-50"
                />
            </div>

            <div class="space-y-1">
                <label :for="fromId" class="block text-xs font-medium text-fb-foreground">
                    From date
                </label>
                <input
                    :id="fromId"
                    v-model="localFrom"
                    type="date"
                    :disabled="props.disabled"
                    class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:opacity-50"
                />
            </div>

            <div class="space-y-1">
                <label :for="toId" class="block text-xs font-medium text-fb-foreground">
                    To date
                </label>
                <input
                    :id="toId"
                    v-model="localTo"
                    type="date"
                    :disabled="props.disabled"
                    class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-2 text-sm text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:opacity-50"
                />
            </div>

            <div class="flex items-center gap-4 pb-1">
                <label :for="overdueId" class="inline-flex items-center gap-2 text-sm text-fb-foreground fb-touch-target">
                    <input
                        :id="overdueId"
                        type="checkbox"
                        :checked="props.filters.overdue"
                        :disabled="props.disabled"
                        class="size-4 rounded-[4px] border border-fb-border text-fb-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @change="handleOverdueToggle"
                    />
                    <span>Overdue only</span>
                </label>

                <label :for="assignedId" class="inline-flex items-center gap-2 text-sm text-fb-foreground fb-touch-target">
                    <input
                        :id="assignedId"
                        type="checkbox"
                        :checked="props.filters.assigned === 'me'"
                        :disabled="props.disabled"
                        class="size-4 rounded-[4px] border border-fb-border text-fb-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @change="handleAssignedToggle"
                    />
                    <span>Assigned to me</span>
                </label>
            </div>

            <div class="flex items-center gap-2">
                <button
                    type="submit"
                    :disabled="props.disabled"
                    class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] bg-fb-primary px-3.5 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target motion-safe:transition-opacity hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2 disabled:opacity-50"
                >
                    Apply
                </button>
                <button
                    type="button"
                    :disabled="props.disabled"
                    class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3.5 py-2 text-sm font-medium text-fb-foreground fb-touch-target motion-safe:transition-colors hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2 disabled:opacity-50"
                    @click="handleReset"
                >
                    Reset
                </button>
            </div>
        </form>

        <div v-if="props.filterSchema" class="border-t border-fb-border-subtle pt-4">
            <FormRenderer :schema="props.filterSchema">
                <template v-for="(_, slotName) in $slots" #[slotName]="slotProps">
                    <slot :name="slotName" v-bind="slotProps ?? {}" />
                </template>
            </FormRenderer>
        </div>
    </div>
</template>
