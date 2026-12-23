<script setup lang="ts">
import { computed } from 'vue';
import type { MappingPreview } from '../../types/integrations';

const props = defineProps<{
    preview: MappingPreview;
}>();

const entries = computed<Array<{ key: string; value: string }>>(() =>
    Object.entries(props.preview.mapped).map(([key, raw]) => ({
        key,
        value:
            raw === null || raw === undefined
                ? '—'
                : typeof raw === 'object'
                  ? JSON.stringify(raw)
                  : String(raw),
    })),
);
</script>

<template>
    <div data-slot="mapping-preview" class="space-y-3">
        <div
            v-if="props.preview.warnings.length > 0"
            role="note"
            class="space-y-1 rounded-[var(--radius-fb-input)] border border-fb-warning/50 bg-fb-warning/10 p-3 text-xs text-fb-foreground"
        >
            <p class="font-semibold">Mapping warnings</p>
            <ul class="list-disc space-y-0.5 ps-4">
                <li v-for="(warning, idx) in props.preview.warnings" :key="`warn-${idx}`">
                    {{ warning }}
                </li>
            </ul>
        </div>

        <div class="overflow-x-auto rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface">
            <table class="min-w-full border-collapse text-start text-sm text-fb-foreground">
                <caption class="sr-only">Mapped destination payload preview</caption>
                <thead class="border-b border-fb-border-subtle bg-fb-surface-muted text-xs font-semibold uppercase tracking-wide text-fb-muted">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 text-start">Destination property</th>
                        <th scope="col" class="px-4 py-2.5 text-start">Value</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-fb-border-subtle">
                    <tr v-if="entries.length === 0">
                        <td colspan="2" class="px-4 py-6 text-center text-sm text-fb-muted">
                            No mapped properties generated.
                        </td>
                    </tr>
                    <tr v-for="entry in entries" :key="entry.key">
                        <th scope="row" class="px-4 py-2.5 text-start font-mono text-xs font-medium">
                            {{ entry.key }}
                        </th>
                        <td class="px-4 py-2.5 font-mono text-xs break-all">
                            {{ entry.value }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
