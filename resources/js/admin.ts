import type { Component } from 'vue';

// Types
export * from './types/submissions';
export * from './types/signing';
export * from './types/offline';
export * from './types/analytics';

// Offline outbox core
export * from './offline';

// Composables
export * from './composables/useSubmissionInbox';
export * from './composables/useSubmissionExport';
export * from './composables/useSubmissionTransitions';
export * from './composables/useEditWindow';
export * from './composables/useUndoSend';
export * from './composables/useSigningSession';
export * from './composables/useDeliveries';
export * from './composables/useEndpointHealth';
export * from './composables/useNetworkStatus';
export * from './composables/useOfflineQueue';

// Submissions & lifecycle components
export { default as FormSubmissionInbox } from './components/submissions/FormSubmissionInbox.vue';
export { default as FormSubmissionFilters } from './components/submissions/FormSubmissionFilters.vue';
export { default as FormSubmissionTable } from './components/submissions/FormSubmissionTable.vue';
export { default as FormSubmissionStatusBadge } from './components/submissions/FormSubmissionStatusBadge.vue';
export { default as FormExportDialog } from './components/submissions/FormExportDialog.vue';
export { default as FormExportStatus } from './components/submissions/FormExportStatus.vue';
export { default as FormSubmissionTransitions } from './components/submissions/FormSubmissionTransitions.vue';
export { default as FormTransitionDialog } from './components/submissions/FormTransitionDialog.vue';
export { default as FormSubmissionTimeline } from './components/submissions/FormSubmissionTimeline.vue';
export {
    default as FormStageProgress,
    type StageProgressItem,
} from './components/submissions/FormStageProgress.vue';
export { default as FormEditWindowNotice } from './components/submissions/FormEditWindowNotice.vue';
export { default as FormUndoToast } from './components/submissions/FormUndoToast.vue';
export { default as FormToastOutlet } from './components/submissions/FormToastOutlet.vue';
export { default as FormHistoricalNotice } from './components/submissions/FormHistoricalNotice.vue';
export { default as FormValueDisplay } from './components/submissions/FormValueDisplay.vue';
export { default as FormSubmissionDocuments } from './components/submissions/FormSubmissionDocuments.vue';

// Signing components
export { default as FormSigningPanel } from './components/signing/FormSigningPanel.vue';
export { default as FormDeclineDialog } from './components/signing/FormDeclineDialog.vue';
export { default as FormEnvelopeStatus } from './components/signing/FormEnvelopeStatus.vue';

// Integrations components
export { default as FormDeliveryTable } from './components/integrations/FormDeliveryTable.vue';
export { default as FormDeliveryDetail } from './components/integrations/FormDeliveryDetail.vue';
export { default as FormEndpointHealthBadge } from './components/integrations/FormEndpointHealthBadge.vue';
export { default as FormEndpointPanel } from './components/integrations/FormEndpointPanel.vue';
export { default as FormConnectionList } from './components/integrations/FormConnectionList.vue';
export { default as FormMappingPreview } from './components/integrations/FormMappingPreview.vue';

// Offline components
export { default as FormOfflineBanner } from './components/offline/FormOfflineBanner.vue';
export { default as FormOutboxReceipt } from './components/offline/FormOutboxReceipt.vue';
export { default as FormOutbox } from './components/offline/FormOutbox.vue';
export { default as FormOutboxIndicator } from './components/offline/FormOutboxIndicator.vue';
export { default as FormOutboxLogoutGuard } from './components/offline/FormOutboxLogoutGuard.vue';

// Analytics components
export { default as FormAnalyticsDashboard } from './components/analytics/FormAnalyticsDashboard.vue';
export { default as FormExperimentReport } from './components/analytics/FormExperimentReport.vue';

// Inertia page components
export { default as FormBuilderInboxFormsPage } from './pages/FormBuilder/Inbox/Forms.vue';
export { default as FormBuilderInboxIndexPage } from './pages/FormBuilder/Inbox/Index.vue';
export { default as FormBuilderInboxShowPage } from './pages/FormBuilder/Inbox/Show.vue';
export { default as FormBuilderSubmissionEditPage } from './pages/FormBuilder/Submission/Edit.vue';
export { default as FormBuilderSubmissionViewPage } from './pages/FormBuilder/Submission/View.vue';
export { default as FormBuilderSubmissionLookupPage } from './pages/FormBuilder/Submission/Lookup.vue';
export { default as FormBuilderSigningStartPage } from './pages/FormBuilder/Signing/Start.vue';
export { default as FormBuilderSigningSignPage } from './pages/FormBuilder/Signing/Sign.vue';
export { default as FormBuilderSigningDonePage } from './pages/FormBuilder/Signing/Done.vue';
export { default as FormBuilderSigningDeclinedPage } from './pages/FormBuilder/Signing/Declined.vue';
export { default as FormBuilderSigningUnavailablePage } from './pages/FormBuilder/Signing/Unavailable.vue';
export { default as FormBuilderIntegrationsDeliveriesIndexPage } from './pages/FormBuilder/Integrations/Deliveries/Index.vue';
export { default as FormBuilderAnalyticsShowPage } from './pages/FormBuilder/Analytics/Show.vue';
export { default as FormBuilderAnalyticsExperimentPage } from './pages/FormBuilder/Analytics/Experiment.vue';

export type FormBuilderPageLoader = () => Promise<{ default: Component }>;

const FORM_BUILDER_PAGES: Record<string, FormBuilderPageLoader> = {
    'FormBuilder/Inbox/Forms': () => import('./pages/FormBuilder/Inbox/Forms.vue'),
    'FormBuilder/Inbox/Index': () => import('./pages/FormBuilder/Inbox/Index.vue'),
    'FormBuilder/Inbox/Show': () => import('./pages/FormBuilder/Inbox/Show.vue'),
    'FormBuilder/Submission/Edit': () => import('./pages/FormBuilder/Submission/Edit.vue'),
    'FormBuilder/Submission/View': () => import('./pages/FormBuilder/Submission/View.vue'),
    'FormBuilder/Submission/Lookup': () => import('./pages/FormBuilder/Submission/Lookup.vue'),
    'FormBuilder/Signing/Start': () => import('./pages/FormBuilder/Signing/Start.vue'),
    'FormBuilder/Signing/Sign': () => import('./pages/FormBuilder/Signing/Sign.vue'),
    'FormBuilder/Signing/Done': () => import('./pages/FormBuilder/Signing/Done.vue'),
    'FormBuilder/Signing/Declined': () => import('./pages/FormBuilder/Signing/Declined.vue'),
    'FormBuilder/Signing/Unavailable': () => import('./pages/FormBuilder/Signing/Unavailable.vue'),
    'FormBuilder/Integrations/Deliveries/Index': () =>
        import('./pages/FormBuilder/Integrations/Deliveries/Index.vue'),
    'FormBuilder/Analytics/Show': () => import('./pages/FormBuilder/Analytics/Show.vue'),
    'FormBuilder/Analytics/Experiment': () => import('./pages/FormBuilder/Analytics/Experiment.vue'),
};

/**
 * Resolves package-shipped Inertia pages under `FormBuilder/*`.
 * Returns `null` for non-FormBuilder page names so host apps can fall through to their own glob.
 */
export function resolveFormBuilderPage(name: string): Promise<Component> | null {
    if (!name.startsWith('FormBuilder/')) {
        return null;
    }
    const loader = FORM_BUILDER_PAGES[name];
    if (!loader) {
        return null;
    }
    return loader().then((mod) => mod.default);
}
