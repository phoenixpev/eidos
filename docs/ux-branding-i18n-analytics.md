# UX Patterns, Branding, i18n, Observability, Analytics & Octane

This guide covers Wave 4F user-experience patterns (E11) and observability, analytics, A/B experiments, and Octane safety (E12).

---

## Task List Mode (`FormMode::TaskList`)

Group multi-section journeys into independent tasks with a Check-your-answers summary using `FormMode::TaskList`, `Eidos\Forms\Layouts\Task`, and `Eidos\Forms\Layouts\TaskGroup`.

- **Status resolution & `validatedHash` parity:** `TaskStatusResolver` (PHP) and `@eidos/form-builder-core` compute identical SHA-256 `validatedHash` digests (pure ES2022 `sha256HexSync` in JS) over canonical task payloads so editing a completed task invalidates its completion claim deterministically on both client and server.
- **Hidden tasks policy (`task_list.hidden_tasks`):**
  - `'omit'` (default) — hides conditionally inapplicable tasks from the list.
  - `'not_applicable'` — keeps them visible with status `not_applicable`.
- **Configuration keys:** `task_list.completion` (`'auto'`), `task_list.hidden_tasks` (`'omit' | 'not_applicable'`), `task_list.check_answers_per_task` (`false`), and `review.show_change_links` (`true`).

## Blank Print View (`BlankPrintRenderer`)

Serve a clean, printable blank form at `GET /_form-builder/{formKey}/print/blank` (enabled by default via `print.blank.enabled => true`, per-form opt-in via `$config->blankPrintable(true, public: ...)`).

- Renders semantic HTML (`resources/views/print/blank.blade.php`) with configurable numbering (`print.blank.numbering => 'hierarchical'`), blank repeater rows (`repeater_rows => 3`), human-readable conditional notes (`ConditionDescriber`, `conditional_notes => true`), and write-in prompts for remote options (`remote_options => 'write_in'`).
- Inline SVG icons are automatically omitted when rendering PDF copies to avoid PDF engine rendering glitches.

## Runtime Branding (`FormBranding`)

Customize theme tokens, typography, and logos per form or per tenant via `Eidos\Forms\Branding\FormBranding` and `BrandingResolver` (`branding.enabled => true` by default).

- **Color parsing & tokens:** `ColorParser` parses hex, RGB/HSL, and OKLCH color values and resolves semantic CSS tokens including `--color-fb-foreground`, `--color-fb-primary`, `--color-fb-primary-foreground`, `--color-fb-surface`, `--color-fb-border`, `--color-fb-ring`, `--color-fb-danger`, `--color-fb-warning`, and `--color-fb-success`.
- **WCAG contrast enforcement (`branding.contrast.*`):** Checks text contrast (`text_min => 4.5`) and non-text UI contrast (`non_text_min => 3.0`):
  - `'auto_fix'` (default) — adjusts failing foreground/background pairs to meet the minimum ratio.
  - `'reject'` — rejects non-compliant brand definitions and dispatches `BrandingRejected`.
- **Logo allowlisting:** Restrict remote logo URLs via `branding.logo.allowed_hosts`.

## Internationalization, RTL & XLIFF 1.2

Configure runtime localization under `config('form-builder.i18n')`:

- **`i18n.store` (`FORM_BUILDER_I18N_STORE`):**
  - `'lang_files'` (default) — reads standard Laravel translation files.
  - `'database'` — reads tenant-aware overrides from `form_translations`.
  - `'both'` — layers database overrides on top of lang files.
- **RTL locales:** `i18n.rtl_locales` defaults to `['ar', 'fa', 'he', 'ur']`. Switching locales via `GET /_form-builder/{formKey}/i18n/{locale}` returns localized labels, hints, options, and `dir: 'ltr' | 'rtl'`.
- **XLIFF 1.2 & JSON workflow:** Export, import, and audit form translations using `XliffCodec` and Artisan commands:
  - `php artisan form-builder:translations:export {form?*} --locale=ar --format=xliff`
  - `php artisan form-builder:translations:import path/to/messages.xlf --store=database`
  - `php artisan form-builder:translations:status`
  - `php artisan form-builder:check --i18n`

## Filter Presets & Lazy Nodes

- **Filter presets (`filter_presets.enabled => false`):** When enabled (`FORM_BUILDER_FILTER_PRESETS_ENABLED=true`), users can save, share (`allow_shared => true`), and set default presets for `FormMode::Filter` forms via `/_form-builder/{formKey}/filter-presets[/*]`, stored in `form_filter_presets` and `form_filter_preset_defaults` (capped by `max_per_user => 25`).
- **Lazy nodes (`lazy.enabled => true`):** Defer heavy subtrees until expanded or navigated via `GET /_form-builder/{formKey}/nodes/{nodeKey}` (`LazyNodeController`).

---

## Observability: OpenTelemetry & Laravel Pulse

- **Log context (`observability.log_context => true`):** `AttachFormBuilderContext` middleware attaches `form_builder.form_key`, `form_builder.form_version`, `form_builder.transport`, and hidden `form_builder.tenant_id` to Laravel's `Context`.
- **OpenTelemetry (`OpenTelemetryTracer`):** Opt in with `FORM_BUILDER_OTEL_ENABLED=true` (`observability.otel.enabled => false`, requires optional `open-telemetry/api`). Tenant IDs are hashed by default (`hash_tenant => true`, `include_tenant => false`). Recorded exception events emit **sanitized metadata only** (`exception.type` class name — never raw exception messages, stack traces, or user field values).
- **Laravel Pulse cards (`PulseCardRegistrar`):** When optional `laravel/pulse` is installed, registers four Livewire cards and matching recorders (`src/Pulse/Cards/`, `src/Pulse/Recorders/`):
  - `SlowOptionProviders` (`OptionProviderRecorder`)
  - `SubmissionThroughput` (`SubmissionRecorder`)
  - `ValidationFailures` (`ValidationFailureRecorder`)
  - `BotVerdicts` (`BotVerdictRecorder`)

## Field/Funnel Analytics & A/B Experiments

### Analytics (`AnalyticsManager`, `AnalyticsAggregator`)

- Opt in with `FORM_BUILDER_ANALYTICS_ENABLED=true` (`analytics.enabled => false`).
- **Two-pass streaming aggregation:** Run `php artisan form-builder:aggregate-analytics` daily. Pass 1 streams bot-flagged and experiment-exposed sessions in 2,000-row keyset chunks; Pass 2 streams per-`(tenant_id, form_key)` event chunks, writes daily rollups to `form_field_metrics_daily` and `form_funnel_metrics_daily` (500-row upserts), and purges raw `form_telemetry` rows older than `analytics.raw_retention_days` (`90`, unless `--skip-purge`).
- **Privacy suppression:** Field cohorts below `analytics.min_cohort_size` (default `10` sessions) are suppressed in API reports and CSV exports (`GET /{adminPrefix}/analytics/{formKey}` and `.../export.csv`).
- **Beacon endpoint:** Opt-in CSRF-exempt `POST /_form-builder/{formKey}/analytics/events` (gated by `EnsureAnalyticsEnabled` and `VerifyFormContextToken`) delegates to `TelemetryController`.

### A/B Experiments (`ExperimentsManager`)

- Opt in with `FORM_BUILDER_EXPERIMENTS_ENABLED=true` (`experiments.enabled => false`).
- `ExperimentReportBuilder` and `php artisan form-builder:experiment-report {key} {form}` compute:
  - **Wilson score 95% confidence intervals** per variant
  - **Chi-square Sample Ratio Mismatch (SRM)** test (`experiments.srm_alpha => 0.001`)
  - **Bonferroni-adjusted alpha** (`experiments.alpha => 0.05`) across multi-variant comparisons against control
  - Minimum sample warnings (`experiments.default_min_sample_per_variant => 100`)

---

## Laravel Octane Notes

`eidos/laravel-forms` is built for long-lived worker processes (Octane / FrankenPHP / Swoole / RoadRunner):

- **Scoped per-request services:** `FormBuilderContext`, `SchemaCache`, `RedactingLogProcessor`, `AiAccessGate`, and driver managers are registered with `$app->scoped(...)` so per-request state resets between requests.
- **Registry freezing (`octane.freeze_registries => true`):** After `app->booted()`, `PluginRegistry`, `FormBuilderRegistry`, and `HeadlessFormRegistry` freeze outside `testing` so request handlers cannot mutate global registries.
- **Boot-time AI callback persistence:** Registering a runtime AI enable callback via `FormBuilder::enableAiUsing($closure)` stores the closure on the singleton `FormBuilderRegistry` and re-attaches it to each request-scoped `AiAccessGate` instance, surviving Octane scoped resets.
- **Static & smoke verification:** Run `php artisan form-builder:check --octane` to detect unallowlisted mutable static properties on form classes, and run `php scripts/octane-smoke.php` (also executed in CI's `octane-smoke` job).
