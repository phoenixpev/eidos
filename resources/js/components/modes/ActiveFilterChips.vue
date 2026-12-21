<script lang="ts">
import { evaluateCondition, isEmptyValue } from '../../engine/evaluateCondition';
import { getByPath, isPlainObject } from '../../engine/path';
import type {
    ActiveFilterChip,
    DateRangeValue,
    FieldSchema,
    SchemaNode,
} from '../../types';

const HIDDEN_FIELD_COMPONENTS = new Set<string>(['hidden', 'hidden_input']);
const BOOLEAN_FIELD_COMPONENTS = new Set<string>(['checkbox', 'toggle']);
const NON_DESCENDING_CONTAINERS = new Set<string>(['repeater', 'table_repeater', 'block_builder']);

export function isDateRangeValue(value: unknown): value is DateRangeValue {
    return (
        isPlainObject(value) &&
        typeof value.start === 'string' &&
        typeof value.end === 'string'
    );
}

export function resolveFieldOptionLabel(field: FieldSchema, rawValue: unknown): string {
    const candidates = [
        ...field.options,
        ...(field.remote?.hydratedSelected ?? []),
    ];

    for (const option of candidates) {
        if (option.value === rawValue) {
            return option.label;
        }
    }

    const stringValue = String(rawValue);
    for (const option of candidates) {
        if (String(option.value) === stringValue) {
            return option.label;
        }
    }

    return stringValue;
}

export function collectVisibleFilterFields(
    nodes: readonly SchemaNode[],
    state: Record<string, unknown>,
    variables: Record<string, unknown> = {},
): FieldSchema[] {
    const fields: FieldSchema[] = [];

    const walk = (list: readonly SchemaNode[], parentVisible: boolean): void => {
        for (const node of list) {
            if (node.nodeType === 'display') {
                continue;
            }
            if (node.nodeType === 'container') {
                if (NON_DESCENDING_CONTAINERS.has(node.component)) {
                    continue;
                }
                const visible =
                    parentVisible &&
                    evaluateCondition(node.conditions.visible, state, null, true, variables);
                if (visible) {
                    walk(node.children, true);
                }
                continue;
            }
            if (HIDDEN_FIELD_COMPONENTS.has(node.component)) {
                continue;
            }
            const visible =
                parentVisible &&
                evaluateCondition(node.conditions.visible, state, null, true, variables);
            if (visible) {
                fields.push(node);
            }
        }
    };

    walk(nodes, true);
    return fields;
}

export function deriveFilterChips(
    nodes: readonly SchemaNode[],
    state: Record<string, unknown>,
    variables: Record<string, unknown> = {},
): ActiveFilterChip[] {
    const visibleFields = collectVisibleFilterFields(nodes, state, variables);
    const chips: ActiveFilterChip[] = [];

    for (const field of visibleFields) {
        const raw = getByPath(state, field.path);
        if (isEmptyValue(raw)) {
            continue;
        }

        const label = field.label.trim() || field.name;

        if (Array.isArray(raw)) {
            raw.forEach((item, index) => {
                if (isEmptyValue(item) || typeof item === 'object') {
                    return;
                }
                chips.push({
                    id: `${field.path}:${index}:${String(item)}`,
                    path: field.path,
                    label,
                    displayValue: resolveFieldOptionLabel(field, item),
                    itemValue: item,
                });
            });
            continue;
        }

        if (isDateRangeValue(raw)) {
            const start = raw.start.trim();
            const end = raw.end.trim();
            if (!start && !end) {
                continue;
            }
            chips.push({
                id: `${field.path}:range`,
                path: field.path,
                label,
                displayValue: `${start} – ${end}`,
            });
            continue;
        }

        if (typeof raw === 'boolean') {
            if (!raw && BOOLEAN_FIELD_COMPONENTS.has(field.component)) {
                continue;
            }
            if (!raw && field.options.length === 0) {
                continue;
            }
            const displayValue =
                field.options.length > 0
                    ? resolveFieldOptionLabel(field, raw)
                    : 'Yes';
            chips.push({
                id: `${field.path}:${String(raw)}`,
                path: field.path,
                label,
                displayValue,
            });
            continue;
        }

        if (typeof raw === 'object') {
            continue;
        }

        chips.push({
            id: `${field.path}:${String(raw)}`,
            path: field.path,
            label,
            displayValue: resolveFieldOptionLabel(field, raw),
        });
    }

    return chips;
}
</script>

<script setup lang="ts">
import { computed, nextTick, onScopeDispose, useTemplateRef } from 'vue';
import { useFormBuilderRegistry, useOptionalFormRuntime } from '../../composables/context';
import { getClearedValue } from '../../engine/clearHidden';
import { valuesEqual } from '../../engine/evaluateCondition';
import { DATA_SLOT } from '../../registry/constants';
import type { ActiveFilterChip, FieldSchema } from '../../types';

const props = withDefaults(
    defineProps<{
        chips?: ActiveFilterChip[];
        clearAllLabel?: string;
        showClearAll?: boolean;
    }>(),
    {
        chips: undefined,
        clearAllLabel: 'Clear all',
        showClearAll: true,
    },
);

const emit = defineEmits<{
    remove: [chip: ActiveFilterChip];
    'clear-all': [];
}>();

const runtime = useOptionalFormRuntime();
const registry = useFormBuilderRegistry();
const containerEl = useTemplateRef<HTMLElement>('containerEl');
const xIcon = computed(() => registry.resolveIcon('x'));

let isDisposed = false;
onScopeDispose(() => {
    isDisposed = true;
});

const isControlled = computed<boolean>(() => props.chips !== undefined);

const resolvedChips = computed<ActiveFilterChip[]>(() => {
    if (props.chips !== undefined) {
        return props.chips;
    }
    if (!runtime) {
        return [];
    }
    return deriveFilterChips(
        runtime.schema.value.schema,
        runtime.values,
        runtime.computedVariables.value,
    );
});

function findField(path: string): FieldSchema | null {
    if (!runtime) {
        return null;
    }
    const fields = collectVisibleFilterFields(
        runtime.schema.value.schema,
        runtime.values,
        runtime.computedVariables.value,
    );
    return fields.find((field) => field.path === path) ?? null;
}

function clearRuntimeChip(chip: ActiveFilterChip): void {
    if (!runtime) {
        return;
    }
    const field = findField(chip.path);
    if (chip.itemValue !== undefined) {
        const current = runtime.getValue(chip.path);
        if (Array.isArray(current)) {
            const next = current.filter((entry) => !valuesEqual(entry, chip.itemValue));
            runtime.setValue(chip.path, next, field ?? undefined);
        }
        return;
    }
    if (field && BOOLEAN_FIELD_COMPONENTS.has(field.component)) {
        runtime.setValue(chip.path, false, field);
        return;
    }
    runtime.setValue(chip.path, field ? getClearedValue(field) : null, field ?? undefined);
}

async function restoreFocusAfterRemove(removedIndex: number): Promise<void> {
    await nextTick();
    if (isDisposed || !containerEl.value) {
        return;
    }
    const remainingButtons = Array.from(
        containerEl.value.querySelectorAll<HTMLButtonElement>('[data-filter-chip-remove]'),
    );
    if (remainingButtons.length > 0) {
        const nextIndex = Math.min(removedIndex, remainingButtons.length - 1);
        remainingButtons[nextIndex]?.focus();
        return;
    }
    const clearAllBtn = containerEl.value.querySelector<HTMLButtonElement>(
        '[data-filter-clear-all]',
    );
    if (clearAllBtn) {
        clearAllBtn.focus();
        return;
    }
    containerEl.value.focus();
}

function handleRemove(chip: ActiveFilterChip, index: number): void {
    if (!isControlled.value) {
        clearRuntimeChip(chip);
    }
    emit('remove', chip);
    void restoreFocusAfterRemove(index);
}

function handleClearAll(): void {
    if (!isControlled.value && runtime) {
        const seenPaths = new Set<string>();
        for (const chip of resolvedChips.value) {
            if (seenPaths.has(chip.path)) {
                continue;
            }
            seenPaths.add(chip.path);
            const field = findField(chip.path);
            if (field && BOOLEAN_FIELD_COMPONENTS.has(field.component)) {
                runtime.setValue(chip.path, false, field);
            } else {
                runtime.setValue(
                    chip.path,
                    field ? getClearedValue(field) : null,
                    field ?? undefined,
                );
            }
        }
    }
    emit('clear-all');
}
</script>

<template>
    <div
        v-if="resolvedChips.length > 0"
        ref="containerEl"
        :data-slot="DATA_SLOT.activeFilterChips"
        role="region"
        aria-label="Active filters"
        tabindex="-1"
        class="flex flex-wrap items-center gap-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
    >
        <ul class="flex flex-wrap items-center gap-2">
            <li
                v-for="(chip, index) in resolvedChips"
                :key="chip.id"
                class="inline-flex items-center gap-1 rounded-full border border-fb-border bg-fb-surface-muted py-0.5 ps-2.5 pe-1 text-xs text-fb-foreground"
            >
                <span class="font-medium text-fb-muted">{{ chip.label }}:</span>
                <span>{{ chip.displayValue }}</span>
                <button
                    type="button"
                    data-filter-chip-remove
                    :aria-label="`Remove filter ${chip.label}: ${chip.displayValue}`"
                    class="inline-flex items-center justify-center rounded-full p-0.5 text-fb-muted fb-touch-target motion-safe:transition-colors hover:bg-fb-border/50 hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @click="handleRemove(chip, index)"
                >
                    <component
                        :is="xIcon"
                        v-if="xIcon"
                        class="size-3.5"
                        aria-hidden="true"
                    />
                    <svg
                        v-else
                        class="size-3.5"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        aria-hidden="true"
                    >
                        <path d="M18 6 6 18M6 6l12 12" stroke-linecap="round" />
                    </svg>
                </button>
            </li>
        </ul>

        <button
            v-if="props.showClearAll"
            type="button"
            data-filter-clear-all
            class="inline-flex items-center rounded-[var(--radius-fb-input)] px-2 py-1 text-xs font-medium text-fb-primary underline-offset-4 fb-touch-target motion-safe:transition-colors hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            @click="handleClearAll"
        >
            {{ props.clearAllLabel }}
        </button>
    </div>
</template>
