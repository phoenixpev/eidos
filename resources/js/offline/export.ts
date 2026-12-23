import type { OfflineFileRecord, OfflineQueueItem } from '../types/offline';

export interface ZipFileEntry {
    name: string;
    data: Uint8Array;
}

const CRC32_TABLE = (() => {
    const table = new Uint32Array(256);
    for (let i = 0; i < 256; i += 1) {
        let crc = i;
        for (let bit = 0; bit < 8; bit += 1) {
            crc = (crc & 1) !== 0 ? (0xedb88320 ^ (crc >>> 1)) >>> 0 : crc >>> 1;
        }
        table[i] = crc >>> 0;
    }
    return table;
})();

function crc32(bytes: Uint8Array): number {
    let crc = 0xffffffff;
    for (let i = 0; i < bytes.length; i += 1) {
        const idx = (crc ^ (bytes[i] ?? 0)) & 0xff;
        crc = ((CRC32_TABLE[idx] ?? 0) ^ (crc >>> 8)) >>> 0;
    }
    return (crc ^ 0xffffffff) >>> 0;
}

function sanitizeZipEntryName(rawName: string): string {
    const cleaned = rawName.replace(/[/\\:*?"<>|\x00-\x1F]/g, '_').replace(/^\.+/, '');
    return cleaned.length > 0 ? cleaned.slice(0, 120) : 'file.bin';
}

/**
 * Pure TypeScript uncompressed ZIP archive builder (`STORE` method 0) with zero dependencies.
 */
export function buildZipArchive(entries: readonly ZipFileEntry[]): Blob {
    const encoder = new TextEncoder();
    const localParts: Uint8Array<ArrayBuffer>[] = [];
    const centralParts: Uint8Array<ArrayBuffer>[] = [];
    let offset = 0;

    for (const entry of entries) {
        const nameBytes = encoder.encode(entry.name);
        const data = entry.data;
        const checksum = crc32(data);
        const size = data.byteLength;

        const localHeader = new Uint8Array(new ArrayBuffer(30 + nameBytes.byteLength));
        const localView = new DataView(localHeader.buffer);
        localView.setUint32(0, 0x04034b50, true);
        localView.setUint16(4, 20, true);
        localView.setUint16(6, 0x0800, true);
        localView.setUint16(8, 0, true);
        localView.setUint16(10, 0, true);
        localView.setUint16(12, 0, true);
        localView.setUint32(14, checksum, true);
        localView.setUint32(18, size, true);
        localView.setUint32(22, size, true);
        localView.setUint16(26, nameBytes.byteLength, true);
        localView.setUint16(28, 0, true);
        localHeader.set(nameBytes, 30);

        const dataCopy = new Uint8Array(new ArrayBuffer(size));
        dataCopy.set(data);
        localParts.push(localHeader, dataCopy);

        const centralHeader = new Uint8Array(new ArrayBuffer(46 + nameBytes.byteLength));
        const centralView = new DataView(centralHeader.buffer);
        centralView.setUint32(0, 0x02014b50, true);
        centralView.setUint16(4, 20, true);
        centralView.setUint16(6, 20, true);
        centralView.setUint16(8, 0x0800, true);
        centralView.setUint16(10, 0, true);
        centralView.setUint16(12, 0, true);
        centralView.setUint16(14, 0, true);
        centralView.setUint32(16, checksum, true);
        centralView.setUint32(20, size, true);
        centralView.setUint32(24, size, true);
        centralView.setUint16(28, nameBytes.byteLength, true);
        centralView.setUint16(30, 0, true);
        centralView.setUint16(32, 0, true);
        centralView.setUint16(34, 0, true);
        centralView.setUint16(36, 0, true);
        centralView.setUint32(38, 0, true);
        centralView.setUint32(42, offset, true);
        centralHeader.set(nameBytes, 46);
        centralParts.push(centralHeader);

        offset += localHeader.byteLength + size;
    }

    const centralSize = centralParts.reduce((sum, part) => sum + part.byteLength, 0);
    const endRecord = new Uint8Array(new ArrayBuffer(22));
    const endView = new DataView(endRecord.buffer);
    endView.setUint32(0, 0x06054b50, true);
    endView.setUint16(4, 0, true);
    endView.setUint16(6, 0, true);
    endView.setUint16(8, entries.length, true);
    endView.setUint16(10, entries.length, true);
    endView.setUint32(12, centralSize, true);
    endView.setUint32(16, offset, true);
    endView.setUint16(20, 0, true);

    return new Blob([...localParts, ...centralParts, endRecord], {
        type: 'application/zip',
    });
}

export interface OutboxExportBundle {
    filename: string;
    blob: Blob;
}

/**
 * Packages an offline queue item (and any decrypted file bytes) as a downloadable
 * `.zip` archive (or `.json` when no files are attached).
 */
export function buildOutboxExportBundle(
    item: OfflineQueueItem,
    values: Record<string, unknown>,
    files: Array<{ record: OfflineFileRecord; bytes: ArrayBuffer }>,
): OutboxExportBundle {
    const manifest = {
        clientItemId: item.clientItemId,
        localReference: item.localReference,
        serverReference: item.serverReference,
        formKey: item.formKey,
        formLabel: item.formLabel,
        formVersion: item.formVersion,
        schemaHash: item.schemaHash,
        capturedAt: item.capturedAt,
        status: item.status,
        lastError: item.lastError,
        values,
        files: files.map((file, index) => ({
            archivePath: `files/${index + 1}-${sanitizeZipEntryName(file.record.name)}`,
            field: file.record.field,
            name: file.record.name,
            type: file.record.type,
            size: file.record.size,
            sha256: file.record.sha256,
        })),
    };

    const jsonString = JSON.stringify(manifest, null, 2);
    const safeRef = sanitizeZipEntryName(item.localReference || item.clientItemId);

    if (files.length === 0) {
        return {
            filename: `${safeRef}.json`,
            blob: new Blob([jsonString], { type: 'application/json' }),
        };
    }

    const encoder = new TextEncoder();
    const entries: ZipFileEntry[] = [
        { name: 'submission.json', data: encoder.encode(jsonString) },
        ...files.map((file, index) => ({
            name: `files/${index + 1}-${sanitizeZipEntryName(file.record.name)}`,
            data: new Uint8Array(file.bytes),
        })),
    ];

    return {
        filename: `${safeRef}.zip`,
        blob: buildZipArchive(entries),
    };
}
