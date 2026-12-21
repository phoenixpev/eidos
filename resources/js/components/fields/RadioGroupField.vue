<script setup lang="ts">
import { RadioGroupIndicator, RadioGroupItem, RadioGroupRoot } from 'reka-ui';
import { computed, onMounted, watch } from 'vue';
import { useOptionalFormRuntime, useRepeaterRow } from '../../composables/context';
import { useRemoteOptions } from '../../composables/useRemoteOptions';
import { cn } from '../../engine/cn';
import type { FieldComponentProps, OptionItem, OtherOptionValue } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';
import OptionTemplateRenderer, {
    appendAllowOtherOption,
    extractSingleOtherText,
    extractSingleScalar,
    resolveAllowOtherConfig,
} from './shared/OptionTemplateRenderer.vue';
import RemoteOptionsFooter from './shared/RemoteOptionsFooter.vue';

type RadioModelValue = string | number | OtherOptionValue | null;

const props = defineProps<FieldComponentProps<RadioModelValue>>();

const emit = defineEmits<{
    'update:modelValue': [value: RadioModelValue];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();

const isRemote = computed(() => props.field.remote !== null);
const optionTemplate = computed(() => props.field.remote?.optionTemplate ?? 'simple');
const layout = computed(() =>
    props.field.props.layout === 'cards' ? 'cards' : 'list',
);
const orientation = computed<'horizontal' | 'vertical'>(() =>
    props.field.props.orientation === 'horizontal' ? 'horizontal' : 'vertical',
);

const COLUMN_GRID_CLASSES: Record<number, string> = {
    1: 'grid grid-cols-1 gap-2',
    2: 'grid grid-cols-1 gap-2 sm:grid-cols-2',
    3: 'grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3',
    4: 'grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4',
};

const gridClass = computed(() => {
    const rawCols = props.field.props.columns;
    if (typeof rawCols === 'number' && rawCols in COLUMN_GRID_CLASSES) {
        return COLUMN_GRID_CLASSES[rawCols];
    }
    return orientation.value === 'horizontal'
        ? 'flex flex-wrap gap-x-5 gap-y-2'
        : 'flex flex-col gap-2';
});

const effectiveFieldState = computed(() =>
    runtime ? runtime.getFieldState(props.field, rowScope.value) : null,
);

const allowOtherConfig = computed(() => resolveAllowOtherConfig(props.field.props));
const selectedScalarValue = computed<string | number | null>(() =>
    extractSingleScalar(props.modelValue),
);
const isOtherSelected = computed<boolean>(
    () =>
        allowOtherConfig.value !== null &&
        selectedScalarValue.value === allowOtherConfig.value.sentinel,
);
const otherText = computed<string>(() =>
    allowOtherConfig.value
        ? extractSingleOtherText(props.modelValue, allowOtherConfig.value.sentinel)
        : '',
);
const otherInputId = computed(() => `${props.id}-other`);

const remote = useRemoteOptions({
    path: () => props.field.path,
    remote: () => props.field.remote,
    contextToken: () => runtime?.contextToken.value ?? '',
    state: () => runtime?.values ?? {},
    rowScope: () => rowScope.value,
    visible: () => effectiveFieldState.value?.visible ?? true,
    fetchAllowed: () => effectiveFieldState.value?.fetchAllowed ?? true,
    currentValue: () => selectedScalarValue.value,
    onClearValue: () => {
        emit('update:modelValue', null);
    },
    onLoaded: (payload) => {
        runtime?.emitEvent('remote-loaded', payload);
    },
});

onMounted(() => {
    if (
        isRemote.value &&
        (effectiveFieldState.value?.visible ?? true) &&
        (effectiveFieldState.value?.fetchAllowed ?? true) &&
        !remote.hasLoaded.value
    ) {
        void remote.fetchOptions({ targetPage: 1 });
    }
});

const options = computed<OptionItem[]>(() => {
    const base = isRemote.value
        ? remote.optionsWithPinned.value
        : (effectiveFieldState.value?.options ?? props.field.options);
    return appendAllowOtherOption(base, allowOtherConfig.value);
});

const valueLookup = computed(() => {
    const map = new Map<string, string | number>();
    for (const opt of options.value) {
        map.set(String(opt.value), opt.value);
    }
    return map;
});

const radioModelValue = computed<string | undefined>(() => {
    if (selectedScalarValue.value === null || selectedScalarValue.value === undefined) {
        return undefined;
    }
    return String(selectedScalarValue.value);
});

const isControlDisabled = computed(
    () => props.disabled || props.readonly || remote.isWaiting.value,
);

function isOptionSelected(value: string | number): boolean {
    return selectedScalarValue.value === value;
}

function optionDomId(value: string | number, index: number): string {
    const slug = String(value).replace(/[^a-zA-Z0-9_-]+/g, '-');
    return `${props.id}-radio-${slug || index}`;
}

function handleUpdate(raw: unknown): void {
    if (raw === null || raw === undefined) {
        emit('update:modelValue', null);
        return;
    }
    const key = String(raw);
    const resolved = valueLookup.value.get(key) ?? key;
    if (allowOtherConfig.value && resolved === allowOtherConfig.value.sentinel) {
        emit('update:modelValue', {
            value: allowOtherConfig.value.sentinel,
            other: otherText.value,
        });
    } else {
        emit('update:modelValue', resolved);
    }
    if (isRemote.value) {
        const matched =
            allowOtherConfig.value && resolved === allowOtherConfig.value.sentinel
                ? undefined
                : options.value.find((opt) => opt.value === resolved);
        remote.pinSelected(matched ? [matched] : []);
    }
}

function handleOtherTextInput(event: Event): void {
    const cfg = allowOtherConfig.value;
    if (!cfg || isControlDisabled.value) {
        return;
    }
    const target = event.target as HTMLInputElement;
    emit('update:modelValue', {
        value: cfg.sentinel,
        other: target.value,
    });
}

watch(selectedScalarValue, (next) => {
    if (isRemote.value) {
        remote.syncSelectedFromValues(
            allowOtherConfig.value && next === allowOtherConfig.value.sentinel ? null : next,
        );
    }
});
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :disabled="isControlDisabled"
        :readonly="readonly"
        :required="required"
        :loading="loading || remote.loading.value"
        :use-fieldset="true"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <div class="space-y-2">
                <RadioGroupRoot
                    :model-value="radioModelValue"
                    :name="field.path"
                    :orientation="orientation"
                    :disabled="isControlDisabled"
                    :required="required"
                    :aria-describedby="describedBy"
                    :aria-invalid="invalid"
                    :aria-required="ariaRequired"
                    :class="gridClass"
                    @update:model-value="handleUpdate"
                >
                    <label
                        v-for="(opt, idx) in options"
                        :key="`${typeof opt.value}:${String(opt.value)}`"
                        :for="optionDomId(opt.value, idx)"
                        :class="
                            cn(
                                'fb-touch-target flex cursor-pointer items-start gap-2.5 text-start transition-colors motion-safe:duration-150',
                                layout === 'cards' &&
                                    'border-fb-border bg-fb-surface hover:bg-fb-surface-muted/60 rounded-[var(--radius-fb-card)] border p-3',
                                layout === 'cards' &&
                                    isOptionSelected(opt.value) &&
                                    'border-fb-primary bg-fb-primary/5',
                                (isControlDisabled || opt.disabled) &&
                                    'cursor-not-allowed opacity-60',
                            )
                        "
                    >
                        <RadioGroupItem
                            :id="optionDomId(opt.value, idx)"
                            :value="String(opt.value)"
                            :disabled="isControlDisabled || opt.disabled"
                            data-slot="field-input"
                            :class="
                                cn(
                                    'border-fb-border bg-fb-surface data-[state=checked]:border-fb-primary focus-visible:ring-fb-ring mt-0.5 inline-flex size-4 shrink-0 items-center justify-center rounded-full border transition-colors motion-safe:duration-150 focus-visible:outline-none focus-visible:ring-2',
                                    invalid && 'border-fb-danger',
                                )
                            "
                            @blur="emit('blur', $event)"
                            @focus="emit('focus', $event)"
                        >
                            <RadioGroupIndicator class="bg-fb-primary block size-2 rounded-full" />
                        </RadioGroupItem>

                        <span class="min-w-0 flex-1">
                            <slot
                                name="option"
                                :option="opt"
                                :selected="isOptionSelected(opt.value)"
                            >
                                <OptionTemplateRenderer
                                    :option="opt"
                                    :template="optionTemplate"
                                    :selected="isOptionSelected(opt.value)"
                                />
                            </slot>
                        </span>
                    </label>
                </RadioGroupRoot>

                <div
                    v-if="allowOtherConfig && isOtherSelected"
                    class="space-y-1"
                >
                    <label
                        :for="otherInputId"
                        class="text-fb-foreground block text-start text-xs font-medium"
                    >
                        Specify {{ allowOtherConfig.label }}
                    </label>
                    <input
                        :id="otherInputId"
                        type="text"
                        data-slot="other-input"
                        :value="otherText"
                        :placeholder="allowOtherConfig.placeholder"
                        :disabled="disabled || remote.isWaiting.value"
                        :readonly="readonly"
                        :aria-describedby="describedBy"
                        :aria-invalid="invalid"
                        :class="
                            cn(
                                'border-fb-border bg-fb-surface text-fb-foreground placeholder:text-fb-muted focus-visible:ring-fb-ring w-full rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-sm transition-colors motion-safe:duration-150 focus-visible:outline-none focus-visible:ring-2 disabled:cursor-not-allowed disabled:opacity-60',
                                invalid && 'border-fb-danger focus-visible:ring-fb-danger',
                                readonly && 'bg-fb-surface-muted/60',
                            )
                        "
                        @input="handleOtherTextInput"
                        @blur="emit('blur', $event)"
                        @focus="emit('focus', $event)"
                    />
                </div>

                <RemoteOptionsFooter
                    v-if="isRemote"
                    :loading="remote.loading.value"
                    :loading-more="remote.loadingMore.value"
                    :error="remote.error.value"
                    :has-more="remote.hasMore.value"
                    :empty="options.length === 0"
                    :count="options.length"
                    :is-waiting="remote.isWaiting.value"
                    :waiting-placeholder="remote.waitingPlaceholder.value"
                    :has-loaded="remote.hasLoaded.value"
                    @retry="remote.retry"
                    @load-more="remote.loadMore"
                />
                <p
                    v-else-if="options.length === 0"
                    class="text-fb-muted text-start text-xs"
                >
                    No options found.
                </p>
            </div>
        </template>
    </FieldWrapper>
</template>
