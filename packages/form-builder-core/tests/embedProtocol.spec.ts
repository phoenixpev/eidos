// @vitest-environment node
import { describe, expect, it } from 'vitest';
import {
    EMBED_MESSAGE_SOURCE,
    EMBED_PROTOCOL_VERSION,
    createEmbedMessage,
    isSafeEmbedRedirectUrl,
    isValidEmbedMessage,
    isValidEmbedOrigin,
} from '../src/embed-protocol';

describe('embedProtocol (pure Node)', () => {
    describe('isValidEmbedOrigin', () => {
        it.each([
            'https://app.example.com',
            'https://app.example.com:8443',
            'http://localhost:3000',
            'http://127.0.0.1:8080',
            'https://[::1]:8443',
        ])('accepts valid origin %s', (origin) => {
            expect(isValidEmbedOrigin(origin)).toBe(true);
        });

        it.each([
            ['null value', null],
            ['undefined value', undefined],
            ['empty string', ''],
            ['wildcard', '*'],
            ['subdomain wildcard', 'https://*.example.com'],
            ['opaque null origin', 'null'],
            ['javascript scheme', 'javascript:alert(1)'],
            ['data scheme', 'data:text/html,<script>alert(1)</script>'],
            ['ftp scheme', 'ftp://example.com'],
            ['trailing slash', 'https://app.example.com/'],
            ['path included', 'https://app.example.com/embed'],
            ['query included', 'https://app.example.com?x=1'],
            ['fragment included', 'https://app.example.com#top'],
            ['userinfo', 'https://user:pass@app.example.com'],
            ['CRLF injection', 'https://app.example.com\r\nX-Test: 1'],
            ['LF injection', 'https://app.example.com\n'],
            ['semicolon delimiter', 'https://app.example.com;evil'],
            ['default https port 443', 'https://app.example.com:443'],
            ['default http port 80', 'http://app.example.com:80'],
            ['uppercase host', 'https://APP.EXAMPLE.COM'],
            ['uppercase scheme', 'HTTPS://app.example.com'],
            ['out-of-range port', 'https://app.example.com:65536'],
            ['port zero', 'https://app.example.com:0'],
            ['leading space', ' https://app.example.com'],
            ['double dot host', 'https://bad..example.com'],
            ['leading dot host', 'https://.example.com'],
            ['empty IPv6', 'https://[]'],
        ])('rejects invalid origin (%s)', (_label, origin) => {
            expect(isValidEmbedOrigin(origin)).toBe(false);
        });
    });

    describe('isSafeEmbedRedirectUrl', () => {
        it.each([
            'https://example.com/thanks',
            'https://example.com:8443/done?ref=abc#summary',
            'http://localhost:8000/callback',
            'https://[::1]:9000/ok',
        ])('accepts safe redirect URL %s', (url) => {
            expect(isSafeEmbedRedirectUrl(url)).toBe(true);
        });

        it.each([
            ['null value', null],
            ['undefined value', undefined],
            ['empty string', ''],
            ['javascript scheme', 'javascript:alert(1)'],
            ['uppercase javascript scheme', 'JAVASCRIPT:alert(1)'],
            ['data scheme', 'data:text/html,<svg onload=alert(1)>'],
            ['vbscript scheme', 'vbscript:msgbox(1)'],
            ['protocol-relative URL', '//evil.example/path'],
            ['relative path', '/thanks'],
            ['userinfo', 'https://user:pass@example.com/thanks'],
            ['single userinfo', 'https://admin@example.com/thanks'],
            ['CRLF injection', 'https://example.com/ok\r\nSet-Cookie: a=1'],
            ['LF injection', 'https://example.com/ok\nfoo'],
            ['semicolon', 'https://example.com/ok;evil'],
            ['backslash', 'https://example.com\\@evil.com'],
            ['leading whitespace', ' https://example.com/ok'],
            ['wildcard host', 'https://*.example.com/ok'],
            ['invalid port', 'https://example.com:70000/ok'],
        ])('rejects unsafe redirect URL (%s)', (_label, url) => {
            expect(isSafeEmbedRedirectUrl(url)).toBe(false);
        });
    });

    describe('createEmbedMessage & isValidEmbedMessage', () => {
        it('creates and validates protocol v1 envelopes', () => {
            const msg = createEmbedMessage('inst-1', 'contact-form', 'ready', {
                title: 'Contact',
                locale: 'en',
            });

            expect(msg).toEqual({
                source: EMBED_MESSAGE_SOURCE,
                version: EMBED_PROTOCOL_VERSION,
                instance: 'inst-1',
                formKey: 'contact-form',
                type: 'ready',
                payload: { title: 'Contact', locale: 'en' },
            });
            expect(isValidEmbedMessage(msg, 'inst-1', 'contact-form')).toBe(true);
            expect(isValidEmbedMessage(msg, 'inst-1')).toBe(true);
        });

        it('rejects mismatched source, version, instance, formKey, type, or payload shape', () => {
            const valid = createEmbedMessage('inst-1', 'contact-form', 'resize', { height: 420 });

            expect(isValidEmbedMessage(valid, 'inst-2', 'contact-form')).toBe(false);
            expect(isValidEmbedMessage(valid, 'inst-1', 'other-form')).toBe(false);
            expect(isValidEmbedMessage({ ...valid, source: 'other' }, 'inst-1')).toBe(false);
            expect(isValidEmbedMessage({ ...valid, version: 2 }, 'inst-1')).toBe(false);
            expect(isValidEmbedMessage({ ...valid, formKey: '' }, 'inst-1')).toBe(false);
            expect(isValidEmbedMessage({ ...valid, type: 'eval-js' }, 'inst-1')).toBe(false);
            expect(isValidEmbedMessage({ ...valid, payload: null }, 'inst-1')).toBe(false);
            expect(isValidEmbedMessage({ ...valid, payload: [] }, 'inst-1')).toBe(false);
            expect(isValidEmbedMessage('not-an-object', 'inst-1')).toBe(false);
        });
    });
});
