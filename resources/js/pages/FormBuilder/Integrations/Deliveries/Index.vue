<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref, shallowRef, useId } from 'vue';
import FormConnectionList from '../../../../components/integrations/FormConnectionList.vue';
import FormDeliveryDetail from '../../../../components/integrations/FormDeliveryDetail.vue';
import FormDeliveryTable from '../../../../components/integrations/FormDeliveryTable.vue';
import FormEndpointPanel from '../../../../components/integrations/FormEndpointPanel.vue';
import { useDeliveries, type DeliveryFilterState } from '../../../../composables/useDeliveries';
import type {
    AttemptRecord,
    ConnectionSummary,
    DeliveryDetail,
    DeliveryStatus,
    DeliverySummary,
} from '../../../../types/integrations';

const props = withDefaults(
    defineProps<{
        endpoint?: string;
        endpointsBase?: string;
        connections?: ConnectionSummary[];
        selectedEndpointId?: string | null;
        canReplay?: boolean;
        canManage?: boolean;
    }>(),
    {
        endpoint: undefined,
        endpointsBase: undefined,
        connections: () => [],
        selectedEndpointId: null,
        canReplay: false,
        canManage: false,
    },
);

const idBase = useId();
const filters = ref<DeliveryFilterState>({
    status: '',
    driver: '',
    form_key: '',
    page: 1,
});

const state = useDeliveries(filters, {
    endpoint: props.endpoint,
});

const selectedDetail = shallowRef<DeliveryDetail | null>(null);
const selectedAttempts = shallowRef<AttemptRecord[]>([]);
const acting = shallowRef(false);

async function handleSelect(row: DeliverySummary): Promise<void> {
    const detail = await state.loadDetail(row.id);
    if (detail) {
        selectedDetail.value = detail;
        selectedAttempts.value = [];
    }
}

async function handleReplay(id: string, mode: 'original' | 'latest'): Promise<void> {
    acting.value = true;
    try {
        await state.replay(id, mode);
    } finally {
        acting.value = false;
    }
}

async function handleCancel(id: string): Promise<void> {
    acting.value = true;
    try {
        await state.cancel(id);
    } finally {
        acting.value = false;
    }
}

function setStatus(event: Event): void {
    const value = (event.target as HTMLSelectElement).value as DeliveryStatus | '';
    filters.value = { ...filters.value, status: value, page: 1 };
}

function setPage(page: number): void {
    filters.value = { ...filters.value, page };
}
</script>

<template>
    <Head title="Integration Deliveries" />

    <main class="mx-auto max-w-7xl space-y-6 p-6 text-fb-foreground">
        <header class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold">Integration Deliveries</h1>
                <p class="text-sm text-fb-muted">
                    Monitor outbound webhooks and destination sync attempts.
                </p>
            </div>
            <button
                type="button"
                class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3.5 py-2 text-sm font-medium fb-touch-target hover:bg-fb-surface-muted"
                @click="state.refresh()"
            >
                Refresh
            </button>
        </header>

        <FormEndpointPanel
            v-if="props.selectedEndpointId"
            :endpoint-id="props.selectedEndpointId"
            :endpoint-base="props.endpointsBase"
            :can-manage="props.canManage"
        />

        <div class="flex flex-wrap items-end gap-3">
            <div class="space-y-1">
                <label :for="`${idBase}-status`" class="block text-xs font-medium text-fb-muted">
                    Status
                </label>
                <select
                    :id="`${idBase}-status`"
                    :value="filters.status"
                    class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm"
                    @change="setStatus"
                >
                    <option value="">All statuses</option>
                    <option value="pending">Pending</option>
                    <option value="in_flight">In flight</option>
                    <option value="retrying">Retrying</option>
                    <option value="succeeded">Succeeded</option>
                    <option value="failed">Failed</option>
                    <option value="suppressed">Suppressed</option>
                    <option value="cancelled">Cancelled</option>
                </select>
            </div>
            <div class="space-y-1">
                <label :for="`${idBase}-driver`" class="block text-xs font-medium text-fb-muted">
                    Driver
                </label>
                <input
                    :id="`${idBase}-driver`"
                    v-model="filters.driver"
                    type="text"
                    placeholder="webhook, hubspot…"
                    class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm"
                />
            </div>
            <div class="space-y-1">
                <label :for="`${idBase}-form`" class="block text-xs font-medium text-fb-muted">
                    Form key
                </label>
                <input
                    :id="`${idBase}-form`"
                    v-model="filters.form_key"
                    type="text"
                    class="rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm"
                />
            </div>
        </div>

        <div
            v-if="state.error.value"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-4 py-3 text-sm text-fb-danger"
        >
            {{ state.error.value }}
        </div>

        <FormDeliveryTable
            :deliveries="state.items.value"
            :loading="state.loading.value"
            :announcement="state.announcement.value"
            @select="handleSelect"
        />

        <nav
            v-if="state.meta.value.last_page > 1"
            aria-label="Deliveries pagination"
            class="flex items-center justify-between gap-3 text-xs text-fb-muted"
        >
            <span class="tabular-nums">
                Page {{ state.meta.value.current_page }} of {{ state.meta.value.last_page }}
            </span>
            <div class="flex gap-2">
                <button
                    type="button"
                    :disabled="state.meta.value.current_page <= 1"
                    class="rounded-[var(--radius-fb-input)] border border-fb-border px-3 py-1.5 text-fb-foreground fb-touch-target disabled:opacity-50"
                    @click="setPage(state.meta.value.current_page - 1)"
                >
                    Previous
                </button>
                <button
                    type="button"
                    :disabled="state.meta.value.current_page >= state.meta.value.last_page"
                    class="rounded-[var(--radius-fb-input)] border border-fb-border px-3 py-1.5 text-fb-foreground fb-touch-target disabled:opacity-50"
                    @click="setPage(state.meta.value.current_page + 1)"
                >
                    Next
                </button>
            </div>
        </nav>

        <FormDeliveryDetail
            v-if="selectedDetail"
            :delivery="selectedDetail"
            :attempts="selectedAttempts"
            :can-replay="props.canReplay"
            :acting="acting"
            @replay="handleReplay"
            @cancel="handleCancel"
            @close="selectedDetail = null"
        />

        <FormConnectionList
            v-if="props.connections.length > 0"
            :connections="props.connections"
            :can-manage="props.canManage"
        />
    </main>
</template>
