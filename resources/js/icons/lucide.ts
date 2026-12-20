import type { Component } from 'vue';

export type IconResolver = (name: string) => Component | null;

export const lucideIcons: Record<string, Component> = {};

export const resolveLucideIcon: IconResolver = (name) => lucideIcons[name] ?? null;
