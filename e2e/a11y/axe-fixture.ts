import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
    test as base,
    expect,
    type ConsoleMessage,
    type Locator,
    type Page,
    type Response,
    type TestInfo,
} from '@playwright/test';

export const WCAG_TAGS = [
    'wcag2a',
    'wcag2aa',
    'wcag21a',
    'wcag21aa',
    'wcag22aa',
] as const;

const AXE_PACKAGE: string = '@axe-core/playwright';
const ALLOWLIST_PATH = path.join(path.dirname(fileURLToPath(import.meta.url)), 'allowlist.json');

export interface BrowserErrorBag {
    pageErrors: string[];
    consoleErrors: string[];
}

export interface AllowlistEntry {
    ruleId: string;
    reason: string;
    trackingRef: string;
    selector?: string;
    routes?: string[];
}

interface AllowlistDocument {
    version: number;
    entries: AllowlistEntry[];
}

interface AxeNodeLike {
    target?: ReadonlyArray<string | string[]>;
}

export interface AxeViolationLike {
    id: string;
    impact?: string | null;
    description?: string;
    helpUrl?: string;
    nodes: readonly AxeNodeLike[];
}

interface AxeResultsLike {
    violations: readonly AxeViolationLike[];
}

interface AxeBuilderLike {
    withTags(tags: string[]): AxeBuilderLike;
    include(selector: string): AxeBuilderLike;
    exclude(selector: string): AxeBuilderLike;
    analyze(): Promise<AxeResultsLike>;
}

type AxeBuilderConstructor = new (options: { page: Page }) => AxeBuilderLike;

interface OptionalAxeLoadResult {
    available: true;
    AxeBuilder: AxeBuilderConstructor;
}

interface OptionalAxeUnavailableResult {
    available: false;
    reason: string;
}

export interface AxeAuditOptions {
    include?: readonly string[];
    exclude?: readonly string[];
    tags?: readonly string[];
}

export interface AxeAuditOutcome {
    ran: boolean;
    skippedReason: string | null;
    violations: readonly AxeViolationLike[];
    suppressedCount: number;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isStringArray(value: unknown): value is string[] {
    return Array.isArray(value) && value.every((item) => typeof item === 'string');
}

function isAllowlistEntry(value: unknown): value is AllowlistEntry {
    if (!isRecord(value)) {
        return false;
    }
    if (
        typeof value.ruleId !== 'string' ||
        value.ruleId.trim().length === 0 ||
        typeof value.reason !== 'string' ||
        typeof value.trackingRef !== 'string'
    ) {
        return false;
    }
    if (value.selector !== undefined && typeof value.selector !== 'string') {
        return false;
    }
    if (value.routes !== undefined && !isStringArray(value.routes)) {
        return false;
    }
    return true;
}

function readAllowlist(): AllowlistDocument {
    const raw = fs.readFileSync(ALLOWLIST_PATH, 'utf8');
    const parsed: unknown = JSON.parse(raw);
    if (!isRecord(parsed) || !Array.isArray(parsed.entries)) {
        throw new Error(`Invalid a11y allowlist format at ${ALLOWLIST_PATH}.`);
    }
    const entries: AllowlistEntry[] = [];
    for (const candidate of parsed.entries) {
        if (!isAllowlistEntry(candidate)) {
            throw new Error(`Invalid allowlist entry in ${ALLOWLIST_PATH}.`);
        }
        entries.push(candidate);
    }
    return {
        version: typeof parsed.version === 'number' ? parsed.version : 1,
        entries,
    };
}

function isModuleNotFoundError(err: unknown, pkgName: string): boolean {
    if (typeof err === 'object' && err !== null && 'code' in err) {
        const code = err.code;
        if (code === 'ERR_MODULE_NOT_FOUND' || code === 'MODULE_NOT_FOUND') {
            return true;
        }
    }
    if (err instanceof Error) {
        return (
            err.message.includes(`Cannot find package '${pkgName}'`) ||
            err.message.includes(`Cannot find module '${pkgName}'`) ||
            err.message.includes(`Failed to resolve module specifier '${pkgName}'`)
        );
    }
    return false;
}

function isAxeBuilderConstructor(value: unknown): value is AxeBuilderConstructor {
    return typeof value === 'function';
}

function isAxeResults(value: unknown): value is AxeResultsLike {
    return isRecord(value) && Array.isArray(value.violations);
}

async function loadOptionalAxeBuilder(): Promise<
    OptionalAxeLoadResult | OptionalAxeUnavailableResult
> {
    try {
        const rawModule: unknown = await import(/* @vite-ignore */ AXE_PACKAGE);
        if (!isRecord(rawModule)) {
            return {
                available: false,
                reason: `${AXE_PACKAGE} loaded without a valid module object.`,
            };
        }
        const candidate = rawModule.default ?? rawModule.AxeBuilder;
        if (!isAxeBuilderConstructor(candidate)) {
            return {
                available: false,
                reason: `${AXE_PACKAGE} did not export an AxeBuilder constructor.`,
            };
        }
        return { available: true, AxeBuilder: candidate };
    } catch (err: unknown) {
        if (isModuleNotFoundError(err, AXE_PACKAGE)) {
            return {
                available: false,
                reason: `Optional peer ${AXE_PACKAGE} is not installed; structural, landmark, heading, focus, and error checks still ran.`,
            };
        }
        throw err;
    }
}

function entryAppliesToPath(entry: AllowlistEntry, pathname: string): boolean {
    if (!entry.routes || entry.routes.length === 0) {
        return true;
    }
    return entry.routes.some((route) => pathname === route || pathname.startsWith(route));
}

function nodeMatchesSelector(node: AxeNodeLike, selector: string): boolean {
    if (!Array.isArray(node.target)) {
        return false;
    }
    return node.target.some((part) =>
        Array.isArray(part) ? part.join(' ').includes(selector) : part.includes(selector),
    );
}

function filterAllowlistedViolations(
    violations: readonly AxeViolationLike[],
    entries: readonly AllowlistEntry[],
    pathname: string,
): { remaining: AxeViolationLike[]; suppressedCount: number } {
    const activeEntries = entries.filter((entry) => entryAppliesToPath(entry, pathname));
    if (activeEntries.length === 0) {
        return { remaining: [...violations], suppressedCount: 0 };
    }

    let suppressedCount = 0;
    const remaining: AxeViolationLike[] = [];

    for (const violation of violations) {
        const ruleEntries = activeEntries.filter((entry) => entry.ruleId === violation.id);
        if (ruleEntries.length === 0) {
            remaining.push(violation);
            continue;
        }
        const hasGlobalSuppression = ruleEntries.some((entry) => !entry.selector);
        if (hasGlobalSuppression) {
            suppressedCount += violation.nodes.length;
            continue;
        }
        const unsuppressedNodes = violation.nodes.filter((node) => {
            const matched = ruleEntries.some(
                (entry) => entry.selector !== undefined && nodeMatchesSelector(node, entry.selector),
            );
            if (matched) {
                suppressedCount += 1;
            }
            return !matched;
        });
        if (unsuppressedNodes.length > 0) {
            remaining.push({ ...violation, nodes: unsuppressedNodes });
        }
    }

    return { remaining, suppressedCount };
}

function formatViolationSummary(violations: readonly AxeViolationLike[]): string {
    return JSON.stringify(
        violations.map((violation) => ({
            rule: violation.id,
            impact: violation.impact ?? null,
            description: violation.description ?? '',
            nodes: violation.nodes.length,
            targets: violation.nodes.slice(0, 5).map((node) => node.target ?? []),
            helpUrl: violation.helpUrl ?? '',
        })),
        null,
        2,
    );
}

export async function gotoAndAssertOk(page: Page, targetPath: string): Promise<Response> {
    const response = await page.goto(targetPath);
    if (response === null) {
        throw new Error(`Expected HTTP response for ${targetPath}, received null.`);
    }
    expect(response.status(), `Expected HTTP status < 400 for ${targetPath}`).toBeLessThan(400);
    return response;
}

export async function assertPageLandmarksAndHeading(
    page: Page,
    options: { checkHeadingOrder?: boolean } = {},
): Promise<void> {
    const mainLandmark = page.getByRole('main');
    await expect(mainLandmark).toHaveCount(1);
    await expect(mainLandmark).toBeVisible();

    const h1 = page.getByRole('heading', { level: 1 });
    await expect(h1).toHaveCount(1);
    await expect(h1).toBeVisible();
    await expect(h1).toHaveText(/\S+/);

    if (options.checkHeadingOrder !== false) {
        const headingLevels = await page.locator('h1, h2, h3, h4, h5, h6').evaluateAll((elements) =>
            elements
                .filter((el) => {
                    const style = window.getComputedStyle(el);
                    return style.display !== 'none' && style.visibility !== 'hidden';
                })
                .map((el) => ({
                    level: Number.parseInt(el.tagName.slice(1), 10),
                    text: (el.textContent ?? '').trim(),
                })),
        );

        let previousLevel = 0;
        for (const heading of headingLevels) {
            if (previousLevel > 0 && heading.level > previousLevel + 1) {
                throw new Error(
                    `Heading hierarchy skipped from h${previousLevel} to h${heading.level}: "${heading.text}".`,
                );
            }
            previousLevel = heading.level;
        }
    }
}

export async function assertVisibleFocusIndicator(locator: Locator): Promise<void> {
    await expect(locator).toBeFocused();
    const indicator = await locator.evaluate((el) => {
        const style = window.getComputedStyle(el);
        const outlineWidth = Number.parseFloat(style.outlineWidth);
        const hasVisibleOutline =
            style.outlineStyle !== 'none' &&
            style.outlineStyle !== 'hidden' &&
            Number.isFinite(outlineWidth) &&
            outlineWidth >= 1 &&
            style.outlineColor !== 'rgba(0, 0, 0, 0)' &&
            style.outlineColor !== 'transparent';

        const splitTopLevel = (raw: string): string[] => {
            const parts: string[] = [];
            let depth = 0;
            let start = 0;
            for (let i = 0; i < raw.length; i += 1) {
                const ch = raw[i];
                if (ch === '(') {
                    depth += 1;
                } else if (ch === ')') {
                    depth = Math.max(0, depth - 1);
                } else if (ch === ',' && depth === 0) {
                    parts.push(raw.slice(start, i).trim());
                    start = i + 1;
                }
            }
            parts.push(raw.slice(start).trim());
            return parts;
        };

        const isTransparentColor = (layer: string): boolean => {
            if (/\btransparent\b/i.test(layer)) {
                return true;
            }
            const rgbaMatch = /rgba\(\s*[\d.]+\s*,\s*[\d.]+\s*,\s*[\d.]+\s*,\s*([\d.]+)\s*\)/i.exec(
                layer,
            );
            if (rgbaMatch && rgbaMatch[1] !== undefined) {
                return Number.parseFloat(rgbaMatch[1]) === 0;
            }
            const slashAlpha = /\/\s*([\d.]+)(%?)\s*\)/.exec(layer);
            if (slashAlpha && slashAlpha[1] !== undefined) {
                return Number.parseFloat(slashAlpha[1]) === 0;
            }
            return false;
        };

        const hasVisibleBoxShadowRing =
            style.boxShadow !== 'none' &&
            splitTopLevel(style.boxShadow).some((layer) => {
                if (!layer || isTransparentColor(layer)) {
                    return false;
                }
                const withoutFuncs = layer.replace(/[a-z-]+\([^)]*\)/gi, ' ');
                const lengths = withoutFuncs.match(/-?\d*\.?\d+px/g) ?? [];
                const blur = lengths[2] ? Number.parseFloat(lengths[2]) : 0;
                const spread = lengths[3] ? Number.parseFloat(lengths[3]) : 0;
                return blur > 0 || spread > 0;
            });

        return {
            tagName: el.tagName.toLowerCase(),
            outlineStyle: style.outlineStyle,
            outlineWidth: style.outlineWidth,
            outlineColor: style.outlineColor,
            boxShadow: style.boxShadow,
            hasVisibleOutline,
            hasVisibleBoxShadowRing,
            matchesFocusVisible: el.matches(':focus-visible'),
            appearance: style.appearance || style.getPropertyValue('-webkit-appearance'),
        };
    });

    expect(
        indicator.hasVisibleOutline || indicator.hasVisibleBoxShadowRing,
        `Expected visible focus indicator on <${indicator.tagName}>, got outline="${indicator.outlineWidth} ${indicator.outlineStyle} ${indicator.outlineColor}" box-shadow="${indicator.boxShadow}" focusVisible=${indicator.matchesFocusVisible} appearance="${indicator.appearance}".`,
    ).toBe(true);
}

export async function runAxeAudit(
    page: Page,
    testInfo: TestInfo,
    options: AxeAuditOptions = {},
): Promise<AxeAuditOutcome> {
    const loader = await loadOptionalAxeBuilder();
    if (!loader.available) {
        testInfo.annotations.push({
            type: 'axe-skipped',
            description: loader.reason,
        });
        return {
            ran: false,
            skippedReason: loader.reason,
            violations: [],
            suppressedCount: 0,
        };
    }

    const tags = options.tags ? [...options.tags] : [...WCAG_TAGS];
    let builder = new loader.AxeBuilder({ page }).withTags(tags);
    for (const selector of options.include ?? []) {
        builder = builder.include(selector);
    }
    for (const selector of options.exclude ?? []) {
        builder = builder.exclude(selector);
    }

    const rawResults: unknown = await builder.analyze();
    if (!isAxeResults(rawResults)) {
        throw new Error(`${AXE_PACKAGE} analyze() returned an unexpected payload.`);
    }

    const pathname = new URL(page.url()).pathname;
    const allowlist = readAllowlist();
    const { remaining, suppressedCount } = filterAllowlistedViolations(
        rawResults.violations,
        allowlist.entries,
        pathname,
    );

    if (suppressedCount > 0) {
        testInfo.annotations.push({
            type: 'axe-allowlisted',
            description: `Suppressed ${suppressedCount} allowlisted axe node(s) on ${pathname}.`,
        });
    }

    expect(remaining, formatViolationSummary(remaining)).toEqual([]);

    return {
        ran: true,
        skippedReason: null,
        violations: remaining,
        suppressedCount,
    };
}

export const test = base.extend<{ browserErrors: BrowserErrorBag }>({
    browserErrors: [
        async ({ page }, use) => {
            const bag: BrowserErrorBag = {
                pageErrors: [],
                consoleErrors: [],
            };
            const onPageError = (err: Error): void => {
                bag.pageErrors.push(err.message);
            };
            const onConsole = (msg: ConsoleMessage): void => {
                if (msg.type() === 'error') {
                    bag.consoleErrors.push(msg.text());
                }
            };
            page.on('pageerror', onPageError);
            page.on('console', onConsole);
            try {
                await use(bag);
                expect(bag.pageErrors, 'Unexpected pageerror events').toEqual([]);
                expect(bag.consoleErrors, 'Unexpected console.error events').toEqual([]);
            } finally {
                page.off('pageerror', onPageError);
                page.off('console', onConsole);
            }
        },
        { auto: true },
    ],
});

export { expect };
