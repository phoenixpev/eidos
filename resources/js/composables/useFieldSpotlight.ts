import {
    getCurrentInstance,
    getCurrentScope,
    nextTick,
    onMounted,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { buildFieldId, buildSectionId } from '../engine/id';
import { getBlockBuilderKeys, getBlockDefinitions, isBlockBuilderNode, isSafeKey } from '../engine/path';
import { buildQueryParamUrl } from '../engine/urlSafety';
import { REPEATER_COMPONENTS } from '../registry/constants';
import type { FormBuilderRuntime, SchemaNode } from '../types';
import { useOptionalFormRuntime } from './context';

export interface UseFieldSpotlightOptions {
    runtime?: FormBuilderRuntime | null;
    queryParam?: string | null;
    root?: MaybeRefOrGetter<HTMLElement | null | undefined>;
    highlightDurationMs?: number;
    stickyOffsetPaddingPx?: number;
    clearQueryAfterFocus?: boolean;
}

export interface UseFieldSpotlightReturn {
    activeSpotlightPath: Readonly<Ref<string | null>>;
    spotlight: (fieldPath: string) => Promise<boolean>;
    clearSpotlight: () => void;
}

const MAX_SPOTLIGHT_PATH_LENGTH = 256;
const CONTROL_CHAR_RE = /[\x00-\x1F\x7F]/;
const SAFE_PATH_RE = /^[A-Za-z0-9_$-]+(?:\.[A-Za-z0-9_$-]+)*$/;
const HIGHLIGHT_CLASSES = ['ring-2', 'ring-fb-ring', 'ring-offset-2'] as const;
const FOCUSABLE_SELECTOR =
    'input:not([type="hidden"]):not([disabled]):not([tabindex="-1"]):not(.sr-only), select:not([disabled]):not([tabindex="-1"]):not(.sr-only), textarea:not([disabled]):not([tabindex="-1"]):not(.sr-only), button:not([disabled]):not([tabindex="-1"]):not(.sr-only), [tabindex]:not([tabindex="-1"]):not([disabled]):not(.sr-only)';

/**
 * Escapes an arbitrary string for safe use inside a CSS attribute selector value.
 * Uses native `CSS.escape()` when available and falls back to strict CSSOM escaping.
 */
export function escapeCssAttrValue(value: string): string {
    if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
        return CSS.escape(value);
    }

    const str = String(value);
    const length = str.length;
    let result = '';

    for (let index = 0; index < length; index += 1) {
        const codeUnit = str.charCodeAt(index);
        if (codeUnit === 0x0000) {
            result += '\uFFFD';
            continue;
        }
        if (
            (codeUnit >= 0x0001 && codeUnit <= 0x001f) ||
            codeUnit === 0x007f ||
            (index === 0 && codeUnit >= 0x0030 && codeUnit <= 0x0039) ||
            (index === 1 && codeUnit >= 0x0030 && codeUnit <= 0x0039 && str.charCodeAt(0) === 0x002d)
        ) {
            result += `\\${codeUnit.toString(16)} `;
            continue;
        }
        if (index === 0 && length === 1 && codeUnit === 0x002d) {
            result += `\\${str.charAt(index)}`;
            continue;
        }
        if (
            codeUnit >= 0x0080 ||
            codeUnit === 0x002d ||
            codeUnit === 0x005f ||
            (codeUnit >= 0x0030 && codeUnit <= 0x0039) ||
            (codeUnit >= 0x0041 && codeUnit <= 0x005a) ||
            (codeUnit >= 0x0061 && codeUnit <= 0x007a)
        ) {
            result += str.charAt(index);
            continue;
        }
        result += `\\${str.charAt(index)}`;
    }

    return result;
}

function isValidSpotlightPath(path: unknown): path is string {
    if (typeof path !== 'string' || path.length === 0 || path.length > MAX_SPOTLIGHT_PATH_LENGTH) {
        return false;
    }
    if (CONTROL_CHAR_RE.test(path) || !SAFE_PATH_RE.test(path)) {
        return false;
    }
    return path.split('.').every((segment) => isSafeKey(segment));
}

interface SpotlightTarget {
    stepName: string | null;
    isSection: boolean;
}

function findSpotlightTarget(
    nodes: readonly SchemaNode[],
    targetPath: string,
    currentStepName: string | null = null,
    scopePrefix = '',
): SpotlightTarget | null {
    for (const node of nodes) {
        if (node.nodeType === 'display') {
            continue;
        }

        const baseNodePath = node.path.startsWith('$.') ? node.path.slice(2) : node.path;
        const effectivePath = scopePrefix
            ? baseNodePath
                ? `${scopePrefix}.${baseNodePath}`
                : scopePrefix
            : baseNodePath;

        if (node.nodeType === 'field') {
            if (effectivePath === targetPath || node.path === targetPath) {
                return { stepName: currentStepName, isSection: false };
            }
            continue;
        }

        const nextStepName = node.component === 'step' ? node.name : currentStepName;

        if (
            node.component === 'section' &&
            (effectivePath === targetPath || node.path === targetPath || node.name === targetPath)
        ) {
            return { stepName: currentStepName, isSection: true };
        }

        if (effectivePath === targetPath || node.path === targetPath) {
            return { stepName: nextStepName, isSection: node.component === 'section' };
        }

        if (REPEATER_COMPONENTS.has(node.component)) {
            const prefix = `${effectivePath}.`;
            if (targetPath.startsWith(prefix)) {
                const match = targetPath.slice(prefix.length).match(/^(\d+)(?:\.(.*))?$/);
                if (match && match[1] !== undefined) {
                    if (!match[2]) {
                        return { stepName: nextStepName, isSection: false };
                    }
                    const found = findSpotlightTarget(
                        node.children,
                        targetPath,
                        nextStepName,
                        `${effectivePath}.${match[1]}`,
                    );
                    if (found) {
                        return found;
                    }
                }
            }
            continue;
        }

        if (isBlockBuilderNode(node)) {
            const { dataKey } = getBlockBuilderKeys(node);
            const prefix = `${effectivePath}.`;
            if (targetPath.startsWith(prefix)) {
                const match = targetPath.slice(prefix.length).match(/^(\d+)\.([^.]+)(?:\.(.*))?$/);
                if (match && match[1] !== undefined && match[2] === dataKey) {
                    if (!match[3]) {
                        return { stepName: nextStepName, isSection: false };
                    }
                    const itemScopePrefix = `${effectivePath}.${match[1]}.${dataKey}`;
                    for (const block of getBlockDefinitions(node)) {
                        const found = findSpotlightTarget(
                            block.children,
                            targetPath,
                            nextStepName,
                            itemScopePrefix,
                        );
                        if (found) {
                            return found;
                        }
                    }
                }
            }
            continue;
        }

        const found = findSpotlightTarget(node.children, targetPath, nextStepName, scopePrefix);
        if (found) {
            return found;
        }
    }

    return null;
}

function measureStickyHeight(el: HTMLElement | null): number {
    if (!el || typeof window === 'undefined' || typeof window.getComputedStyle !== 'function') {
        return 0;
    }
    const style = window.getComputedStyle(el);
    if (style.position !== 'sticky' && style.position !== 'fixed') {
        return 0;
    }
    const rect = el.getBoundingClientRect();
    return Number.isFinite(rect.height) ? Math.max(0, Math.ceil(rect.height)) : 0;
}

function parsePixelValue(raw: string): number {
    const parsed = Number.parseFloat(raw);
    return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
}

export function useFieldSpotlight(
    options: UseFieldSpotlightOptions = {},
): UseFieldSpotlightReturn {
    const runtime = options.runtime ?? useOptionalFormRuntime();
    const queryParam = options.queryParam === undefined ? 'focus' : options.queryParam;
    const highlightDurationMs = options.highlightDurationMs ?? 2000;
    const stickyOffsetPaddingPx = options.stickyOffsetPaddingPx ?? 16;
    const clearQueryAfterFocus = options.clearQueryAfterFocus ?? false;

    const activeSpotlightPath = shallowRef<string | null>(null);
    let highlightTimer: ReturnType<typeof setTimeout> | null = null;
    let activeEl: HTMLElement | null = null;
    let addedClasses: string[] = [];
    let addedTabIndex = false;
    let previousScrollMarginTop = '';
    let previousScrollMarginBottom = '';
    let disposed = false;

    function clearSpotlight(): void {
        if (highlightTimer !== null) {
            clearTimeout(highlightTimer);
            highlightTimer = null;
        }
        if (activeEl) {
            activeEl.removeAttribute('data-spotlight');
            for (const cls of addedClasses) {
                activeEl.classList.remove(cls);
            }
            if (addedTabIndex) {
                activeEl.removeAttribute('tabindex');
                addedTabIndex = false;
            }
            activeEl.style.scrollMarginTop = previousScrollMarginTop;
            activeEl.style.scrollMarginBottom = previousScrollMarginBottom;
            activeEl = null;
            addedClasses = [];
            previousScrollMarginTop = '';
            previousScrollMarginBottom = '';
        }
        activeSpotlightPath.value = null;
    }

    async function spotlight(fieldPath: string): Promise<boolean> {
        if (disposed || typeof document === 'undefined' || !runtime) {
            return false;
        }
        if (!isValidSpotlightPath(fieldPath)) {
            return false;
        }

        const target = findSpotlightTarget(runtime.schema.value.schema, fieldPath);
        if (!target) {
            return false;
        }

        clearSpotlight();

        if (target.stepName !== null && runtime.activeStep.value !== target.stepName) {
            const switched = await runtime.goToStep(target.stepName, { skipValidation: true });
            if (!switched) {
                return false;
            }
            await nextTick();
        }

        runtime.requestRevealPath(fieldPath);
        await nextTick();
        await nextTick();

        if (disposed) {
            return false;
        }

        const scopeEl = toValue(options.root) ?? null;
        const queryRoot: ParentNode = scopeEl ?? document;

        const primaryId = target.isSection
            ? buildSectionId(runtime.schema.value.id, fieldPath)
            : buildFieldId(runtime.schema.value.id, fieldPath);
        let foundEl = document.getElementById(primaryId);
        if (foundEl && scopeEl && !scopeEl.contains(foundEl)) {
            foundEl = null;
        }

        if (!foundEl) {
            const escaped = escapeCssAttrValue(fieldPath);
            foundEl = queryRoot.querySelector<HTMLElement>(`[data-form-field="${escaped}"]`);
        }

        if (!foundEl) {
            return false;
        }

        const scrollTarget =
            foundEl.closest<HTMLElement>('[data-slot="field-wrapper"]') ?? foundEl;

        let stickyFooterHeight = 0;
        const actionAreas = queryRoot.querySelectorAll<HTMLElement>('[data-slot="action-area"]');
        for (const area of actionAreas) {
            stickyFooterHeight = Math.max(stickyFooterHeight, measureStickyHeight(area));
        }

        let stickyHeaderHeight = 0;
        const headerCandidates = document.querySelectorAll<HTMLElement>('header, [data-sticky-header]');
        for (const header of headerCandidates) {
            const h = measureStickyHeight(header);
            if (h > 0 && header.getBoundingClientRect().top <= 16) {
                stickyHeaderHeight = Math.max(stickyHeaderHeight, h);
            }
        }

        const computedMarginTop =
            typeof window !== 'undefined' && typeof window.getComputedStyle === 'function'
                ? parsePixelValue(window.getComputedStyle(scrollTarget).scrollMarginTop)
                : 0;
        const topMargin = Math.max(
            stickyOffsetPaddingPx,
            computedMarginTop,
            stickyHeaderHeight > 0 ? stickyHeaderHeight + stickyOffsetPaddingPx : 0,
        );
        const bottomMargin = Math.max(
            stickyOffsetPaddingPx,
            stickyFooterHeight > 0 ? stickyFooterHeight + stickyOffsetPaddingPx : 0,
        );

        previousScrollMarginTop = scrollTarget.style.scrollMarginTop;
        previousScrollMarginBottom = scrollTarget.style.scrollMarginBottom;
        scrollTarget.style.scrollMarginTop = `${topMargin}px`;
        scrollTarget.style.scrollMarginBottom = `${bottomMargin}px`;

        const reduceMotion =
            typeof window !== 'undefined' &&
            typeof window.matchMedia === 'function' &&
            window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (typeof scrollTarget.scrollIntoView === 'function') {
            scrollTarget.scrollIntoView({
                behavior: reduceMotion ? 'auto' : 'smooth',
                block: 'center',
            });
        }

        const focusTarget = target.isSection
            ? foundEl
            : foundEl.matches(FOCUSABLE_SELECTOR)
              ? foundEl
              : (foundEl.querySelector<HTMLElement>(FOCUSABLE_SELECTOR) ?? scrollTarget);
        if (focusTarget === scrollTarget && !focusTarget.hasAttribute('tabindex')) {
            focusTarget.setAttribute('tabindex', '-1');
            addedTabIndex = true;
        }
        focusTarget.focus?.({ preventScroll: true });

        scrollTarget.setAttribute('data-spotlight', 'true');
        const nextAdded: string[] = [];
        for (const cls of HIGHLIGHT_CLASSES) {
            if (!scrollTarget.classList.contains(cls)) {
                scrollTarget.classList.add(cls);
                nextAdded.push(cls);
            }
        }
        activeEl = scrollTarget;
        addedClasses = nextAdded;
        activeSpotlightPath.value = fieldPath;

        if (highlightDurationMs > 0) {
            highlightTimer = setTimeout(() => {
                highlightTimer = null;
                clearSpotlight();
            }, highlightDurationMs);
        }

        if (clearQueryAfterFocus && queryParam && typeof window !== 'undefined') {
            const nextUrl = buildQueryParamUrl(window.location.href, queryParam, null);
            if (nextUrl !== null) {
                window.history.replaceState(window.history.state, '', nextUrl);
            }
        }

        return true;
    }

    if (queryParam && getCurrentInstance()) {
        onMounted(() => {
            if (typeof window === 'undefined') {
                return;
            }
            const focusValue = new URLSearchParams(window.location.search).get(queryParam);
            if (focusValue) {
                void spotlight(focusValue);
            }
        });
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            clearSpotlight();
        });
    }

    return {
        activeSpotlightPath: readonly(activeSpotlightPath),
        spotlight,
        clearSpotlight,
    };
}
