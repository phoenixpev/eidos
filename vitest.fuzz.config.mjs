import { resolve } from 'node:path';
import { defineConfig } from 'vitest/config';

export default defineConfig({
    resolve: {
        alias: {
            '@': resolve(__dirname, 'resources/js'),
        },
    },
    test: {
        environment: 'node',
        include: ['tests/Frontend/parity/fuzz.parity.ts'],
        testTimeout: 120000,
    },
});
