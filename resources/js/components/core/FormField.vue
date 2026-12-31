<script setup lang="ts">
import {
    computed,
    defineComponent,
    inject,
    useSlots,
    type PropType,
    type Slot,
    type Slots,
} from 'vue';
import {
    useFormBuilderRegistry,
    useFormRuntime,
    useRepeaterRow,
} from '../../composables/context';
import { useField } from '../../composables/useField';
import { DATA_SLOT } from '../../registry/constants';
import type { FieldSchema, RepeaterRowScope, SchemaNode } from '../../types';
import { FORM_SLOTS_KEY } from './FormProvider.vue';

const FALLBACK_FIELD: FieldSchema = {
    nodeType: 'field',
    component: 'text',
    name: '',
    path: '',
    label: '',
    placeholder: null,
    hint: null,
    tooltip: null,
    prefix: null,
    suffix: null,
    icon: null,
    copyable: false,
    columnSpan: null,
    columnStart: null,
    labelPosition: null,
    wrapperClass: null,
    inputClass: null,
    default: null,
    required: false,
    disabled: false,
    readonly: false,
    clearWhenHidden: null,
    validateOn: null,
    validationDebounceMs: null,
    errorDisplay: null,
    inputMask: null,
    unmaskOnSubmit: true,
    deprecated: null,
    conditions: {
        visible: null,
        disabled: null,
        readonly: null,
        required: null,
        fetch: null,
    },
    overrides: [],
    props: {},
    options: [],
    remote: null,
};

const SlotOutlet = defineComponent({
    name: 'FormFieldSlotOutlet',
    props: {
        fn: {
            type: Function as PropType<Slot>,
            required: true,
        },
        scope: {
            type: Object as PropType<Record<string, unknown>>,
            default: () => ({}),
        },
    },
    setup(outletProps) {
        return () => outletProps.fn(outletProps.scope);
    },
});

const props = withDefaults(
    defineProps<{
        name?: string;
        field?: FieldSchema;
        rowScope?: RepeaterRowScope | null;
        parentVisible?: boolean;
        parentDisabled?: boolean;
        parentReadonly?: boolean;
    }>(),
    {
        name: undefined,
        field: undefined,
        rowScope: undefined,
        parentVisible: true,
        parentDisabled: false,
        parentReadonly: false,
    },
);

const runtime = useFormRuntime();
const registry = useFormBuilderRegistry();
const injectedRowScope = useRepeaterRow();
const localSlots = useSlots();
const providedSlots = inject<Slots>(FORM_SLOTS_KEY, {});

const effectiveRowScope = computed<RepeaterRowScope | null>(() =>
    props.rowScope !== undefined ? (props.rowScope ?? null) : injectedRowScope.value,
);

function findFieldByName(nodes: SchemaNode[], target: string): FieldSchema | null {
    for (const node of nodes) {
        if (node.nodeType === 'field') {
            if (node.path === target || node.name === target) {
                return node;
            }
        } else if (node.nodeType === 'container') {
            const match = findFieldByName(node.children, target);
            if (match) {
                return match;
            }
        }
    }
    return null;
}

const resolvedField = computed<FieldSchema | null>(() => {
    if (props.field) {
        return props.field;
    }
    if (!props.name) {
        return null;
    }
    return findFieldByName(runtime.schema.value.schema, props.name);
});

const fieldCtrl = useField<unknown>(
    () => resolvedField.value ?? FALLBACK_FIELD,
    {
        rowScope: props.rowScope !== undefined ? () => props.rowScope ?? null : undefined,
        parentVisible: () => props.parentVisible,
        parentDisabled: () => props.parentDisabled,
        parentReadonly: () => props.parentReadonly,
    },
);

const effectiveField = computed<FieldSchema>(() => {
    const base = resolvedField.value ?? FALLBACK_FIELD;
    const eff = fieldCtrl.effective.value;
    // Interpolate placeholder once here (rendered directly by input components);
    // label/hint/tooltip/prefix/suffix stay raw so FieldWrapper interpolates them
    // strictly once with zero risk of double-interpolation template injection.
    const placeholder =
        eff.placeholder != null
            ? runtime.interpolate(eff.placeholder, effectiveRowScope.value)
            : null;
    return {
        ...base,
        path: fieldCtrl.path.value,
        label: eff.label,
        placeholder,
        hint: eff.hint,
        tooltip: eff.tooltip,
        prefix: eff.prefix,
        suffix: eff.suffix,
        icon: eff.icon,
        options: eff.options,
        wrapperClass: eff.wrapperClass,
        inputClass: eff.inputClass,
        required: eff.required,
        disabled: eff.disabled,
        readonly: eff.readonly,
    };
});

function lookupSlot(prefix: string): Slot | undefined {
    const field = resolvedField.value;
    if (!field) {
        return undefined;
    }
    const candidates = [
        `${prefix}-${fieldCtrl.path.value}`,
        `${prefix}-${field.path}`,
        `${prefix}-${field.name}`,
    ];
    for (const key of candidates) {
        if (localSlots[key]) {
            return localSlots[key];
        }
    }
    for (const key of candidates) {
        if (providedSlots[key]) {
            return providedSlots[key];
        }
    }
    return undefined;
}

const fieldOverrideSlot = computed<Slot | undefined>(() => lookupSlot('field'));
const labelSlot = computed<Slot | undefined>(() => lookupSlot('label'));
const optionSlot = computed<Slot | undefined>(() => lookupSlot('option'));
const errorSlot = computed<Slot | undefined>(() => lookupSlot('error'));

const fieldComponent = computed(() => {
    if (!resolvedField.value) {
        return null;
    }
    return registry.resolveField(resolvedField.value.component);
});

const fieldLoading = computed<boolean>(() => false);

function handleUpdate(nextValue: unknown): void {
    fieldCtrl.value.value = nextValue;
}

function isSoftLockPresenceActive(): boolean {
    const presence = runtime.schema.value.presence;
    return (
        presence?.enabled === true &&
        presence.softLock === true &&
        runtime.schema.value.availability?.open !== false
    );
}

function handleFocus(): void {
    if (
        isSoftLockPresenceActive() &&
        !fieldCtrl.effective.value.disabled &&
        !fieldCtrl.effective.value.readonly
    ) {
        runtime.announceEditing?.(fieldCtrl.path.value);
    }
}

function handleBlur(): void {
    fieldCtrl.onBlur();
    if (isSoftLockPresenceActive()) {
        runtime.announceEditing?.(null);
    }
}

const overrideSlotScope = computed<Record<string, unknown>>(() => ({
    field: effectiveField.value,
    path: fieldCtrl.path.value,
    modelValue: fieldCtrl.value.value,
    id: fieldCtrl.id.value,
    errors: fieldCtrl.errors.value,
    warnings: fieldCtrl.warnings.value,
    positiveMessage: fieldCtrl.positiveFeedback.value,
    infoMessage: fieldCtrl.infoFeedback.value,
    actionableErrors: fieldCtrl.actionableErrors.value,
    disabled: fieldCtrl.effective.value.disabled,
    readonly: fieldCtrl.effective.value.readonly,
    required: fieldCtrl.effective.value.required,
    loading: fieldLoading.value,
    nativeAttrs: fieldCtrl.nativeAttrs.value,
    update: handleUpdate,
    'onUpdate:modelValue': handleUpdate,
    onFocus: handleFocus,
    focus: handleFocus,
    onBlur: handleBlur,
    blur: handleBlur,
}));
</script>

<template>
    <template v-if="resolvedField && fieldCtrl.effective.value.visible">
        <div
            v-if="fieldOverrideSlot"
            :data-slot="DATA_SLOT.fieldWrapper"
            :data-form-field="fieldCtrl.path.value"
            :data-form-component="resolvedField.component"
            :data-state="fieldCtrl.hasError.value ? 'invalid' : fieldCtrl.dirty.value ? 'dirty' : undefined"
        >
            <SlotOutlet :fn="fieldOverrideSlot" :scope="overrideSlotScope" />
        </div>

        <component
            :is="fieldComponent"
            v-else-if="fieldComponent"
            :id="fieldCtrl.id.value"
            :field="effectiveField"
            :model-value="fieldCtrl.value.value"
            :errors="fieldCtrl.errors.value"
            :warnings="fieldCtrl.warnings.value"
            :positive-message="fieldCtrl.positiveFeedback.value"
            :info-message="fieldCtrl.infoFeedback.value"
            :actionable-errors="fieldCtrl.actionableErrors.value"
            :disabled="fieldCtrl.effective.value.disabled"
            :readonly="fieldCtrl.effective.value.readonly"
            :required="fieldCtrl.effective.value.required"
            :loading="fieldLoading"
            :native-attrs="fieldCtrl.nativeAttrs.value"
            @update:model-value="handleUpdate"
            @focus="handleFocus"
            @blur="handleBlur"
        >
            <template v-if="labelSlot" #label="slotProps">
                <SlotOutlet :fn="labelSlot" :scope="slotProps ?? {}" />
            </template>
            <template v-if="optionSlot" #option="slotProps">
                <SlotOutlet :fn="optionSlot" :scope="slotProps ?? {}" />
            </template>
            <template v-if="errorSlot" #error="slotProps">
                <SlotOutlet :fn="errorSlot" :scope="slotProps ?? {}" />
            </template>
        </component>

        <div
            v-else
            :data-slot="DATA_SLOT.fieldWrapper"
            :data-form-field="fieldCtrl.path.value"
            :data-form-component="resolvedField.component"
            role="note"
            class="rounded-[var(--radius-fb-input)] border border-fb-warning/40 bg-fb-surface-muted px-3 py-2 text-xs text-fb-muted"
        >
            Unregistered field component: {{ resolvedField.component }}
        </div>
    </template>
</template>
