import type {
    ConditionAst,
    ConditionAstV2,
    ContainerSchemaLike,
    EvaluationContext,
    RepeaterRowScope,
    StepEarlyEndState,
    StepJumpRule,
    StepStatus,
} from '../types';
import { evaluateCondition } from './evaluateCondition';
import { isConditionAst, isPlainObject } from './path';

export const MAX_STEP_TRANSITIONS = 32;

export type StepTransitionResult =
    | { kind: 'next'; target: string }
    | { kind: 'jump'; target: string }
    | {
          kind: 'end_early';
          fromStep: string;
          outcome: string | null;
          message: string | null;
          submitAction: string | null;
      }
    | { kind: 'complete' };

function normalizeOptionalString(value: unknown): string | null {
    if (typeof value !== 'string') {
        return null;
    }
    const trimmed = value.trim();
    return trimmed.length > 0 ? trimmed : null;
}

function parseStepJumpRules(raw: unknown): StepJumpRule[] {
    if (!Array.isArray(raw)) {
        return [];
    }

    const rules: StepJumpRule[] = [];
    for (const item of raw) {
        if (!isPlainObject(item) || !isConditionAst(item.when)) {
            continue;
        }
        const when = item.when;
        if (item.type === 'jump' && typeof item.target === 'string' && item.target.trim() !== '') {
            rules.push({
                type: 'jump',
                target: item.target.trim(),
                when,
            });
            continue;
        }
        if (item.type === 'end_early') {
            rules.push({
                type: 'end_early',
                outcome: normalizeOptionalString(item.outcome),
                message: normalizeOptionalString(item.message),
                submitAction: normalizeOptionalString(item.submitAction),
                when,
            });
        }
    }

    return rules;
}

export interface StepTransitionOptions {
    evaluationContext?: (rowScope?: RepeaterRowScope | null) => EvaluationContext;
    evaluateCondition?: (
        condition: ConditionAst | ConditionAstV2 | null | undefined,
        state: Record<string, unknown>,
        rowScope: RepeaterRowScope | null,
        defaultWhenNull: boolean,
        variables: Record<string, unknown>,
    ) => boolean;
}

/**
 * Evaluates a single-hop forward step transition from `currentStep`.
 * Parity-locked with PHP `Eidos\Forms\Conditions\StepBranchEvaluator`.
 */
export function resolveNextStepTransition(
    currentStep: ContainerSchemaLike,
    visibleSteps: readonly ContainerSchemaLike[],
    stepHistory: readonly string[],
    state: Record<string, unknown>,
    variables: Record<string, unknown> = {},
    options?: StepTransitionOptions,
): StepTransitionResult {
    const visibleSet = new Set(visibleSteps.map((step) => step.name));
    const historySet = new Set(stepHistory);
    const rules = parseStepJumpRules(currentStep.props?.jumpRules);

    for (const rule of rules) {
        const matched = options?.evaluateCondition
            ? options.evaluateCondition(rule.when, state, null, false, variables)
            : options?.evaluationContext
              ? evaluateCondition(rule.when, options.evaluationContext(null))
              : evaluateCondition(rule.when, state, null, false, variables);
        if (!matched) {
            continue;
        }

        if (rule.type === 'end_early') {
            return {
                kind: 'end_early',
                fromStep: currentStep.name,
                outcome: rule.outcome,
                message: rule.message,
                submitAction: rule.submitAction,
            };
        }

        // Safety guards: ignore targets that are hidden/missing, self-loops, or already in history (cycle guard).
        if (
            !visibleSet.has(rule.target) ||
            rule.target === currentStep.name ||
            historySet.has(rule.target)
        ) {
            continue;
        }

        return { kind: 'jump', target: rule.target };
    }

    const currentIndex = visibleSteps.findIndex((step) => step.name === currentStep.name);
    if (currentIndex !== -1) {
        for (let i = currentIndex + 1; i < visibleSteps.length; i += 1) {
            const candidate = visibleSteps[i];
            if (candidate && !historySet.has(candidate.name)) {
                return { kind: 'next', target: candidate.name };
            }
        }
    }

    return { kind: 'complete' };
}

/**
 * Removes step names that are no longer visible and deduplicates while preserving order.
 */
export function pruneStepHistory(
    stepHistory: readonly string[],
    visibleStepNames: ReadonlySet<string>,
): string[] {
    const seen = new Set<string>();
    const pruned: string[] = [];

    for (const name of stepHistory) {
        if (visibleStepNames.has(name) && !seen.has(name)) {
            seen.add(name);
            pruned.push(name);
        }
    }

    return pruned;
}

/**
 * Resolves display status for a step button in Wizard/Conversational navigation.
 */
export function resolveStepStatus(
    stepName: string,
    visibleSteps: readonly ContainerSchemaLike[],
    activeStep: string | null,
    stepHistory: readonly string[],
    errorCount: number,
    earlyEnd: StepEarlyEndState | null,
): StepStatus {
    if (errorCount > 0) {
        return 'has-errors';
    }

    if (activeStep === stepName && earlyEnd === null) {
        return 'active';
    }

    const historyIdx = stepHistory.indexOf(stepName);
    if (historyIdx !== -1) {
        if (earlyEnd !== null) {
            return 'complete';
        }
        const activeIdx = activeStep !== null ? stepHistory.indexOf(activeStep) : -1;
        if (activeIdx !== -1 && historyIdx < activeIdx) {
            return 'complete';
        }
        if (activeIdx === -1 && stepName !== activeStep) {
            return 'complete';
        }
    }

    if (earlyEnd !== null && historyIdx === -1) {
        return 'skipped';
    }

    if (historyIdx === -1 && stepHistory.length >= 2) {
        const indexByName = new Map<string, number>();
        visibleSteps.forEach((step, idx) => {
            indexByName.set(step.name, idx);
        });
        const stepIdx = indexByName.get(stepName);
        if (stepIdx !== undefined) {
            for (let i = 0; i < stepHistory.length - 1; i += 1) {
                const prevName = stepHistory[i];
                const nextName = stepHistory[i + 1];
                const prevIdx = prevName !== undefined ? indexByName.get(prevName) : undefined;
                const nextIdx = nextName !== undefined ? indexByName.get(nextName) : undefined;
                if (prevIdx !== undefined && nextIdx !== undefined) {
                    const low = Math.min(prevIdx, nextIdx);
                    const high = Math.max(prevIdx, nextIdx);
                    if (stepIdx > low && stepIdx < high) {
                        return 'skipped';
                    }
                }
            }
        }
    }

    return 'incomplete';
}
