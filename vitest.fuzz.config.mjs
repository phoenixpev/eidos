import { resolve } from 'node:path';
import { defineConfig } from 'vitest/config';

export default defineConfig({
    resolve: {
        alias: [
            { find: '@eidos/form-builder-core/embed-protocol', replacement: resolve(__dirname, 'packages/form-builder-core/src/embed-protocol/index.ts') },
            { find: '@eidos/form-builder-core/browser', replacement: resolve(__dirname, 'packages/form-builder-core/src/browser/index.ts') },
            { find: '@eidos/form-builder-core/testing', replacement: resolve(__dirname, 'packages/form-builder-core/src/testing/index.ts') },
            { find: '@eidos/form-builder-core', replacement: resolve(__dirname, 'packages/form-builder-core/src/index.ts') },
            { find: '@', replacement: resolve(__dirname, 'resources/js') },
        ],
    },
    test: {
        environment: 'node',
        include: ['tests/Frontend/parity/fuzz.parity.ts'],
        testTimeout: 120000,
    },
});
