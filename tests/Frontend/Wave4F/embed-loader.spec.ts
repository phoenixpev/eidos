import { afterEach, describe, expect, it, vi } from 'vitest';
import { mountEmbed } from '@/embed/loader';

function makeContainer(dataset: Record<string, string>): HTMLElement {
    const el = document.createElement('div');
    for (const [key, value] of Object.entries(dataset)) {
        el.dataset[key] = value;
    }
    document.body.appendChild(el);
    return el;
}

describe('embed loader iframe title fallback', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        vi.restoreAllMocks();
    });

    it('falls back to "Embedded form: <formKey>" and warns when data-title is omitted or blank', () => {
        const warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => undefined);

        const omittedContainer = makeContainer({
            vendorForm: 'contact-us',
            src: 'https://forms.example.com',
        });
        const omittedMounted = mountEmbed(omittedContainer);
        expect(omittedMounted).not.toBeNull();
        expect(omittedMounted?.iframe.title).toBe('Embedded form: contact-us');
        expect(warnSpy).toHaveBeenCalledWith(
            '[vendor-form] Missing data-title for embedded form "contact-us".',
        );

        const blankContainer = makeContainer({
            vendorForm: 'feedback-form',
            src: 'https://forms.example.com',
            title: '   ',
        });
        const blankMounted = mountEmbed(blankContainer);
        expect(blankMounted).not.toBeNull();
        expect(blankMounted?.iframe.title).toBe('Embedded form: feedback-form');
        expect(warnSpy).toHaveBeenCalledWith(
            '[vendor-form] Missing data-title for embedded form "feedback-form".',
        );

        // A valid ready envelope replaces the fallback title when data-title was omitted.
        window.dispatchEvent(
            new MessageEvent('message', {
                origin: 'https://forms.example.com',
                source: omittedMounted!.iframe.contentWindow,
                data: {
                    source: 'vendor-form-builder',
                    version: 1,
                    instance: omittedMounted!.instance,
                    formKey: 'contact-us',
                    type: 'ready',
                    payload: { title: 'Contact Support Form' },
                },
            }),
        );
        expect(omittedMounted?.iframe.title).toBe('Contact Support Form');

        omittedMounted?.destroy();
        blankMounted?.destroy();
        expect(omittedContainer.dataset.vendorFormMounted).toBeUndefined();
    });

    it('honors explicit data-title without warning and preserves it on ready events', () => {
        const warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => undefined);

        const container = makeContainer({
            vendorForm: 'contact-us',
            src: 'https://forms.example.com',
            title: '  Support Intake  ',
        });
        const mounted = mountEmbed(container);
        expect(mounted).not.toBeNull();
        expect(mounted?.iframe.title).toBe('Support Intake');
        expect(warnSpy).not.toHaveBeenCalled();

        window.dispatchEvent(
            new MessageEvent('message', {
                origin: 'https://forms.example.com',
                source: mounted!.iframe.contentWindow,
                data: {
                    source: 'vendor-form-builder',
                    version: 1,
                    instance: mounted!.instance,
                    formKey: 'contact-us',
                    type: 'ready',
                    payload: { title: 'Server Title Should Not Override' },
                },
            }),
        );
        expect(mounted?.iframe.title).toBe('Support Intake');

        mounted?.destroy();
    });
});
