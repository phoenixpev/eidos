const activeReloadFormIds = new Set<string>();

export function markSubmitActionReloaded(formId: string): void {
    activeReloadFormIds.add(formId);
}

export function clearSubmitActionReloaded(formId: string): void {
    activeReloadFormIds.delete(formId);
}

export function didSubmitActionReload(formId: string): boolean {
    return activeReloadFormIds.has(formId);
}
