<script setup lang="ts">
import {
    computed,
    onScopeDispose,
    reactive,
    watch,
} from 'vue';
import { provideFormRuntime, useOptionalFormRuntime } from '../../composables/context';
import { useFormBuilder } from '../../composables/useFormBuilder';
import { getClearedValue } from '../../engine/clearHidden';
import { cn } from '../../engine/cn';
import {
    cloneValue,
    getByPath,
    isSafeKey,
    setByPathMutable,
} from '../../engine/path';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type {
    BulkFieldMode,
    FieldEffectiveState,
    FieldSchema,
    FormSchema,
    SchemaNode,
} from '../../types';
import FormField from '../core/FormField.vue';

const HIDDEN_FIELD_COMPONENTS = new Set<string>(['hidden', 'hidden_input']);
const NON_DESCENDING_CONTAINERS = new Set<string>(['repeater', 'table_repeater', 'block_builder']);
const RESERVED_SNAPSHOT_KEYS = new Set<string>(['contextToken', '_action', 'acknowledged_warnings']);
const VALID_BULK_MODES = new Set<BulkFieldMode>(['unchanged', 'set', 'clear']);

interface BulkFieldEntry {
    field: FieldSchema;
    state: FieldEffectiveState;
}

const props = withDefaults(
    defineProps<{
        schema?: FormSchema;
        recordIds?: (string | number)[];
        recordLabel?: string;
        defaultModes?: Record<string, BulkFieldMode>;
    }>(),
    {
        schema: undefined,
        recordIds: () => [],
        recordLabel: 'records',
        defaultModes: undefined,
    },
);

const emit = defineEmits<{
    'mode-change': [payload: { path: string; mode: BulkFieldMode }];
    'update:modes': [modes: Record<string, BulkFieldMode>];
}>();

const existingRuntime = useOptionalFormRuntime();
const initialStandaloneSchema = props.schema;
const ownedRuntime =
    !existingRuntime && initialStandaloneSchema
        ? useFormBuilder(() => props.schema ?? initialStandaloneSchema, { submitMode: 'inertia' })
        : null;

if (ownedRuntime) {
    provideFormRuntime(ownedRuntime);
}

const runtime = existingRuntime ?? ownedRuntime;

const modes = reactive<Record<string, BulkFieldMode>>({});

if (props.defaultModes) {
    for (const [path, mode] of Object.entries(props.defaultModes)) {
        if (isSafePath(path) && VALID_BULK_MODES.has(mode)) {
            modes[path] = mode;
        }
    }
}

function isSafePath(path: string): boolean {
    if (!path) {
        return false;
    }
    return path.split('.').every((segment) => isSafeKey(segment));
}

function collectBulkFields(nodes: readonly SchemaNode[]): BulkFieldEntry[] {
    if (!runtime) {
        return [];
    }
    const entries: BulkFieldEntry[] = [];

    const walk = (
        list: readonly SchemaNode[],
        parentVisible: boolean,
        parentDisabled: boolean,
        parentReadonly: boolean,
    ): void => {
        for (const node of list) {
            if (node.nodeType === 'display') {
                continue;
            }
            if (node.nodeType === 'container') {
                if (NON_DESCENDING_CONTAINERS.has(node.component)) {
                    continue;
                }
                const cState = runtime.getContainerState(
                    node,
                    null,
                    parentVisible,
                    parentDisabled,
                    parentReadonly,
                );
                if (cState.visible) {
                    walk(node.children, cState.visible, cState.disabled, cState.readonly);
                }
                continue;
            }
            if (HIDDEN_FIELD_COMPONENTS.has(node.component)) {
                continue;
            }
            const fState = runtime.getFieldState(
                node,
                null,
                parentVisible,
                parentDisabled,
                parentReadonly,
            );
            if (fState.visible) {
                entries.push({ field: node, state: fState });
            }
        }
    };

    walk(nodes, true, false, false);
    return entries;
}

const editableEntries = computed<BulkFieldEntry[]>(() => {
    if (!runtime) {
        return [];
    }
    return collectBulkFields(runtime.schema.value.schema);
});

const recordIdsKey = computed<string>(() => {
    const key = runtime?.schema.value.ui.bulkEdit?.recordIdsKey ?? '_record_ids';
    return isSafeKey(key) ? key : '_record_ids';
});

const modesKey = computed<string>(() => {
    const key = runtime?.schema.value.ui.bulkEdit?.modesKey ?? '_bulk_modes';
    return isSafeKey(key) ? key : '_bulk_modes';
});

function getFieldMode(path: string): BulkFieldMode {
    const current = modes[path];
    return current && VALID_BULK_MODES.has(current) ? current : 'unchanged';
}

function isFieldLocked(entry: BulkFieldEntry): boolean {
    return entry.state.disabled || entry.state.readonly;
}

function isClearDisabled(entry: BulkFieldEntry): boolean {
    return entry.state.required || isFieldLocked(entry);
}

watch(
    editableEntries,
    (entries) => {
        for (const entry of entries) {
            const current = modes[entry.field.path];
            if (current === undefined) {
                if (isSafePath(entry.field.path)) {
                    modes[entry.field.path] = 'unchanged';
                }
                continue;
            }
            if (current === 'clear' && isClearDisabled(entry)) {
                modes[entry.field.path] = 'unchanged';
            }
        }
    },
    { immediate: true },
);

function setFieldMode(path: string, nextMode: BulkFieldMode): void {
    if (!isSafePath(path) || !VALID_BULK_MODES.has(nextMode)) {
        return;
    }
    const entry = editableEntries.value.find((candidate) => candidate.field.path === path);
    if (!entry) {
        return;
    }
    if (nextMode === 'set' && isFieldLocked(entry)) {
        return;
    }
    if (nextMode === 'clear' && isClearDisabled(entry)) {
        return;
    }

    modes[path] = nextMode;
    emit('mode-change', { path, mode: nextMode });
    emit('update:modes', { ...modes });
}

const activeFieldCount = computed<number>(() => {
    let count = 0;
    for (const entry of editableEntries.value) {
        if (getFieldMode(entry.field.path) !== 'unchanged') {
            count += 1;
        }
    }
    return count;
});

const canSubmit = computed<boolean>(() => {
    return (
        props.recordIds.length > 0 &&
        activeFieldCount.value > 0 &&
        !runtime?.submitting.value
    );
});

const primarySubmitAction = computed(() => {
    const items = runtime?.schema.value.actions.items ?? [];
    const submits = items.filter((item) => item.type === 'submit');
    return submits.find((item) => item.variant === 'primary') ?? submits[0] ?? null;
});

const submitLabel = computed<string>(() => {
    if (runtime?.submitting.value) {
        return primarySubmitAction.value?.loadingLabel ?? 'Applying...';
    }
    return primarySubmitAction.value?.label ?? 'Apply bulk changes';
});

const bulkErrors = computed<string[]>(() => {
    if (!runtime) {
        return [];
    }
    return [
        ...runtime.getErrors('_bulk'),
        ...runtime.getErrors(recordIdsKey.value),
    ];
});

if (runtime) {
    runtime.setPayloadTransform((snapshot: Record<string, unknown>): Record<string, unknown> => {
        const output: Record<string, unknown> = {};
        for (const reserved of RESERVED_SNAPSHOT_KEYS) {
            if (Object.prototype.hasOwnProperty.call(snapshot, reserved)) {
                output[reserved] = snapshot[reserved];
            }
        }

        const activeModes: Record<string, BulkFieldMode> = {};
        for (const entry of editableEntries.value) {
            const path = entry.field.path;
            if (!isSafePath(path)) {
                continue;
            }
            const mode = getFieldMode(path);
            if (mode === 'unchanged') {
                continue;
            }
            if (mode === 'clear') {
                setByPathMutable(output, path, cloneValue(getClearedValue(entry.field)));
                activeModes[path] = 'clear';
                continue;
            }
            if (mode === 'set') {
                setByPathMutable(output, path, cloneValue(getByPath(snapshot, path)));
                activeModes[path] = 'set';
            }
        }

        output[recordIdsKey.value] = [...props.recordIds];
        output[modesKey.value] = activeModes;
        return output;
    });

    onScopeDispose(() => {
        runtime.setPayloadTransform(null);
    });
}

function modeButtonClasses(active: boolean): string {
    return cn(
        'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border px-2.5 py-1 text-xs font-medium fb-touch-target motion-safe:transition-colors',
        'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50',
        active
            ? 'border-fb-primary bg-fb-primary text-fb-primary-foreground'
            : 'border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted',
    );
}

function handleSubmitClick(event: MouseEvent): void {
    if (!canSubmit.value || !runtime) {
        event.preventDefault();
        return;
    }
    if (event.currentTarget instanceof HTMLButtonElement && !event.currentTarget.form) {
        event.preventDefault();
        void runtime.submit(primarySubmitAction.value);
    }
}

defineExpose({
    modes,
    activeFieldCount,
    canSubmit,
    setFieldMode,
});
</script>

<template>
    <div
        v-if="runtime"
        data-mode="bulk_edit"
        :data-slot="DATA_SLOT.bulkEdit"
        class="space-y-4"
    >
        <div
            role="status"
            aria-live="polite"
            :class="
                cn(
                    'flex flex-wrap items-center justify-between gap-2 rounded-[var(--radius-fb-card)] border px-4 py-3 text-sm',
                    props.recordIds.length === 0
                        ? 'border-fb-warning/60 bg-fb-warning/10 text-fb-foreground'
                        : 'border-fb-border bg-fb-surface-muted/50 text-fb-foreground',
                )
            "
        >
            <span v-if="props.recordIds.length === 0" class="font-medium">
                Select at least one record to apply bulk changes.
            </span>
            <span v-else class="font-medium">
                Editing {{ props.recordIds.length }} {{ props.recordLabel }}
            </span>
            <span class="text-xs text-fb-muted">
                {{ activeFieldCount }} {{ activeFieldCount === 1 ? 'field' : 'fields' }} selected for update
            </span>
        </div>

        <div
            v-if="bulkErrors.length > 0"
            :data-slot="DATA_SLOT.fieldError"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-sm text-fb-danger"
        >
            <p v-for="(err, idx) in bulkErrors" :key="idx">{{ err }}</p>
        </div>

        <div class="space-y-3">
            <fieldset
                v-for="entry in editableEntries"
                :key="entry.field.path"
                :data-bulk-field="entry.field.path"
                :data-bulk-state="getFieldMode(entry.field.path)"
                class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-4"
            >
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <legend class="text-sm font-semibold text-fb-foreground">
                        {{ entry.state.label || entry.field.name }}
                        <span
                            v-if="entry.state.required"
                            aria-hidden="true"
                            class="ms-0.5 text-fb-danger"
                        >*</span>
                    </legend>

                    <div
                        role="group"
                        :aria-label="`Edit mode for ${entry.state.label || entry.field.name}`"
                        class="flex flex-wrap items-center gap-1.5"
                    >
                        <button
                            type="button"
                            data-bulk-mode="unchanged"
                            :aria-pressed="getFieldMode(entry.field.path) === 'unchanged'"
                            :disabled="isFieldLocked(entry)"
                            :class="modeButtonClasses(getFieldMode(entry.field.path) === 'unchanged')"
                            @click="setFieldMode(entry.field.path, 'unchanged')"
                        >
                            Keep unchanged
                        </button>
                        <button
                            type="button"
                            data-bulk-mode="set"
                            :aria-pressed="getFieldMode(entry.field.path) === 'set'"
                            :disabled="isFieldLocked(entry)"
                            :class="modeButtonClasses(getFieldMode(entry.field.path) === 'set')"
                            @click="setFieldMode(entry.field.path, 'set')"
                        >
                            Set value
                        </button>
                        <button
                            type="button"
                            data-bulk-mode="clear"
                            :aria-pressed="getFieldMode(entry.field.path) === 'clear'"
                            :disabled="isClearDisabled(entry)"
                            :title="
                                entry.state.required
                                    ? 'Required fields cannot be cleared'
                                    : undefined
                            "
                            :class="modeButtonClasses(getFieldMode(entry.field.path) === 'clear')"
                            @click="setFieldMode(entry.field.path, 'clear')"
                        >
                            Clear value
                        </button>
                    </div>
                </div>

                <div v-if="getFieldMode(entry.field.path) === 'set'">
                    <FormField
                        :field="entry.field"
                        :parent-visible="true"
                        :parent-disabled="entry.state.disabled"
                        :parent-readonly="entry.state.readonly"
                    />
                </div>
                <p
                    v-else-if="getFieldMode(entry.field.path) === 'clear'"
                    class="text-xs text-fb-warning"
                >
                    Value will be cleared for all selected {{ props.recordLabel }}.
                </p>
                <p v-else class="text-xs text-fb-muted">
                    Existing values will be kept unchanged.
                </p>
            </fieldset>
        </div>

        <div class="flex justify-end pt-2 print:hidden">
            <button
                type="submit"
                data-bulk-submit
                :disabled="!canSubmit"
                :class="
                    cn(
                        'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors',
                        'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                        ACTION_VARIANT_CLASSES.primary,
                    )
                "
                @click="handleSubmitClick"
            >
                {{ submitLabel }}
            </button>
        </div>
    </div>
</template>
