import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';
import FormAnalyticsDashboard from '@/components/analytics/FormAnalyticsDashboard.vue';
import { normalizeAnalyticsPath, useAnalytics } from '@/composables/useAnalytics';
import type { FormAnalyticsReport } from '@/types/analytics';
import type { AnalyticsConfig, AnalyticsEventItem } from '@/types/ux';

function createSeededRandom(seed: number): () => number {
    let state = seed >>> 0;
    return () => {
        state = (Math.imul(state, 1664525) + 1013904223) >>> 0;
        return state / 0x100000000;
    };
}

function generateSecretToken(rng: () => number, index: number): string {
    const alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
    let suffix = '';
    for (let i = 0; i < 16; i += 1) {
        suffix += alphabet[Math.floor(rng() * alphabet.length)] ?? 'x';
    }
    return `SECRETVAL_${index}_${suffix}`;
}

const ALLOWED_EVENT_KEYS = new Set([
    'event_type',
    'step_name',
    'field_path',
    'rule_name',
    'duration_ms',
]);

describe('analytics collector privacy & dashboard suppression', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('normalizes numeric repeater indices to wildcards and rejects unsafe paths', () => {
        expect(normalizeAnalyticsPath('items.0.name')).toBe('items.*.name');
        expect(normalizeAnalyticsPath('groups.12.rows.3.amount')).toBe('groups.*.rows.*.amount');
        expect(normalizeAnalyticsPath('plain_field')).toBe('plain_field');
        expect(normalizeAnalyticsPath('invalid path with spaces')).toBeUndefined();
        expect(normalizeAnalyticsPath('')).toBeUndefined();
    });

    it('never emits field values in beacon payloads across random runs, normalizes repeater paths, and encodes experiment_exposed', async () => {
        const rng = createSeededRandom(0x4f123456);
        const secretValues = Array.from({ length: 50 }, (_, idx) => generateSecretToken(rng, idx));
        const capturedBlobs: Blob[] = [];
        const sendBeacon = vi.fn((_url: string | URL, data?: BodyInit | null): boolean => {
            if (data instanceof Blob) {
                capturedBlobs.push(data);
            }
            return true;
        });
        const fetchMock = vi.fn<typeof fetch>();
        vi.stubGlobal('fetch', fetchMock);

        Object.defineProperty(navigator, 'sendBeacon', {
            configurable: true,
            writable: true,
            value: sendBeacon,
        });

        let clockMs = 1000;
        const config: AnalyticsConfig = {
            enabled: true,
            consent: false,
            endpoint: '/_form-builder/survey/telemetry',
            excludeFields: ['ssn'],
            maxEvents: 50,
            flushMs: 10_000,
        };

        const scope = effectScope();
        scope.run(() => {
            const analytics = useAnalytics({
                config,
                formKey: 'survey',
                getContextToken: () => 'tok_analytics',
                clock: () => clockMs,
            });

            // Before consent: nothing emitted or buffered.
            analytics.trackFormViewed();
            analytics.trackFieldFocus('items.0.name');
            analytics.flush({ useBeacon: true });
            expect(sendBeacon).not.toHaveBeenCalled();

            // After consent: track interactions referencing repeater rows and excluded field.
            analytics.grantConsent();
            analytics.trackFormViewed();
            analytics.trackStepViewed('step_one');

            for (let i = 0; i < secretValues.length; i += 1) {
                const path = `items.${i}.name`;
                analytics.trackFieldFocus(path);
                clockMs += 250;
                analytics.trackFieldChanged(path);
                analytics.trackFieldBlur(path);
                if ((i + 1) % 10 === 0) {
                    analytics.flush({ useBeacon: true });
                }
            }

            analytics.trackFieldFocus('ssn');
            analytics.trackFieldChanged('ssn');
            analytics.trackFieldErrorShown('items.4.name', 'required');
            analytics.trackFieldCorrected('items.4.name');
            analytics.trackValidationFailed('email', 'email');
            analytics.trackExperimentExposed('checkout_cta', 'variant_b');
            analytics.trackExperimentExposed('checkout_cta', 'variant_b'); // deduplicated
            analytics.trackSubmitAttempted();
            analytics.trackAbandoned();

            // Revoking consent clears subsequent buffered events before flush.
            analytics.trackFieldFocus('after_revoke');
            analytics.revokeConsent();
            analytics.flush({ useBeacon: true });
        });
        scope.stop();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(capturedBlobs.length).toBe(6);
        const allEvents: AnalyticsEventItem[] = [];
        for (const blob of capturedBlobs) {
            const rawText = await blob.text();
            for (const secret of secretValues) {
                expect(rawText).not.toContain(secret);
            }
            const parsed = JSON.parse(rawText) as { events: AnalyticsEventItem[] };
            expect(Array.isArray(parsed.events)).toBe(true);
            for (const event of parsed.events) {
                for (const key of Object.keys(event)) {
                    expect(ALLOWED_EVENT_KEYS.has(key)).toBe(true);
                }
                allEvents.push(event);
            }
        }

        // Repeater indices normalized to items.*.name
        const focusEvents = allEvents.filter((event) => event.event_type === 'field_focus');
        expect(focusEvents.length).toBeGreaterThan(0);
        expect(focusEvents.every((event) => event.field_path === 'items.*.name')).toBe(true);

        // Excluded field and post-revoke event never emitted
        expect(allEvents.some((event) => event.field_path === 'ssn')).toBe(false);
        expect(allEvents.some((event) => event.field_path === 'after_revoke')).toBe(false);

        // experiment_exposed uses field_path and rule_name and deduplicates
        const exposures = allEvents.filter((event) => event.event_type === 'experiment_exposed');
        expect(exposures).toEqual([
            {
                event_type: 'experiment_exposed',
                field_path: 'checkout_cta',
                rule_name: 'variant_b',
            },
        ]);
    });

    it('renders suppressed cells as "—" with "Not enough data" label and supports sorting in FormAnalyticsDashboard', async () => {
        const report: FormAnalyticsReport = {
            formKey: 'onboarding',
            version: 2,
            from: '2026-12-01',
            to: '2026-12-23',
            summary: {
                views: 120,
                starts: 80,
                submissions: 50,
                completionRate: 0.625,
                medianCompletionMs: 45_000,
            },
            funnel: [
                {
                    step: 'details',
                    label: 'Details',
                    entered: 80,
                    completed: 60,
                    dropped: 20,
                    dropRate: 0.25,
                    medianMs: 12_500,
                    suppressed: false,
                },
                {
                    step: 'tiny_step',
                    label: 'Rare Branch',
                    entered: null,
                    completed: null,
                    dropped: null,
                    dropRate: null,
                    medianMs: null,
                    suppressed: true,
                },
            ],
            fields: [
                {
                    path: 'email',
                    label: 'Email',
                    sessions: 70,
                    medianDwellMs: 4200,
                    p90DwellMs: 9100,
                    errorRate: 0.1,
                    correctionRate: 0.8,
                    changeRate: 0.15,
                    blankOnSubmitRate: 0,
                    abandonedHere: 5,
                    topRules: [{ rule: 'email', count: 7 }],
                    suppressed: false,
                },
                {
                    path: 'secret_note',
                    label: 'Rare Field',
                    sessions: null,
                    medianDwellMs: null,
                    p90DwellMs: null,
                    errorRate: null,
                    correctionRate: null,
                    changeRate: null,
                    blankOnSubmitRate: null,
                    abandonedHere: null,
                    topRules: [],
                    suppressed: true,
                },
            ],
        };

        const wrapper = mount(FormAnalyticsDashboard, {
            props: {
                report,
                availableVersions: [1, 2],
                exportUrl: 'javascript:alert(1)',
            },
        });

        // Unsafe export URL suppressed
        expect(wrapper.find('a[href^="javascript:"]').exists()).toBe(false);

        // Suppressed cells render an aria-hidden dash + .sr-only label with legend (no title/aria-label/tabindex="0")
        expect(wrapper.find('[title="Not enough data"]').exists()).toBe(false);
        expect(wrapper.find('[aria-label="Not enough data"]').exists()).toBe(false);
        expect(wrapper.find('span[tabindex="0"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('indicates suppressed data');

        const suppressedSrLabels = wrapper
            .findAll('span.sr-only')
            .filter((el) => el.text() === 'Not enough data');
        expect(suppressedSrLabels).toHaveLength(12);
        for (const srLabel of suppressedSrLabels) {
            const cellSpan = srLabel.element.parentElement;
            expect(cellSpan).not.toBeNull();
            expect(cellSpan?.hasAttribute('title')).toBe(false);
            expect(cellSpan?.hasAttribute('aria-label')).toBe(false);
            expect(cellSpan?.hasAttribute('tabindex')).toBe(false);
            expect(cellSpan?.textContent).toContain('—');
            expect(cellSpan?.querySelector('span[aria-hidden="true"]')?.textContent).toBe('—');
        }

        // Unsuppressed row renders real metrics
        expect(wrapper.text()).toContain('email (7)');
        expect(wrapper.text()).toContain('4.2 s');

        // Clicking active sort header toggles aria-sort
        const abandonedHeader = wrapper.findAll('section[aria-label="Field metrics"] thead th')[6];
        expect(abandonedHeader?.attributes('aria-sort')).toBe('descending');
        await abandonedHeader?.find('button').trigger('click');
        expect(abandonedHeader?.attributes('aria-sort')).toBe('ascending');

        // Submitting filter form emits filter-change
        await wrapper.find('form[aria-label="Analytics filters"]').trigger('submit');
        expect(wrapper.emitted('filter-change')?.[0]?.[0]).toEqual({
            from: '2026-12-01',
            to: '2026-12-23',
            version: 2,
            variant: null,
        });

        wrapper.unmount();
    });
});
