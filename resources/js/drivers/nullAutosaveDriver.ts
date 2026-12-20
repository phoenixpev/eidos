import type { AutosaveDriver } from '../types';

export const nullAutosaveDriver: AutosaveDriver = {
    async save() {
        return null;
    },
    async load() {
        return null;
    },
    async clear() {
        // No-op
    },
};
