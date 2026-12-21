import { afterEach, describe, expect, it, vi } from 'vitest';
import { buildQueryParamUrl, sanitizeSameOriginUrl } from '@/engine/urlSafety';

describe('urlSafety', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        window.history.replaceState(null, '', '/');
    });

    describe('sanitizeSameOriginUrl', () => {
        const origin = () => window.location.origin;

        it('accepts safe relative URLs and normalizes same-origin absolute URLs to pathname + search + hash', () => {
            expect(sanitizeSameOriginUrl('/users/42?tab=edit#bio')).toBe('/users/42?tab=edit#bio');
            expect(sanitizeSameOriginUrl('/')).toBe('/');
            expect(sanitizeSameOriginUrl(`${origin()}/users/42?tab=edit#bio`)).toBe(
                '/users/42?tab=edit#bio',
            );
            expect(sanitizeSameOriginUrl(`${origin()}`)).toBe('/');
        });

        it.each<[string, string]>([
            ['lowercase javascript:', 'javascript:alert(1)'],
            ['mixed-case JaVaScRiPt:', 'JaVaScRiPt:alert(1)'],
            ['tab-obfuscated java\\tscript:', 'java\tscript:alert(1)'],
            ['data: URL', 'data:text/html,<script>alert(1)</script>'],
            ['vbscript: URL', 'vbscript:msgbox(1)'],
            ['file: URL', 'file:///etc/passwd'],
            ['blob: URL', 'blob:https://example.com/550e8400-e29b-41d4-a716-446655440000'],
            ['mailto: URL', 'mailto:admin@example.com'],
            ['custom scheme', 'ftp://localhost/file'],
            ['protocol-relative //evil.com', '//evil.com'],
            ['protocol-relative //evil.com/path', '//evil.com/path'],
            ['triple-slash ///evil.com', '///evil.com'],
            ['slash-backslash /\\evil.com', '/\\evil.com'],
            ['leading backslash \\evil.com', '\\evil.com'],
            ['backslash in path', '/users\\42'],
            ['backslash in query', '/users?redirect=https:\\\\evil.com'],
            ['NUL control char', '/users\0/42'],
            ['CR control char', '/users\r/42'],
            ['LF control char', '/users\n/42'],
            ['TAB control char', '/users\t/42'],
            ['US (0x1F) control char', '/users\x1F/42'],
            ['DEL (0x7F) control char', '/users\x7F/42'],
            ['cross-origin https://evil.com/path', 'https://evil.com/path'],
            ['cross-origin http://evil.example', 'http://evil.example/'],
            ['empty string', ''],
            ['whitespace only', '   '],
            ['leading whitespace', ' /users'],
            ['trailing whitespace', '/users '],
            ['exceeds MAX_URL_LENGTH (2048)', `/${'a'.repeat(2048)}`],
        ])('rejects %s', (_label, input) => {
            expect(sanitizeSameOriginUrl(input)).toBeNull();
        });

        it('rejects null and undefined inputs', () => {
            expect(sanitizeSameOriginUrl(null)).toBeNull();
            expect(sanitizeSameOriginUrl(undefined)).toBeNull();
        });

        it('rejects userinfo embedded in a same-origin URL', () => {
            const parsed = new URL(origin());
            const withUserPass = `${parsed.protocol}//user:pass@${parsed.host}/users/42`;
            const withUserOnly = `${parsed.protocol}//user@${parsed.host}/users/42`;

            expect(sanitizeSameOriginUrl(withUserPass)).toBeNull();
            expect(sanitizeSameOriginUrl(withUserOnly)).toBeNull();
        });

        it('rejects port mismatch and scheme mismatch against current origin', () => {
            const parsed = new URL(origin());
            const otherScheme = parsed.protocol === 'https:' ? 'http:' : 'https:';
            const schemeMismatch = `${otherScheme}//${parsed.host}/users/42`;
            const otherPort = parsed.port === '9999' ? '8888' : '9999';
            const portMismatch = `${parsed.protocol}//${parsed.hostname}:${otherPort}/users/42`;

            expect(sanitizeSameOriginUrl(schemeMismatch)).toBeNull();
            expect(sanitizeSameOriginUrl(portMismatch)).toBeNull();
        });

        it('handles SSR (window undefined) by accepting relative URLs and rejecting absolute or unsafe URLs', () => {
            vi.stubGlobal('window', undefined);

            expect(sanitizeSameOriginUrl('/users/42?tab=edit#bio')).toBe('/users/42?tab=edit#bio');
            expect(sanitizeSameOriginUrl('https://example.com/users/42')).toBeNull();
            expect(sanitizeSameOriginUrl('http://localhost:3000/users/42')).toBeNull();
            expect(sanitizeSameOriginUrl('//evil.com')).toBeNull();
            expect(sanitizeSameOriginUrl('javascript:alert(1)')).toBeNull();
            expect(sanitizeSameOriginUrl('/\\evil.com')).toBeNull();
        });

        it('treats opaque origin ("null") like SSR by rejecting absolute URLs', () => {
            vi.stubGlobal('window', {
                location: {
                    origin: 'null',
                    href: 'about:blank',
                },
            });

            expect(sanitizeSameOriginUrl('/users/42?tab=edit#bio')).toBe('/users/42?tab=edit#bio');
            expect(sanitizeSameOriginUrl('https://example.com/users/42')).toBeNull();
        });
    });

    describe('buildQueryParamUrl', () => {
        it('sets, replaces, and removes query parameters cleanly while preserving path, siblings, and hash', () => {
            expect(buildQueryParamUrl('/users', 'modal', 'edit')).toBe('/users?modal=edit');
            expect(buildQueryParamUrl('/users/42?tab=edit#bio', 'modal', 'settings')).toBe(
                '/users/42?tab=edit&modal=settings#bio',
            );
            expect(buildQueryParamUrl('/users/42?tab=edit&modal=a#bio', 'tab', 'security')).toBe(
                '/users/42?tab=security&modal=a#bio',
            );
            expect(buildQueryParamUrl('/users/42?tab=edit&modal=a#bio', 'modal', null)).toBe(
                '/users/42?tab=edit#bio',
            );
            expect(buildQueryParamUrl('/users/42?modal=a#bio', 'modal', null)).toBe(
                '/users/42#bio',
            );
            expect(buildQueryParamUrl('/users/42?tab=edit', 'missing', null)).toBe(
                '/users/42?tab=edit',
            );
        });

        it('normalizes same-origin absolute currentHref to a relative URL', () => {
            const href = `${window.location.origin}/users/42?tab=edit#bio`;
            expect(buildQueryParamUrl(href, 'modal', 'edit')).toBe(
                '/users/42?tab=edit&modal=edit#bio',
            );
        });

        it.each<[string, string]>([
            ['__proto__', '__proto__'],
            ['constructor', 'constructor'],
            ['prototype', 'prototype'],
            ['empty string', ''],
            ['whitespace padded', ' modal '],
            ['control char in name', 'mod\tal'],
            ['over 128 chars', 'p'.repeat(129)],
        ])('rejects unsafe param name (%s)', (_label, param) => {
            expect(buildQueryParamUrl('/users', param, 'value')).toBeNull();
            expect(buildQueryParamUrl('/users', param, null)).toBeNull();
        });

        it('rejects cross-origin and unsafe base hrefs', () => {
            expect(buildQueryParamUrl('https://evil.com/users', 'modal', 'edit')).toBeNull();
            expect(buildQueryParamUrl('//evil.com/users', 'modal', 'edit')).toBeNull();
            expect(buildQueryParamUrl('javascript:alert(1)', 'modal', 'edit')).toBeNull();
            expect(buildQueryParamUrl('/\\evil.com', 'modal', 'edit')).toBeNull();
            expect(buildQueryParamUrl('/users\r\n', 'modal', 'edit')).toBeNull();
        });

        it('rejects control characters in param values and resulting URLs exceeding max length', () => {
            expect(buildQueryParamUrl('/users', 'q', 'bad\0value')).toBeNull();
            expect(buildQueryParamUrl('/users', 'q', 'bad\rvalue')).toBeNull();
            expect(buildQueryParamUrl('/users', 'q', 'bad\nvalue')).toBeNull();
            expect(buildQueryParamUrl('/users', 'q', 'bad\tvalue')).toBeNull();
            expect(buildQueryParamUrl('/users', 'q', 'bad\x1Fvalue')).toBeNull();
            expect(buildQueryParamUrl('/users', 'q', 'bad\x7Fvalue')).toBeNull();
            expect(buildQueryParamUrl('/users', 'q', 'a'.repeat(2048))).toBeNull();
        });

        it('works in SSR (window undefined) for relative hrefs and rejects absolute hrefs', () => {
            vi.stubGlobal('window', undefined);

            expect(buildQueryParamUrl('/users/42?tab=edit#bio', 'modal', 'open')).toBe(
                '/users/42?tab=edit&modal=open#bio',
            );
            expect(buildQueryParamUrl('https://example.com/users/42', 'modal', 'open')).toBeNull();
        });
    });
});
