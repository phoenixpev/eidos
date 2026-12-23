/**
 * Zero-dependency, DOM-free testing helpers for @eidos/form-builder-core/testing.
 * Usable directly in Node Vitest suites without jsdom/happy-dom or Vue.
 */

export interface CoreTransportRequest {
    url: string;
    method: string;
    headers?: Record<string, string>;
    body?: unknown;
}

export interface CoreTransportResponse<T = unknown> {
    status: number;
    data: T;
    headers?: Record<string, string>;
}

export interface CoreTransport {
    send<T = unknown>(req: CoreTransportRequest): Promise<CoreTransportResponse<T>>;
}

export interface FakeTransport extends CoreTransport {
    readonly calls: ReadonlyArray<CoreTransportRequest>;
    respond(
        matcher: string | ((req: CoreTransportRequest) => boolean),
        response: CoreTransportResponse | ((req: CoreTransportRequest) => CoreTransportResponse),
    ): FakeTransport;
    reset(): void;
}

export function createFakeTransport(
    defaultResponse: CoreTransportResponse = { status: 200, data: { ok: true } },
): FakeTransport {
    const calls: CoreTransportRequest[] = [];
    const routes: Array<{
        match: (req: CoreTransportRequest) => boolean;
        reply: (req: CoreTransportRequest) => CoreTransportResponse;
    }> = [];

    const transport: FakeTransport = {
        get calls(): ReadonlyArray<CoreTransportRequest> {
            return calls;
        },

        respond(matcher, response): FakeTransport {
            const match =
                typeof matcher === 'string'
                    ? (req: CoreTransportRequest) => req.url === matcher
                    : matcher;
            const reply =
                typeof response === 'function' ? response : () => response;
            routes.push({ match, reply });
            return transport;
        },

        reset(): void {
            calls.length = 0;
            routes.length = 0;
        },

        async send<T = unknown>(req: CoreTransportRequest): Promise<CoreTransportResponse<T>> {
            calls.push(req);
            const route = routes.find((entry) => entry.match(req));
            const res = route ? route.reply(req) : defaultResponse;
            return res as CoreTransportResponse<T>;
        },
    };

    return transport;
}

export interface TestStoreOptions {
    initialValues?: Record<string, unknown>;
}

export interface CoreTestStore {
    getValues(): Record<string, unknown>;
    getValue(path: string): unknown;
    setValue(path: string, value: unknown): void;
    reset(nextValues?: Record<string, unknown>): void;
    subscribe(listener: (values: Readonly<Record<string, unknown>>) => void): () => void;
}

export function createTestStore(options: TestStoreOptions = {}): CoreTestStore {
    const initial: Record<string, unknown> = { ...(options.initialValues ?? {}) };
    let state: Record<string, unknown> = { ...initial };
    const listeners = new Set<(values: Readonly<Record<string, unknown>>) => void>();

    function notify(): void {
        const snapshot: Readonly<Record<string, unknown>> = { ...state };
        for (const listener of listeners) {
            listener(snapshot);
        }
    }

    return {
        getValues: () => ({ ...state }),
        getValue: (path: string) => state[path],
        setValue: (path: string, value: unknown) => {
            if (path === '__proto__' || path === 'constructor' || path === 'prototype') {
                return;
            }
            state = { ...state, [path]: value };
            notify();
        },
        reset: (nextValues?: Record<string, unknown>) => {
            state = nextValues ? { ...nextValues } : { ...initial };
            notify();
        },
        subscribe: (listener) => {
            listeners.add(listener);
            return () => {
                listeners.delete(listener);
            };
        },
    };
}
