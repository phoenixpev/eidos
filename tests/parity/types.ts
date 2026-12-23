import type {
    ConditionAstV2,
    EngineJsonValue,
    FormulaErrorCodeV2,
    LookupTableSpec,
} from '../../resources/js/types/engine';

export type ParityCaseKind =
    | 'condition'
    | 'formula'
    | 'normalize'
    | 'canonical_number'
    | 'unit_convert'
    | 'recurrence_summary';

export interface ParityLookupTableSpec {
    type: 'map' | 'ranges';
    entries: LookupTableSpec['entries'];
    default: string | number | boolean | null;
    serverOnly?: boolean;
}

export interface ParityScopeEnv {
    row: string;
}

export interface ParityVariablesEnv {
    context?: Record<string, EngineJsonValue>;
    user?: Record<string, EngineJsonValue>;
}

export interface ParityEnv {
    timezone?: string;
    locale?: string;
    now?: string;
    variables?: ParityVariablesEnv;
    computed?: Record<string, EngineJsonValue>;
    lookupTables?: Record<string, ParityLookupTableSpec>;
    serverFlags?: Record<string, boolean>;
    hidden?: string[];
    scope?: ParityScopeEnv;
    allowServerOnly?: boolean;
    knownReferences?: string[];
}

export interface ParitySkipMap {
    php?: string;
    ts?: string;
}

interface ParityCaseMeta {
    id: string;
    description?: string;
    env?: ParityEnv;
    tags?: string[];
    since?: number;
    until?: number;
    skip?: ParitySkipMap;
}

interface ParityCaseBase extends ParityCaseMeta {
    state: Record<string, EngineJsonValue>;
}

export interface ConditionParityCase extends ParityCaseBase {
    kind: 'condition';
    ast: ConditionAstV2;
    expect: boolean;
}

export interface FormulaValueParityCase extends ParityCaseBase {
    kind: 'formula';
    expression: string;
    expect: EngineJsonValue;
    expectCanonical?: string;
    expectError?: never;
}

export interface FormulaErrorParityCase extends ParityCaseBase {
    kind: 'formula';
    expression: string;
    expectError: FormulaErrorCodeV2;
    expect?: never;
    expectCanonical?: never;
}

export type FormulaParityCase = FormulaValueParityCase | FormulaErrorParityCase;

export interface NormalizeParityCase extends ParityCaseBase {
    kind: 'normalize';
    input: EngineJsonValue;
    expect: EngineJsonValue;
}

export interface CanonicalNumberParityCase extends ParityCaseBase {
    kind: 'canonical_number';
    input: number;
    expect: string;
}

export interface UnitConvertParityCase extends ParityCaseMeta {
    kind: 'unit_convert';
    value: number;
    from: string;
    to: string;
    dimension?: string;
    precision?: number;
    tolerance?: number;
    expect: number;
    state?: Record<string, EngineJsonValue>;
}

export interface RecurrenceSummaryParityCase extends ParityCaseMeta {
    kind: 'recurrence_summary';
    rrule: string;
    allDay?: boolean;
    tzid?: string | null;
    exdatesCount?: number;
    expect: string;
    state?: Record<string, EngineJsonValue>;
}

export type ParityCase =
    | ConditionParityCase
    | FormulaParityCase
    | NormalizeParityCase
    | CanonicalNumberParityCase
    | UnitConvertParityCase
    | RecurrenceSummaryParityCase;

export interface ParityFixtureFile {
    format: 'fb-parity/1';
    suite: string;
    engineVersion: number;
    defaults?: ParityEnv;
    cases: ParityCase[];
}

export interface ParityRegistryFile {
    engineVersion: number;
    operators: string[];
    quantifiers: string[];
    combinators: string[];
    functions: string[];
    errorCodes: FormulaErrorCodeV2[];
}

export type ParityEvalResponse =
    | { ok: true; value: EngineJsonValue }
    | { ok: false; error: string; message?: string };
