import { computed, toValue, type MaybeRefOrGetter } from 'vue';
import {
    buildFieldCountId,
    buildFieldErrorId,
    buildFieldFeedbackId,
    buildFieldHintId,
    buildFieldId,
    buildFieldWarningId,
} from '../engine/id';
import { applyMask, unmaskValue } from '../engine/mask';
import { resolveFieldModelPath } from '../engine/path';
import type { ActionableErrorPayload, FieldSchema, RepeaterRowScope } from '../types';
import { useFormRuntime, useRepeaterRow } from './context';

export interface UseFieldOptions {
    parentVisible?: MaybeRefOrGetter<boolean>;
    parentDisabled?: MaybeRefOrGetter<boolean>;
    parentReadonly?: MaybeRefOrGetter<boolean>;
    rowScope?: MaybeRefOrGetter<RepeaterRowScope | null>;
}

export function useField<TValue = unknown>(
    fieldSource: MaybeRefOrGetter<FieldSchema>,
    options: UseFieldOptions = {},
) {
    const runtime = useFormRuntime();
    const injectedRowScope = useRepeaterRow();

    const field = computed(() => toValue(fieldSource));

    const rowScope = computed<RepeaterRowScope | null>(() => {
        return options.rowScope !== undefined ? toValue(options.rowScope) : injectedRowScope.value;
    });

    const path = computed(() => resolveFieldModelPath(field.value.path, rowScope.value));

    const id = computed(() => buildFieldId(runtime.schema.value.id, path.value));
    const hintId = computed(() => buildFieldHintId(id.value));
    const errorId = computed(() => buildFieldErrorId(id.value));
    const warningId = computed(() => buildFieldWarningId(id.value));
    const feedbackId = computed(() => buildFieldFeedbackId(id.value));
    const countId = computed(() => buildFieldCountId(id.value));

    const effective = computed(() =>
        runtime.getFieldState(
            field.value,
            rowScope.value,
            options.parentVisible !== undefined ? toValue(options.parentVisible) : true,
            options.parentDisabled !== undefined ? toValue(options.parentDisabled) : false,
            options.parentReadonly !== undefined ? toValue(options.parentReadonly) : false,
        ),
    );

    const errorDisplay = computed(() => {
        return field.value.errorDisplay ?? runtime.schema.value.ui.errorDisplay;
    });

    const rawErrors = computed(() => runtime.getErrors(path.value));

    const errors = computed<string[]>(() => {
        const list = rawErrors.value;
        if (list.length === 0) {
            return [];
        }
        return errorDisplay.value.strategy === 'first' ? list.slice(0, 1) : list;
    });

    const hasError = computed(() => rawErrors.value.length > 0);
    const warnings = computed<string[]>(() => runtime.getWarnings(path.value));
    const hasWarning = computed(
        () => !hasError.value && warnings.value.some((msg) => msg.trim().length > 0),
    );
    const positiveFeedback = computed<string | null>(() =>
        !hasError.value && !hasWarning.value ? runtime.getPositiveFeedback(path.value) : null,
    );
    const infoFeedback = computed<string | null>(() =>
        !hasError.value ? runtime.getInfoFeedback(path.value) : null,
    );
    const actionableErrors = computed<ActionableErrorPayload[]>(() =>
        runtime.getActionableErrors(path.value),
    );
    const touched = computed(() => runtime.isTouched(path.value));
    const isTouchedByUser = computed(() => runtime.isTouchedByUser(path.value));
    const dirty = computed(() => runtime.isFieldDirty(path.value));

    const value = computed<TValue>({
        get: () => runtime.getValue(path.value) as TValue,
        set: (nextValue: TValue) => {
            runtime.setValue(path.value, nextValue, field.value, { source: 'user' });
        },
    });

    const displayValue = computed<string>(() => {
        const current = runtime.getValue(path.value);
        const asString = current === null || current === undefined ? '' : String(current);
        return field.value.inputMask ? applyMask(asString, field.value.inputMask) : asString;
    });

    function onMaskedInput(rawInput: string): void {
        const mask = field.value.inputMask;
        if (!mask) {
            runtime.setValue(path.value, rawInput, field.value, { source: 'user' });
            return;
        }
        const masked = applyMask(rawInput, mask);
        const stored = field.value.unmaskOnSubmit ? unmaskValue(masked, mask) : masked;
        runtime.setValue(path.value, stored, field.value, { source: 'user' });
    }

    const ariaDescribedBy = computed<string | undefined>(() => {
        const ids: string[] = [];
        if (effective.value.hint) {
            ids.push(hintId.value);
        }
        if (hasError.value && errorDisplay.value.placement !== 'summary_only') {
            ids.push(errorId.value);
        }
        if (hasWarning.value) {
            ids.push(warningId.value);
        }
        if (positiveFeedback.value?.trim() || infoFeedback.value?.trim()) {
            ids.push(feedbackId.value);
        }
        return ids.length > 0 ? ids.join(' ') : undefined;
    });

    const ariaInvalid = computed<'true' | undefined>(() => (hasError.value ? 'true' : undefined));
    const ariaRequired = computed<'true' | undefined>(() =>
        effective.value.required ? 'true' : undefined,
    );

    const labelPosition = computed(() => {
        return field.value.labelPosition ?? runtime.schema.value.ui.labelPosition;
    });

    function onBlur(): void {
        runtime.handleFieldBlur(path.value, field.value);
    }

    function validate(): Promise<boolean> {
        return runtime.validateFields([path.value]);
    }

    function resetToDefault(): void {
        runtime.resetFieldToDefault(path.value, field.value, rowScope.value);
    }

    return {
        field,
        path,
        id,
        hintId,
        errorId,
        warningId,
        feedbackId,
        countId,
        effective,
        value,
        displayValue,
        onMaskedInput,
        rawErrors,
        errors,
        errorDisplay,
        hasError,
        warnings,
        hasWarning,
        positiveFeedback,
        infoFeedback,
        actionableErrors,
        touched,
        isTouchedByUser,
        dirty,
        ariaDescribedBy,
        ariaInvalid,
        ariaRequired,
        labelPosition,
        onBlur,
        validate,
        resetToDefault,
    };
}
