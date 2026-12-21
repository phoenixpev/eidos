export function slugify(value: string): string {
    return value
        .toLowerCase()
        .replace(/[^a-z0-9_-]+/g, '-')
        .replace(/-{2,}/g, '-')
        .replace(/^-+|-+$/g, '');
}

export function buildFieldId(formId: string, path: string): string {
    const formSlug = slugify(formId) || 'form';
    const pathSlug = slugify(path) || 'field';
    return `fb-${formSlug}-${pathSlug}`;
}

export function buildFieldHintId(fieldId: string): string {
    return `${fieldId}-hint`;
}

export function buildFieldErrorId(fieldId: string): string {
    return `${fieldId}-error`;
}

export function buildFieldWarningId(fieldId: string): string {
    return `${fieldId}-warning`;
}

export function buildFieldFeedbackId(fieldId: string): string {
    return `${fieldId}-feedback`;
}

export function buildFieldCountId(fieldId: string): string {
    return `${fieldId}-count`;
}

export function buildStepId(formId: string, stepName: string): string {
    const formSlug = slugify(formId) || 'form';
    const stepSlug = slugify(stepName) || 'step';
    return `fb-${formSlug}-step-${stepSlug}`;
}

export function buildSectionId(formId: string, sectionKey: string): string {
    const formSlug = slugify(formId) || 'form';
    const sectionSlug = slugify(sectionKey) || 'section';
    return `fb-${formSlug}-section-${sectionSlug}`;
}
