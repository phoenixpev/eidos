/**
 * Pure ES2022 synchronous SHA-256 implementation (FIPS 180-4).
 * Zero dependencies, zero DOM/Node APIs (manual UTF-8 encoding).
 */

const K = new Uint32Array([
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
]);

/**
 * Encodes a JavaScript UTF-16 string into UTF-8 bytes without relying on `TextEncoder`
 * (replaces lone surrogates with U+FFFD to match standard UTF-8 encoding).
 */
export function encodeUtf8(input: string): Uint8Array {
    const out: number[] = [];
    for (let i = 0; i < input.length; i += 1) {
        let codePoint = input.charCodeAt(i);
        if (codePoint >= 0xd800 && codePoint <= 0xdbff) {
            if (i + 1 < input.length) {
                const next = input.charCodeAt(i + 1);
                if (next >= 0xdc00 && next <= 0xdfff) {
                    codePoint = ((codePoint - 0xd800) << 10) + (next - 0xdc00) + 0x10000;
                    i += 1;
                } else {
                    codePoint = 0xfffd;
                }
            } else {
                codePoint = 0xfffd;
            }
        } else if (codePoint >= 0xdc00 && codePoint <= 0xdfff) {
            codePoint = 0xfffd;
        }

        if (codePoint <= 0x7f) {
            out.push(codePoint);
        } else if (codePoint <= 0x7ff) {
            out.push(0xc0 | (codePoint >>> 6), 0x80 | (codePoint & 0x3f));
        } else if (codePoint <= 0xffff) {
            out.push(
                0xe0 | (codePoint >>> 12),
                0x80 | ((codePoint >>> 6) & 0x3f),
                0x80 | (codePoint & 0x3f),
            );
        } else {
            out.push(
                0xf0 | (codePoint >>> 18),
                0x80 | ((codePoint >>> 12) & 0x3f),
                0x80 | ((codePoint >>> 6) & 0x3f),
                0x80 | (codePoint & 0x3f),
            );
        }
    }
    return Uint8Array.from(out);
}

/**
 * Compares two strings by raw UTF-8 byte order (matching PHP `SORT_STRING`).
 */
export function compareUtf8Bytes(a: string, b: string): number {
    const ba = encodeUtf8(a);
    const bb = encodeUtf8(b);
    const minLen = Math.min(ba.length, bb.length);
    for (let i = 0; i < minLen; i += 1) {
        const diff = (ba[i] ?? 0) - (bb[i] ?? 0);
        if (diff !== 0) {
            return diff;
        }
    }
    return ba.length - bb.length;
}

function rotr(value: number, bits: number): number {
    return (value >>> bits) | (value << (32 - bits));
}

function wordToHex(word: number): string {
    return (word >>> 0).toString(16).padStart(8, '0');
}

/**
 * Computes a lowercase 64-character SHA-256 hex digest synchronously in pure ES2022.
 */
export function sha256HexSync(input: string): string {
    const bytes = encodeUtf8(input);
    const bitLen = bytes.length * 8;
    const paddedLen = Math.ceil((bytes.length + 9) / 64) * 64;
    const padded = new Uint8Array(paddedLen);
    padded.set(bytes, 0);
    padded[bytes.length] = 0x80;

    const bitLenHigh = Math.floor(bitLen / 0x100000000);
    const bitLenLow = bitLen >>> 0;
    const lenOffset = paddedLen - 8;
    padded[lenOffset] = (bitLenHigh >>> 24) & 0xff;
    padded[lenOffset + 1] = (bitLenHigh >>> 16) & 0xff;
    padded[lenOffset + 2] = (bitLenHigh >>> 8) & 0xff;
    padded[lenOffset + 3] = bitLenHigh & 0xff;
    padded[lenOffset + 4] = (bitLenLow >>> 24) & 0xff;
    padded[lenOffset + 5] = (bitLenLow >>> 16) & 0xff;
    padded[lenOffset + 6] = (bitLenLow >>> 8) & 0xff;
    padded[lenOffset + 7] = bitLenLow & 0xff;

    let h0 = 0x6a09e667;
    let h1 = 0xbb67ae85;
    let h2 = 0x3c6ef372;
    let h3 = 0xa54ff53a;
    let h4 = 0x510e527f;
    let h5 = 0x9b05688c;
    let h6 = 0x1f83d9ab;
    let h7 = 0x5be0cd19;

    const w = new Uint32Array(64);

    for (let offset = 0; offset < paddedLen; offset += 64) {
        for (let i = 0; i < 16; i += 1) {
            const j = offset + i * 4;
            w[i] =
                (((padded[j] ?? 0) << 24) |
                    ((padded[j + 1] ?? 0) << 16) |
                    ((padded[j + 2] ?? 0) << 8) |
                    (padded[j + 3] ?? 0)) >>>
                0;
        }
        for (let i = 16; i < 64; i += 1) {
            const w15 = w[i - 15] ?? 0;
            const w2 = w[i - 2] ?? 0;
            const s0 = (rotr(w15, 7) ^ rotr(w15, 18) ^ (w15 >>> 3)) >>> 0;
            const s1 = (rotr(w2, 17) ^ rotr(w2, 19) ^ (w2 >>> 10)) >>> 0;
            w[i] = ((w[i - 16] ?? 0) + s0 + (w[i - 7] ?? 0) + s1) >>> 0;
        }

        let a = h0;
        let b = h1;
        let c = h2;
        let d = h3;
        let e = h4;
        let f = h5;
        let g = h6;
        let h = h7;

        for (let i = 0; i < 64; i += 1) {
            const S1 = (rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25)) >>> 0;
            const ch = ((e & f) ^ (~e & g)) >>> 0;
            const temp1 = (h + S1 + ch + (K[i] ?? 0) + (w[i] ?? 0)) >>> 0;
            const S0 = (rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22)) >>> 0;
            const maj = ((a & b) ^ (a & c) ^ (b & c)) >>> 0;
            const temp2 = (S0 + maj) >>> 0;

            h = g;
            g = f;
            f = e;
            e = (d + temp1) >>> 0;
            d = c;
            c = b;
            b = a;
            a = (temp1 + temp2) >>> 0;
        }

        h0 = (h0 + a) >>> 0;
        h1 = (h1 + b) >>> 0;
        h2 = (h2 + c) >>> 0;
        h3 = (h3 + d) >>> 0;
        h4 = (h4 + e) >>> 0;
        h5 = (h5 + f) >>> 0;
        h6 = (h6 + g) >>> 0;
        h7 = (h7 + h) >>> 0;
    }

    return (
        wordToHex(h0) +
        wordToHex(h1) +
        wordToHex(h2) +
        wordToHex(h3) +
        wordToHex(h4) +
        wordToHex(h5) +
        wordToHex(h6) +
        wordToHex(h7)
    );
}
