import type { FieldSchema } from './schema';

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

export interface CalculatedFieldSchema extends Omit<FieldSchema, 'formula'> {
    component: 'calculated';
    formula: string | null;
    dependsOn: string[];
    format: DisplayFormat;
    emptyDisplay: string;
    announce: 'polite' | 'off';
}

export interface NativeConstraints {
    required?: boolean;
    maxlength?: number;
    minlength?: number;
    min?: number | string;
    max?: number | string;
    step?: number | 'any';
    pattern?: string;
    type?: 'text' | 'email' | 'url' | 'tel' | 'search' | 'number';
    inputmode?: 'none' | 'text' | 'decimal' | 'numeric' | 'tel' | 'search' | 'email' | 'url';
    autocomplete?: string;
    enterkeyhint?: 'enter' | 'done' | 'go' | 'next' | 'previous' | 'search' | 'send';
    spellcheck?: boolean;
    accept?: string;
    maxFileSizeKb?: number;
    maxFiles?: number;
}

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
