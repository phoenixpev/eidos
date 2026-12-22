export const ENGINE_VERSION = 2;

export const ENGINE_LIMITS = {
    maxConditionDepth: 32,
    maxConditionNodes: 1000,
    maxRegexPatternLength: 512,
    maxRegexSubjectLength: 10000,
    maxFormulaLength: 2000,
    maxParseDepth: 64,
    maxLookupEntries: 1000,
    maxWildcardItems: 10000,
} as const;
