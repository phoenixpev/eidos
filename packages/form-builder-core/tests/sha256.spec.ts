// @vitest-environment node
import { createHash } from 'node:crypto';
import { describe, expect, it } from 'vitest';
import { compareUtf8Bytes, sha256HexSync } from '../src';

describe('sha256HexSync (pure Node ES2022)', () => {
    it.each([
        '',
        'abc',
        'abcdbcdecdefdefgefghfghighijhijkijkljklmklmnlmnomnopnopq',
        '{"a":"https://example.com/path","b":"café 😀","c":null}',
        '[]',
        'x'.repeat(55),
        'x'.repeat(56),
        'x'.repeat(64),
        'x'.repeat(250),
    ])('matches node:crypto SHA-256 for input length %s', (input) => {
        const expected = createHash('sha256').update(input, 'utf8').digest('hex');
        expect(sha256HexSync(input)).toBe(expected);
    });

    it('matches UTF-8 byte sorting (PHP SORT_STRING) for BMP vs non-BMP strings', () => {
        const sorted = ['\u{1f600}', '\ue000', 'z', 'a'].sort(compareUtf8Bytes);
        expect(sorted).toEqual(['a', 'z', '\ue000', '\u{1f600}']);
    });
});
