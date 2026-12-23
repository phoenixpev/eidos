/**
 * Pure ES2022, framework-free, DOM-free core types for @eidos/form-builder-core.
 * Structurally compatible with @eidos/laravel-forms schema, engine, and dev-tooling types.
 */

export type FieldPath = string;

export type ComparisonOp = 'equals' | 'not_equals' | 'gt' | 'gte' | 'lt' | 'lte';
export type StringSetOp =
    | 'in'
    | 'not_in'
    | 'contains'
    | 'not_contains'
    | 'starts_with'
    | 'ends_with';
export type PresenceOp = 'filled' | 'empty' | 'is_true' | 'is_false';
export type DateOp = 'before' | 'after' | 'on_or_before' | 'on_or_after';
export type WindowOp = 'within_last_days' | 'within_next_days';
export type LengthOp =
    | 'length_eq'
    | 'length_gt'
    | 'length_gte'
    | 'length_lt'
    | 'length_lte';
export type QuantifierOp = 'any' | 'all' | 'none';

export type RelativeDate =
    | { relative: 'today'; offsetDays?: number }
    | { relative: 'now'; offsetMinutes?: number };

export type DateOperand = string | RelativeDate;

export type JsonValue =
    | string
    | number
    | boolean
    | null
    | JsonValue[]
    | { [k: string]: JsonValue };

export type ContextScalar = string | number | boolean | null;
export type ContextValue = ContextScalar | ContextScalar[];

export interface SchemaVariables {
    context: Record<string, ContextValue>;
    user: Record<string, ContextValue> & { authenticated: boolean };
}

export type LookupTableSpec =
    | {
          type: 'map';
          entries: Record<string, string | number | boolean | null>;
          default: unknown;
      }
    | {
          type: 'ranges';
          entries: Array<[number, string | number | boolean | null]>;
          default: unknown;
      };

export type EngineValue = string | number | boolean | null | EngineValue[];

export type EngineJsonValue =
    | string
    | number
    | boolean
    | null
    | EngineJsonValue[]
    | { [key: string]: EngineJsonValue };

/** Exactly one of `value` / `valueField`. */
export type ConditionOperand<T> =
    | { value: T; valueField?: never }
    | { valueField: FieldPath; value?: never };

export type ConditionAstV2 =
    | { op: 'and' | 'or'; rules: ConditionAstV2[] }
    | { op: 'not'; rule: ConditionAstV2 }
    | { op: 'const'; value: boolean }
    | { op: 'server'; key: string }
    | ({ op: 'equals' | 'not_equals'; field: FieldPath; ci?: boolean } & ConditionOperand<JsonValue>)
    | ({ op: 'gt' | 'gte' | 'lt' | 'lte'; field: FieldPath } & ConditionOperand<number | string>)
    | { op: 'in' | 'not_in'; field: FieldPath; value: JsonValue[]; ci?: boolean }
    | ({
          op: 'contains' | 'not_contains' | 'starts_with' | 'ends_with';
          field: FieldPath;
          ci?: boolean;
      } & ConditionOperand<string | number | boolean>)
    | { op: 'regex'; field: FieldPath; value: string; flags?: 'i' }
    | { op: PresenceOp; field: FieldPath }
    | ({ op: DateOp; field: FieldPath } & ConditionOperand<DateOperand>)
    | { op: WindowOp; field: FieldPath; value: number }
    | {
          op: 'between';
          field: FieldPath;
          value: [number | DateOperand | null, number | DateOperand | null];
      }
    | ({ op: LengthOp; field: FieldPath } & ConditionOperand<number>)
    | { op: QuantifierOp; field: FieldPath; where: ConditionAstV2 }
    | ({
          op: 'count';
          field: FieldPath;
          cmp: ComparisonOp;
          where?: ConditionAstV2;
      } & ConditionOperand<number>)
    | {
          op: 'count';
          field: FieldPath;
          cmp: 'between';
          value: [number | null, number | null];
          where?: ConditionAstV2;
      };

export type ConditionOpV2 = ConditionAstV2['op'];
export type ConditionNodeV2<O extends ConditionOpV2> = Extract<ConditionAstV2, { op: O }>;

export interface EngineSchema {
    version: number;
    timezone: string;
    locale: string;
    serverNow: string;
    normalizeStrings: boolean;
}

export interface EngineRuntimeConfig {
    timezone: string;
    locale: string;
    now: () => number;
}

export interface EvaluationScope {
    rowPath: string;
    index: number;
    parent?: EvaluationScope;
}

export interface EvaluationContext {
    state: Record<string, unknown>;
    scope?: EvaluationScope;
    computed: Record<string, unknown>;
    variables: SchemaVariables;
    lookupTables: Record<string, LookupTableSpec>;
    serverFlags: Record<string, boolean>;
    isHidden: (concretePath: string) => boolean;
    engine: EngineRuntimeConfig;
}

export type ServerConditionPending = 'keep_last' | 'assume_true' | 'assume_false';

export interface ServerConditionSpec {
    dependsOn: string[];
    debounceMs: number;
    pending: ServerConditionPending;
    scope: string | null;
    value?: boolean;
    values?: Record<string, boolean>;
}

export type DisplayFormat =
    | {
          kind: 'number';
          decimals: number;
          prefix?: string | null;
          suffix?: string | null;
          locale?: string | null;
      }
    | {
          kind: 'percent';
          decimals: number;
          locale?: string | null;
      }
    | {
          kind: 'date';
          pattern: string;
          locale?: string | null;
      }
    | { kind: 'text' };

export interface RepeaterCountFrom {
    field: string;
    shrink: 'confirm_if_filled' | 'silent';
    debounceMs: number;
}

export type FormulaErrorCodeV2 =
    | 'E_PARSE'
    | 'E_UNKNOWN_FUNCTION'
    | 'E_ARITY'
    | 'E_UNKNOWN_REFERENCE'
    | 'E_UNKNOWN_TABLE'
    | 'E_TABLE_ORDER'
    | 'E_WILDCARD_CONTEXT'
    | 'E_SERVER_ONLY'
    | 'E_SCOPE'
    | 'E_FORMAT'
    | 'E_DEPTH';

export type FormulaBinaryOpV2 =
    | '+'
    | '-'
    | '*'
    | '/'
    | '%'
    | '=='
    | '!='
    | '<'
    | '<='
    | '>'
    | '>='
    | '&&'
    | '||';

export type FormulaUnaryOpV2 = '!' | '-';

export type FormulaAstV2 =
    | { type: 'literal'; value: number | string | boolean | null }
    | { type: 'ref'; path: string }
    | { type: 'unary'; op: FormulaUnaryOpV2; arg: FormulaAstV2 }
    | { type: 'binary'; op: FormulaBinaryOpV2; left: FormulaAstV2; right: FormulaAstV2 }
    | { type: 'call'; name: string; args: FormulaAstV2[] };

export interface LocaleDataEntry {
    decimal: string;
    group: string;
    grouping: number[];
    months: string[];
    monthsShort: string[];
    weekdays: string[];
    weekdaysShort: string[];
    am: string;
    pm: string;
}

export interface LocaleDataFile {
    version: number;
    fallback: string;
    locales: Record<string, LocaleDataEntry>;
}

export interface EngineRegistry {
    version: number;
    operators: string[];
    leafOperators: string[];
    functions: string[];
    errorCodes: FormulaErrorCodeV2[];
}

export type CustomFormulaFunction = (...args: EngineValue[]) => EngineValue;

export interface EvaluateConditionV2Options {
    onUnknownOperator?: (op: string) => void;
}

export interface EvaluateFormulaV2Options {
    customFunctions?: Record<string, CustomFormulaFunction>;
    maxWildcardItems?: number;
    onError?: (error: Error) => void;
}

// ---------------------------------------------------------------------------
// Minimal schema/runtime types shared by pure engine helpers
// ---------------------------------------------------------------------------

export type ConditionOperator =
    | 'equals'
    | 'not_equals'
    | 'in'
    | 'not_in'
    | 'gt'
    | 'gte'
    | 'lt'
    | 'lte'
    | 'filled'
    | 'empty'
    | 'is_true'
    | 'is_false'
    | 'contains'
    | 'not_contains'
    | 'starts_with'
    | 'ends_with'
    | 'regex';

export interface ConditionLeaf {
    op: ConditionOperator;
    field: string;
    value?: unknown;
}

export interface ConditionAnd {
    and: ConditionAst[];
}

export interface ConditionOr {
    or: ConditionAst[];
}

export interface ConditionNot {
    not: ConditionAst;
}

export type ConditionAst = ConditionLeaf | ConditionAnd | ConditionOr | ConditionNot;

export type ClearWhenHidden = 'on_hidden' | 'on_hidden_container' | 'on_submit' | 'never';

export interface RepeaterRowScope {
    path: string;
    index: number;
    row: Record<string, unknown>;
    parent: RepeaterRowScope | null;
}

export type StepStatus = 'active' | 'complete' | 'incomplete' | 'has-errors' | 'skipped';

export interface StepEarlyEndState {
    fromStep: string;
    outcome: string | null;
    message: string | null;
    submitAction: string | null;
}

export type StepJumpRule =
    | {
          type: 'jump';
          target: string;
          when: ConditionAst;
      }
    | {
          type: 'end_early';
          outcome: string | null;
          message: string | null;
          submitAction: string | null;
          when: ConditionAst;
      };

export type FormulaBinaryOp = FormulaBinaryOpV2;
export type FormulaUnaryOp = '-' | '+' | '!';

export type FormulaAst =
    | { type: 'literal'; value: number | string | boolean | null }
    | { type: 'ref'; path: string }
    | { type: 'var'; name: string }
    | { type: 'unary'; op: FormulaUnaryOp; arg: FormulaAst }
    | { type: 'binary'; op: FormulaBinaryOp; left: FormulaAst; right: FormulaAst }
    | { type: 'call'; fn: string; args: FormulaAst[] };

export interface FormulaDependencies {
    fields: string[];
    variables: string[];
}

export interface ComputedVariableSchema {
    name: string;
    expression: string;
    ast: FormulaAst;
    dependencies: FormulaDependencies;
}

export interface FieldFormulaConfig {
    expression: string;
    ast: FormulaAst;
    dependencies: FormulaDependencies;
}

export type FieldDefaultFromConfig =
    | {
          kind: 'field';
          source: string;
          map: Record<string, unknown> | null;
          fallback: unknown;
          showResetAction: boolean;
      }
    | {
          kind: 'formula';
          expression: string;
          ast: FormulaAst;
          dependencies: FormulaDependencies;
          showResetAction: boolean;
      };

export interface ConditionOverrideLike {
    when: ConditionAst;
    attributes: object;
}

export interface FieldConditionsLike {
    visible: ConditionAst | null;
    disabled: ConditionAst | null;
    readonly: ConditionAst | null;
    required: ConditionAst | null;
    fetch: ConditionAst | null;
}

export interface ContainerConditionsLike {
    visible: ConditionAst | null;
    disabled: ConditionAst | null;
    readonly: ConditionAst | null;
}

export interface DisplayConditionsLike {
    visible: ConditionAst | null;
}

export interface FieldSchemaLike {
    nodeType: 'field';
    component: string;
    name: string;
    path: string;
    label: string;
    placeholder?: string | null;
    hint?: string | null;
    tooltip?: string | null;
    prefix?: string | null;
    suffix?: string | null;
    clearWhenHidden: ClearWhenHidden | null;
    conditions: FieldConditionsLike;
    overrides: ConditionOverrideLike[];
    props: Record<string, unknown>;
    remote: { dependsOn: string[] } | null;
    formula?: FieldFormulaConfig | string | null;
    defaultFrom?: FieldDefaultFromConfig | null;
    lookup?: { mapsTo: string[]; dependsOn: string[] } | null;
    dependsOn?: string[];
}

export interface ContainerSchemaLike {
    nodeType: 'container';
    component: string;
    name: string;
    path: string;
    label: string | null;
    description?: string | null;
    conditions: ContainerConditionsLike;
    props: Record<string, unknown>;
    children: SchemaNodeLike[];
    countFrom?: RepeaterCountFrom | null;
}

export interface DisplaySchemaLike {
    nodeType: 'display';
    component: string;
    name: string;
    path: string;
    conditions: DisplayConditionsLike;
    overrides: ConditionOverrideLike[];
    props: Record<string, unknown>;
}

export type SchemaNodeLike = FieldSchemaLike | ContainerSchemaLike | DisplaySchemaLike;

export interface BlockDefinitionSchemaLike {
    type: string;
    label: string;
    description: string | null;
    icon: string | null;
    maxInstances: number | null;
    conditions: {
        visible: ConditionAst | null;
    };
    children: SchemaNodeLike[];
}

export interface FormSchemaLike {
    id: string;
    schema: SchemaNodeLike[];
    computedVariables?: ComputedVariableSchema[];
    serverConditions?: Record<string, ServerConditionSpec>;
}

// ---------------------------------------------------------------------------
// Calendar & unit registry types
// ---------------------------------------------------------------------------

export type DurationUnit =
    | 'years'
    | 'months'
    | 'weeks'
    | 'days'
    | 'hours'
    | 'minutes'
    | 'seconds';

export type DurationStorage = 'seconds' | 'iso8601';

export type DurationWire = Partial<Record<DurationUnit, number>>;

export type FirstDayOfWeek = 0 | 1 | 2 | 3 | 4 | 5 | 6;

export type UnitDimension =
    | 'length'
    | 'mass'
    | 'volume'
    | 'temperature'
    | 'area'
    | 'speed'
    | 'data'
    | 'time';

export interface UnitDefinition {
    key: string;
    dimension: UnitDimension | (string & {});
    factor: number;
    offset: number;
    symbol: string;
    label: string;
    labelKey?: string;
}

export interface UnitRegistryFile {
    version: number;
    dimensions: Record<string, { base: string }>;
    units: UnitDefinition[];
}

// ---------------------------------------------------------------------------
// Dependency graph types
// ---------------------------------------------------------------------------

export const GRAPH_EDGE_KINDS = [
    'condition.visible',
    'condition.hidden',
    'condition.disabled',
    'condition.readonly',
    'condition.required',
    'condition.fetch',
    'condition.override',
    'formula',
    'remote.depends_on',
    'lookup.maps_to',
    'default_from',
    'piping',
    'count_from',
    'server_condition',
] as const;

export type GraphEdgeKind = (typeof GRAPH_EDGE_KINDS)[number];

export const VALUE_FLOW_EDGE_KINDS: readonly GraphEdgeKind[] = [
    'formula',
    'lookup.maps_to',
    'default_from',
    'count_from',
];

export type GraphNodeType = 'field' | 'computed' | 'container';

export interface GraphNode {
    id: string;
    type: GraphNodeType;
    label: string;
    ghost?: boolean;
}

export interface GraphEdge {
    from: string;
    to: string;
    kind: GraphEdgeKind;
}

export type GraphCycleSeverity = 'error' | 'warning';

export interface GraphCycle {
    nodeIds: string[];
    severity: GraphCycleSeverity;
}

export interface DependencyGraph {
    nodes: GraphNode[];
    edges: GraphEdge[];
    cycles: GraphCycle[];
}
