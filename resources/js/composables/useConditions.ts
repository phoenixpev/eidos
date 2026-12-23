import {
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import {
    conditionHasRelativeDate,
    evaluateConditionV2,
} from '../engine/conditions';
import { civilFromDays, epochMsToLocalParts, localToUtcMs } from '../engine/dates';
import {
    evaluateCondition,
    normalizeToConditionAstV2,
    toEvaluationScope,
} from '../engine/evaluateCondition';
import { ENGINE_VERSION } from '../engine/version';
import type {
    ConditionAst,
    ConditionAstV2,
    ContainerSchema,
    DisplaySchema,
    EvaluationContext,
    FieldEffectiveState,
    FieldSchema,
    RepeaterRowScope,
} from '../types';

export interface EvaluatedContainerConditions {
    visible: boolean;
    disabled: boolean;
    readonly: boolean;
}

export interface UseConditionsOptions {
    engineVersion?: MaybeRefOrGetter<number>;
    evaluationContext?: (rowScope?: RepeaterRowScope | null) => EvaluationContext;
    onClockRollover?: () => void;
    clockVersion?: Ref<number>;
}

const MAX_MIDNIGHT_TIMEOUT_MS = 86_400_000 * 2;
const FALLBACK_ROLLOVER_MS = 60_000;
const MIDNIGHT_CUSHION_MS = 100;

function msUntilNextMidnight(nowMs: number, timezone: string): number {
    const parts = epochMsToLocalParts(nowMs, timezone);
    const nextDay = civilFromDays(parts.epochDays + 1);
    const nextMidnightMs = localToUtcMs(
        nextDay.year,
        nextDay.month,
        nextDay.day,
        0,
        0,
        0,
        0,
        timezone,
    );
    const delta = nextMidnightMs - nowMs;
    if (!Number.isFinite(delta) || delta <= 0) {
        return FALLBACK_ROLLOVER_MS;
    }
    return Math.min(delta + MIDNIGHT_CUSHION_MS, MAX_MIDNIGHT_TIMEOUT_MS);
}

export function useConditions(
    stateSource: MaybeRefOrGetter<Record<string, unknown>>,
    rowScopeSource?: MaybeRefOrGetter<RepeaterRowScope | null>,
    variablesSource?: MaybeRefOrGetter<Record<string, unknown>>,
    options: UseConditionsOptions = {},
) {
    const localClockTick = shallowRef(0);
    const clockVersion = options.clockVersion ?? localClockTick;

    let midnightTimer: ReturnType<typeof setTimeout> | null = null;
    let hasRelativeDateCondition = false;
    let disposed = false;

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

    function isV2Active(): boolean {
        if (options.engineVersion !== undefined) {
            return toValue(options.engineVersion) === ENGINE_VERSION;
        }
        return options.evaluationContext !== undefined;
    }

    function resolveContext(scope: RepeaterRowScope | null): EvaluationContext {
        if (options.evaluationContext) {
            return options.evaluationContext(scope);
        }
        return {
            state: getState(),
            scope: toEvaluationScope(scope),
            computed: getVariables(),
            variables: {
                context: {},
                user: { authenticated: false },
            },
            lookupTables: {},
            serverFlags: {},
            isHidden: () => false,
            engine: {
                timezone: 'UTC',
                locale: 'en',
                now: () => Date.now(),
            },
        };
    }

    function clearMidnightTimer(): void {
        if (midnightTimer !== null) {
            clearTimeout(midnightTimer);
            midnightTimer = null;
        }
    }

    function scheduleMidnightRollover(nowMs: number, timezone: string): void {
        if (disposed || midnightTimer !== null || !hasRelativeDateCondition) {
            return;
        }
        const delay = msUntilNextMidnight(nowMs, timezone);
        midnightTimer = setTimeout(() => {
            midnightTimer = null;
            if (disposed) {
                return;
            }
            clockVersion.value += 1;
            options.onClockRollover?.();
            if (hasRelativeDateCondition) {
                const ctx = resolveContext(null);
                scheduleMidnightRollover(ctx.engine.now(), ctx.engine.timezone);
            }
        }, delay);
    }

    function evalConditionInternal(
        condition: ConditionAst | ConditionAstV2 | null | undefined,
        defaultWhenNull: boolean,
        scope: RepeaterRowScope | null,
        state: Record<string, unknown>,
        variables: Record<string, unknown>,
        ctx: EvaluationContext | null,
    ): boolean {
        if (!condition) {
            return defaultWhenNull;
        }
        if (ctx !== null) {
            // Establish reactive dependency so Vue computeds re-evaluate at midnight rollover.
            void clockVersion.value;
            const normalized = normalizeToConditionAstV2(condition);
            if (!hasRelativeDateCondition && conditionHasRelativeDate(normalized)) {
                hasRelativeDateCondition = true;
                scheduleMidnightRollover(ctx.engine.now(), ctx.engine.timezone);
            }
            return evaluateConditionV2(normalized, ctx);
        }
        return evaluateCondition(condition, state, scope, defaultWhenNull, variables);
    }

    function evaluate(
        condition: ConditionAst | ConditionAstV2 | null | undefined,
        defaultWhenNull = true,
        rowScope?: RepeaterRowScope | null,
    ): boolean {
        const scope = getRowScope(rowScope);
        const ctx = isV2Active() ? resolveContext(scope) : null;
        return evalConditionInternal(
            condition,
            defaultWhenNull,
            scope,
            ctx ? ctx.state : getState(),
            ctx ? ctx.computed : getVariables(),
            ctx,
        );
    }

    function evaluateField(
        field: FieldSchema,
        evalOptions: {
            rowScope?: RepeaterRowScope | null;
            parentVisible?: boolean;
            parentDisabled?: boolean;
            parentReadonly?: boolean;
        } = {},
    ): FieldEffectiveState {
        const scope = getRowScope(evalOptions.rowScope);
        const ctx = isV2Active() ? resolveContext(scope) : null;
        const state = ctx ? ctx.state : getState();
        const variables = ctx ? ctx.computed : getVariables();
        const parentVisible = evalOptions.parentVisible ?? true;
        const parentDisabled = evalOptions.parentDisabled ?? false;
        const parentReadonly = evalOptions.parentReadonly ?? false;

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
            if (!evalConditionInternal(override.when, false, scope, state, variables, ctx)) {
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
            evalConditionInternal(field.conditions.visible, true, scope, state, variables, ctx);

        const condDisabled = evalConditionInternal(
            field.conditions.disabled,
            false,
            scope,
            state,
            variables,
            ctx,
        );
        const condReadonly = evalConditionInternal(
            field.conditions.readonly,
            false,
            scope,
            state,
            variables,
            ctx,
        );
        const condRequired = evalConditionInternal(
            field.conditions.required,
            false,
            scope,
            state,
            variables,
            ctx,
        );
        const fetchAllowed = evalConditionInternal(
            field.conditions.fetch,
            true,
            scope,
            state,
            variables,
            ctx,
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
        evalOptions: {
            rowScope?: RepeaterRowScope | null;
            parentVisible?: boolean;
            parentDisabled?: boolean;
            parentReadonly?: boolean;
        } = {},
    ): EvaluatedContainerConditions {
        const scope = getRowScope(evalOptions.rowScope);
        const ctx = isV2Active() ? resolveContext(scope) : null;
        const state = ctx ? ctx.state : getState();
        const variables = ctx ? ctx.computed : getVariables();
        const parentVisible = evalOptions.parentVisible ?? true;
        const parentDisabled = evalOptions.parentDisabled ?? false;
        const parentReadonly = evalOptions.parentReadonly ?? false;

        return {
            visible:
                parentVisible &&
                evalConditionInternal(
                    container.conditions.visible,
                    true,
                    scope,
                    state,
                    variables,
                    ctx,
                ),
            disabled:
                parentDisabled ||
                container.disabled ||
                evalConditionInternal(
                    container.conditions.disabled,
                    false,
                    scope,
                    state,
                    variables,
                    ctx,
                ),
            readonly:
                parentReadonly ||
                container.readonly ||
                evalConditionInternal(
                    container.conditions.readonly,
                    false,
                    scope,
                    state,
                    variables,
                    ctx,
                ),
        };
    }

    function evaluateDisplay(
        node: DisplaySchema,
        evalOptions: { rowScope?: RepeaterRowScope | null; parentVisible?: boolean } = {},
    ): { visible: boolean; props: Record<string, unknown> } {
        const scope = getRowScope(evalOptions.rowScope);
        const ctx = isV2Active() ? resolveContext(scope) : null;
        const state = ctx ? ctx.state : getState();
        const variables = ctx ? ctx.computed : getVariables();
        const parentVisible = evalOptions.parentVisible ?? true;

        let mergedProps: Record<string, unknown> = node.props;
        if (node.overrides.length > 0) {
            mergedProps = { ...node.props };
            for (const override of node.overrides) {
                if (evalConditionInternal(override.when, false, scope, state, variables, ctx)) {
                    Object.assign(mergedProps, override.attributes);
                }
            }
        }

        return {
            visible:
                parentVisible &&
                evalConditionInternal(node.conditions.visible, true, scope, state, variables, ctx),
            props: mergedProps,
        };
    }

    function dispose(): void {
        disposed = true;
        clearMidnightTimer();
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        evaluate,
        evaluateField,
        evaluateContainer,
        evaluateDisplay,
        clockVersion: readonly(clockVersion),
        dispose,
    };
}
