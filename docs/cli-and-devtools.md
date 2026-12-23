# Dev Tooling, Static Analysis, Opt-in AI & CLI Reference

This reference covers Wave 4F developer tooling (E13) and lists all **58** Artisan commands registered by `FormBuilderServiceProvider` (`56` available in all environments + `2` parity commands registered in `local`/`testing`).

---

## Schema Snapshots, Breaking-Change Diffs & Generated Docs

- **Schema snapshots (`form-builder:snapshot`):** Captures deterministic JSON snapshots (`tests/Fixtures/forms` by default) via `SchemaSnapshotter`. Use `--check` in CI to catch unintended schema drift, and `--manifest=build/form-builder/phpstan-manifest.json` to emit the field manifest consumed by the PHPStan extension.
- **Schema diffing (`form-builder:diff`):** Compares current forms against snapshots, database definitions, or a git ref (`--against=snapshot | database | git:<ref>`). Supports `--format=text | json | github | markdown`, `--fail-on=breaking | warning | any | never`, and `--require-snapshot`.
- **Data dictionary docs (`form-builder:docs`):** Generates Markdown or HTML form documentation (`docs/forms` by default) including condition summaries and optional dependency graphs (`dev_tooling.docs.include_graph => true`, capped at `max_graph_nodes => 150`). Pass `--check` in CI to verify docs are up to date.
- **Frontend fixtures (`form-builder:fixture`):** Emits serialized JSON form fixtures to `resources/js/tests/fixtures/<formKey>.json`.

## Dependency Graph (`DependencyGraph`, `<FormDependencyGraph>`)

`Eidos\Forms\Support\Graph\DependencyGraph` and `@eidos/form-builder-core`'s graph builder analyze condition, formula, option-dependency, and lookup edges and detect cycles identically across PHP and TypeScript (verified against 10 parity fixtures in `tests/fixtures/graph`).

`<FormDependencyGraph>` renders both an accessible interactive SVG (`role="group"` with focusable `role="button"` nodes and keyboard navigation) and a tabular `role="grid"` view.

## PHPStan Extension & Rector Upgrade Sets

### PHPStan (`extension.neon`)

`composer.json` registers `extension.neon` under `extra.phpstan.includes` (automatically picked up by `phpstan/extension-installer`, or include `vendor/eidos/laravel-forms/extension.neon` manually). It provides:

- **5 static rules:**
  1. `FieldPathReferenceRule` — validates field paths in conditions and references (with optional `reportDeprecatedReferences` and `staticFallback`).
  2. `FormulaReferenceRule` — validates field and variable references inside formulas (`checkFormulas: true`).
  3. `OperatorLiteralRule` — flags invalid string condition operators.
  4. `DtoHandleSignatureRule` — validates `handle()` parameter types against `->dto(...)`.
  5. `ManifestStaleRule` — flags stale `build/form-builder/phpstan-manifest.json` files.
- **2 dynamic return-type extensions:** `FormDtoReturnTypeExtension` and `TestableFormDtoReturnTypeExtension`.

Configuration parameters (under `parameters.formBuilder` in `phpstan.neon`): `manifestPath`, `checkFormulas` (`true`), `staticFallback` (`false`), `reportDeprecatedReferences` (`true`).

### Rector upgrades (`form-builder:upgrade`)

Bundled Rector rules live in `rector/` (`ClosureCanSeeToAbilityRector`, `FormBuilderConfigKeyRenameRector`, `SpamProtectionToBotDetectionRector`, `StringOperatorToEnumRector`) with version sets for `2.0` and `3.0`. Preview or run upgrades (requires optional `rector/rector`):

```bash
php artisan form-builder:upgrade --to=2.0 --dry-run
```

## Preview-as-Subject (`PreviewAsController`)

Preview how a form resolves for different personas (`guest`, custom registered personas via `PreviewRegistry`) or users without signing out:

- **Opt-in & hard-404 in production:** Gated by `dev_tooling.preview_as.enabled` (`FORM_BUILDER_PREVIEW_AS_ENABLED=false`) **and** `DevToolsGate::isInspectorEnabled()` (`dev.environments` defaults to `['local', 'testing']`). `'production'` and `'prod'` always return HTTP `404` regardless of configuration.
- **Routes:** `POST /_form-builder/{formKey}/dev/preview-as` and `GET /_form-builder/{formKey}/dev/preview-as/subjects`.
- Preview context tokens carry `purpose: 'preview'` and are rejected as read-only (`403 preview_token_read_only`) by mutating endpoints.

## Opt-in AI Helpers

All AI capabilities are **disabled by default** (`ai.enabled => false`, `ai.driver => 'null'`). Supported optional backends: `laravel/ai` (`LaravelAiDriver`), `prism-php/prism` (`PrismAiDriver`), plus built-in `NullAiDriver` and `FakeAiDriver` for offline testing/demos.

- **`AiSourcePolicy` (default `'block'`):** Controls which fields can ever be passed to an AI provider (`ai.pii_policy.default => 'block'`). Fields marked `->encrypted()`, `->sensitive()`, or `PasswordInput` are **unconditionally blocked**. Special-category PII (`Sensitivity::Special`) and `credential` categories always default to `'block'` even if the global default is relaxed.
- **Blueprint scaffolding (`make:form --prompt` / `--from-blueprint`):** Generates validated JSON blueprints checked by `FormBlueprintValidator` (rejecting unknown field types, invalid layouts, and regex rules unless `--allow-regex` is passed) and emits safe PHP code using `Eidos\Forms\Support\PhpLiteral` (preventing code injection). Requires interactive confirmation unless `--accept-ai-output` is set.
- **Runtime classification & document extraction:** `POST /_form-builder/{formKey}/fields/{field}/ai/classify` (`AiClassifier`) and `AiDocumentLookupProvider` (enforcing `ai.extraction.max_bytes`, allowed MIME types, clean malware scan, and explicit consent). Runs are recorded to `form_ai_runs` without storing raw payloads by default (`ai.log.store_payloads => false`).
- **Octane-safe access gate (`AiAccessGate`):** Register custom runtime gating closures via `FormBuilder::enableAiUsing($closure)`. The callback persists on the singleton `FormBuilderRegistry` and is applied to every request-scoped `AiAccessGate` instance.

---

## Artisan Commands Reference (58)

### Generators & scaffolding (4)

| Command | Summary |
| --- | --- |
| `make:form {name} {--steps} {--modal} {--model=} {--dto=} {--prompt=} {--from-blueprint=} {--blueprint-out=} {--accept-ai-output} {--allow-regex} {--force}` | Generate a form class in `app/Forms/`, optionally from an AI prompt or validated JSON blueprint |
| `make:form-field {name} {--vue} {--options} {--force}` | Generate a custom PHP field class (and optional Vue component) |
| `make:option-provider {name} {--model=} {--force}` | Generate a remote option provider class |
| `form-builder:publish-component {component?} {--list} {--path=components/forms} {--force}` | Eject any of 52 allowlisted built-in Vue components into `resources/js/{path}` |

### Linting, types, schemas, snapshots, docs & upgrades (10)

| Command | Summary |
| --- | --- |
| `form-builder:check {--form=*} {--all} {--octane} {--i18n} {--json} {--strict}` | Statically lint forms, Octane static-property safety (`--octane`), and i18n parity (`--i18n`) |
| `form-builder:types {--form=*} {--all} {--output=resources/js/types/forms.d.ts} {--stdout} {--exclude-sensitive} {--check}` | Generate or verify TypeScript interfaces for registered forms |
| `form-builder:export-schema {form?} {--all} {--format=json-schema} {--output=} {--include-sensitive} {--exclude-sensitive} {--compact}` | Export JSON Schema Draft 2020-12 or OpenAPI 3.1.0 |
| `form-builder:snapshot {form?*} {--all} {--variant=*} {--path=} {--check} {--manifest=}` | Write/verify schema snapshots and optional PHPStan manifest |
| `form-builder:diff {form?*} {--against=snapshot} {--format=text} {--fail-on=} {--require-snapshot} {--output=}` | Detect breaking and non-breaking schema changes |
| `form-builder:docs {form?*} {--all} {--format=} {--output=} {--locale=} {--single-file} {--check} {--with-timestamp}` | Generate or verify Markdown/HTML form documentation |
| `form-builder:fixture {form} {--variant=} {--values=} {--output=}` | Export a frontend JSON test fixture |
| `form-builder:cache {--clear}` | Cache or clear the headless form discovery manifest |
| `form-builder:upgrade {--to=2.0} {--dry-run} {--path=*}` | Run bundled Rector upgrade sets |
| `form-builder:mcp-manifest {--output=} {--compact}` | Export the static MCP server tool manifest JSON |

### Translations (3)

| Command | Summary |
| --- | --- |
| `form-builder:translations:export {form?*} {--locale=} {--source=en} {--format=xliff} {--output=} {--missing-only} {--tenant=}` | Export form translation strings to XLIFF 1.2 or JSON |
| `form-builder:translations:import {file} {--form=} {--locale=} {--dry-run} {--store=} {--tenant=}` | Import XLIFF 1.2 or JSON translations into `lang_files` or `database` |
| `form-builder:translations:status {form?*} {--source=en} {--tenant=}` | Report translation coverage across configured locales |

### Submissions, documents, signing, reminders & workflows (8)

| Command | Summary |
| --- | --- |
| `form-builder:check-sla {--chunk=200} {--dry-run}` | Detect and mark overdue workflow SLA stages |
| `form-builder:reindex-submissions {formKey} {--tenant=} {--chunk=200} {--dry-run}` | Rebuild `index_data` / `search_text` for stored submissions |
| `form-builder:archive-schemas {--form=}` | Snapshot current schemas into `form_schema_versions` |
| `form-builder:send-draft-reminders {--tenant=} {--max=} {--dry-run}` | Send eligible draft abandonment reminders |
| `form-builder:document-fields {template} {--disk=} {--json}` | Inspect placeholder field names in `.docx` or `.pdf` templates |
| `form-builder:process-signing {--tenant=} {--max=1000}` | Send signing reminders and expire overdue signing envelopes |
| `form-builder:verify-envelope {id} {--tenant=}` | Verify the HKDF-HMAC-SHA256 audit chain of a signing envelope |
| `form-builder:hash-password` | Generate a bcrypt/argon hash for password-protected forms |

### Analytics, experiments, integrations, payments, capacity, quiz, timers & security (12)

| Command | Summary |
| --- | --- |
| `form-builder:aggregate-analytics {--date=} {--skip-purge}` | Aggregate daily field/funnel metrics and purge expired telemetry |
| `form-builder:experiment-report {key} {form} {--from=} {--to=} {--version=} {--tenant=} {--format=table}` | Display experiment conversion rates, Wilson CIs, SRM, and significance |
| `form-builder:destinations:sweep` | Sweep and enqueue due/stuck outbound destination deliveries |
| `form-builder:destinations:rotate-secret {key} {--overlap=24} {--tenant=}` | Rotate a webhook endpoint signing secret with overlap window |
| `form-builder:reconcile-payments {--minutes=} {--action=} {--tenant=} {--dry-run} {--max-batches=}` | Reconcile orphaned payment intents |
| `form-builder:release-capacity-holds {--tenant=}` | Release expired capacity holds and promote waitlists |
| `form-builder:quiz-regrade {form} {--attempt=*} {--since=} {--tenant=} {--dry-run}` | Regrade submitted quiz attempts |
| `form-builder:expire-timers {--tenant=}` | Expire overdue timed form sessions |
| `form-builder:check-bot-detection {detector?}` | Health-check configured remote bot detectors |
| `form-builder:bot-stats {form?} {--since=7d} {--detector=} {--action=} {--tenant=} {--json}` | Inspect bot detection statistics |
| `form-builder:scanner-health {--driver=}` | Check configured malware scanner health |
| `form-builder:scan {disk} {path} {--driver=}` | Scan a single object on a configured disk |

### Privacy, DSR & quarantine (7)

| Command | Summary |
| --- | --- |
| `form-builder:apply-retention {--dry-run} {--resource=} {--form=} {--tenant=} {--chunk=} {--max-seconds=} {--json}` | Preview or execute data retention policies across registered privacy resources |
| `form-builder:privacy:map {--format=md} {--output=}` | Generate a PII/retention data map |
| `form-builder:privacy:export {--email=*} {--phone=*} {--user=} {--identifier=*} {--tenant=} {--scan} {--include-pdf}` | Build a data subject access export archive |
| `form-builder:privacy:erase {--email=*} {--phone=*} {--user=} {--identifier=*} {--tenant=} {--request=} {--scan} {--dry-run} {--confirm=}` | Plan (`--dry-run`) and execute (`--confirm=`) data subject erasure |
| `form-builder:privacy:dsr-overdue {--tenant=}` | Report overdue DSR requests |
| `form-builder:privacy:reindex {--resource=form_submissions} {--since=} {--tenant=} {--key-version=1} {--chunk=500}` | Rebuild subject blind-index rows |
| `form-builder:quarantine {action=list} {--id=} {--older-than=} {--tenant=} {--since=} {--reveal-names}` | List, purge, or delete quarantined uploads |

### Pruning & maintenance (12)

| Command | Summary |
| --- | --- |
| `form-builder:prune-uploads {--hours=}` | Prune expired temporary uploads and orphan files |
| `form-builder:prune-drafts {--driver=} {--max-batches=100}` | Prune expired server drafts, autosaves, handoffs, and partials |
| `form-builder:prune-telemetry {--days=} {--max-batches=}` | Prune raw telemetry events |
| `form-builder:prune-submissions {--hours=} {--recover-stuck-minutes=15} {--dry-run}` | Prune transient submissions and recover stuck undo-send/queued rows |
| `form-builder:prune-exports {--days=} {--dry-run}` | Expire and delete old submission export files |
| `form-builder:prune-schema-versions {--older-than=365} {--dry-run}` | Delete unreferenced historical schema snapshots |
| `form-builder:prune-ai-runs {--days=} {--max-batches=}` | Prune `form_ai_runs` audit rows |
| `form-builder:prune-bot-stats {--days=}` | Prune bot detection stat buckets |
| `form-builder:destinations:prune {--days=} {--tenant=} {--dry-run}` | Prune terminal outbound webhook deliveries |
| `form-builder:prune-notification-logs {--days=} {--max-batches=100} {--dry-run}` | Prune notification delivery logs |
| `form-builder:prune-quiz-attempts {--hours=} {--tenant=}` | Mark stale in-progress quiz attempts abandoned |
| `form-builder:prune-verifications {--hours=}` | Prune unconsumed field verification codes |

### Local/testing engine parity commands (2)

Registered only when `$app->environment(['local', 'testing'])`:

| Command | Summary |
| --- | --- |
| `form-builder:engine-eval` | Evaluate parity corpus fixtures through the PHP engine |
| `form-builder:engine-registry {--write} {--check} {--path=}` | Generate or verify `tests/parity/registry.json` against the PHP engine |
