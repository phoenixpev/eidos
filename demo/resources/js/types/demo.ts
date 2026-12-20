import type { FormFlashPayload } from '@eidos/laravel-forms';

export interface DemoUser {
    id: number | string;
    name: string;
    email: string;
}

export interface DemoRouteItem {
    title: string;
    href: string;
    description: string;
}

export type ValidationModeOption = 'on_submit' | 'per_field' | 'on_blur' | 'blur_then_live';

export interface DemoSharedProps {
    demoUser?: DemoUser | null;
    flash?: {
        formBuilder?: FormFlashPayload | null;
    };
    [key: string]: unknown;
}
