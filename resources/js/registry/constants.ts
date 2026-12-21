export const EMPTY_SELECT_SENTINEL = '__eidos_empty__' as const;

export const DEFAULT_BASE_HEADING_LEVEL = 2;
export const MIN_HEADING_LEVEL = 2;
export const MAX_HEADING_LEVEL = 6;

export const MAX_REGEX_LENGTH = 256;
export const MAX_REGEX_SUBJECT_LENGTH = 16384;

export const MULTI_VALUE_COMPONENTS = new Set<string>([
    'multi-select',
    'checkbox-group',
    'tag-input',
    'repeater',
    'table_repeater',
]);

export const LAYOUT_ONLY_COMPONENTS = new Set<string>([
    'grid',
    'columns',
    'flex',
    'section',
    'fieldset',
    'tabs',
    'tab',
    'step',
]);

export const REPEATER_COMPONENTS = new Set<string>(['repeater', 'table_repeater']);

export const DATA_SLOT = {
    formRoot: 'form-root',
    fieldWrapper: 'field-wrapper',
    fieldLabel: 'field-label',
    fieldHint: 'field-hint',
    fieldInput: 'field-input',
    fieldError: 'field-error',
    fieldWarning: 'field-warning',
    fieldPositive: 'field-positive',
    fieldInfo: 'field-info',
    fieldCount: 'field-count',
    section: 'section',
    sectionHeader: 'section-header',
    sectionBody: 'section-body',
    repeater: 'repeater',
    repeaterItem: 'repeater-item',
    actionArea: 'action-area',
    actionButton: 'action-button',
    modalContent: 'modal-content',
    autosaveBanner: 'autosave-banner',
    autosaveStatus: 'autosave-status',
    errorSummary: 'error-summary',
    warningSummary: 'warning-summary',
    filterBar: 'filter-bar',
    activeFilterChips: 'active-filter-chips',
    bulkEdit: 'bulk-edit',
    conversationalCard: 'conversational-card',
    splitPreview: 'split-preview',
    outlineSidebar: 'outline-sidebar',
    fieldInline: 'field-inline',
    blockBuilder: 'block-builder',
    blockBuilderItem: 'block-builder-item',
    receiptView: 'receipt-view',
    crossTabBanner: 'cross-tab-banner',
    presenceBanner: 'presence-banner',
    formSkeleton: 'form-skeleton',
    debugInspectorToggle: 'debug-inspector-toggle',
    debugInspectorPanel: 'debug-inspector-panel',
    inspectorAutofill: 'inspector-autofill',
    SPAM_HONEYPOT: 'spam-honeypot',
    SPAM_CAPTCHA: 'spam-captcha',
} as const;
