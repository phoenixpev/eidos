<script setup lang="ts">
import { computed } from 'vue';
import { useOptionalFormRuntime, useRepeaterRow } from '../../../composables/context';
import type { DisplaySchema, FieldSchema, SchemaNode } from '../../../types';

interface SummaryEntry {
    path: string;
    label: string;
    displayValue: string;
}

const props = defineProps<{
    node: DisplaySchema;
}>();

const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();

const title = computed<string | null>(() => {
    const raw = props.node.props.title;
    if (typeof raw !== 'string' || raw.length === 0) {
        return null;
    }
    const interpolated = runtime ? runtime.interpolate(raw, rowScope.value) : raw;
    return interpolated.length > 0 ? interpolated : null;
});

const emptyMessage = computed(() => {
    const raw = props.node.props.emptyMessage;
    if (typeof raw !== 'string' || raw.length === 0) {
        return 'No values entered yet.';
    }
    return runtime ? runtime.interpolate(raw, rowScope.value) : raw;
});

const showEmpty = computed(() => props.node.props.showEmpty === true);

const includeSet = computed<Set<string> | null>(() => {
    const raw = props.node.props.includeFields;
    if (!Array.isArray(raw) || raw.length === 0) {
        return null;
    }
    return new Set(raw.filter((item): item is string => typeof item === 'string'));
});

const excludeSet = computed<Set<string>>(() => {
    const raw = props.node.props.excludeFields;
    if (!Array.isArray(raw)) {
        return new Set();
    }
    return new Set(raw.filter((item): item is string => typeof item === 'string'));
});

function isEmptyValue(value: unknown): boolean {
    if (value === null || value === undefined || value === '') {
        return true;
    }
    if (Array.isArray(value)) {
        return value.length === 0;
    }
    if (typeof value === 'object') {
        return Object.keys(value as Record<string, unknown>).length === 0;
    }
    return false;
}

function formatSingleValue(field: FieldSchema, value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    if (typeof value === 'boolean') {
        return value ? 'Yes' : 'No';
    }
    if (typeof value === 'object' && !Array.isArray(value)) {
        const rec = value as Record<string, unknown>;
        if (typeof rec.start === 'string' || typeof rec.end === 'string') {
            return `${String(rec.start ?? '')} – ${String(rec.end ?? '')}`.trim();
        }
        if (typeof rec.name === 'string' && typeof rec.token === 'string') {
            return rec.name;
        }
        if (typeof rec.label === 'string') {
            return rec.label;
        }
        return JSON.stringify(rec);
    }

    const optionMatch = (list: FieldSchema['options'], candidate: unknown): string | null => {
        const found = list.find((opt) => opt.value === candidate);
        return found ? found.label : null;
    };

    if (Array.isArray(value)) {
        return value
            .map((item) => {
                if (typeof item === 'object' && item !== null) {
                    const rec = item as Record<string, unknown>;
                    if (typeof rec.name === 'string') {
                        return rec.name;
                    }
                    if (typeof rec.label === 'string') {
                        return rec.label;
                    }
                }
                return (
                    optionMatch(field.options, item) ??
                    optionMatch(field.remote?.hydratedSelected ?? [], item) ??
                    String(item)
                );
            })
            .join(', ');
    }

    const matchedLabel =
        optionMatch(field.options, value) ??
        optionMatch(field.remote?.hydratedSelected ?? [], value);
    if (matchedLabel !== null) {
        return matchedLabel;
    }

    if (field.component === 'currency' && typeof value === 'number') {
        const currency =
            typeof field.props.currency === 'string' ? field.props.currency : 'USD';
        const locale = typeof field.props.locale === 'string' ? field.props.locale : 'en-US';
        const minor = field.props.storeInMinorUnits === true;
        try {
            const formatter = new Intl.NumberFormat(locale, {
                style: 'currency',
                currency,
            });
            const digits = formatter.resolvedOptions().maximumFractionDigits ?? 2;
            const amount = minor ? value / Math.pow(10, digits) : value;
            return formatter.format(amount);
        } catch {
            return String(value);
        }
    }

    return String(value);
}

const entries = computed<SummaryEntry[]>(() => {
    if (!runtime) {
        return [];
    }

    const collected: SummaryEntry[] = [];
    const include = includeSet.value;
    const exclude = excludeSet.value;

    const visit = (nodes: SchemaNode[], parentVisible: boolean): void => {
        for (const node of nodes) {
            if (node.nodeType === 'display') {
                continue;
            }
            if (node.nodeType === 'container') {
                const state = runtime.getContainerState(node, null, parentVisible);
                if (!state.visible) {
                    continue;
                }
                if (node.component === 'repeater' || node.component === 'table_repeater') {
                    if (exclude.has(node.path) || (include && !include.has(node.path))) {
                        continue;
                    }
                    const rows = runtime.getValue(node.path);
                    const count = Array.isArray(rows) ? rows.length : 0;
                    if (count > 0 || showEmpty.value) {
                        collected.push({
                            path: node.path,
                            label: node.label ? runtime.interpolate(node.label, null) : node.name,
                            displayValue: count === 1 ? '1 item' : `${count} items`,
                        });
                    }
                    continue;
                }
                visit(node.children, state.visible);
                continue;
            }

            if (
                node.component === 'hidden' ||
                node.component === 'password' ||
                node.props.sensitive === true
            ) {
                continue;
            }
            if (exclude.has(node.path) || (include && !include.has(node.path))) {
                continue;
            }
            const fieldState = runtime.getFieldState(node, null, parentVisible);
            if (!fieldState.visible) {
                continue;
            }
            const rawValue = runtime.getValue(node.path);
            if (isEmptyValue(rawValue) && !showEmpty.value) {
                continue;
            }
            collected.push({
                path: node.path,
                label: runtime.interpolate(fieldState.label, null),
                displayValue: formatSingleValue(node, rawValue),
            });
        }
    };

    visit(runtime.schema.value.schema, true);
    return collected;
});
</script>

<template>
    <div
        :data-form-field="node.path"
        class="border-fb-border bg-fb-surface-muted/40 rounded-[var(--radius-fb-card)] border p-4 text-start"
    >
        <h3 v-if="title" class="text-fb-foreground mb-3 text-sm font-semibold">
            {{ title }}
        </h3>

        <dl v-if="entries.length > 0" class="divide-fb-border divide-y">
            <div
                v-for="entry in entries"
                :key="entry.path"
                class="grid grid-cols-1 gap-1 py-2 first:pt-0 last:pb-0 sm:grid-cols-3 sm:gap-4"
            >
                <dt class="text-fb-muted text-xs font-medium">{{ entry.label }}</dt>
                <dd class="text-fb-foreground text-sm break-words sm:col-span-2">
                    {{ entry.displayValue }}
                </dd>
            </div>
        </dl>

        <p v-else class="text-fb-muted text-sm">
            {{ emptyMessage }}
        </p>
    </div>
</template>
