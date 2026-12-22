<script setup lang="ts">
import { computed } from 'vue';
import {
    useFormBuilderRegistry,
    useFormRuntime,
    useRepeaterRow,
} from '../../composables/context';
import { useConditions } from '../../composables/useConditions';
import { cn } from '../../engine/cn';
import { toEvaluationScope } from '../../engine/evaluateCondition';
import { resolveColSpanClasses, resolveColStartClasses } from '../../engine/theme';
import { ENGINE_VERSION } from '../../engine/version';
import type {
    ContainerSchema,
    DisplaySchema,
    FieldSchema,
    RepeaterRowScope,
    SchemaNode,
} from '../../types';
import FormField from './FormField.vue';

const HIDDEN_FIELD_COMPONENTS = new Set<string>(['hidden', 'hidden_input']);

const props = withDefaults(
    defineProps<{
        node: SchemaNode;
        parentVisible?: boolean;
        parentDisabled?: boolean;
        parentReadonly?: boolean;
        rowScope?: RepeaterRowScope | null;
    }>(),
    {
        parentVisible: true,
        parentDisabled: false,
        parentReadonly: false,
        rowScope: undefined,
    },
);

const runtime = useFormRuntime();
const registry = useFormBuilderRegistry();
const injectedRowScope = useRepeaterRow();
const conditions = useConditions(
    () => runtime.values,
    undefined,
    () => runtime.computedVariables.value,
    {
        engineVersion: () =>
            runtime.schema.value.engine?.version === ENGINE_VERSION ? ENGINE_VERSION : 1,
        evaluationContext: (scope) =>
            runtime.evaluationContext
                ? runtime.evaluationContext(scope ?? null)
                : {
                      state: runtime.values,
                      scope: toEvaluationScope(scope ?? null),
                      computed: runtime.computedVariables.value,
                      variables: runtime.variables?.value ?? {
                          context: {},
                          user: { authenticated: false },
                      },
                      lookupTables: runtime.schema.value.lookupTables ?? {},
                      serverFlags: runtime.serverConditions?.flags ?? {},
                      isHidden: () => false,
                      engine: {
                          timezone:
                              runtime.schema.value.engine?.timezone ??
                              runtime.schema.value.ui.timezone ??
                              'UTC',
                          locale: runtime.schema.value.engine?.locale ?? 'en',
                          now: () => Date.now() + (runtime.serverClockSkewMs?.value ?? 0),
                      },
                  },
    },
);

const effectiveRowScope = computed<RepeaterRowScope | null>(() => {
    return props.rowScope !== undefined ? props.rowScope : injectedRowScope.value;
});

const fieldNode = computed<FieldSchema | null>(() =>
    props.node.nodeType === 'field' ? props.node : null,
);

const displayNode = computed<DisplaySchema | null>(() =>
    props.node.nodeType === 'display' ? props.node : null,
);

const containerNode = computed<ContainerSchema | null>(() =>
    props.node.nodeType === 'container' ? props.node : null,
);

const fieldState = computed(() => {
    if (!fieldNode.value) {
        return null;
    }
    return runtime.getFieldState(
        fieldNode.value,
        effectiveRowScope.value,
        props.parentVisible,
        props.parentDisabled,
        props.parentReadonly,
    );
});

const displayEval = computed(() => {
    if (!displayNode.value) {
        return null;
    }
    return conditions.evaluateDisplay(displayNode.value, {
        rowScope: effectiveRowScope.value,
        parentVisible: props.parentVisible,
    });
});

const mergedDisplayNode = computed<DisplaySchema | null>(() => {
    if (!displayNode.value || !displayEval.value) {
        return null;
    }
    return {
        ...displayNode.value,
        props: displayEval.value.props,
    };
});

const containerState = computed(() => {
    if (!containerNode.value) {
        return null;
    }
    return runtime.getContainerState(
        containerNode.value,
        effectiveRowScope.value,
        props.parentVisible,
        props.parentDisabled,
        props.parentReadonly,
    );
});

const isHiddenInput = computed<boolean>(() => {
    return fieldNode.value !== null && HIDDEN_FIELD_COMPONENTS.has(fieldNode.value.component);
});

const displayComponent = computed(() => {
    if (!displayNode.value) {
        return null;
    }
    return registry.resolveDisplay(displayNode.value.component);
});

const layoutComponent = computed(() => {
    if (!containerNode.value) {
        return null;
    }
    return registry.resolveLayout(containerNode.value.component);
});

const gridCellClasses = computed<string>(() =>
    cn(
        'min-w-0',
        resolveColSpanClasses(props.node.columnSpan),
        resolveColStartClasses('columnStart' in props.node ? props.node.columnStart : null),
    ),
);
</script>

<template>
    <template v-if="fieldNode && fieldState?.visible">
        <FormField
            v-if="isHiddenInput"
            :field="fieldNode"
            :row-scope="props.rowScope"
            :parent-visible="props.parentVisible"
            :parent-disabled="props.parentDisabled"
            :parent-readonly="props.parentReadonly"
        />
        <div v-else :class="gridCellClasses">
            <FormField
                :field="fieldNode"
                :row-scope="props.rowScope"
                :parent-visible="props.parentVisible"
                :parent-disabled="props.parentDisabled"
                :parent-readonly="props.parentReadonly"
            />
        </div>
    </template>

    <template v-else-if="mergedDisplayNode && displayEval?.visible">
        <div :class="gridCellClasses">
            <component
                :is="displayComponent"
                v-if="displayComponent"
                :node="mergedDisplayNode"
            />
            <div
                v-else
                role="note"
                class="rounded-[var(--radius-fb-input)] border border-fb-warning/40 bg-fb-surface-muted px-3 py-2 text-xs text-fb-muted"
            >
                Unregistered display component: {{ mergedDisplayNode.component }}
            </div>
        </div>
    </template>

    <template v-else-if="containerNode && containerState?.visible">
        <div :class="gridCellClasses">
            <component
                :is="layoutComponent"
                v-if="layoutComponent"
                :node="containerNode"
                :parent-visible="containerState.visible"
                :parent-disabled="containerState.disabled"
                :parent-readonly="containerState.readonly"
                :row-scope="props.rowScope"
            />
            <div
                v-else
                role="note"
                class="rounded-[var(--radius-fb-input)] border border-fb-warning/40 bg-fb-surface-muted px-3 py-2 text-xs text-fb-muted"
            >
                Unregistered layout component: {{ containerNode.component }}
            </div>
        </div>
    </template>
</template>
