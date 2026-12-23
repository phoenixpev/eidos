# Changelog

All notable changes to `eidos/laravel-forms` and `@eidos/laravel-forms` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- **Wave 4F performance indexes (`add_wave4f_performance_indexes.php.stub`):** Added additive reversible migration stub (demo `2026_12_23_000051_add_wave4f_performance_indexes.php`; `56` total package stubs under `--tag=form-builder-migrations`) creating indexes `fb_ss_status_notified_idx` on `form_signing_signers(status, notified_at)`, `fb_ai_runs_created_at_idx` on `form_ai_runs(created_at)`, and `fb_idem_token_tenant_form_idx` on `form_idempotency_records(token_id, tenant_id, form_key)`.
- **Polish regression tests:** Added `PostV04PolishTest` (including the once-per-export `SubmissionExporter` `temporaryUrl()` fallback logging and per-export reset regression test) and extended `MigrationParityWave4FTest` (`56` stubs, including `000051` index parity and SQLite `up()`/`down()`/`re-up()` reversibility).

### Changed

- **Tenant-prefixed promoted uploads:** Scoped promoted tenant upload directories with `TenantContext::pathSegment($tenantId)` (`t_{sha256_24}`) in `TempUploadStore::promote()` and `DefaultStorageMediaAdapter::store()` without double-appending when the segment is already present; non-tenant paths remain unchanged.

### Fixed

- **Disabled/readonly field contrast (WCAG 2.2 AA):** Removed outer `opacity-60` wrappers in `FileUploadField.vue`, `ImageUploadField.vue`, `FieldWrapper.vue`, `SignatureField.vue`, `RichTextField.vue`, `MarkdownEditorField.vue`, and `SegmentedControlField.vue` to preserve contrast (`7.04:1` for upload helper metadata in light and dark themes) and prevent opacity compounding; scoped dimming to disabled controls and decorative icons while keeping readonly uploaded avatar previews at full opacity in `ImageUploadField.vue`.
- **Export `temporaryUrl()` fallback logging (`SubmissionExporter`):** Logged `temporaryUrl()` fallback failures once per export (reset per CSV/XLSX export run) as `debug` (`form_builder.export.file_url_generation_unavailable`) for `RuntimeException` and `warning` (`form_builder.export.file_url_generation_failed`) otherwise, emitting strictly `['disk', 'exception']` with zero paths or PII.
- **Deferred submission & embed cleanups:** Passed `$decoded` to `UndoSendCoordinator::claimLinkedSubmissionForProcessing()` in `ProcessDeferredSubmissionJob` and removed unused `EmbedController::EMBED_OWNER_KEY_ATTRIBUTE`.

### Security, CI & Dependencies

- **Real axe-core WCAG 2.2 AA audits:** Installed `@axe-core/playwright` (`^4.0.0`) in root `devDependencies` (retaining `optional: true` in `peerDependenciesMeta` for package consumers) and added an `expect(audit.ran).toBe(true)` guard in `e2e/a11y/playground.spec.ts` so `e2e/a11y/` (`12/12` Playground and focus/motion specs green) and the `a11y-playground` CI job execute real WCAG 2.2 AA axe-core audits.
- **GitHub Actions hardening (`.github/workflows/ci.yml`):** Pinned all `39` `uses:` workflow references to commit SHAs (matching `shivammathur/setup-php`'s inline comment to exact upstream tag `# 2.41.0`), added `pnpm --dir demo audit` to the `demo` job, and updated `a11y-playground` job metadata for installed `@axe-core/playwright`.

## [0.4.0] - 2026-12-23

### Added

#### Submissions & Lifecycle (E01)

- **Admin submission inbox (`FormSubmissionInbox`):** Opt-in admin inbox routes under `form-builder.admin.prefix` (`form-builder/admin/inbox/*`, gated by `admin.enabled => false`), per-form columns, status counts, search, date filters, and `@eidos/laravel-forms/admin` UI components.
- **Multi-stage quorum workflows:** Configurable submission workflows (`SubmissionWorkflow`, `WorkflowEngine`) supporting sequential/parallel approval stages, quorum counts, SLA breach detection (`form-builder:check-sla`), and audited transitions (`form_submission_transitions`, `form_submission_approvals`).
- **Optimistic-lock conflict resolution:** `POST /_form-builder/{formKey}/conflict` (`ConflictController`, `ConflictResolver`) returning 3-way field diffs and short-lived resolution tokens, returning `410` (`subject_deleted`) when the target record was deleted and `409` with `details.current_lock_version` on optimistic-lock mismatches (`OptimisticLockException`).
- **Submission exports (`SubmissionExporter`):** Native streaming CSV export with optional `openspout/openspout` streaming XLSX support, spreadsheet formula-injection neutralization (`export.csv_injection_guard => true`), signed downloads, fail-closed `FormSubmission::values()` decryption checks, and `form-builder:prune-exports`.
- **Self-service submission editing (`SubmissionEditController`):** Wildcard-aware `canSee` / `canEdit` enforcement across repeaters and blocks, strict upload token allowlisting on edit updates, hidden `BlockBuilder` row preservation, withdrawal endpoint, and `submissions.edit.*` limits.
- **Anti-oracle submission lookup (`SubmissionLookupController`):** Opt-in (`submissions.lookup.enabled => false`) lookup endpoint returning HTTP `202` with identical response bodies and constant-time padding (`submissions.lookup.min_response_ms => 400`).
- **Undo-send cancel (`UndoSendCoordinator`, `SubmissionCancelController`):** Configurable undo window (`undo_send.*`) with HKDF-HMAC-SHA256 `cancelled_idempotency_hash` metadata, split-brain protection against concurrent workers, and owner/tenant IDOR checks.
- **Historical schema resolver (`HistoricalSchemaResolver`, `SchemaArchive`):** Reconstructs archived submission schemas from `form_schema_versions` with configurable `schema_history.removed_field_policy` (`'preserve'`).

#### Draft Reminders, Documents & E-Signing (E02)

- **Database draft reminders (`DraftReminderPlanner`, `form-builder:send-draft-reminders`):** Opt-in (`reminders.enabled => false`) reminder scheduling with DST-aware quiet hours, recipient consent checks, `SuppressionList` filtering, signed unsubscribe links, and keyset-paginated batching (`form_draft_reminders`).
- **Document generation (`DocumentGenerator`, `DocxDriver`, `PdfAcroformDriver`):** Opt-in (`documents.enabled => false`) template rendering (`form_generated_documents`) with optional `phpoffice/phpword` support behind `class_exists()`, path-traversal / macro (`.docm`, `.dotm`, `vbaProject.bin`, ActiveX) / zip-bomb / Zip-Slip / XXE / external-relationship guards, lock-serialized revision numbering, `form-builder:document-fields`, and signed downloads.
- **Signing envelopes (`EnvelopeService`, `SigningAuditLog`, `SigningController`):** Opt-in (`signing.enabled => false`) multi-signer envelopes (`form_signing_envelopes`, `form_signing_signers`, `form_signing_events`) with an HKDF-HMAC-SHA256 tamper-evident audit hash chain, `form-builder:verify-envelope` (`VerifyEnvelopeCommand`), `form-builder:process-signing`, signer-role allowlisting and validation, completion certificates, and configurable IP handling via `signing.record_ip` (`'encrypted' | 'hash' | 'none'`).

#### Integrations & Offline Replay (E03)

- **CRM destination drivers:** Built-in HubSpot (`HubSpotDestinationDriver`, API version `2026-09`) and Salesforce (`SalesforceDestinationDriver`, API version `64.0`, SSRF host allowlisting, automatic `Sforce-Limit-Info` usage ratio `>= 0.9` TTL pause with half-open probe recovery).
- **OAuth 2.0 PKCE connections (`OAuthConnectionService`, `IntegrationOAuthController`):** Opt-in (`integrations.oauth.enabled => false`) S256 PKCE authorization flow with encrypted state storage and callback handling at `/_form-builder/oauth/{driver}/callback`.
- **Offline submission replay queue (`OfflineSubmissionService`, `VerifyOfflineReplay`):** Opt-in (`integrations.offline.enabled => false`) replay endpoint (`POST /_form-builder/{formKey}/offline-submissions`) with `client:{ULID}` idempotency keys backed by `DatabaseIdempotencyStore` (shared with online submissions on offline-enabled forms), IndexedDB v2 split storage (`autosaves`, `outbox`, `outbox_files`, `keys` in `eidos_form_builder_autosave`), and zero-dependency Service Worker helper (`resources/stubs/form-builder-sw.js`, publishable to `public/sw-form-builder.js` via `--tag=form-builder-sw`, exported at `@eidos/laravel-forms/offline/sw`).

#### UX Patterns, Reach & Localization (E11)

- **Task list mode (`FormMode::TaskList`):** `Task` and `TaskGroup` containers, Check-your-answers summary, configurable `task_list.hidden_tasks` (`'omit' | 'not_applicable'`), and pure ES2022 SHA-256 `validatedHash` parity between PHP (`TaskStatusResolver`) and `@eidos/form-builder-core`.
- **Blank print view (`BlankPrintRenderer`, `BlankPrintController`):** Semantic printable HTML at `GET /_form-builder/{formKey}/print/blank` with hierarchical numbering, conditional notes, write-in placeholders, and SVG omission when rendering PDF copies.
- **Embeddable forms (`EmbedController`, `EmbedPolicy`, `@eidos/laravel-forms/embed`, `@eidos/laravel-forms/embed/loader`):** Opt-in (`embed.enabled => false`) iframe and `<eidos-form>` Web Component embedding with exact-origin `Content-Security-Policy: frame-ancestors` enforcement, `embed:` owner-key session binding, cookieless `X-Form-Embed-Session` flow, and a standalone iframe loader (`resources/js/embed/loader.ts` built to `dist/embed/loader.js` at `2,023 / 3,072 B` gzip).
- **Runtime branding (`FormBranding`, `BrandingResolver`, `ColorParser`):** Per-form and per-tenant token overrides with OKLCH color parsing, `--color-fb-foreground` derivation, and WCAG 4.5:1 text / 3.0:1 non-text contrast enforcement (`auto_fix` or `reject`).
- **i18n, RTL switcher & XLIFF 1.2 (`TranslationStoreManager`, `XliffCodec`, `LocaleOverlayController`):** Configurable `i18n.store` (`'lang_files' | 'database' | 'both'`), RTL locale detection (`ar`, `fa`, `he`, `ur`), runtime locale overlay endpoint (`GET /_form-builder/{formKey}/i18n/{locale}`), and `form-builder:translations:{export,import,status}` commands.
- **Filter presets & lazy nodes:** Saved per-user/shared filter presets (`filter_presets.enabled => false`, `form_filter_presets`, `form_filter_preset_defaults`) and on-demand subtree loading (`GET /_form-builder/{formKey}/nodes/{nodeKey}`).

#### Architecture, Performance & Insights (E12)

- **`@eidos/form-builder-core@0.4.0`:** Pure ES2022, framework-free, DOM-free workspace package with zero runtime dependencies and four subpath exports (`.`, `./browser`, `./testing`, `./embed-protocol`), verified by `node scripts/check-core-boundaries.mjs --require-bundles`.
- **Headless JSON API (`HeadlessRequestGuard`, `VerifyHeadlessRequest`):** Opt-in (`headless.enabled => false`) stateless JSON endpoints under `/api/_form-builder/v1/*` accepting `X-Form-Context` (with `X-Form-Context-Token` legacy fallback), normalized 40-character guest session IDs mapping `guest_headless:` tokens to `guest:<hmac>`, `X-Form-Schema-Format` negotiation, `201` completed / `202` queued status envelopes, and `form-builder:cache`.
- **Batched option hydration & cacheable public options:** `BatchResolvesSelected` contract and `POST /_form-builder/{formKey}/options/hydrate` (`OptionsHydrateController`), plus opt-in `GET /_form-builder/{formKey}/fields/{field}/options` (`http_cache.options.get_transport => false`) with `ETag` / `304` handling and `Vary: X-Form-Locale, Accept-Language`.
- **Observability & Octane:** `OpenTelemetryTracer` (`observability.otel.enabled => false`) emitting sanitized exception events (exception class name only, never raw messages or field values), four Laravel Pulse cards and recorders (`SlowOptionProviders`, `SubmissionThroughput`, `ValidationFailures`, `BotVerdicts`), Octane registry freezing (`octane.freeze_registries => true`), and `scripts/octane-smoke.php`.
- **Field/funnel analytics & A/B experiments:** Opt-in analytics (`analytics.enabled => false`) with privacy cohort suppression (`min_cohort_size => 10`), two-pass streaming daily aggregation (`AnalyticsAggregator`, `form-builder:aggregate-analytics`), and opt-in experiments (`experiments.enabled => false`, `form-builder:experiment-report`) computing Wilson 95% confidence intervals, chi-square Sample Ratio Mismatch (`SRM`), and Bonferroni multiple-comparison adjustments.

#### Dev Tooling & Opt-in AI (E13)

- **Schema snapshots, diffing & generated docs:** `SchemaSnapshotter` (`form-builder:snapshot`), breaking-change detector `DiffFormsCommand` (`form-builder:diff`), Markdown/HTML data dictionary generator (`form-builder:docs`), and fixture export (`form-builder:fixture`).
- **Dependency graph:** `DependencyGraph` with PHP↔TS parity verified across 10 fixtures (`tests/fixtures/graph`) and accessible `<FormDependencyGraph>` (`role="group"` SVG with keyboard node navigation and table grid view).
- **PHPStan extension & Rector upgrade sets:** Bundled `extension.neon` (auto-included via `composer.json#extra.phpstan`) with 5 static rules (`FieldPathReferenceRule`, `FormulaReferenceRule`, `OperatorLiteralRule`, `DtoHandleSignatureRule`, `ManifestStaleRule`) and 2 DTO dynamic return-type extensions; Rector upgrade sets (`rector/`) invoked via `form-builder:upgrade`.
- **Preview-as-Subject (`PreviewAsController`):** Opt-in (`dev_tooling.preview_as.enabled => false`) persona/subject preview endpoints (`POST /_form-builder/{formKey}/dev/preview-as`, `GET .../subjects`) that hard-return `404` in production environments.
- **Opt-in AI helpers:** Strictly opt-in (`ai.enabled => false`, default driver `'null'`) field classification (`POST /_form-builder/{formKey}/fields/{field}/ai/classify`), document extraction (`AiDocumentLookupProvider`), and blueprint scaffolding (`make:form --prompt` / `--from-blueprint`), enforced by `AiSourcePolicy` (default `'block'`, unconditionally blocking encrypted/sensitive/password fields), `FormBlueprintValidator`, safe PHP code generation via `PhpLiteral`, audit logging (`form_ai_runs`, `form-builder:prune-ai-runs`), and Octane-safe `AiAccessGate` callback persistence via `FormBuilderRegistry::enableAiUsing()`.

#### Migrations

- Added `14` additive migration stubs (`000037`–`000050` in demo ordering; `55` total package migration stubs under `--tag=form-builder-migrations`), leaving all `41` pre-existing stubs untouched:
  - `create_form_submission_transitions_table.php.stub`
  - `create_form_submission_approvals_table.php.stub`
  - `create_form_submission_exports_table.php.stub`
  - `create_form_draft_reminders_table.php.stub`
  - `create_form_generated_documents_table.php.stub`
  - `create_form_signing_envelopes_table.php.stub`
  - `create_form_signing_signers_table.php.stub`
  - `create_form_signing_events_table.php.stub`
  - `create_form_filter_presets_table.php.stub` (`scope_hash` unique key)
  - `create_form_filter_preset_defaults_table.php.stub` (`scope_hash` unique key)
  - `create_form_translations_table.php.stub` (`scope_hash` unique key)
  - `create_form_field_metrics_daily_table.php.stub` (`scope_hash` unique key)
  - `create_form_funnel_metrics_daily_table.php.stub` (`scope_hash` unique key)
  - `create_form_ai_runs_table.php.stub`
- Zero `tenant_scope` columns introduced; tenant-scoped unique constraints use deterministic `scope_hash` columns.

### Security & Dependencies

- Updated `league/commonmark` in lockfiles from `2.10.15` to `2.11.1` (zero advisories across `composer audit` and `pnpm audit`).
- Zero new mandatory runtime Composer or npm dependencies: Wave 4F added `9` optional Composer `suggest` entries (`laravel/ai`, `laravel/octane`, `laravel/pulse`, `open-telemetry/api`, `openspout/openspout`, `phpoffice/phpword`, `phpstan/phpstan`, `prism-php/prism`, `rector/rector`; `27` total `suggest` entries) and keeps optional frontend integrations in `peerDependenciesMeta`.

---

## [0.3.0] - 2026-12-21

### Added

- Phase 2 & Phase 3 release: reactive formulas, answer piping, field lookups, nested inline create-option modals, soft validation & actionable/external errors, extended modes (`filter`, `bulk_edit`, `conversational`, `comparison`), `split_preview` layout, `BlockBuilder`, `SchemaPatcher`, `FormChain`, `<FormFieldInline>`, routable modals, field spotlight, IndexedDB autosave, undo/redo history, CSV/TSV repeater import, revisions, templates, submission pipelines, multi-destination delivery, queued/deferred jobs, receipts, `FormPluginContract`, database schema driver, two-layer `SchemaCache`, feature flags, Inertia history encryption, Monolog log redaction, spam protection, PDF export, funnel telemetry, 10 Tier 2 plugin fields + `ImageCropModal`, media adapters, availability/quotas, signed guest links, consent snapshots, draft handoffs, field reviews & locks, Echo presence, partial capture, and draft-only MCP JSON-RPC bridge (`2025-06-18`).

## [0.1.0] - 2026-12-21

### Added

- Initial Phase 1 core foundation MVP: `AbstractForm`, 21 Tier 1 fields, 5 display elements, core layouts, conditional AST evaluation, Laravel Precognition validation, explicit drafts, autosave, temporary uploads, optimistic locking, idempotency, multi-tenancy, keyboard shortcuts, JSON Schema / OpenAPI export, and `TestableForm`.
