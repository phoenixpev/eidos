import { describe, expect, it } from 'vitest';
import { applyMask, unmaskValue } from '@/engine/mask';

describe('input mask helpers', () => {
    it('returns input unchanged when mask is null, undefined, or empty', () => {
        expect(applyMask('abc-123', null)).toBe('abc-123');
        expect(applyMask('abc-123', undefined)).toBe('abc-123');
        expect(applyMask('abc-123', '')).toBe('abc-123');
        expect(unmaskValue('abc-123', null)).toBe('abc-123');
        expect(unmaskValue('abc-123', undefined)).toBe('abc-123');
        expect(unmaskValue('abc-123', '')).toBe('abc-123');
    });

    it('formats digits using # and 9 tokens with literal separators', () => {
        expect(applyMask('5551234567', '(###) ###-####')).toBe('(555) 123-4567');
        expect(applyMask('4242424242424242', '9999 9999 9999 9999')).toBe('4242 4242 4242 4242');
        expect(applyMask('(555) 123-4567', '(###) ###-####')).toBe('(555) 123-4567');
    });

    it('supports A (letter) and * (alphanumeric) tokens', () => {
        expect(applyMask('ab12c', 'AA-**-*')).toBe('ab-12-c');
        expect(applyMask('12ab34', 'AA-##')).toBe('ab-34');
        expect(applyMask('a!b@1#2', 'AA-**')).toBe('ab-12');
    });

    it('handles partial inputs and extra trailing characters safely', () => {
        expect(applyMask('5551', '(###) ###-####')).toBe('(555) 1');
        expect(applyMask('123456789012345', '###-###')).toBe('123-456');
        expect(applyMask('', '(###) ###-####')).toBe('');
    });

    it('unmasks formatted values back to raw token characters', () => {
        expect(unmaskValue('(555) 123-4567', '(###) ###-####')).toBe('5551234567');
        expect(unmaskValue('4242 4242 4242 4242', '9999 9999 9999 9999')).toBe('4242424242424242');
        expect(unmaskValue('AB-12-C', 'AA-**-*')).toBe('AB12C');
        expect(unmaskValue('5551234567', '(###) ###-####')).toBe('5551234567');
    });

    it('preserves round-trip parity between applyMask and unmaskValue', () => {
        const mask = 'AA-####-**';
        const raw = 'GB2026X9';
        const masked = applyMask(raw, mask);
        expect(masked).toBe('GB-2026-X9');
        expect(unmaskValue(masked, mask)).toBe(raw);
    });
});
