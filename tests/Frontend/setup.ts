import { vi } from 'vitest';

if (typeof globalThis.ResizeObserver === 'undefined') {
    class ResizeObserverPolyfill implements ResizeObserver {
        observe(): void {}
        unobserve(): void {}
        disconnect(): void {}
    }
    globalThis.ResizeObserver = ResizeObserverPolyfill;
}

if (typeof window !== 'undefined' && typeof window.matchMedia !== 'function') {
    Object.defineProperty(window, 'matchMedia', {
        writable: true,
        configurable: true,
        value: vi.fn((query: string): MediaQueryList => ({
            matches: false,
            media: query,
            onchange: null,
            addListener: vi.fn(),
            removeListener: vi.fn(),
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
            dispatchEvent: vi.fn(() => false),
        })),
    });
}

if (typeof Element !== 'undefined') {
    if (typeof Element.prototype.scrollIntoView !== 'function') {
        Element.prototype.scrollIntoView = vi.fn();
    }
    if (typeof Element.prototype.hasPointerCapture !== 'function') {
        Element.prototype.hasPointerCapture = vi.fn(() => false);
    }
    if (typeof Element.prototype.setPointerCapture !== 'function') {
        Element.prototype.setPointerCapture = vi.fn();
    }
    if (typeof Element.prototype.releasePointerCapture !== 'function') {
        Element.prototype.releasePointerCapture = vi.fn();
    }
}

if (typeof globalThis.PointerEvent === 'undefined' && typeof MouseEvent !== 'undefined') {
    class PointerEventPolyfill extends MouseEvent {
        readonly pointerId: number;
        readonly pointerType: string;
        readonly isPrimary: boolean;
        readonly width: number;
        readonly height: number;
        readonly pressure: number;

        constructor(type: string, params: PointerEventInit = {}) {
            super(type, params);
            this.pointerId = params.pointerId ?? 0;
            this.pointerType = params.pointerType ?? '';
            this.isPrimary = params.isPrimary ?? false;
            this.width = params.width ?? 1;
            this.height = params.height ?? 1;
            this.pressure = params.pressure ?? 0;
        }
    }

    Object.defineProperty(globalThis, 'PointerEvent', {
        writable: true,
        configurable: true,
        value: PointerEventPolyfill,
    });
}
