<script setup lang="ts">
import { RadioGroupIndicator, RadioGroupItem, RadioGroupRoot } from 'reka-ui';
import { computed, nextTick, onMounted, useTemplateRef, watch } from 'vue';
import { useOptionalFormRuntime, useRepeaterRow } from '../../composables/context';
import { useChoice } from '../../composables/useChoice';
import { useRemoteOptions } from '../../composables/useRemoteOptions';
import { cn } from '../../engine/cn';
import { resolveFieldModelPath } from '../../engine/path';
import type {
    ChoiceOptionValue,
    ChoiceOtherSpec,
    FieldComponentProps,
    OptionCapacity,
    OptionItem,
    OtherOptionValue,
    ReportingMeta,
    ScaleStackBreakpoint,
} from '../../types';
import FormCapacityBadge from '../core/FormCapacityBadge.vue';
import FormQuizFeedback from '../core/FormQuizFeedback.vue';
import FieldWrapper from './shared/FieldWrapper.vue';
import FormScale from './shared/FormScale.vue';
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
const layout = computed<'scale' | 'cards' | 'list'>(() => {
    if (props.field.props.layout === 'scale') {
        return 'scale';
    }
    return props.field.props.layout === 'cards' ? 'cards' : 'list';
});
const orientation = computed<'horizontal' | 'vertical'>(() =>
    props.field.props.orientation === 'horizontal' ? 'horizontal' : 'vertical',
);
const scaleStackOn = computed<ScaleStackBreakpoint>(() => {
    const raw = props.field.props.scaleStackOn;
    return raw === 'sm' || raw === 'md' || raw === null ? raw : 'sm';
});
const scaleShowMidpointLabel = computed<boolean>(
    () => props.field.props.showMidpointLabel === true,
);
const scaleColorize = computed<boolean>(() => props.field.props.colorize === true);
const scaleReporting = computed<ReportingMeta | null>(
    () => props.field.reporting ?? (props.field.props.reporting as ReportingMeta | null) ?? null,
);
const fieldModelPath = computed<string>(() =>
    resolveFieldModelPath(props.field.path, rowScope.value),
);
const capacityController = computed(
    () => runtime?.getFieldCapacity?.(fieldModelPath.value) ?? runtime?.getFieldCapacity?.(props.field.path) ?? null,
);
const capacityWhenFull = computed<'disable' | 'waitlist' | 'hide' | null>(
    () => props.field.capacity?.whenFull ?? null,
);

function getOptionCapacity(value: string | number): OptionCapacity | null {
    const ctrl = capacityController.value;
    if (ctrl) {
        return ctrl.getOptionCapacity(value);
    }
    const key = String(value);
    const spec = props.field.capacity;
    if (spec) {
        const fromOpts = spec.options?.[key];
        if (fromOpts) {
            return fromOpts;
        }
        const fromSnaps = spec.snapshots?.[key];
        if (fromSnaps) {
            return fromSnaps;
        }
    }
    const fromOption = options.value.find((opt) => String(opt.value) === key)?.capacity;
    return fromOption ?? null;
}

function isOptionCapacityDisabled(opt: OptionItem): boolean {
    if (opt.disabled) {
        return true;
    }
    const cap = getOptionCapacity(opt.value);
    return capacityWhenFull.value === 'disable' && cap?.state === 'full';
}

const quizController = computed(() => runtime?.quiz ?? null);
const quizResult = computed(() => {
    const quiz = quizController.value;
    if (!quiz) {
        return null;
    }
    return quiz.results.value[fieldModelPath.value] ?? quiz.results.value[props.field.path] ?? null;
});
const quizFeedbackRef = useTemplateRef<HTMLElement>('quizFeedbackEl');
const isQuizLocked = computed<boolean>(() => quizResult.value !== null);

watch(isQuizLocked, (locked, wasLocked) => {
    if (locked && !wasLocked) {
        void nextTick(() => {
            quizFeedbackRef.value?.focus();
        });
    }
});
const canCheckQuizAnswer = computed<boolean>(() => {
    const quiz = quizController.value;
    if (!quiz || props.field.quiz?.graded === false) {
        return false;
    }
    return quiz.canCheck(fieldModelPath.value, selectedScalarValue.value);
});
const showQuizCheckButton = computed<boolean>(() => {
    const quiz = quizController.value;
    if (!quiz || props.field.quiz?.graded === false || isQuizLocked.value) {
        return false;
    }
    return quiz.spec.value?.feedback === 'immediate';
});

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

const companionOtherSpec = computed<ChoiceOtherSpec | null>(
    () => props.field.other ?? null,
);
const allowOtherConfig = computed(() =>
    companionOtherSpec.value ? null : resolveAllowOtherConfig(props.field.props),
);
const selectedScalarValue = computed<string | number | null>(() =>
    extractSingleScalar(props.modelValue),
);
const choice = useChoice(props.field.path, {
    fieldPath: () => fieldModelPath.value,
    field: () => props.field,
    value: () => selectedScalarValue.value,
    multiple: false,
    onUpdateValue: (next) => {
        emit('update:modelValue', next as RadioModelValue);
    },
});
const isOtherSelected = computed<boolean>(() => {
    if (companionOtherSpec.value) {
        return choice.isOtherSelected.value;
    }
    return (
        allowOtherConfig.value !== null &&
        selectedScalarValue.value === allowOtherConfig.value.sentinel
    );
});
const otherText = computed<string>(() => {
    if (companionOtherSpec.value) {
        return choice.otherText.value;
    }
    return allowOtherConfig.value
        ? extractSingleOtherText(props.modelValue, allowOtherConfig.value.sentinel)
        : '';
});
const otherInputId = computed(() => `${props.id}-other`);
const activeOtherLabel = computed<string>(() =>
    companionOtherSpec.value
        ? companionOtherSpec.value.inputLabel
        : `Specify ${allowOtherConfig.value?.label ?? 'Other'}`,
);
const activeOtherPlaceholder = computed<string | undefined>(() =>
    companionOtherSpec.value
        ? (companionOtherSpec.value.placeholder ?? undefined)
        : allowOtherConfig.value?.placeholder,
);
const activeOtherMaxLength = computed<number | undefined>(() =>
    companionOtherSpec.value?.maxLength,
);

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
    let withOther = appendAllowOtherOption(base, allowOtherConfig.value);
    if (
        companionOtherSpec.value &&
        !withOther.some((opt) => String(opt.value) === String(companionOtherSpec.value?.value))
    ) {
        withOther = [
            ...withOther,
            {
                value: companionOtherSpec.value.value,
                label: companionOtherSpec.value.label,
                isOther: true,
            },
        ];
    }
    if (capacityWhenFull.value === 'hide') {
        return withOther.filter((opt) => {
            if (isOptionSelected(opt.value)) {
                return true;
            }
            const cap =
                capacityController.value?.getOptionCapacity(opt.value) ??
                props.field.capacity?.options?.[String(opt.value)] ??
                props.field.capacity?.snapshots?.[String(opt.value)] ??
                opt.capacity ??
                null;
            return cap?.state !== 'full';
        });
    }
    return withOther;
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
    () => props.disabled || props.readonly || remote.isWaiting.value || isQuizLocked.value,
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
    if (companionOtherSpec.value) {
        choice.select(resolved);
    } else if (allowOtherConfig.value && resolved === allowOtherConfig.value.sentinel) {
        emit('update:modelValue', {
            value: allowOtherConfig.value.sentinel,
            other: otherText.value,
        });
    } else {
        emit('update:modelValue', resolved);
    }
    if (isRemote.value) {
        const matched =
            (allowOtherConfig.value && resolved === allowOtherConfig.value.sentinel) ||
            (companionOtherSpec.value && String(resolved) === String(companionOtherSpec.value.value))
                ? undefined
                : options.value.find((opt) => opt.value === resolved);
        remote.pinSelected(matched ? [matched] : []);
    }
}

function handleScaleUpdate(next: ChoiceOptionValue | null): void {
    handleUpdate(next);
}

function handleOtherTextInput(event: Event): void {
    if (isControlDisabled.value) {
        return;
    }
    const target = event.target as HTMLInputElement;
    if (companionOtherSpec.value) {
        choice.setOtherText(target.value);
        return;
    }
    const cfg = allowOtherConfig.value;
    if (!cfg) {
        return;
    }
    emit('update:modelValue', {
        value: cfg.sentinel,
        other: target.value,
    });
}

function handleCheckQuizAnswer(): void {
    void quizController.value?.check(fieldModelPath.value, selectedScalarValue.value);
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
                <FormScale
                    v-if="layout === 'scale'"
                    :id="id"
                    :model-value="selectedScalarValue"
                    :options="options"
                    :name="field.path"
                    :disabled="isControlDisabled"
                    :readonly="readonly"
                    :required="required"
                    :invalid="Boolean(invalid)"
                    :described-by="describedBy"
                    :stack-on="scaleStackOn"
                    :show-midpoint-label="scaleShowMidpointLabel"
                    :colorize="scaleColorize"
                    :reporting="scaleReporting"
                    @update:model-value="handleScaleUpdate"
                    @blur="emit('blur', $event)"
                    @focus="emit('focus', $event)"
                />

                <RadioGroupRoot
                    v-else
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
                                (isControlDisabled || isOptionCapacityDisabled(opt)) &&
                                    'cursor-not-allowed opacity-60',
                            )
                        "
                    >
                        <RadioGroupItem
                            :id="optionDomId(opt.value, idx)"
                            :value="String(opt.value)"
                            :disabled="isControlDisabled || isOptionCapacityDisabled(opt)"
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

                        <span class="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-2">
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
                            <FormCapacityBadge
                                v-if="getOptionCapacity(opt.value)"
                                :capacity="getOptionCapacity(opt.value)!"
                                :compact="true"
                            />
                        </span>
                    </label>
                </RadioGroupRoot>

                <div
                    v-if="(companionOtherSpec || allowOtherConfig) && isOtherSelected"
                    class="space-y-1"
                >
                    <label
                        :for="otherInputId"
                        class="text-fb-foreground block text-start text-xs font-medium"
                    >
                        {{ activeOtherLabel }}
                    </label>
                    <input
                        :id="otherInputId"
                        type="text"
                        data-slot="other-input"
                        :value="otherText"
                        :placeholder="activeOtherPlaceholder"
                        :maxlength="activeOtherMaxLength"
                        :disabled="disabled || remote.isWaiting.value || isQuizLocked"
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

                <p
                    v-if="capacityController?.warningMessage.value"
                    data-slot="capacity-warning"
                    role="alert"
                    class="text-fb-warning text-start text-xs font-medium"
                >
                    {{ capacityController.warningMessage.value }}
                </p>

                <span
                    v-if="props.field.capacity || capacityController"
                    data-slot="capacity-hold-status"
                    class="sr-only"
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                >
                    {{ capacityController?.holdAnnouncement.value ?? '' }}
                </span>

                <span
                    v-if="companionOtherSpec"
                    data-slot="choice-status"
                    class="sr-only"
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                >
                    {{ choice.liveAnnouncement.value }}
                </span>

                <span
                    v-if="quizController && props.field.quiz?.graded !== false"
                    data-slot="quiz-live-status"
                    class="sr-only"
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                >
                    {{ quizController.liveAnnouncement.value }}
                </span>

                <div v-if="showQuizCheckButton" class="pt-1">
                    <button
                        type="button"
                        data-form-action="quiz-check"
                        :disabled="!canCheckQuizAnswer"
                        class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex items-center rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-xs font-medium disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                        @click="handleCheckQuizAnswer"
                    >
                        Check answer
                    </button>
                </div>

                <div
                    v-if="quizResult"
                    ref="quizFeedbackEl"
                    tabindex="-1"
                    class="rounded-[var(--radius-fb-input)] focus:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >
                    <FormQuizFeedback
                        :result="quizResult"
                        :max-points="props.field.quiz?.points ?? null"
                        :show-points="quizController?.spec.value?.showPoints ?? true"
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
