import type { OfflineEncryptedPayload } from '../types/offline';

const AES_GCM_IV_BYTES = 12;
const AES_GCM_KEY_LENGTH = 256;

export function hasWebCrypto(): boolean {
    return (
        typeof globalThis !== 'undefined' &&
        typeof globalThis.crypto !== 'undefined' &&
        typeof globalThis.crypto.subtle !== 'undefined' &&
        typeof globalThis.crypto.subtle.generateKey === 'function' &&
        typeof globalThis.crypto.subtle.encrypt === 'function' &&
        typeof globalThis.crypto.subtle.decrypt === 'function' &&
        typeof globalThis.crypto.getRandomValues === 'function'
    );
}

/**
 * Copies bytes into a fresh `ArrayBuffer`-backed `Uint8Array` for strict WebCrypto compatibility.
 */
export function toOwnedUint8Array(input: ArrayBuffer | ArrayBufferView): Uint8Array<ArrayBuffer> {
    if (input instanceof ArrayBuffer) {
        const copy = new ArrayBuffer(input.byteLength);
        const view = new Uint8Array(copy);
        view.set(new Uint8Array(input));
        return view;
    }
    const copy = new ArrayBuffer(input.byteLength);
    const view = new Uint8Array(copy);
    view.set(new Uint8Array(input.buffer, input.byteOffset, input.byteLength));
    return view;
}

/**
 * Generates a non-extractable AES-GCM 256-bit CryptoKey suitable for IndexedDB storage.
 */
export async function generateNonExtractableKey(): Promise<CryptoKey> {
    if (!hasWebCrypto()) {
        throw new Error('WebCrypto API is not available in this environment.');
    }
    return globalThis.crypto.subtle.generateKey(
        {
            name: 'AES-GCM',
            length: AES_GCM_KEY_LENGTH,
        },
        false,
        ['encrypt', 'decrypt'],
    );
}

export async function encryptBytes(
    key: CryptoKey,
    plaintext: ArrayBuffer | ArrayBufferView,
): Promise<{ iv: Uint8Array<ArrayBuffer>; ciphertext: ArrayBuffer }> {
    if (!hasWebCrypto()) {
        throw new Error('WebCrypto API is not available in this environment.');
    }
    const iv = new Uint8Array(new ArrayBuffer(AES_GCM_IV_BYTES));
    globalThis.crypto.getRandomValues(iv);
    const data = toOwnedUint8Array(plaintext);
    const ciphertext = await globalThis.crypto.subtle.encrypt(
        { name: 'AES-GCM', iv },
        key,
        data,
    );
    return { iv, ciphertext };
}

export async function decryptBytes(
    key: CryptoKey,
    iv: ArrayBuffer | ArrayBufferView,
    ciphertext: ArrayBuffer | ArrayBufferView,
): Promise<ArrayBuffer> {
    if (!hasWebCrypto()) {
        throw new Error('WebCrypto API is not available in this environment.');
    }
    const normalizedIv = toOwnedUint8Array(iv);
    const normalizedCiphertext = toOwnedUint8Array(ciphertext);
    return globalThis.crypto.subtle.decrypt(
        { name: 'AES-GCM', iv: normalizedIv },
        key,
        normalizedCiphertext,
    );
}

export async function encryptJsonPayload(
    key: CryptoKey,
    payload: unknown,
): Promise<OfflineEncryptedPayload> {
    const encoded = new TextEncoder().encode(JSON.stringify(payload));
    return encryptBytes(key, encoded);
}

export async function decryptJsonPayload<T = unknown>(
    key: CryptoKey,
    encrypted: OfflineEncryptedPayload,
): Promise<T> {
    const plaintext = await decryptBytes(key, encrypted.iv, encrypted.ciphertext);
    const text = new TextDecoder('utf-8', { fatal: true }).decode(plaintext);
    return JSON.parse(text) as T;
}

export async function sha256Hex(buffer: ArrayBuffer | ArrayBufferView): Promise<string | null> {
    const subtle = typeof globalThis !== 'undefined' ? globalThis.crypto?.subtle : undefined;
    if (!subtle || typeof subtle.digest !== 'function') {
        return null;
    }
    const bytes = toOwnedUint8Array(buffer);
    const digest = await subtle.digest('SHA-256', bytes);
    const digestView = new Uint8Array(digest);
    let hex = '';
    for (let i = 0; i < digestView.length; i += 1) {
        hex += (digestView[i] ?? 0).toString(16).padStart(2, '0');
    }
    return hex;
}
