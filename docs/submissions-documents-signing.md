# Submissions Inbox, Draft Reminders, Documents, Signing & Integrations

This guide covers the Wave 4F operational modules: admin inbox & submission lifecycle (E01), draft reminders, document generation & e-signing (E02), and CRM/OAuth integrations & offline replay (E03).

Every high-risk surface defaults to **disabled (`enabled => false`)** in `config/form-builder.php`.

---

## Admin Inbox & Submission Lifecycle (E01)

Enable the admin surface with `FORM_BUILDER_ADMIN_ENABLED=true` (`admin.enabled => false` by default). Routes mount under `admin.prefix` (`form-builder/admin`) with `admin.middleware` (`['web', 'auth']`) and `EnsureAdminEnabled`. Authorization maps to Gate abilities under `config('form-builder.admin.abilities.inbox')`:

- `form-builder.inbox.view`
- `form-builder.inbox.transition`
- `form-builder.inbox.export`
- `form-builder.inbox.manage`

### Inbox & quorum workflows

- **Admin inbox UI:** Exported via `@eidos/laravel-forms/admin` (`FormSubmissionInbox`). Endpoints cover form index (`/inbox`), per-form listing (`/inbox/{formKey}`), submission detail, transitions, edit-link minting, soft/hard delete, notification log/resend, and async exports.
- **Multi-stage quorum workflows:** Configure states, reviewer roles, quorum thresholds, and SLA deadlines with `SubmissionWorkflow`. State transitions and individual reviewer decisions are stored in `form_submission_transitions` and `form_submission_approvals`. Run `php artisan form-builder:check-sla` on a schedule to flag overdue stages.
- **Optimistic-lock conflicts (`ConflictController`):** `POST /_form-builder/{formKey}/conflict` computes 3-way field diffs (`revision_then_client` by default) and issues a short-lived resolution token (`conflicts.resolution_token_ttl_minutes => 30`). Deleted records return HTTP **`410`** (`code: "subject_deleted"`). Stale writes return HTTP **`409`** (`OptimisticLockException`) with `details.current_lock_version`.

### Streaming exports (`SubmissionExporter`)

- Streams **native CSV** with zero extra Composer packages. Installing optional `openspout/openspout` unlocks streaming **XLSX** exports.
- Spreadsheet formula injection (`=`, `+`, `-`, `@`, `\t`, `\r`) is neutralized by default (`export.csv_injection_guard => true`).
- `FormSubmission::values()` fails closed on decryption failure so corrupt or unreadable encrypted rows cannot silently export blank data.
- Exports are tracked in `form_submission_exports`, downloaded via signed URLs (`export.download_ttl_minutes => 60`), and cleaned up by `php artisan form-builder:prune-exports`.

### Self-service editing, anti-oracle lookup, undo-send & historical schemas

- **Submission editing (`SubmissionEditController`):** Serves `GET/PUT /_form-builder/{formKey}/submissions/{submission}[/edit]` and `POST .../withdraw`. Enforces wildcard-aware `canSee` / `canEdit` rules across nested repeaters and `BlockBuilder` rows, preserves hidden `BlockBuilder` rows untouched, strictly allowlists upload tokens on edit, and enforces `submissions.edit.default_statuses` (`['submitted', 'changes_requested']`) and `max_edits` (`10`).
- **Anti-oracle lookup (`SubmissionLookupController`):** Opt in with `submissions.lookup.enabled => true` (default `false`). `POST /_form-builder/{formKey}/submissions/lookup` always returns HTTP **`202`** with an identical response body and constant-time response padding (`submissions.lookup.min_response_ms => 400`) to avoid leaking whether a reference or email exists.
- **Undo-send cancel (`UndoSendCoordinator`, `SubmissionCancelController`):** Holds submissions during a short cancel window (`undo_send.default_seconds => 10`, clamped `3`–`60`). `POST /_form-builder/{formKey}/submissions/{submission}/cancel` verifies owner/tenant scope, defends against split-brain worker execution, and records an HKDF-HMAC-SHA256 `cancelled_idempotency_hash` so duplicate replays cannot revive a cancelled submission.
- **Historical schema resolution (`HistoricalSchemaResolver`):** Replays historical `form_schema_versions` snapshots when rendering or editing older submissions, preserving removed fields according to `schema_history.removed_field_policy` (`'preserve'`).

---

## Draft Reminders, Document Generation & E-Signing (E02)

### Draft reminders (`DraftReminderPlanner`)

- Opt in with `FORM_BUILDER_REMINDERS_ENABLED=true` (`reminders.enabled => false`).
- `php artisan form-builder:send-draft-reminders {--tenant=} {--max=} {--dry-run}` uses keyset-paginated batching (`reminders.chunk_size => 200`, `max_per_run => 1000`), respects DST-aware `reminders.quiet_hours`, checks recipient consent and `SuppressionList` entries, and records reminder history in `form_draft_reminders`.

### Document generation (`DocumentGenerator`, `DocxDriver`, `PdfAcroformDriver`)

- Opt in with `FORM_BUILDER_DOCUMENTS_ENABLED=true` (`documents.enabled => false`) and choose `documents.default_driver` (`'null'`, `'docx'`, `'pdf_acroform'`) and optional `documents.converter` (`'null'`, `'libreoffice'`, `'gotenberg'`).
- **`DocxDriver`** uses optional `phpoffice/phpword` behind `class_exists()` with `Settings::setOutputEscapingEnabled(true)`, rejecting macro-enabled templates (`.docm`, `.dotm`, `vbaProject.bin`, ActiveX), path traversal, zip bombs (`max_entries => 1000`, `max_uncompressed_bytes => 52_428_800`), Zip-Slip paths, XXE (`<!DOCTYPE`/`<!ENTITY`), and external relationships.
- Document revisions in `form_generated_documents` are serialized under locks (`revision + 1`). Inspect template placeholders with `php artisan form-builder:document-fields {template} {--disk=} {--json}`.

### Signing envelopes (`EnvelopeService`, `SigningAuditLog`)

- Opt in with `FORM_BUILDER_SIGNING_ENABLED=true` (`signing.enabled => false`). Uses `form_signing_envelopes`, `form_signing_signers`, and `form_signing_events`.
- **Tamper-evident audit chain:** Every signing event appends an HKDF-HMAC-SHA256 hash chained to the previous event hash and bound to a frozen content hash covering submission answers, schema hash, and unsigned document SHA-256. Verify chain integrity with:

```bash
php artisan form-builder:verify-envelope {envelopeUlid} --tenant=acme
```

- **Signer-role allowlisting & IP policy:** Signer roles are validated against the form's configured allowlist. Control IP storage in `config/form-builder.php` via `signing.record_ip`:
  - `'encrypted'` (default) — stores the IP encrypted at rest.
  - `'hash'` — stores only an HKDF-keyed HMAC-SHA256 digest (`ip:...`).
  - `'none'` — omits IP addresses from signing records and completion certificates.
- Process signer reminders and expirations on a schedule via `php artisan form-builder:process-signing`.

---

## CRM Integrations, OAuth & Offline Replay (E03)

### HubSpot & Salesforce drivers

Enable outbound integrations via `FORM_BUILDER_INTEGRATIONS_ENABLED=true` (`integrations.enabled => false`).

- **HubSpot (`HubSpotDestinationDriver`):** Targets API version `2026-09` (`FORM_BUILDER_HUBSPOT_API_VERSION`, default `'2026-09'`) on allowlisted `api.hubapi.com` using `/crm/objects/{version}/{object}/batch/upsert` and `/crm/objects/{version}/{object}`.
- **Salesforce (`SalesforceDestinationDriver`):** Targets API version `64.0` (`FORM_BUILDER_SALESFORCE_API_VERSION`, default `'64.0'`) with SSRF allowlist checks. Parses the `Sforce-Limit-Info` response header (`api-usage=used/limit`) and automatically pauses deliveries when usage reaches `integrations.drivers.salesforce.pause_at_usage_ratio` (`0.9`), recovering via a bounded TTL pause and half-open probe.

### OAuth 2.0 PKCE (`OAuthConnectionService`)

- Opt in with `FORM_BUILDER_OAUTH_ENABLED=true` (`integrations.oauth.enabled => false`).
- Starts S256 PKCE authorization via `POST /{adminPrefix}/integrations/connections/{driver}/authorize`, stores short-lived PKCE state (`state_ttl_minutes => 10`), and completes tokens at `GET /_form-builder/oauth/{driver}/callback`.

### Offline submission replay (`OfflineSubmissionService`)

- Opt in with `FORM_BUILDER_OFFLINE_ENABLED=true` (`integrations.offline.enabled => false`). By default requires authenticated users (`require_auth => true`), excludes sensitive fields (`allow_sensitive => false`), and encrypts outbox payloads at rest in IndexedDB (`encrypt_at_rest => true`).
- **Idempotency (`client:{ULID}`):** Queued submissions replay to `POST /_form-builder/{formKey}/offline-submissions` (guarded by `VerifyOfflineReplay`) using `client:{ULID}` idempotency keys persisted in `DatabaseIdempotencyStore` (`form_idempotency_records`), shared with online submissions on offline-enabled forms so duplicate replays never double-submit.
- **Browser IndexedDB v2 & Service Worker:** Uses the shared `eidos_form_builder_autosave` IndexedDB database upgraded to v2, preserving `autosaves` and adding split stores `outbox` (`clientItemId`), `outbox_files` (`localFileId`), and `keys` (`ownerKey`). Publish the zero-dependency Service Worker helper (`resources/stubs/form-builder-sw.js`) with:

```bash
php artisan vendor:publish --tag=form-builder-sw
```

This publishes `public/sw-form-builder.js` (also importable via `@eidos/laravel-forms/offline/sw`), handling Background Sync tag `form-builder-outbox` with strict same-origin URL enforcement and zero `eval()`.
