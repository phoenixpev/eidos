<script setup lang="ts">
import { onBeforeUnmount, shallowRef } from 'vue';
import type { ConnectionSummary } from '../../types/integrations';

const props = withDefaults(
    defineProps<{
        connections: ConnectionSummary[];
        canManage?: boolean;
    }>(),
    {
        canManage: false,
    },
);

const emit = defineEmits<{
    reconnect: [connection: ConnectionSummary];
    revoke: [connection: ConnectionSummary];
}>();

const copiedId = shallowRef<string | null>(null);
const announcement = shallowRef('');
let timer: ReturnType<typeof setTimeout> | null = null;

function statusClasses(status: ConnectionSummary['status']): string {
    switch (status) {
        case 'active':
            return 'border-fb-success/40 bg-fb-success/10 text-fb-success';
        case 'needs_reauth':
            return 'border-fb-warning/50 bg-fb-warning/10 text-fb-warning';
        default:
            return 'border-fb-danger/40 bg-fb-danger/10 text-fb-danger';
    }
}

async function copyEmail(id: string, email: string): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard) {
        return;
    }
    try {
        await navigator.clipboard.writeText(email);
        copiedId.value = id;
        announcement.value = 'Service account email copied.';
        if (timer) {
            clearTimeout(timer);
        }
        timer = setTimeout(() => {
            copiedId.value = null;
            timer = null;
        }, 2500);
    } catch {
        announcement.value = 'Could not copy email.';
    }
}

onBeforeUnmount(() => {
    if (timer) {
        clearTimeout(timer);
        timer = null;
    }
});
</script>

<template>
    <section
        data-slot="connection-list"
        class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4 text-fb-foreground"
        aria-label="Destination connections"
    >
        <span role="status" aria-live="polite" class="sr-only">{{ announcement }}</span>
        <h2 class="text-sm font-semibold">Connections</h2>

        <p v-if="props.connections.length === 0" class="text-sm text-fb-muted">
            No destination connections configured.
        </p>

        <ul v-else class="divide-y divide-fb-border-subtle">
            <li
                v-for="conn in props.connections"
                :key="conn.id"
                class="flex flex-wrap items-start justify-between gap-3 py-3 text-sm"
            >
                <div class="min-w-0 flex-1 space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-medium">{{ conn.label ?? conn.key }}</span>
                        <span class="text-xs uppercase text-fb-muted">{{ conn.driver }}</span>
                        <span
                            :data-state="conn.status"
                            :class="[
                                'inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-medium',
                                statusClasses(conn.status),
                            ]"
                        >
                            {{ conn.status.replace(/_/g, ' ') }}
                        </span>
                    </div>

                    <p v-if="conn.meta.serviceAccountEmail" class="flex flex-wrap items-center gap-2 text-xs text-fb-muted">
                        <span class="font-mono">{{ conn.meta.serviceAccountEmail }}</span>
                        <button
                            type="button"
                            class="rounded border border-fb-border px-2 py-0.5 text-[11px] font-medium fb-touch-target hover:bg-fb-surface-muted"
                            @click="copyEmail(conn.id, conn.meta.serviceAccountEmail!)"
                        >
                            {{ copiedId === conn.id ? 'Copied' : 'Copy' }}
                        </button>
                    </p>

                    <p class="text-xs text-fb-muted">
                        {{ conn.endpointsCount }} {{ conn.endpointsCount === 1 ? 'endpoint' : 'endpoints' }}
                        <span v-if="conn.meta.instanceUrl"> · {{ conn.meta.instanceUrl }}</span>
                    </p>
                </div>

                <div v-if="props.canManage" class="flex items-center gap-2">
                    <button
                        v-if="conn.status !== 'active'"
                        type="button"
                        class="rounded-[var(--radius-fb-input)] bg-fb-primary px-3 py-1.5 text-xs font-medium text-fb-primary-foreground fb-touch-target"
                        @click="emit('reconnect', conn)"
                    >
                        Reconnect
                    </button>
                    <button
                        v-if="conn.status !== 'revoked'"
                        type="button"
                        class="rounded-[var(--radius-fb-input)] border border-fb-danger px-3 py-1.5 text-xs font-medium text-fb-danger fb-touch-target hover:bg-fb-danger/10"
                        @click="emit('revoke', conn)"
                    >
                        Revoke
                    </button>
                </div>
            </li>
        </ul>
    </section>
</template>
