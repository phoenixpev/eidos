<script setup lang="ts">
export interface StageProgressItem {
    name: string;
    label: string;
    status: 'pending' | 'active' | 'completed' | 'skipped';
    approvalsReceived?: number;
    approvalsRequired?: number;
    dueAt?: string | null;
    overdue?: boolean;
}

const props = withDefaults(
    defineProps<{
        stages: StageProgressItem[];
        label?: string;
    }>(),
    {
        label: 'Approval progress',
    },
);

const dueFormatter = (() => {
    try {
        return new Intl.DateTimeFormat(undefined, {
            month: 'short',
            day: 'numeric',
            hour: 'numeric',
            minute: '2-digit',
        });
    } catch {
        return null;
    }
})();

function formatDue(iso: string): string {
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime()) || !dueFormatter) {
        return iso;
    }
    return dueFormatter.format(parsed);
}
</script>

<template>
    <nav
        v-if="props.stages.length > 0"
        data-slot="stage-progress"
        :aria-label="props.label"
        class="rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4"
    >
        <ol class="flex flex-wrap gap-2">
            <li
                v-for="stage in props.stages"
                :key="stage.name"
                :aria-current="stage.status === 'active' ? 'step' : undefined"
                :data-state="stage.status"
                class="flex min-w-[10rem] flex-col gap-1 rounded-[var(--radius-fb-input)] border px-3 py-2 text-xs"
                :class="
                    stage.overdue
                        ? 'border-fb-danger/50 bg-fb-danger/5 text-fb-foreground'
                        : stage.status === 'active'
                          ? 'border-fb-primary bg-fb-primary/10 text-fb-foreground'
                          : stage.status === 'completed'
                            ? 'border-fb-success/40 bg-fb-success/10 text-fb-foreground'
                            : 'border-fb-border-subtle bg-fb-surface-muted/40 text-fb-muted'
                "
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="font-semibold">{{ stage.label }}</span>
                    <span
                        v-if="stage.overdue"
                        class="inline-flex items-center gap-1 font-medium text-fb-danger"
                    >
                        <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <circle cx="12" cy="12" r="9" />
                            <path d="M12 8v4m0 4h.01" stroke-linecap="round" />
                        </svg>
                        <span>Overdue</span>
                    </span>
                    <span v-else-if="stage.status === 'completed'" class="font-medium text-fb-success">
                        Done
                    </span>
                    <span v-else-if="stage.status === 'active'" class="font-medium text-fb-primary">
                        Current
                    </span>
                </div>

                <p
                    v-if="typeof stage.approvalsRequired === 'number' && stage.approvalsRequired > 0"
                    class="tabular-nums text-fb-muted"
                >
                    {{ stage.approvalsReceived ?? 0 }} of {{ stage.approvalsRequired }} approvals
                </p>

                <p v-if="stage.dueAt" class="text-fb-muted">
                    Due <time :datetime="stage.dueAt">{{ formatDue(stage.dueAt) }}</time>
                </p>
            </li>
        </ol>
    </nav>
</template>
