import { toValue, type MaybeRefOrGetter } from 'vue';
import { evaluateCondition } from '../engine/evaluateCondition';
import type {
    ConditionAst,
    ContainerSchema,
    DisplaySchema,
    FieldEffectiveState,
    FieldSchema,
    RepeaterRowScope,
} from '../types';

export interface EvaluatedContainerConditions {
    visible: boolean;
    disabled: boolean;
    readonly: boolean;
}

export function useConditions(
    stateSource: MaybeRefOrGetter<Record<string, unknown>>,
    rowScopeSource?: MaybeRefOrGetter<RepeaterRowScope | null>,
    variablesSource?: MaybeRefOrGetter<Record<string, unknown>>,
) {
    function getState(): Record<string, unknown> {
        return toValue(stateSource);
    }

    function getVariables(): Record<string, unknown> {
        return variablesSource ? toValue(variablesSource) : {};
    }

    function getRowScope(override?: RepeaterRowScope | null): RepeaterRowScope | null {
        if (override !== undefined) {
            return override;
        }
        return rowScopeSource ? toValue(rowScopeSource) : null;
    }

    function evaluate(
        condition: ConditionAst | null | undefined,
        defaultWhenNull = true,
        rowScope?: RepeaterRowScope | null,
    ): boolean {
        return evaluateCondition(
            condition,
            getState(),
            getRowScope(rowScope),
            defaultWhenNull,
            getVariables(),
        );
    }

    function evaluateField(
        field: FieldSchema,
        options: {
            rowScope?: RepeaterRowScope | null;
            parentVisible?: boolean;
            parentDisabled?: boolean;
            parentReadonly?: boolean;
        } = {},
    ): FieldEffectiveState {
        const state = getState();
        const scope = getRowScope(options.rowScope);
        const variables = getVariables();
        const parentVisible = options.parentVisible ?? true;
        const parentDisabled = options.parentDisabled ?? false;
        const parentReadonly = options.parentReadonly ?? false;

        let label = field.label;
        let placeholder = field.placeholder;
        let hint = field.hint;
        let tooltip = field.tooltip;
        let prefix = field.prefix;
        let suffix = field.suffix;
        let icon = field.icon;
        let optionsList = field.options;
        let wrapperClass = field.wrapperClass;
        let inputClass = field.inputClass;
        let required = field.required;
        let disabled = field.disabled;
        let readonly = field.readonly;

        for (const override of field.overrides) {
            if (!evaluateCondition(override.when, state, scope, false, variables)) {
                continue;
            }
            const attrs = override.attributes;
            if (attrs.label !== undefined) label = attrs.label;
            if (attrs.placeholder !== undefined) placeholder = attrs.placeholder;
            if (attrs.hint !== undefined) hint = attrs.hint;
            if (attrs.tooltip !== undefined) tooltip = attrs.tooltip;
            if (attrs.prefix !== undefined) prefix = attrs.prefix;
            if (attrs.suffix !== undefined) suffix = attrs.suffix;
            if (attrs.icon !== undefined) icon = attrs.icon;
            if (attrs.options !== undefined) optionsList = attrs.options;
            if (attrs.wrapperClass !== undefined) wrapperClass = attrs.wrapperClass;
            if (attrs.inputClass !== undefined) inputClass = attrs.inputClass;
            if (attrs.required !== undefined) required = attrs.required;
            if (attrs.disabled !== undefined) disabled = attrs.disabled;
            if (attrs.readonly !== undefined) readonly = attrs.readonly;
        }

        const visible =
            parentVisible &&
            evaluateCondition(field.conditions.visible, state, scope, true, variables);

        const condDisabled = evaluateCondition(
            field.conditions.disabled,
            state,
            scope,
            false,
            variables,
        );
        const condReadonly = evaluateCondition(
            field.conditions.readonly,
            state,
            scope,
            false,
            variables,
        );
        const condRequired = evaluateCondition(
            field.conditions.required,
            state,
            scope,
            false,
            variables,
        );
        const fetchAllowed = evaluateCondition(
            field.conditions.fetch,
            state,
            scope,
            true,
            variables,
        );

        return {
            visible,
            disabled: parentDisabled || disabled || condDisabled,
            readonly: parentReadonly || readonly || condReadonly,
            required: required || condRequired,
            fetchAllowed,
            label,
            placeholder,
            hint,
            tooltip,
            prefix,
            suffix,
            icon,
            options: optionsList,
            wrapperClass,
            inputClass,
        };
    }

    function evaluateContainer(
        container: ContainerSchema,
        options: {
            rowScope?: RepeaterRowScope | null;
            parentVisible?: boolean;
            parentDisabled?: boolean;
            parentReadonly?: boolean;
        } = {},
    ): EvaluatedContainerConditions {
        const state = getState();
        const scope = getRowScope(options.rowScope);
        const variables = getVariables();
        const parentVisible = options.parentVisible ?? true;
        const parentDisabled = options.parentDisabled ?? false;
        const parentReadonly = options.parentReadonly ?? false;

        return {
            visible:
                parentVisible &&
                evaluateCondition(container.conditions.visible, state, scope, true, variables),
            disabled:
                parentDisabled ||
                container.disabled ||
                evaluateCondition(container.conditions.disabled, state, scope, false, variables),
            readonly:
                parentReadonly ||
                container.readonly ||
                evaluateCondition(container.conditions.readonly, state, scope, false, variables),
        };
    }

    function evaluateDisplay(
        node: DisplaySchema,
        options: { rowScope?: RepeaterRowScope | null; parentVisible?: boolean } = {},
    ): { visible: boolean; props: Record<string, unknown> } {
        const state = getState();
        const scope = getRowScope(options.rowScope);
        const variables = getVariables();
        const parentVisible = options.parentVisible ?? true;

        let mergedProps: Record<string, unknown> = node.props;
        if (node.overrides.length > 0) {
            mergedProps = { ...node.props };
            for (const override of node.overrides) {
                if (evaluateCondition(override.when, state, scope, false, variables)) {
                    Object.assign(mergedProps, override.attributes);
                }
            }
        }

        return {
            visible:
                parentVisible &&
                evaluateCondition(node.conditions.visible, state, scope, true, variables),
            props: mergedProps,
        };
    }

    return {
        evaluate,
        evaluateField,
        evaluateContainer,
        evaluateDisplay,
    };
}
