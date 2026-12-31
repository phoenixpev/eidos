import {
    computed,
    getCurrentInstance,
    inject,
    provide,
    toValue,
    type ComputedRef,
    type InjectionKey,
    type MaybeRefOrGetter,
} from 'vue';
import {
    DEFAULT_BASE_HEADING_LEVEL,
    MAX_HEADING_LEVEL,
    MIN_HEADING_LEVEL,
} from '../registry/constants';
import { createRegistry } from '../registry/createRegistry';
import type {
    FormBuilderPluginContext,
    FormBuilderRegistry,
    FormBuilderRuntime,
    RepeaterRowScope,
} from '../types';

export const FORM_BUILDER_PLUGIN_KEY: InjectionKey<FormBuilderPluginContext> =
    Symbol('eidos:form-builder:plugin');

export const FORM_RUNTIME_KEY: InjectionKey<FormBuilderRuntime> =
    Symbol('eidos:form-builder:runtime');

export const HEADING_LEVEL_KEY: InjectionKey<ComputedRef<number>> =
    Symbol('eidos:form-builder:heading-level');

export const REPEATER_ROW_KEY: InjectionKey<ComputedRef<RepeaterRowScope | null>> =
    Symbol('eidos:form-builder:repeater-row');

export const IN_TABLE_REPEATER_CELL_KEY: InjectionKey<ComputedRef<boolean>> =
    Symbol('eidos:form-builder:in-table-repeater-cell');

export function clampHeadingLevel(level: number): number {
    if (!Number.isFinite(level)) {
        return DEFAULT_BASE_HEADING_LEVEL;
    }
    return Math.min(MAX_HEADING_LEVEL, Math.max(MIN_HEADING_LEVEL, Math.round(level)));
}

export function provideFormBuilderPlugin(context: FormBuilderPluginContext): FormBuilderPluginContext {
    provide(FORM_BUILDER_PLUGIN_KEY, context);
    return context;
}

export function useFormBuilderPlugin(): FormBuilderPluginContext {
    if (!getCurrentInstance()) {
        return { registry: createRegistry() };
    }
    return inject(FORM_BUILDER_PLUGIN_KEY, () => ({ registry: createRegistry() }), true);
}

export function useFormBuilderRegistry(): FormBuilderRegistry {
    return useFormBuilderPlugin().registry;
}

export function provideFormRuntime(runtime: FormBuilderRuntime): FormBuilderRuntime {
    provide(FORM_RUNTIME_KEY, runtime);
    return runtime;
}

export function useFormRuntime(): FormBuilderRuntime {
    if (!getCurrentInstance()) {
        throw new Error(
            '[@eidos/laravel-forms] useFormRuntime() requires an ancestor <FormProvider> or <FormRenderer>.',
        );
    }
    const runtime = inject(FORM_RUNTIME_KEY);
    if (!runtime) {
        throw new Error(
            '[@eidos/laravel-forms] useFormRuntime() requires an ancestor <FormProvider> or <FormRenderer>.',
        );
    }
    return runtime;
}

export function useOptionalFormRuntime(): FormBuilderRuntime | null {
    if (!getCurrentInstance()) {
        return null;
    }
    return inject(FORM_RUNTIME_KEY, null);
}

export function provideHeadingLevel(
    level: MaybeRefOrGetter<number> = DEFAULT_BASE_HEADING_LEVEL,
): ComputedRef<number> {
    const clamped = computed(() => clampHeadingLevel(toValue(level)));
    provide(HEADING_LEVEL_KEY, clamped);
    return clamped;
}

export function useHeadingLevel(): ComputedRef<number> {
    if (!getCurrentInstance()) {
        return computed(() => DEFAULT_BASE_HEADING_LEVEL);
    }
    return inject(
        HEADING_LEVEL_KEY,
        () => computed(() => DEFAULT_BASE_HEADING_LEVEL),
        true,
    );
}

/**
 * Computes the next nested heading level (clamped to 6) and provides it to descendants.
 */
export function useNextHeadingLevel(): ComputedRef<number> {
    const parent = useHeadingLevel();
    const next = computed(() => clampHeadingLevel(parent.value + 1));
    provide(HEADING_LEVEL_KEY, next);
    return next;
}

export function provideRepeaterRow(
    scope: MaybeRefOrGetter<RepeaterRowScope | null>,
): ComputedRef<RepeaterRowScope | null> {
    const current = computed(() => toValue(scope));
    provide(REPEATER_ROW_KEY, current);
    return current;
}

export function useRepeaterRow(): ComputedRef<RepeaterRowScope | null> {
    if (!getCurrentInstance()) {
        return computed(() => null);
    }
    return inject(
        REPEATER_ROW_KEY,
        () => computed(() => null),
        true,
    );
}

export function provideInTableRepeaterCell(
    inCell: MaybeRefOrGetter<boolean> = true,
): ComputedRef<boolean> {
    const current = computed(() => Boolean(toValue(inCell)));
    provide(IN_TABLE_REPEATER_CELL_KEY, current);
    return current;
}

export function useInTableRepeaterCell(): ComputedRef<boolean> {
    if (!getCurrentInstance()) {
        return computed(() => false);
    }
    return inject(
        IN_TABLE_REPEATER_CELL_KEY,
        () => computed(() => false),
        true,
    );
}
