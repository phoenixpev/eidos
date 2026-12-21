import type {
    ActionAlign,
    ActionVariant,
    BreakpointKey,
    CollapseBreakpoint,
    Density,
    LabelPosition,
    ModalSize,
    ResponsiveSpan,
    SlideOverSide,
    SplitPreviewRatio,
    ThemePreset,
} from '../types';

export interface ThemePresetStyle {
    root: string;
    fieldInput: string;
    section: string;
    fieldset: string;
    card: string;
}

export interface DensityStyle {
    formGap: string;
    fieldGap: string;
    inputPadding: string;
    sectionPadding: string;
    textSize: string;
    labelSize: string;
}

export interface LabelPositionStyle {
    wrapper: string;
    label: string;
    control: string;
}

export const THEME_PRESET_CLASSES: Record<ThemePreset, ThemePresetStyle> = {
    default: {
        root: 'bg-fb-surface text-fb-foreground',
        fieldInput:
            'rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
        section:
            'rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface shadow-xs',
        fieldset: 'rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface',
        card: 'rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface shadow-xs',
    },
    minimal: {
        root: 'bg-transparent text-fb-foreground',
        fieldInput:
            'rounded-none border-0 border-b border-fb-border bg-transparent text-fb-foreground focus-visible:border-fb-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-fb-ring',
        section: 'border-0 border-b border-fb-border bg-transparent',
        fieldset: 'border-0 bg-transparent',
        card: 'bg-transparent',
    },
    bordered: {
        root: 'bg-fb-surface text-fb-foreground',
        fieldInput:
            'rounded-[var(--radius-fb-input)] border-2 border-fb-border bg-fb-surface-muted/40 text-fb-foreground focus-visible:border-fb-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
        section:
            'rounded-[var(--radius-fb-card)] border-2 border-fb-border bg-fb-surface-muted/30',
        fieldset:
            'rounded-[var(--radius-fb-card)] border-2 border-fb-border bg-fb-surface-muted/30',
        card: 'rounded-[var(--radius-fb-card)] border-2 border-fb-border bg-fb-surface',
    },
};

export const DENSITY_CLASSES: Record<Density, DensityStyle> = {
    compact: {
        formGap: 'space-y-3',
        fieldGap: 'gap-1',
        inputPadding: 'px-2.5 py-1.5',
        sectionPadding: 'p-3',
        textSize: 'text-sm',
        labelSize: 'text-xs font-medium',
    },
    comfortable: {
        formGap: 'space-y-5',
        fieldGap: 'gap-1.5',
        inputPadding: 'px-3 py-2',
        sectionPadding: 'p-5',
        textSize: 'text-sm',
        labelSize: 'text-sm font-medium',
    },
    spacious: {
        formGap: 'space-y-7',
        fieldGap: 'gap-2',
        inputPadding: 'px-4 py-2.5',
        sectionPadding: 'p-6',
        textSize: 'text-base',
        labelSize: 'text-sm font-semibold',
    },
};

export const LABEL_POSITION_CLASSES: Record<LabelPosition, LabelPositionStyle> = {
    top: {
        wrapper: 'flex flex-col',
        label: 'block',
        control: 'w-full',
    },
    left: {
        wrapper: 'grid grid-cols-1 items-start gap-2 sm:grid-cols-12 sm:gap-4',
        label: 'sm:col-span-4 sm:pt-2',
        control: 'sm:col-span-8',
    },
    hidden: {
        wrapper: 'flex flex-col',
        label: 'sr-only',
        control: 'w-full',
    },
};

export const COL_SPAN_CLASSES: Record<BreakpointKey, Record<number, string>> = {
    default: {
        1: 'col-span-1',
        2: 'col-span-2',
        3: 'col-span-3',
        4: 'col-span-4',
        5: 'col-span-5',
        6: 'col-span-6',
        7: 'col-span-7',
        8: 'col-span-8',
        9: 'col-span-9',
        10: 'col-span-10',
        11: 'col-span-11',
        12: 'col-span-12',
    },
    sm: {
        1: 'sm:col-span-1',
        2: 'sm:col-span-2',
        3: 'sm:col-span-3',
        4: 'sm:col-span-4',
        5: 'sm:col-span-5',
        6: 'sm:col-span-6',
        7: 'sm:col-span-7',
        8: 'sm:col-span-8',
        9: 'sm:col-span-9',
        10: 'sm:col-span-10',
        11: 'sm:col-span-11',
        12: 'sm:col-span-12',
    },
    md: {
        1: 'md:col-span-1',
        2: 'md:col-span-2',
        3: 'md:col-span-3',
        4: 'md:col-span-4',
        5: 'md:col-span-5',
        6: 'md:col-span-6',
        7: 'md:col-span-7',
        8: 'md:col-span-8',
        9: 'md:col-span-9',
        10: 'md:col-span-10',
        11: 'md:col-span-11',
        12: 'md:col-span-12',
    },
    lg: {
        1: 'lg:col-span-1',
        2: 'lg:col-span-2',
        3: 'lg:col-span-3',
        4: 'lg:col-span-4',
        5: 'lg:col-span-5',
        6: 'lg:col-span-6',
        7: 'lg:col-span-7',
        8: 'lg:col-span-8',
        9: 'lg:col-span-9',
        10: 'lg:col-span-10',
        11: 'lg:col-span-11',
        12: 'lg:col-span-12',
    },
    xl: {
        1: 'xl:col-span-1',
        2: 'xl:col-span-2',
        3: 'xl:col-span-3',
        4: 'xl:col-span-4',
        5: 'xl:col-span-5',
        6: 'xl:col-span-6',
        7: 'xl:col-span-7',
        8: 'xl:col-span-8',
        9: 'xl:col-span-9',
        10: 'xl:col-span-10',
        11: 'xl:col-span-11',
        12: 'xl:col-span-12',
    },
};

export const COL_START_CLASSES: Record<BreakpointKey, Record<number, string>> = {
    default: {
        1: 'col-start-1',
        2: 'col-start-2',
        3: 'col-start-3',
        4: 'col-start-4',
        5: 'col-start-5',
        6: 'col-start-6',
        7: 'col-start-7',
        8: 'col-start-8',
        9: 'col-start-9',
        10: 'col-start-10',
        11: 'col-start-11',
        12: 'col-start-12',
    },
    sm: {
        1: 'sm:col-start-1',
        2: 'sm:col-start-2',
        3: 'sm:col-start-3',
        4: 'sm:col-start-4',
        5: 'sm:col-start-5',
        6: 'sm:col-start-6',
        7: 'sm:col-start-7',
        8: 'sm:col-start-8',
        9: 'sm:col-start-9',
        10: 'sm:col-start-10',
        11: 'sm:col-start-11',
        12: 'sm:col-start-12',
    },
    md: {
        1: 'md:col-start-1',
        2: 'md:col-start-2',
        3: 'md:col-start-3',
        4: 'md:col-start-4',
        5: 'md:col-start-5',
        6: 'md:col-start-6',
        7: 'md:col-start-7',
        8: 'md:col-start-8',
        9: 'md:col-start-9',
        10: 'md:col-start-10',
        11: 'md:col-start-11',
        12: 'md:col-start-12',
    },
    lg: {
        1: 'lg:col-start-1',
        2: 'lg:col-start-2',
        3: 'lg:col-start-3',
        4: 'lg:col-start-4',
        5: 'lg:col-start-5',
        6: 'lg:col-start-6',
        7: 'lg:col-start-7',
        8: 'lg:col-start-8',
        9: 'lg:col-start-9',
        10: 'lg:col-start-10',
        11: 'lg:col-start-11',
        12: 'lg:col-start-12',
    },
    xl: {
        1: 'xl:col-start-1',
        2: 'xl:col-start-2',
        3: 'xl:col-start-3',
        4: 'xl:col-start-4',
        5: 'xl:col-start-5',
        6: 'xl:col-start-6',
        7: 'xl:col-start-7',
        8: 'xl:col-start-8',
        9: 'xl:col-start-9',
        10: 'xl:col-start-10',
        11: 'xl:col-start-11',
        12: 'xl:col-start-12',
    },
};

export const GRID_COLS_CLASSES: Record<number, string> = {
    1: 'grid-cols-1',
    2: 'grid-cols-2',
    3: 'grid-cols-3',
    4: 'grid-cols-4',
    5: 'grid-cols-5',
    6: 'grid-cols-6',
    7: 'grid-cols-7',
    8: 'grid-cols-8',
    9: 'grid-cols-9',
    10: 'grid-cols-10',
    11: 'grid-cols-11',
    12: 'grid-cols-12',
};

export const GAP_CLASSES: Record<number, string> = {
    0: 'gap-0',
    1: 'gap-1',
    2: 'gap-2',
    3: 'gap-3',
    4: 'gap-4',
    5: 'gap-5',
    6: 'gap-6',
    7: 'gap-7',
    8: 'gap-8',
    9: 'gap-9',
    10: 'gap-10',
    11: 'gap-11',
    12: 'gap-12',
};

export const ACTION_ALIGN_CLASSES: Record<ActionAlign, string> = {
    start: 'justify-start',
    center: 'justify-center',
    end: 'justify-end',
    between: 'justify-between',
};

export const ACTION_VARIANT_CLASSES: Record<ActionVariant, string> = {
    primary:
        'bg-fb-primary text-fb-primary-foreground hover:opacity-90 focus-visible:ring-fb-ring',
    secondary:
        'bg-fb-surface-muted text-fb-foreground hover:bg-fb-border/60 focus-visible:ring-fb-ring',
    outline:
        'border border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring',
    ghost: 'bg-transparent text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring',
    destructive:
        'bg-fb-danger text-fb-danger-foreground hover:opacity-90 focus-visible:ring-fb-danger',
    link: 'bg-transparent text-fb-primary underline-offset-4 hover:underline focus-visible:ring-fb-ring',
};

export const MODAL_SIZE_CLASSES: Record<ModalSize, string> = {
    sm: 'max-w-sm',
    md: 'max-w-md',
    lg: 'max-w-lg',
    xl: 'max-w-xl',
    '2xl': 'max-w-2xl',
    full: 'max-w-[calc(100vw-2rem)]',
};

export const SLIDE_OVER_SIDE_CLASSES: Record<SlideOverSide, string> = {
    left: 'inset-y-0 start-0 border-e',
    right: 'inset-y-0 end-0 border-s',
};

export const BREAKPOINT_MAX_WIDTH_PX: Record<CollapseBreakpoint, number> = {
    sm: 639,
    md: 767,
    lg: 1023,
    xl: 1279,
};

export const SPLIT_PREVIEW_RATIO_CLASSES: Record<
    SplitPreviewRatio,
    { form: string; preview: string }
> = {
    '40/60': {
        form: 'lg:col-span-5',
        preview: 'lg:col-span-7',
    },
    '50/50': {
        form: 'lg:col-span-6',
        preview: 'lg:col-span-6',
    },
    '60/40': {
        form: 'lg:col-span-7',
        preview: 'lg:col-span-5',
    },
    '65/35': {
        form: 'lg:col-span-8',
        preview: 'lg:col-span-4',
    },
};

const BREAKPOINT_ORDER: readonly BreakpointKey[] = ['default', 'sm', 'md', 'lg', 'xl'];

export function resolveColSpanClasses(span: ResponsiveSpan | null | undefined): string {
    if (!span) {
        return COL_SPAN_CLASSES.default[12] ?? 'col-span-12';
    }

    const classes: string[] = [];
    for (const bp of BREAKPOINT_ORDER) {
        const value = span[bp];
        if (typeof value === 'number') {
            const cls = COL_SPAN_CLASSES[bp][value];
            if (cls) {
                classes.push(cls);
            }
        }
    }

    return classes.length > 0 ? classes.join(' ') : (COL_SPAN_CLASSES.default[12] ?? 'col-span-12');
}

export function resolveColStartClasses(start: ResponsiveSpan | null | undefined): string {
    if (!start) {
        return '';
    }

    const classes: string[] = [];
    for (const bp of BREAKPOINT_ORDER) {
        const value = start[bp];
        if (typeof value === 'number') {
            const cls = COL_START_CLASSES[bp][value];
            if (cls) {
                classes.push(cls);
            }
        }
    }

    return classes.join(' ');
}

export function resolveGridColsClass(cols: number | undefined): string {
    if (typeof cols !== 'number') {
        return GRID_COLS_CLASSES[12] ?? 'grid-cols-12';
    }
    return GRID_COLS_CLASSES[cols] ?? GRID_COLS_CLASSES[12] ?? 'grid-cols-12';
}

export function resolveGapClass(gap: number | undefined): string {
    if (typeof gap !== 'number') {
        return GAP_CLASSES[4] ?? 'gap-4';
    }
    return GAP_CLASSES[gap] ?? GAP_CLASSES[4] ?? 'gap-4';
}
