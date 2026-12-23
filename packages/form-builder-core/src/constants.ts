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
