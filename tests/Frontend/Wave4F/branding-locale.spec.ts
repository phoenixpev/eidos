import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope, ref } from 'vue';
import FormBrandLogo from '@/components/ux/FormBrandLogo.vue';
import {
    filterSafeBrandVars,
    isValidBrandRadius,
    isValidOklchColor,
    sanitizeBrandFontFamily,
    useBranding,
    validateSafeLogoUrl,
} from '@/composables/useBranding';
import { isValidLocaleCode, useLocale } from '@/composables/useLocale';
import { LOCALE_HEADER } from '@/engine/http';
import type { I18nSchema, LocaleOverlay } from '@/types/ux';

function makeJsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

describe('branding & locale security/accessibility contracts', () => {
    afterEach(() => {
        document.documentElement.removeAttribute('lang');
        document.documentElement.removeAttribute('dir');
        document.documentElement.classList.remove('dark');
    });

    describe('useBranding & FormBrandLogo', () => {
        it('validates oklch() colors, radii, fonts, and allowlisted CSS vars strictly', () => {
            expect(isValidOklchColor('oklch(0.62 0.21 255)')).toBe(true);
            expect(isValidOklchColor('oklch(62% 0.21 255deg / 80%)')).toBe(true);
            expect(isValidOklchColor('oklch(0.5 0.1 120 / 0.5)')).toBe(true);

            expect(isValidOklchColor('#3b82f6')).toBe(false);
            expect(isValidOklchColor('rgb(0, 0, 0)')).toBe(false);
            expect(isValidOklchColor('oklch(1.5 0.2 255)')).toBe(false);
            expect(isValidOklchColor('oklch(0.5 0.9 255)')).toBe(false);
            expect(isValidOklchColor('oklch(0.5 0.1 255); background: url(x)')).toBe(false);
            expect(isValidOklchColor(' oklch(0.5 0.1 255)')).toBe(false);

            expect(isValidBrandRadius('0.5rem')).toBe(true);
            expect(isValidBrandRadius('12px')).toBe(true);
            expect(isValidBrandRadius('3rem')).toBe(false);
            expect(isValidBrandRadius('40px')).toBe(false);

            expect(sanitizeBrandFontFamily('Inter', ['Inter', 'Roboto'])).toBe(
                '"Inter", system-ui',
            );
            expect(sanitizeBrandFontFamily('Comic Sans', ['Inter'])).toBeNull();
            expect(sanitizeBrandFontFamily('Inter; background:red')).toBeNull();

            expect(
                filterSafeBrandVars({
                    '--color-fb-primary': 'oklch(0.55 0.2 250)',
                    '--color-fb-muted': '#999999',
                    '--radius-fb-card': '1rem',
                    '--evil-var': 'oklch(0.5 0.1 200)',
                }),
            ).toEqual({
                '--color-fb-primary': 'oklch(0.55 0.2 250)',
                '--radius-fb-card': '1rem',
            });
        });

        it('validates safe logo URLs and renders SVG logos strictly via <img>', () => {
            const smallSvg = 'data:image/svg+xml;base64,' + btoa('<svg xmlns="http://www.w3.org/2000/svg"></svg>');
            const oversizedSvg = 'data:image/svg+xml,' + 'a'.repeat(65 * 1024);

            expect(validateSafeLogoUrl('/images/logo.svg')).toBe('/images/logo.svg');
            expect(validateSafeLogoUrl('https://cdn.example.com/logo.svg')).toBe(
                'https://cdn.example.com/logo.svg',
            );
            expect(validateSafeLogoUrl(smallSvg)).toBe(smallSvg);
            expect(validateSafeLogoUrl(oversizedSvg)).toBeNull();
            expect(validateSafeLogoUrl('javascript:alert(1)')).toBeNull();
            expect(validateSafeLogoUrl('data:text/html,<script>alert(1)</script>')).toBeNull();
            expect(validateSafeLogoUrl('//evil.example/logo.svg')).toBeNull();
            expect(validateSafeLogoUrl('https://user:pass@cdn.example.com/logo.svg')).toBeNull();

            const safeWrapper = mount(FormBrandLogo, {
                props: {
                    logo: { url: smallSvg, alt: 'Acme Brand', height: 120 },
                    aboveFold: true,
                },
            });
            const img = safeWrapper.find('img[data-slot="brand-logo"]');
            expect(img.exists()).toBe(true);
            expect(safeWrapper.find('svg').exists()).toBe(false);
            expect(img.attributes('alt')).toBe('Acme Brand');
            expect(img.attributes('height')).toBe('80');
            expect(img.attributes('fetchpriority')).toBe('high');
            safeWrapper.unmount();

            const unsafeWrapper = mount(FormBrandLogo, {
                props: {
                    logo: { url: 'javascript:alert(1)', alt: 'Bad', height: 32 },
                },
            });
            expect(unsafeWrapper.find('img').exists()).toBe(false);
            expect(unsafeWrapper.text()).toBe('');
            expect(unsafeWrapper.html()).toBe('<!--v-if-->');
            unsafeWrapper.unmount();
        });

        it('computes dark-mode brand overrides cleanly in useBranding', () => {
            const scope = effectScope();
            scope.run(() => {
                const dark = ref(true);
                const branding = useBranding({
                    branding: {
                        cssVars: { '--color-fb-primary': 'oklch(0.5 0.2 250)' },
                        cssVarsDark: { '--color-fb-primary': 'oklch(0.75 0.15 250)' },
                        fontFamily: 'system-ui',
                        logo: { url: '/logo.svg', alt: 'Logo', height: 40 },
                    },
                    dark,
                });

                expect(branding.isDark.value).toBe(true);
                expect(branding.rootStyle.value['--color-fb-primary']).toBe(
                    'oklch(0.75 0.15 250)',
                );
                expect(branding.rootStyle.value.fontFamily).toBe('system-ui');

                dark.value = false;
                expect(branding.rootStyle.value['--color-fb-primary']).toBe(
                    'oklch(0.5 0.2 250)',
                );
            });
            scope.stop();
        });
    });

    describe('useLocale', () => {
        it('switches to RTL locale, sets dir="rtl", sends X-Form-Locale header, and detects structure mismatches', async () => {
            expect(isValidLocaleCode('ar')).toBe(true);
            expect(isValidLocaleCode('en-US')).toBe(true);
            expect(isValidLocaleCode('../etc/passwd')).toBe(false);

            const targetEl = document.createElement('div');
            const emitEvent = vi.fn();
            const onStructureMismatch = vi.fn();
            const onApplyOverlay = vi.fn();

            const overlay: LocaleOverlay = {
                locale: 'ar',
                dir: 'rtl',
                structureHash: 'hash-v1',
                strings: {},
                options: {},
                messages: { submit: 'إرسال' },
            };

            const fetchMock = vi.fn<typeof fetch>(async () => makeJsonResponse(overlay));
            const i18n: I18nSchema = {
                locale: 'en',
                dir: 'ltr',
                available: [
                    { code: 'en', endonym: 'English' },
                    { code: 'ar', endonym: 'العربية' },
                ],
                switcher: true,
                endpoint: '/_form-builder/contact/locale/{locale}',
            };

            const scope = effectScope();
            await scope.run(async () => {
                const localeState = useLocale({
                    i18n,
                    structureHash: 'hash-v1',
                    targetEl,
                    syncDocument: true,
                    fetchImpl: fetchMock,
                    onApplyOverlay,
                    onStructureMismatch,
                    emitEvent,
                });

                expect(localeState.locale.value).toBe('en');
                expect(localeState.dir.value).toBe('ltr');
                expect(localeState.isRtl.value).toBe(false);
                expect(localeState.switcherVisible.value).toBe(true);
                expect(localeState.localeHeader.value).toEqual({ [LOCALE_HEADER]: 'en' });

                const result = await localeState.switchTo('ar');
                await flushPromises();

                expect(result.ok).toBe(true);
                expect(result.status).toBe('applied');
                expect(localeState.locale.value).toBe('ar');
                expect(localeState.dir.value).toBe('rtl');
                expect(localeState.isRtl.value).toBe(true);
                expect(localeState.localeHeader.value).toEqual({ [LOCALE_HEADER]: 'ar' });
                expect(localeState.rootAttrs.value).toEqual({ lang: 'ar', dir: 'rtl' });
                expect(targetEl.getAttribute('dir')).toBe('rtl');
                expect(document.documentElement.getAttribute('dir')).toBe('rtl');
                expect(localeState.t('submit')).toBe('إرسال');
                expect(onApplyOverlay).toHaveBeenCalledWith(overlay);
                expect(emitEvent).toHaveBeenCalledWith('locale-change', { from: 'en', to: 'ar' });

                const sentHeaders = (fetchMock.mock.calls[0]?.[1]?.headers ?? {}) as Record<
                    string,
                    string
                >;
                expect(sentHeaders[LOCALE_HEADER]).toBe('ar');

                // Reject unknown locale without issuing HTTP request
                const bad = await localeState.switchTo('fr');
                expect(bad.ok).toBe(false);
                expect(bad.status).toBe('unavailable');
                expect(fetchMock).toHaveBeenCalledTimes(1);

                // Structure hash mismatch delegates to onStructureMismatch
                fetchMock.mockResolvedValueOnce(
                    makeJsonResponse({ ...overlay, locale: 'en', dir: 'ltr', structureHash: 'hash-v2' }),
                );
                const mismatch = await localeState.switchTo('en');
                expect(mismatch.ok).toBe(false);
                expect(mismatch.status).toBe('structure_mismatch');
                expect(onStructureMismatch).toHaveBeenCalledWith('en');
            });
            scope.stop();
        });
    });
});
