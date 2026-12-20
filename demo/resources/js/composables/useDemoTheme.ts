import { shallowRef } from 'vue';

const STORAGE_KEY = 'eidos-demo-theme';

const isDark = shallowRef<boolean>(false);
let initialized = false;

function applyThemeClass(dark: boolean): void {
    if (typeof document === 'undefined') {
        return;
    }
    document.documentElement.classList.toggle('dark', dark);
}

export function initDemoTheme(): void {
    if (initialized || typeof window === 'undefined') {
        return;
    }
    initialized = true;

    let initial = document.documentElement.classList.contains('dark');
    try {
        const stored = window.localStorage.getItem(STORAGE_KEY);
        if (stored === 'dark') {
            initial = true;
        } else if (stored === 'light') {
            initial = false;
        } else if (window.matchMedia?.('(prefers-color-scheme: dark)').matches) {
            initial = true;
        }
    } catch {
        // Ignore storage restrictions
    }

    isDark.value = initial;
    applyThemeClass(initial);
}

export function useDemoTheme() {
    initDemoTheme();

    function setDark(next: boolean): void {
        isDark.value = next;
        applyThemeClass(next);
        if (typeof window !== 'undefined') {
            try {
                window.localStorage.setItem(STORAGE_KEY, next ? 'dark' : 'light');
            } catch {
                // Ignore storage restrictions
            }
        }
    }

    function toggleDark(): void {
        setDark(!isDark.value);
    }

    return {
        isDark,
        setDark,
        toggleDark,
    };
}
