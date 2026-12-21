<script lang="ts">
import type { Density, FormMode, FormSchema, ResponsiveSpan } from '../../types';

export type SkeletonNodeHint =
    | { kind: 'field'; span?: ResponsiveSpan | number; tall?: boolean; compact?: boolean }
    | { kind: 'section'; title?: boolean; children: SkeletonNodeHint[] }
    | { kind: 'tabs'; tabCount?: number; children: SkeletonNodeHint[] }
    | { kind: 'repeater'; rows?: number; columns?: number };

export interface FormSkeletonProps {
    schema?: FormSchema | null;
    layout?: SkeletonNodeHint[] | null;
    columns?: number;
    gap?: number;
    density?: Density;
    rows?: number;
    mode?: FormMode;
    showSteps?: boolean;
    showActions?: boolean;
    label?: string;
}
</script>

<script setup lang="ts">
import { computed, defineComponent, h, type PropType, type VNode } from 'vue';
import { cn } from '../../engine/cn';
import {
    COL_SPAN_CLASSES,
    DENSITY_CLASSES,
    resolveColSpanClasses,
    resolveGapClass,
    resolveGridColsClass,
} from '../../engine/theme';
import type { SchemaNode } from '../../types';

type ResolvedSkeletonNode =
    | {
          kind: 'field';
          span?: ResponsiveSpan | number | null;
          tall?: boolean;
          compact?: boolean;
      }
    | {
          kind: 'section';
          title?: boolean;
          span?: ResponsiveSpan | number | null;
          columns?: number;
          gap?: number;
          children: ResolvedSkeletonNode[];
      }
    | {
          kind: 'tabs';
          tabCount: number;
          span?: ResponsiveSpan | number | null;
          columns?: number;
          gap?: number;
          children: ResolvedSkeletonNode[];
      }
    | {
          kind: 'grid';
          span?: ResponsiveSpan | number | null;
          columns: number;
          gap: number;
          children: ResolvedSkeletonNode[];
      }
    | {
          kind: 'repeater';
          rows: number;
          columns: number;
          span?: ResponsiveSpan | number | null;
      };

const HIDDEN_FIELD_COMPONENTS = new Set<string>(['hidden', 'hidden_input']);
const TALL_FIELD_COMPONENTS = new Set<string>(['textarea', 'file', 'image']);
const COMPACT_FIELD_COMPONENTS = new Set<string>(['checkbox', 'toggle']);
const SECTION_COMPONENTS = new Set<string>(['section', 'fieldset']);
const REPEATER_LIKE_COMPONENTS = new Set<string>(['repeater', 'table_repeater', 'block_builder']);
const GRID_LIKE_COMPONENTS = new Set<string>(['grid', 'columns']);

// Literal slot string; Wave 2D.5a swaps to DATA_SLOT.formSkeleton.
const FORM_SKELETON_SLOT = 'form-skeleton';

const props = withDefaults(defineProps<FormSkeletonProps>(), {
    schema: null,
    layout: null,
    columns: undefined,
    gap: undefined,
    density: undefined,
    rows: 4,
    mode: undefined,
    showSteps: undefined,
    showActions: undefined,
    label: 'Loading form',
});

function clampInt(value: number, min: number, max: number): number {
    if (!Number.isFinite(value)) {
        return min;
    }
    return Math.min(max, Math.max(min, Math.round(value)));
}

function resolveSpanClass(
    span: ResponsiveSpan | number | null | undefined,
    gridColumns: number,
): string {
    if (typeof span === 'number') {
        const clamped = clampInt(span, 1, 12);
        return COL_SPAN_CLASSES.default[clamped] ?? 'col-span-12';
    }
    if (span) {
        return resolveColSpanClasses(span);
    }
    if (gridColumns <= 1) {
        return COL_SPAN_CLASSES.default[1] ?? 'col-span-1';
    }
    if (gridColumns >= 12) {
        return COL_SPAN_CLASSES.default[12] ?? 'col-span-12';
    }
    return COL_SPAN_CLASSES.default[clampInt(gridColumns, 1, 12)] ?? 'col-span-12';
}

function convertHints(hints: readonly SkeletonNodeHint[]): ResolvedSkeletonNode[] {
    return hints.map((hint): ResolvedSkeletonNode => {
        if (hint.kind === 'field') {
            return {
                kind: 'field',
                span: hint.span ?? null,
                tall: hint.tall === true,
                compact: hint.compact === true,
            };
        }
        if (hint.kind === 'section') {
            return {
                kind: 'section',
                title: hint.title ?? true,
                children: convertHints(hint.children),
            };
        }
        if (hint.kind === 'tabs') {
            return {
                kind: 'tabs',
                tabCount: clampInt(hint.tabCount ?? 3, 2, 6),
                children: convertHints(hint.children),
            };
        }
        return {
            kind: 'repeater',
            rows: clampInt(hint.rows ?? 2, 1, 5),
            columns: clampInt(hint.columns ?? 3, 1, 4),
        };
    });
}

function deriveFromSchemaNodes(
    nodes: readonly SchemaNode[],
    parentColumns: number,
    parentGap: number,
): { nodes: ResolvedSkeletonNode[]; stepCount: number } {
    const result: ResolvedSkeletonNode[] = [];
    let stepCount = 0;

    for (const node of nodes) {
        if (node.nodeType === 'display') {
            continue;
        }

        if (node.nodeType === 'field') {
            if (HIDDEN_FIELD_COMPONENTS.has(node.component)) {
                continue;
            }
            result.push({
                kind: 'field',
                span: node.columnSpan,
                tall: TALL_FIELD_COMPONENTS.has(node.component),
                compact: COMPACT_FIELD_COMPONENTS.has(node.component),
            });
            continue;
        }

        if (node.component === 'step') {
            stepCount += 1;
            // Mirror only the first step body to match visible wizard height.
            if (stepCount === 1) {
                const nested = deriveFromSchemaNodes(node.children, parentColumns, parentGap);
                result.push(...nested.nodes);
            }
            continue;
        }

        if (node.component === 'tabs') {
            const tabChildren = node.children.filter(
                (child) => child.nodeType === 'container' && child.component === 'tab',
            );
            const tabCount = clampInt(tabChildren.length > 0 ? tabChildren.length : 2, 2, 6);
            const firstTabBody =
                tabChildren[0]?.nodeType === 'container' ? tabChildren[0].children : node.children;
            const nested = deriveFromSchemaNodes(firstTabBody, parentColumns, parentGap);
            result.push({
                kind: 'tabs',
                tabCount,
                span: node.columnSpan,
                columns: parentColumns,
                gap: parentGap,
                children: nested.nodes,
            });
            continue;
        }

        if (node.component === 'tab') {
            const nested = deriveFromSchemaNodes(node.children, parentColumns, parentGap);
            result.push(...nested.nodes);
            continue;
        }

        if (SECTION_COMPONENTS.has(node.component)) {
            const nested = deriveFromSchemaNodes(node.children, parentColumns, parentGap);
            result.push({
                kind: 'section',
                title: Boolean(node.label),
                span: node.columnSpan,
                columns: parentColumns,
                gap: parentGap,
                children: nested.nodes,
            });
            continue;
        }

        if (REPEATER_LIKE_COMPONENTS.has(node.component)) {
            const visibleChildCount = node.children.filter(
                (child) =>
                    child.nodeType === 'field' && !HIDDEN_FIELD_COMPONENTS.has(child.component),
            ).length;
            result.push({
                kind: 'repeater',
                rows: 2,
                columns:
                    node.component === 'block_builder'
                        ? 1
                        : clampInt(visibleChildCount > 0 ? visibleChildCount : 2, 1, 4),
                span: node.columnSpan,
            });
            continue;
        }

        if (GRID_LIKE_COMPONENTS.has(node.component)) {
            const rawCols = node.props.columns;
            const rawGap = node.props.gap;
            const childCols =
                typeof rawCols === 'number' && Number.isFinite(rawCols)
                    ? clampInt(rawCols, 1, 12)
                    : parentColumns;
            const childGap =
                typeof rawGap === 'number' && Number.isFinite(rawGap)
                    ? clampInt(rawGap, 0, 12)
                    : parentGap;
            const nested = deriveFromSchemaNodes(node.children, childCols, childGap);
            stepCount += nested.stepCount;
            result.push({
                kind: 'grid',
                span: node.columnSpan,
                columns: childCols,
                gap: childGap,
                children: nested.nodes,
            });
            continue;
        }

        const nested = deriveFromSchemaNodes(node.children, parentColumns, parentGap);
        stepCount += nested.stepCount;
        result.push(...nested.nodes);
    }

    return { nodes: result, stepCount };
}

function buildDefaultNodes(rowCount: number, gridColumns: number): ResolvedSkeletonNode[] {
    const safeRows = clampInt(rowCount, 0, 24);
    const items: ResolvedSkeletonNode[] = [];

    for (let i = 0; i < safeRows; i += 1) {
        const isLastTall = safeRows >= 3 && i === safeRows - 1;
        let span: ResponsiveSpan | number = 12;

        if (gridColumns <= 1) {
            span = 1;
        } else if (gridColumns >= 12) {
            if (safeRows >= 4 && i > 0 && i < safeRows - 1) {
                span = { default: 12, sm: 6 };
            } else {
                span = 12;
            }
        } else if (gridColumns === 2) {
            span = isLastTall ? 2 : 1;
        } else {
            span = isLastTall ? gridColumns : 1;
        }

        items.push({
            kind: 'field',
            span,
            tall: isLastTall,
            compact: false,
        });
    }

    return items;
}

const effectiveColumns = computed<number>(() =>
    clampInt(props.columns ?? props.schema?.ui.columns ?? 12, 1, 12),
);

const effectiveGap = computed<number>(() =>
    clampInt(props.gap ?? props.schema?.ui.gap ?? 4, 0, 12),
);

const effectiveDensity = computed<Density>(
    () => props.density ?? props.schema?.ui.density ?? 'comfortable',
);

const effectiveMode = computed<FormMode>(
    () => props.mode ?? props.schema?.mode ?? 'single_page',
);

const derivedStructure = computed<{ nodes: ResolvedSkeletonNode[]; stepCount: number }>(() => {
    if (props.schema) {
        return deriveFromSchemaNodes(
            props.schema.schema,
            effectiveColumns.value,
            effectiveGap.value,
        );
    }
    if (props.layout && props.layout.length > 0) {
        return { nodes: convertHints(props.layout), stepCount: 0 };
    }
    return {
        nodes: buildDefaultNodes(props.rows, effectiveColumns.value),
        stepCount: 0,
    };
});

const stepPillCount = computed<number>(() => {
    if (derivedStructure.value.stepCount > 0) {
        return clampInt(derivedStructure.value.stepCount, 2, 6);
    }
    return 3;
});

const shouldShowSteps = computed<boolean>(() => {
    if (props.showSteps !== undefined) {
        return props.showSteps;
    }
    return effectiveMode.value === 'multi_step' || derivedStructure.value.stepCount > 0;
});

const shouldShowActions = computed<boolean>(() => {
    if (props.showActions !== undefined) {
        return props.showActions;
    }
    return effectiveMode.value !== 'view';
});

const densityStyles = computed(() => DENSITY_CLASSES[effectiveDensity.value]);

const inputHeightClass = computed<string>(() => {
    if (effectiveDensity.value === 'compact') {
        return 'h-8';
    }
    if (effectiveDensity.value === 'spacious') {
        return 'h-11';
    }
    return 'h-10';
});

const tallHeightClass = computed<string>(() => {
    if (effectiveDensity.value === 'compact') {
        return 'h-20';
    }
    if (effectiveDensity.value === 'spacious') {
        return 'h-28';
    }
    return 'h-24';
});

const SkeletonNodes = defineComponent({
    name: 'FormSkeletonNodes',
    props: {
        nodes: {
            type: Array as PropType<ResolvedSkeletonNode[]>,
            required: true,
        },
        gridColumns: {
            type: Number,
            required: true,
        },
        gridGap: {
            type: Number,
            required: true,
        },
        sectionPadding: {
            type: String,
            required: true,
        },
        inputHeight: {
            type: String,
            required: true,
        },
        tallHeight: {
            type: String,
            required: true,
        },
    },
    setup(localProps) {
        function renderList(
            nodes: readonly ResolvedSkeletonNode[],
            parentCols: number,
            parentGap: number,
        ): VNode[] {
            return nodes.map((node, index) => {
                const spanClass = resolveSpanClass(
                    node.kind === 'grid' ||
                        node.kind === 'section' ||
                        node.kind === 'tabs' ||
                        node.kind === 'repeater' ||
                        node.kind === 'field'
                        ? node.span
                        : null,
                    parentCols,
                );

                if (node.kind === 'field') {
                    if (node.compact) {
                        return h(
                            'div',
                            {
                                key: `field-${index}`,
                                class: cn('flex items-center gap-2 py-1', spanClass),
                                'data-slot': 'form-skeleton-field',
                                'data-skeleton-kind': 'compact',
                            },
                            [
                                h('div', {
                                    class: 'size-5 shrink-0 rounded bg-fb-surface-muted',
                                }),
                                h('div', {
                                    class: 'h-4 w-32 rounded bg-fb-surface-muted',
                                }),
                            ],
                        );
                    }

                    return h(
                        'div',
                        {
                            key: `field-${index}`,
                            class: cn('space-y-2', spanClass),
                            'data-slot': 'form-skeleton-field',
                            'data-skeleton-kind': node.tall ? 'tall' : 'default',
                        },
                        [
                            h('div', {
                                class: 'h-3.5 w-28 max-w-[60%] rounded bg-fb-surface-muted',
                            }),
                            h('div', {
                                class: cn(
                                    'w-full rounded-[var(--radius-fb-input)] bg-fb-surface-muted',
                                    node.tall ? localProps.tallHeight : localProps.inputHeight,
                                ),
                            }),
                        ],
                    );
                }

                if (node.kind === 'section') {
                    const childCols = node.columns ?? parentCols;
                    const childGap = node.gap ?? parentGap;
                    return h(
                        'div',
                        {
                            key: `section-${index}`,
                            class: cn(
                                'space-y-4 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface',
                                localProps.sectionPadding,
                                spanClass,
                            ),
                            'data-slot': 'form-skeleton-section',
                        },
                        [
                            node.title !== false
                                ? h('div', {
                                      class: 'h-5 w-40 max-w-[70%] rounded bg-fb-surface-muted',
                                  })
                                : null,
                            h(
                                'div',
                                {
                                    class: cn(
                                        'grid',
                                        resolveGridColsClass(childCols),
                                        resolveGapClass(childGap),
                                    ),
                                },
                                renderList(node.children, childCols, childGap),
                            ),
                        ],
                    );
                }

                if (node.kind === 'tabs') {
                    const childCols = node.columns ?? parentCols;
                    const childGap = node.gap ?? parentGap;
                    const tabPills: VNode[] = [];
                    for (let t = 0; t < node.tabCount; t += 1) {
                        tabPills.push(
                            h('div', {
                                key: `tab-${t}`,
                                class: cn(
                                    'h-8 w-24 rounded-[var(--radius-fb-input)]',
                                    t === 0 ? 'bg-fb-border-subtle' : 'bg-fb-surface-muted',
                                ),
                            }),
                        );
                    }

                    return h(
                        'div',
                        {
                            key: `tabs-${index}`,
                            class: cn('space-y-4', spanClass),
                            'data-slot': 'form-skeleton-tabs',
                        },
                        [
                            h(
                                'div',
                                {
                                    class: 'flex flex-wrap gap-2 border-b border-fb-border-subtle pb-2',
                                },
                                tabPills,
                            ),
                            h(
                                'div',
                                {
                                    class: cn(
                                        'grid',
                                        resolveGridColsClass(childCols),
                                        resolveGapClass(childGap),
                                    ),
                                },
                                renderList(node.children, childCols, childGap),
                            ),
                        ],
                    );
                }

                if (node.kind === 'grid') {
                    return h(
                        'div',
                        {
                            key: `grid-${index}`,
                            class: cn(
                                'grid',
                                resolveGridColsClass(node.columns),
                                resolveGapClass(node.gap),
                                spanClass,
                            ),
                            'data-slot': 'form-skeleton-grid',
                        },
                        renderList(node.children, node.columns, node.gap),
                    );
                }

                const repeaterRows: VNode[] = [];
                for (let r = 0; r < node.rows; r += 1) {
                    const cells: VNode[] = [];
                    for (let c = 0; c < node.columns; c += 1) {
                        cells.push(
                            h('div', {
                                key: `cell-${r}-${c}`,
                                class: cn(
                                    'w-full rounded-[var(--radius-fb-input)] bg-fb-surface-muted',
                                    localProps.inputHeight,
                                ),
                            }),
                        );
                    }
                    repeaterRows.push(
                        h(
                            'div',
                            {
                                key: `rep-row-${r}`,
                                class: cn(
                                    'grid gap-3 rounded-[var(--radius-fb-input)] border border-fb-border-subtle p-3',
                                    resolveGridColsClass(node.columns),
                                ),
                                'data-slot': 'form-skeleton-repeater-row',
                            },
                            cells,
                        ),
                    );
                }

                return h(
                    'div',
                    {
                        key: `repeater-${index}`,
                        class: cn('space-y-3', spanClass),
                        'data-slot': 'form-skeleton-repeater',
                    },
                    [
                        h('div', { class: 'h-4 w-36 rounded bg-fb-surface-muted' }),
                        ...repeaterRows,
                    ],
                );
            });
        }

        return () =>
            h(
                'div',
                {
                    class: cn(
                        'grid',
                        resolveGridColsClass(localProps.gridColumns),
                        resolveGapClass(localProps.gridGap),
                    ),
                },
                renderList(localProps.nodes, localProps.gridColumns, localProps.gridGap),
            );
    },
});
</script>

<template>
    <div
        role="status"
        aria-busy="true"
        :aria-label="props.label"
        :data-slot="FORM_SKELETON_SLOT"
        :data-density="effectiveDensity"
        :class="cn('motion-safe:animate-pulse', densityStyles.formGap)"
    >
        <span class="sr-only">{{ props.label }}</span>

        <div aria-hidden="true" :class="densityStyles.formGap">
            <div
                v-if="shouldShowSteps"
                data-slot="form-skeleton-steps"
                class="flex flex-wrap items-center gap-2 border-b border-fb-border-subtle pb-3"
            >
                <div
                    v-for="stepIdx in stepPillCount"
                    :key="stepIdx"
                    :class="
                        cn(
                            'h-8 w-28 rounded-full',
                            stepIdx === 1 ? 'bg-fb-border-subtle' : 'bg-fb-surface-muted',
                        )
                    "
                />
            </div>

            <SkeletonNodes
                :nodes="derivedStructure.nodes"
                :grid-columns="effectiveColumns"
                :grid-gap="effectiveGap"
                :section-padding="densityStyles.sectionPadding"
                :input-height="inputHeightClass"
                :tall-height="tallHeightClass"
            />

            <div
                v-if="shouldShowActions"
                data-slot="form-skeleton-actions"
                class="flex items-center justify-end gap-2 pt-2"
            >
                <div class="h-9 w-20 rounded-[var(--radius-fb-input)] bg-fb-surface-muted" />
                <div class="h-9 w-28 rounded-[var(--radius-fb-input)] bg-fb-surface-muted" />
            </div>
        </div>
    </div>
</template>
