# eidos/laravel-forms

Schema-driven form builder for Laravel 11/12, Inertia.js v2, Vue 3, Reka UI v2, and Tailwind CSS v4.

The repository ships a Composer package (`eidos/laravel-forms`), a Vue/Inertia npm package (`@eidos/laravel-forms`), and a framework-free pure ES2022 workspace engine (`@eidos/form-builder-core`). Forms are defined as PHP classes extending `AbstractForm`, serialized to JSON props for Inertia (or served via the stateless headless JSON API / embed runtime), rendered by `<FormRenderer>`, and validated through Laravel Precognition and standard form submissions.

## Scope

`eidos/laravel-forms` ships:

- 21 core (Tier 1) input fields (`text`, `password`, `textarea`, `number`, `currency`, `hidden`, `select`, `multi-select`, `combobox`, `checkbox`, `checkbox-group`, `radio-group`, `toggle`, `segmented-control`, `tag-input`, `date`, `time`, `datetime`, `date-range`, `file`, `image`), 10 opt-in Tier 2 plugin fields (`slider`, `rating`, `color`, `otp`, `key-value`, `ranking`, `matrix`, `rich-text`, `markdown`, `signature`), an opt-in `ImageCropModal`, and 5 display elements (`alert`, `heading`, `paragraph`, `divider`, `summary`)
- 11 layout containers (`grid`, `columns`, `flex`, `section`, `fieldset`, `group`, `tabs`, `step`, `repeater`, `table_repeater`, `block_builder`), plus `Task` and `TaskGroup` containers for task-list journeys
- 11 rendering modes (`single_page`, `multi_step`, `modal`, `slide_over`, `view`, `freeform`, `filter`, `bulk_edit`, `conversational`, `comparison`, `task_list`), plus `split_preview` layout and `outlineSidebar` navigation
- Conditional visibility, disabled/readonly/required rules, dynamic overrides, reactive formulas, answer piping (`{{ field }}`), remote option providers, field lookups, and nested inline create-option modals
- Laravel Precognition validation (`on_submit`, `on_blur`, `per_field`, `blur_then_live`, `per_step`) with per-form error bags, soft warnings, positive/informational feedback, and actionable/external errors
- Explicit drafts, browser (`local_storage`, `session_storage`, `indexed_db`) and server autosave, offline queue, cross-tab sync, client undo/redo history, CSV/TSV repeater import, asynchronous temporary uploads with transactional rollback cleanup, pluggable media adapters (`default`, `spatie`) with `ImageProcessor`, optimistic locking, idempotent submissions, and encrypted context tokens
- Record cloning (`fillFromRecord`), structured change diffs (`getChanges`), server-side revisions, reusable form templates, receipt screens, composable submission pipelines, multi-destination delivery (`eloquent`, SSRF-hardened `webhook`, `mail`), and queued/deferred background jobs
- Schema patching (`SchemaPatcher` / `mergeSchema`), cross-form chains (`FormChain`), inline single-field editing (`<FormFieldInline>`), routable modals (`useFormModal`), and deep-link field spotlight (`useFieldSpotlight`)
- Modular plugin ecosystem (`FormPluginContract`, `PluginRegistry`), database-backed schemas (`form_schema_definitions`), two-layer Octane-safe `SchemaCache`, feature-flag gating (`FeatureFlagResolverContract` / `PennantFeatureFlagResolver`), Inertia history encryption, log redaction (`RedactingLogProcessor`), spam/CAPTCHA protection, PDF export (`dompdf`, `browsershot`, `gotenberg`), and funnel telemetry (`form_telemetry`)
- Collaboration, access control, compliance & funnels: availability windows and submission quotas (`AvailabilityGuard`), signed guest links, append-only consent snapshots (`ConsentSnapshotRecorder`), signed multi-stage draft handoffs, field-level review comments and approval locks (`ReviewLockEnforcer`), real-time Laravel Echo presence (`PresenceChannelAuthorizer`), and partial submission capture (`usePartialCapture`)
- **Submissions inbox, workflows, documents, e-signing & CRM/offline integrations (Wave 4F):** Opt-in admin inbox (`<FormSubmissionInbox>`), multi-stage quorum workflows, optimistic-lock 3-way conflict resolution, native CSV / optional OpenSpout XLSX export, self-service submission editing, anti-oracle lookup (`202`), undo-send cancel, historical schema resolver, database draft reminders, DOCX/AcroForm document generation, HKDF-HMAC-SHA256 signing envelopes (`form-builder:verify-envelope`), HubSpot (`2026-09`) & Salesforce (`64.0`) drivers, OAuth S256 PKCE connect, and IndexedDB v2 + Service Worker offline replay (`client:{ULID}`)
- **Reach, headless API, observability & dev tooling (Wave 4F):** `FormMode::TaskList` with SHA-256 `validatedHash` parity, blank print renderer, origin-locked iframe & `<eidos-form>` embeds (`dist/embed/loader.js` at `2,023 / 3,072 B` gzip), runtime `FormBranding` (OKLCH + WCAG 4.5:1 enforcement), i18n/RTL switcher & XLIFF 1.2 codec, filter presets, lazy nodes, `@eidos/form-builder-core@0.4.0`, stateless headless JSON API (`/api/_form-builder/v1/*`), batched `BatchResolvesSelected` hydration & cacheable public options, `OpenTelemetryTracer` & Laravel Pulse cards, field/funnel analytics (`min_cohort_size => 10`), A/B experiments (Wilson CI, SRM, Bonferroni), schema snapshots/diffs/docs/dependency graph, PHPStan `extension.neon` (5 rules) & Rector upgrade sets, `PreviewAsController` (hard-404 in prod), and strictly opt-in AI helpers (`AiSourcePolicy` default `'block'`)
- Opt-in AI/MCP bridge (`exposeToMcp()`, JSON-RPC 2.0 protocol `2025-06-18`, strictly draft-only, with `form-builder:mcp-manifest`)
- Multi-tenant isolation across context tokens, drafts, autosaves, browser storage, temporary uploads, chains, templates, revisions, deferred submissions, schemas, telemetry, quotas, consents, handoffs, reviews, presence channels, partials, MCP, idempotency keys, rate limiters, and events
- Form-scoped keyboard shortcuts (`Mod+Enter`, `Mod+S`, `Escape`, and per-action bindings) with WCAG 2.1.4 validation and `aria-keyshortcuts`
- JSON Schema Draft 2020-12 and OpenAPI 3.1.0 schema export (`toJsonSchema()`, `toOpenApiSchema()`, `toOpenApiDocument()`, and `form-builder:export-schema`)
- DX tooling (`form-builder:check`, `form-builder:types`, `form-builder:publish-component`, `AbstractForm::fakeData()`, `@eidos/laravel-forms/dev` inspector & playground, optional `@tanstack/vue-virtual` option virtualization, and `<FormSkeleton>`)
- Eloquent model persistence, DTO hydration, the `TestableForm` Pest/PHPUnit helper, and Playwright E2E coverage

See [CHANGELOG.md](CHANGELOG.md) for detailed release notes and the [`docs/`](docs/headless-and-embed.md) guides for deep dives.

### Out of scope

- A visual drag-and-drop form builder UI is out of scope; forms are defined in PHP classes or stored as structured JSON definitions via the database schema driver.

## Requirements & Verified Versions

| Dependency | Constraint | Verified Version | Notes |
| --- | --- | --- | --- |
| PHP | `^8.4` | `8.4.28` | Requires `ext-dom`, `ext-fileinfo`, `ext-json`, and `ext-libxml` (`ext-dom`/`ext-libxml` back `HtmlSanitizer`); suggests `ext-curl` (SSRF-safe DNS IP pinning & proxy disabling in `WebhookDestinationDriver`/`GotenbergPdfDriver`), `ext-gd` (`ImageProcessor` resizing, EXIF stripping, WebP conversion), and `ext-intl` (IDN/punycode normalization in `WebhookUrlGuard`) |
| Laravel (`illuminate/*`) | `^11.0 \|\| ^12.0` | `12.77.0` | Verified against `laravel/framework`; requires `illuminate/{bus,cache,console,contracts,database,filesystem,http,mail,queue,routing,session,support,translation,validation}`; zero forced third-party runtime packages — `27` optional Composer `suggest` entries (`9` added in Wave 4F: `laravel/ai`, `laravel/octane`, `laravel/pulse`, `open-telemetry/api`, `openspout/openspout`, `phpoffice/phpword`, `phpstan/phpstan`, `prism-php/prism`, `rector/rector`); `league/commonmark` locked at `2.11.1` (0 advisories) |
| `inertiajs/inertia-laravel` | `^2.0` | `2.0.28` | Server-side Inertia v2 adapter |
| `@inertiajs/vue3` | `>=2.3.0 <3.0.0` | `2.3.29` | Pinned below v3 |
| `vue` | `^3.5.0` | `3.5.48` | Composition API + `<script setup>` |
| `reka-ui` | `^2.12.0` | `2.12.0` | Reka UI v2 primitives (`2.12.x`) |
| `tailwindcss` | `^4.0.0` | `4.3.5` | Tailwind CSS v4 (`4.x`) |
| `@lucide/vue` | `^1.0.0` | `1.94.0` | Optional peer dependency for `@eidos/laravel-forms/icons/lucide` |
| `@tanstack/vue-virtual` | `^3.13.0` | `3.14.4` | Optional peer dependency for option-list virtualization (`> 50` options) |
| `typescript` | `^5.9.3` | `5.9.3` | Keep below TypeScript 7.x; TS 7.x breaks `vue-tsc` (`@vue/language-core` requires `typescript: <7`) |

## Installation & Quickstart

### 1. Install packages

```bash
composer require eidos/laravel-forms
pnpm add @eidos/laravel-forms
# Optional: icon support via resolveLucideIcon
pnpm add @lucide/vue
# Optional: virtualized option lists when > 50 options are rendered
pnpm add @tanstack/vue-virtual
```

*(Replace `pnpm add` with `npm install` if your application uses npm.)*

### 2. Publish migrations, config, and translations

The service provider registers **56** migration stubs via `publishesMigrations()` under `--tag=form-builder-migrations` (`41` Phase 1–4E stubs + `14` additive Wave 4F table stubs covering submission workflows/exports, draft reminders, generated documents, e-signing envelopes/signers/events, filter presets, database translations, daily field/funnel analytics, and AI run logs + `1` additive performance-index stub — zero `tenant_scope` columns, using `scope_hash` unique keys on tenant-scoped unique tables).

Publish what you need and run migrations:

```bash
php artisan vendor:publish --tag=form-builder-migrations
php artisan migrate

php artisan vendor:publish --tag=form-builder-config
php artisan vendor:publish --tag=form-builder-lang
```

Additional publish tags:

- `--tag=form-builder-stubs` — customize files generated by `make:form`, `make:form-field`, and `make:option-provider`.
- `--tag=form-builder-sw` — publish the zero-dependency offline outbox Service Worker (`resources/stubs/form-builder-sw.js`) to `public/sw-form-builder.js`.
- `--tag=form-builder-moderation` — publish default content-moderation wordlists.

### 3. Register the Vue plugin

Pass `FormBuilderPluginOptions` to `createFormBuilder()` in your Inertia app entry point (`resources/js/app.ts`). All option keys are optional:

```ts
import { createFormBuilder } from '@eidos/laravel-forms';
import { resolveLucideIcon } from '@eidos/laravel-forms/icons/lucide';
import { createInertiaApp } from '@inertiajs/vue3';
import { createApp, h } from 'vue';

createInertiaApp({
    // ...
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(
                createFormBuilder({
                    // components?: Record<string, Component>, // e.g. cropperPluginComponents
                    // fields?: Record<string, Component>,     // e.g. pluginFieldComponents
                    // display?: Record<string, Component>,
                    // layouts?: Record<string, Component>,
                    // actions?: Record<string, Component>,
                    // autosaveDrivers?: Record<string, AutosaveDriver>,
                    iconResolver: resolveLucideIcon,
                    // theme?: Partial<ThemeConfig>,
                }),
            )
            .mount(el);
    },
});
```

TypeScript note: `@eidos/laravel-forms` exports both the `AutosaveStatus` Vue component (`import { AutosaveStatus } from '@eidos/laravel-forms'`) and the `AutosaveStatusState` union type (`'idle' | 'saving' | 'saved' | 'error'`). Use `type AutosaveStatusState` for annotations so it never collides with the component import.

### 4. Share `flash.formBuilder` in `HandleInertiaRequests`

`AbstractForm` flashes post-submit payloads (`StayAndRehydrate`, `ResetAndStay`, `CloseAndRefreshParent`, updated `initialValues`, and rotated `contextToken`) to the Laravel session via `->with('formBuilder', $flashPayload)`. Share that key in `app/Http/Middleware/HandleInertiaRequests.php`:

```php
public function share(Request $request): array
{
    return [
        ...parent::share($request),
        'flash' => [
            'formBuilder' => static fn (): mixed => $request->session()->get('formBuilder'),
        ],
    ];
}
```

`useFormBuilder` reads `page.props.flash.formBuilder` first and falls back to Inertia v2's top-level `page.flash.formBuilder` (populated by `Inertia::flash()`). Because `AbstractForm` writes to Laravel's session flash rather than calling `Inertia::flash()`, sharing `flash.formBuilder` in `HandleInertiaRequests` is required for non-redirect post-submit behaviors to work.

### 5. Define a form, controller, and Vue page

Create a form class extending `Eidos\Forms\Forms\AbstractForm`:

```php
<?php

declare(strict_types=1);

namespace App\Forms;

use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;

final class ContactForm extends AbstractForm
{
    public function configure(FormConfig $config): void
    {
        $config->endpoint('/contact', 'POST');
    }

    public function schema(): array
    {
        return [
            TextInput::make('name')->label('Name')->required()->maxLength(120),
            TextInput::make('email')->label('Email')->email()->required(),
            Textarea::make('message')->label('Message')->rows(4)->required(),
        ];
    }

    public function handle(mixed $data): FormSubmissionResult
    {
        // Persist $data or dispatch a job...

        return FormSubmissionResult::resetAndStay(message: 'Message sent.');
    }
}
```

Wire it up in a controller:

```php
use App\Forms\ContactForm;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ContactController
{
    public function create(Request $request): Response
    {
        return Inertia::render('Contact', [
            'form' => ContactForm::make()->toInertiaProps($request),
        ]);
    }

    public function store(Request $request): mixed
    {
        return ContactForm::make()->submit($request);
    }
}
```

Render it in `resources/js/Pages/Contact.vue`:

```vue
<script setup lang="ts">
import { FormRenderer, type FormSchema } from '@eidos/laravel-forms';

const props = defineProps<{
    form: FormSchema;
}>();
</script>

<template>
    <FormRenderer :schema="props.form" />
</template>
```

### Nested & Cross-Group Conditions

Conditions (`visibleWhen`, `hiddenWhen`, `disabledWhen`, `readonlyWhen`, `requiredWhen`, `fetchWhen`, `overrideWhen`) use the `Eidos\Forms\Conditions\Condition` AST, evaluated identically by PHP (`ConditionEvaluator` + `PathResolver`) and Vue (`evaluateCondition` + `getByPath`):

- **Unprefixed containers (`Section`, `Tabs`, `Grid`, unprefixed `Group`):** Fields live at root state paths and can be referenced directly from anywhere in the form (`Condition::equals('account_type', 'business')`).
- **Prefixed `Group`s:** `Group::make('billing')->prefix('billing')` nests its children under `billing.*` in form state; any other group or section references them by dot path (`Condition::equals('billing.country', 'US')`).
- **Inside `Repeater` / `TableRepeater`:**
  - `$.other_group.field` reads a sibling field or prefixed group inside the **current row**.
  - `../group_a.field` reads one frame up — the **parent repeater row** in nested repeaters, or **root state** from a top-level repeater (`../../` steps up multiple frames; stepping past root returns `null`).
  - Bare `group_a.field` (no `$.` or `../` prefix) always reads **root state** directly.
- **Nested combinators:** `Condition::and(...)`, `Condition::or(...)`, and `Condition::not(...)` (as well as array forms `Condition::all([...])` / `Condition::any([...])`) nest to arbitrary depth on both PHP and Vue:

```php
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;

Group::make('billing')->prefix('billing')->schema([
    TextInput::make('country'),
]);

Group::make('tax')->prefix('tax')->schema([
    TextInput::make('ein')
        ->visibleWhen(Condition::and(
            Condition::equals('account_type', 'business'),
            Condition::equals('billing.country', 'US'),
            Condition::not(Condition::isTrue('tax_exempt')),
        )),
]);

Repeater::make('items')->schema([
    Group::make('pricing')->prefix('pricing')->schema([
        TextInput::make('tax_code')->visibleWhen(Condition::or(
            Condition::isTrue('$.flags.taxable'),
            Condition::isTrue('../requires_tax_breakdown'),
            Condition::equals('billing.country', 'US'),
        )),
    ]),
]);
```

## Tailwind CSS v4 `@source` Configuration

Import the package stylesheet after Tailwind in your main CSS entry file:

```css
@import "tailwindcss";
@import "@eidos/laravel-forms/theme.css";
```

`@eidos/laravel-forms/theme.css` contains:

```css
@source "../../dist/index.js";
```

When installed from npm/pnpm, that `@source` directive tells Tailwind CSS v4 to scan the built `dist/index.js` core bundle so every utility class used by core form components is generated. If you import Tier 2 plugin subpaths (`@eidos/laravel-forms/plugins*`), add `@source` directives for those plugin bundles (e.g. `@source "../node_modules/@eidos/laravel-forms/dist/plugins/*.js";`) so Tailwind includes any plugin-specific utility classes.

If your project aliases `@eidos/laravel-forms` directly to the TypeScript/Vue source tree instead of `dist/` (for example, in a monorepo or the included `demo/resources/css/app.css`), add an explicit `@source` pointing at `resources/js`:

```css
@import "tailwindcss";
@import "@eidos/laravel-forms/theme.css";

@source "../../../resources/js/**/*.{vue,ts}";
@custom-variant dark (&:where(.dark, .dark *));
```

### CSS custom properties and built-in rules

`resources/css/theme.css` defines semantic OKLCH design tokens inside `@theme` that you can override in your application CSS:

- **Color tokens (light & `.dark` / `:root.dark`):** `--color-fb-primary`, `--color-fb-primary-foreground`, `--color-fb-surface`, `--color-fb-surface-muted`, `--color-fb-foreground`, `--color-fb-muted`, `--color-fb-border`, `--color-fb-border-subtle`, `--color-fb-ring`, `--color-fb-danger`, `--color-fb-danger-foreground`, `--color-fb-warning`, `--color-fb-warning-foreground`, `--color-fb-success`, `--color-fb-success-foreground`.
- **Radius tokens:** `--radius-fb-input` (`0.375rem`), `--radius-fb-card` (`0.625rem`).
- **Touch targets (`@utility fb-touch-target`):** `1.5rem` minimum size by default, expanding to `2.75rem` (44px) on coarse pointers (`@media (pointer: coarse)`).
- **Print reset (`@media print`):** Resets `.dark` / `:root.dark` tokens back to high-contrast light values and forces `content-visibility: visible !important` on `[hidden="until-found"]` so collapsed Reka UI accordion panels print.
- **Reduced motion (`@media (prefers-reduced-motion: reduce)`):** Collapses animation/transition durations to `0.01ms` and disables smooth scrolling.

## Multi-Tenancy

Single-tenant mode is the default (`config('form-builder.tenancy.resolver')` defaults to `Eidos\Forms\Support\NullTenantResolver::class`, resolving `null`). To enable multi-tenancy, either implement `Eidos\Forms\Contracts\TenantResolverContract` and set `tenancy.resolver` in `config/form-builder.php`, or register a closure at boot via `FormBuilder::resolveTenantUsing()` (runtime closures take precedence over the container/config resolver):

```php
use Eidos\Forms\Contracts\TenantResolverContract;
use Illuminate\Http\Request;

final class AppTenantResolver implements TenantResolverContract
{
    public function resolve(?Request $request = null): int|string|null
    {
        return $request?->attributes->get('tenant_id');
    }
}
```

```php
use Eidos\Forms\Facades\FormBuilder;
use Illuminate\Http\Request;

// In AppServiceProvider::boot():
FormBuilder::resolveTenantUsing(static fn (?Request $request): int|string|null => $request?->user()?->tenant_id);
```

- **Middleware ordering:** Your host tenant identification middleware must run **before** `VerifyFormContextToken` and `RunFormMiddleware` (for example, inside the `web` group or `config('form-builder.middleware')`) so the active tenant is resolved before context tokens are verified or bound records are queried.
- **Strict mode & signed upload previews:** Setting `tenancy.strict => true` rejects requests whose configured resolver returns `null` with `403` (`invalid_tenant_context`). Tenant-scoped temporary uploads are stored under `{temp_directory}/t_{sha256_24}/` and append `?ts=t_{sha256_24}` to signed preview URLs; promoted tenant uploads (`TempUploadStore::promote()` and `DefaultStorageMediaAdapter::store()`) also scope into `{target_directory}/t_{sha256_24}/` without double-appending the segment (non-tenant paths are unchanged). With `tenancy.allow_stateless_signed_previews => false` (default), previews without a matching request tenant fail closed (`404 upload_not_found`, or `403` when `tenancy.strict` is enabled and no tenant resolves). Set `tenancy.allow_stateless_signed_previews => true` only for header-only multi-tenant apps where `<img src>` cannot send custom tenant headers; preview lookups then fall back to the signed `ts` segment when no request tenant resolves while still returning `404` on any cross-tenant mismatch.
- **End-to-end isolation:** Resolved tenant IDs (trimmed, max 64 bytes, no control characters) are bound into encrypted context tokens, `form_drafts` / `form_autosaves` (`tenant_id` and `ScopeHash`), `FieldEncryption` contexts, temporary and promoted upload paths/metadata, `IdempotencyStore` cache keys, `OptionContext::$tenantId`, and rate limiters (`tenant|actor|formKey`).
- **Browser autosave isolation:** `SchemaSerializer` emits `autosave.storageScope` as a 16-character HMAC-SHA256 hex digest of the tenant ID keyed by `app.key` (or `null` in single-tenant mode). `storageAutosaveDriver` keys browser storage as `fb:autosave:{storageScope}:{formId}` so switching tenants on the same origin never leaks local/session drafts.
- **Events & testing:** All six package events (`FormSubmitted`, `DraftSaved`, `DraftRestored`, `DraftDeleted`, `AutosaveSaved`, `TempFileUploaded`) carry `public int|string|null $tenantId = null`. In tests, scope a form with `TestableForm::forTenant($tenantId)`.

## Keyboard Shortcuts

Keyboard shortcuts are enabled by default in `config/form-builder.php` (`shortcuts.enabled => true`, `submit => 'Mod+Enter'`, `save_draft => 'Mod+S'`, `escape => 'auto'`). `Mod` maps to `Meta` (`⌘`) on macOS/iOS and `Ctrl` elsewhere.

Override shortcuts per profile (`FormProfile::shortcuts()` / `withoutShortcuts()`), per form (`FormConfig::shortcuts()` / `withoutShortcuts()`), or per action (`AbstractAction::shortcut(?string)`):

```php
use Eidos\Forms\Actions\ActionArea;
use Eidos\Forms\Actions\CustomAction;
use Eidos\Forms\Actions\SubmitAction;
use Eidos\Forms\Forms\FormConfig;

// Partial override: omitted/null parameters keep existing values; false (or '' for compat) clears a binding.
$config->shortcuts(submit: 'Mod+Shift+Enter', saveDraft: false);

// Disable all shortcuts on a form or profile:
$config->withoutShortcuts();

// Action-level binding (null clears; '' throws InvalidArgumentException):
ActionArea::make()->actions([
    CustomAction::make('duplicate', 'Duplicate')->shortcut('Alt+D')->url('/projects/duplicate'),
    SubmitAction::make('Save')->shortcut('Mod+Enter'),
]);
```

- **Validation & WCAG 2.1.4 safety (`ShortcutValidator`):** All configured combos are normalized and validated by `Eidos\Forms\Support\ShortcutValidator` (mirrored on the client in `parseShortcut()`). Bare single-character or printable keys (and bare `Enter`) are rejected unless paired with `Mod`, `Ctrl`, `Meta`, or `Alt`, or using an allowlisted key (`Escape`, `F1`–`F12`). Browser/OS-reserved combos are also blocked (`Mod`/`Ctrl`/`Meta` + `W`/`T`/`N`/`Q`/`R`/`L`/`Tab`, `Mod`/`Ctrl`/`Meta` + `Shift` + `W`/`T`/`N`/`Q`/`R`/`Tab`, `Mod+Alt+W` / `Ctrl+Alt+W` / `Meta+Alt+W`, and `Alt+Tab` / `Alt+F4` including `Alt+Shift+Tab` / `Alt+Shift+F4`).
- **Form-scoped listener & `Mod+S` behavior:** `useFormShortcuts` attaches `keydown` strictly to the owning `<form>` element (never `window` or `document`), so multiple forms on one page stay isolated. It ignores IME composition, `event.defaultPrevented`, `event.repeat`, `view` mode, and active confirmation modals. `Mod+S` calls `event.preventDefault()` **only** when `schema.drafts.enabled === true`; on non-draft forms the browser's default save behavior is untouched. With `escape: 'auto'` (default) or `false`, `Escape` is delegated to Reka UI popovers and dialogs; `escape: 'cancel'` dispatches the primary `cancel` action when no inline overlay or tooltip is open.
- **Coordinated confirmation modal:** Button clicks and keyboard shortcuts both route through `runtime.requestAction()`, backed by a single `<ConfirmModal>` rendered in `FormRenderer` / `FormProvider`. Pressing `Mod+Enter` on a confirm-protected submit opens the modal instead of bypassing confirmation and blocks further shortcuts until confirmed or cancelled.
- **Accessibility & events:** `ActionButton` sets `aria-keyshortcuts` via `toAriaKeyShortcuts()` (expanding `Mod` to both chords, e.g. `Mod+Plus` -> `Control+Plus Meta+Plus`). Every dispatched shortcut emits `'shortcut-triggered'` with `{ combo: string, action: 'submit' | 'next_step' | 'save_draft' | 'cancel' | string }`.

## JSON Schema & OpenAPI 3.1 Export

Export any `AbstractForm` programmatically or through the [`form-builder:export-schema`](#artisan-commands) Artisan command:

```php
// JSON Schema Draft 2020-12 (omits sensitive/redacted/encrypted fields by default)
$jsonSchema = $form->toJsonSchema($request); // includeSensitive: false

// OpenAPI 3.1.0 component schema & standalone document (includes sensitive fields as writeOnly: true by default)
$componentSchema = $form->toOpenApiSchema($request); // includeSensitive: true
$openApiDocument = $form->toOpenApiDocument($request, title: 'Projects API', apiVersion: '1.0.0');
```

- **Sensitive field defaults:** `toJsonSchema()` defaults to `includeSensitive: false` (omitting `PasswordInput` and fields marked `->sensitive()`, `->redacted()`, or `->encrypted()`). `toOpenApiSchema()` and `toOpenApiDocument()` default to `includeSensitive: true`, emitting sensitive fields with `writeOnly: true` and always stripping `default` and `examples`.
- **Omissions & static safety:** Nodes failing `canSee($context)`, `AbstractDisplayElement` nodes, and `AbstractForm::INTERNAL_KEYS` (`contextToken`, `_contextToken`, `_action`, `_method`, `_token`, `acknowledged_warnings`) are omitted. `OptionProviderContract` implementations are never invoked during export — remote option fields emit `x-remote-options: true` with `type: ['string', 'integer']` instead of running queries.

## Reactive Logic: Formulas, Answer Piping, Lookups & Inline Create Modals

### Formula engine (`formula()`, `defaultFrom()`, `defaultFromFormula()`, `computedVariable()`)

Declare reactive calculations that evaluate identically on PHP (`FormulaEvaluator`) and Vue (`evaluateFormula`):

- **`$field->formula($expression)`** binds a read-only computed field whose value recomputes live in the browser and is re-evaluated authoritatively on the server before validation and persistence. Cannot be combined with `defaultFrom()` / `defaultFromFormula()`.
- **`$field->defaultFrom($sourceField, $map, $fallback, $showResetAction)`** and **`$field->defaultFromFormula($expression, $showResetAction)`** keep an editable field synced to another field, `$variable`, or expression until the user edits it (with an optional reset action).
- **`$config->computedVariable('subtotal', 'sum(items.*.line_total)')`** defines form-level computed variables referenced as `$subtotal` in formulas, conditions, or answer piping without adding a form field.
- Supported operators (`+`, `-`, `*`, `/`, `%`, `==`, `!=`, `<`, `<=`, `>`, `>=`, `&&`, `||`, `!`), repeater relative/wildcard paths (`$.qty * $.unit_price`, `sum(items.*.total)`), and pure functions: `round`, `floor`, `ceil`, `abs`, `min`, `max`, `clamp`, `sum`, `avg`, `count`, `countfilled`, `iif`, `coalesce`, `ifempty`, `today`, `adddays`, `diffdays`, `concat`, `lower`, `upper`, `len`.

### Answer piping (`{{ field | filter }}`)

Embed live state values inside labels, hints, section titles, display elements, and summaries using `{{ path }}` or `{{ $variable | filter }}`. Both PHP (`Eidos\Forms\Support\AnswerPiper::interpolate()` / `interpolateHtml()`) and Vue (`interpolate()`) perform single-pass plain-text interpolation — substituted values are never re-parsed or rendered as raw HTML, redacted/sensitive paths are masked, and `\{{` emits literal braces.

Supported filters: `fallback` / `default`, `upper`, `lower`, `title`, `trim`, `number`, `currency`, `date`, `join`, `count`.

### Field lookups (`lookup()`)

Populate multiple target fields from an external or database lookup by implementing `Eidos\Forms\Contracts\LookupProviderContract` (returning `LookupResult::found([...])` or `LookupResult::notFound(...)`) and calling `lookup()` on any field:

- Triggers (`Eidos\Forms\Enums\LookupTrigger`): `ActionButton` (`action_button`, default), `OnBlur` (`on_blur`), or `DebouncedChange` (`debounced_change`).
- Requires a non-empty `mapsTo` allowlist of target field paths; respects `overwriteDirty: false` by default and accepts `dependsOn`, `debounceMs`, and `minChars`.
- Served via `POST /_form-builder/{formKey}/fields/{field}/lookup`.

### Nested inline create modals (`createOptionForm()`)

Attach a creation form directly to any `AbstractOptionField` (`Select`, `MultiSelect`, `Combobox`):

```php
use App\Forms\CreateCustomerForm;
use App\Lookups\PostalCodeLookupProvider;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Enums\LookupTrigger;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Forms\FormConfig;
use Eidos\Forms\Forms\FormSubmissionResult;

// Inside Form::configure():
$config->computedVariable('tax_rate', 'iif(tax_exempt, 0, 0.08)');

// Inside Form::schema():
TextInput::make('postal_code')
    ->lookup(
        provider: PostalCodeLookupProvider::class,
        trigger: LookupTrigger::OnBlur,
        mapsTo: ['city', 'state'],
    ),
Select::make('customer_id')
    ->remoteOptions(CustomerOptionProvider::class)
    ->createOptionForm(
        formClass: CreateCustomerForm::class,
        buttonLabel: 'New customer',
        modalTitle: 'Create customer',
        prefillField: 'name',
    ),
CurrencyInput::make('grand_total')
    ->label('Total for {{ company_name | fallback:"Customer" }}')
    ->formula('round(subtotal * (1 + $tax_rate), 2)'),

// Inside CreateCustomerForm::handle():
return FormSubmissionResult::createdOption(
    new OptionItem(value: $customer->id, label: $customer->name),
    message: 'Customer created.',
);
```

`<FormModal>` submits nested create-option forms in `submitMode: 'json'` (guarded by `MAX_MODAL_NESTING_DEPTH`) and automatically selects the returned `createdOption` in the parent option field.

## Soft Validation, Positive Feedback & Actionable / External Errors

- **Soft validation (`softRules()` & `SoftValidationMode`):** Declare non-blocking advisory rules per field (`$field->softRules(...)`, `->softValidationMessages(...)`, `->softValidationMode(...)`) or on the form (`public function softRules(): array`, `softMessages(): array`). Configure form or default behavior with `SoftValidationMode::Informational` (`informational`, allows submit immediately) or `SoftValidationMode::RequireAcknowledgement` (`require_acknowledgement`, blocks submit until the user acknowledges active warning tokens via `acknowledged_warnings`).
- **Positive & informational feedback (`validationFeedback()`):** Return field-level confirmation messages via `$field->positiveMessage(...)` / `->infoMessage(...)` (static string or closure) or form-level `protected function validationFeedback(array $data, ?array $onlyKeys = null, array $errors = []): array` returning `['positive' => [...], 'info' => [...]]`. Positive feedback is automatically suppressed on paths with hard errors or soft warnings; informational feedback is suppressed on paths with hard errors.
- **Actionable errors (`ActionableError`):** Attach safe recovery links or client events to validation failures via field or form `actionableMessages()`:
  - `ActionableError::make('Email already registered.')->action(label: 'Sign in', url: '/login')` (only relative single-slash paths or `http(s)` URLs without credentials; `method: 'post'` enforces same-origin).
  - `ActionableError::make('Plan limit reached.')->eventAction(label: 'Upgrade plan', event: 'billing:upgrade')`.
- **External API errors (`addExternalError()`):** Inside `handle()`, call `$this->addExternalError($field, $messageOrActionableError, $actionLabel, $actionUrl, $actionMethod, $actionEvent, $actionExternal)` targeting any field path or `'_form'`. When external errors are present, `AbstractForm` rolls back the active DB transaction and promoted temp uploads, then returns the errors and actionable metadata in the form's isolated error bag.
- **Precognition feedback header (`X-Form-Precognition-Feedback`):** Passing (`204`) Precognition responses serialize `warnings`, `requiredWarnings`, `positive`, and `info` as RFC 4648 Base64 UTF-8 JSON in `X-Form-Precognition-Feedback`, strictly capped at `4096` bytes (`validation.precognition_feedback_max_bytes`, with deterministic truncation and warning logs if exceeded). Failing (`422`) Precognition responses include those keys plus `actionableErrors` in the JSON body.

## Extended Modes, Responsive Layouts, Block Builder & Orchestration

### Extended modes & page layouts

- **`FormMode::Filter`** (`$config->filter(debounceMs: 300, syncQuery: true, only: ['items'], preserveScroll: true, autoSubmit: true)`) renders `<FormFilterBar>` and `<ActiveFilterChips>`, syncing filter state to URL query parameters and triggering partial Inertia reloads.
- **`FormMode::BulkEdit`** (`$config->bulkEdit(recordIdsKey: '_record_ids', modesKey: '_bulk_modes')`) renders `<FormBulkEdit>` with per-field `unchanged` / `set` / `clear` toggles (up to 1000 record IDs). Read selected IDs and field modes inside `handle()` via `$this->getBulkRecordIds()` and `$this->getBulkModes()`.
- **`FormMode::Conversational`** (`$config->conversational(showQuestionNumbers: true, allowKeyboardEnter: true, groupByStep: false)`) renders one question (or step) at a time with `<FormConversational>`.
- **`FormLayout::SplitPreview`** (`$config->splitPreview(ratio: '50/50', previewPosition: 'right', sticky: true)`) renders `<FormSplitPreview>` (`'40/60'`, `'50/50'`, `'60/40'`, `'65/35'`).
- **Outline sidebar (`$config->outlineSidebar(enabled: true, position: 'right')`)** renders `<FormOutlineSidebar>` for jumping between sections/steps with error indicators.
- **Conditional wizard branching:** On `Step`, chain `->jumpToStep('target_step', Condition::...)` and `->endFormEarly(Condition::..., outcome: 'disqualified', message: '...', submitAction: ...)` (first matching rule wins; read the outcome inside `handle()` with `$this->getEarlyEndOutcome()`).
- **Responsive containers:** `Tabs::collapseToAccordionOn('sm' | 'md' | 'lg' | 'xl' | null)` switches tabs to a Reka UI accordion below the breakpoint; `TableRepeater::stackOnMobile(true | false | 'sm' | 'md' | 'lg' | 'xl')` stacks table rows into mobile cards (`true` defaults to `'md'`).

### Polymorphic blocks (`BlockBuilder`, `Block`, `BlockContract`)

Build ordered heterogeneous content blocks stored as `[{ "type": "...", "data": { ... } }]` envelopes (keys customizable via `typeKey()` and `dataKey()`):

```php
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;

BlockBuilder::make('content_blocks')
    ->reorderable()
    ->collapsible()
    ->cloneable()
    ->blocks([
        Block::make('hero', 'Hero Banner')->maxInstances(1)->schema([
            TextInput::make('headline')->required(),
        ]),
        Block::make('rich_note', 'Note')->schema([
            Textarea::make('body')->rows(4),
        ]),
    ]);
```

> **Contract note (`BlockContract::getSchema()`):** Custom block classes implementing `Eidos\Forms\Contracts\BlockContract` must implement **`getSchema(): array`** (matching `Block::getSchema()`; `Block::schema(array $nodes)` is the fluent setter on `Block`).

### Schema patching & merging (`SchemaPatcher`, `patchSchema()`, `mergeSchema()`)

Override `protected function patchSchema(SchemaPatcher $patch): void` on a subclass (or call `$config->mergeSchema($nodes, into: 'section_name')`) to transform a deep-cloned schema tree without mutating base definitions. `SchemaPatcher` supports `insertBefore()`, `insertAfter()`, `append()`, `prepend()`, `modifyField()` / `modifyNode()`, `replaceNode()`, `removeField()` / `removeNode()`, `moveField($target, before|after|into)`, and `ignoreMissing()` (capped at `256` queued operations).

### Cross-form chains (`FormChain`)

Orchestrate multiple independent `AbstractForm` classes in sequence using `Eidos\Forms\Forms\FormChain`:

```php
use Eidos\Forms\Forms\FormChain;

$chain = FormChain::make('checkout')
    ->forSubject($order->id)
    ->step('shipping', ShippingForm::class, label: 'Shipping')
    ->step('tax', TaxExemptionForm::class, when: fn (array $ctx): bool => ($ctx['shipping']['tax_exempt'] ?? false) === true)
    ->step('payment', PaymentForm::class, label: 'Payment')
    ->onComplete(fn (array $context, array $results) => /* finalize */ null);
```

Expose `toInertiaProps($request, $stepKey)` on `GET`, handle step posts via `submitCurrent($request, $stepKey)`, and inspect or manage progress with `state()`, `currentForm()`, `goToStep()`, `mergeContext()`, and `reset()`. Chain state is persisted in Laravel cache (`chains.store`, `chains.ttl_minutes`), scope-bound to tenant/owner/subject, with excluded paths stripped and encrypted paths encrypted at rest.

### Inline field editing, routable modals & field spotlight

- **`<FormFieldInline>`:** Click-to-edit single-field popover (`placement="popover"`) or inline editor (`placement="inline"`) supporting `submitMode: 'json' | 'inertia'` (default `method="PATCH"`). Sends the `X-Form-Inline-Field` header so `AbstractForm::submit()` validates and persists only that authorized field path (returning `403 forbidden_inline_field` for unauthorized, hidden, readonly, or bulk-mode targets).
- **Routable modals (`useFormModal`):** Pass `routable: { url, baseUrl, historyMode, openOnMatch, queryParam, queryValue }` to synchronize modal open/close state with the browser History API (`pushState`/`replaceState` and `popstate`), restricted to same-origin URLs.
- **Field spotlight (`useFieldSpotlight`):** Reads `?focus=field.path` (configurable via `queryParam`), switches to the owning wizard step if needed, scrolls the target field or section into view, focuses the input, and applies a temporary highlight ring.

## Offline Resilience, History, CSV Import, Receipts & Submission Pipelines

### Browser offline storage, sync & undo/redo history

- **IndexedDB autosave (`indexed_db`):** Set `autosave.driver => 'indexed_db'` (or `$config->autosave(driver: 'indexed_db')`) to store larger autosave snapshots via `indexedDbAutosaveDriver` instead of `localStorage`.
- **Offline queue (`$config->offlineQueue()`):** Buffers failed/offline server autosaves in browser storage and flushes them automatically once the browser reconnects (`autosave.offline_queue`).
- **Cross-tab sync (`$config->crossTabSync()`):** Broadcasts form updates across tabs of the same origin via `BroadcastChannel` (`useCrossTabSync`, `autosave.cross_tab_sync`).
- **Undo/redo history (`$config->history(enabled: true, maxEntries: 50, debounceMs: 300)`):** Tracks debounced client-side state snapshots via `useFormHistory` (`maxEntries` clamped `1`–`200`).

### Repeater CSV/TSV paste import (`csvImportable()`)

Enable clipboard CSV/TSV pasting on any `Repeater` or `TableRepeater` via `->csvImportable(enabled: true, maxRows: 200)`. `parseCsvText()` auto-detects `,`, `\t`, or `;` delimiters, maps header columns to child fields (skipping `password` and display nodes), enforces hard bounds (`1 MB`, `500` rows, `100` columns, `10,000` chars/cell, `50,000` total cells), and neutralizes spreadsheet formula injection (`=`, `+`, `-`, `@`, `\t`, `\r` prefixes) using `sanitizeCsvCell()` (default `formulaPolicy: 'strip'`; also supports `'prefix'`, `'reject'`, `'allow'`, while preserving signed numbers/currencies).

### Cloning, diffs, revisions & templates

- **Record cloning (`fillFromRecord()`):** `$form->fillFromRecord($sourceModel, except: ['slug'], includeSensitive: false)` pre-fills create-mode initial values from an existing model without binding `$this->record`.
- **Change diffs (`getChanges()`):** Inside `handle()` or `afterSave()`, call `$this->getChanges()` to read redacted `['field' => ['old' => ..., 'new' => ...]]` diffs computed against the initial state.
- **Revisions (`$config->revisions(enabled: true, maxPerSubject: 100)`):** Persists submission snapshots in `form_revisions`, queryable at `GET /_form-builder/{formKey}/revisions` and `GET /_form-builder/{formKey}/revisions/{revisionId}`.
- **Templates (`$config->templates(enabled: true, allowShared: false, maxPerOwner: 50)`):** Lets users save and reapply named form presets in `form_templates` via `GET/POST /_form-builder/{formKey}/templates` and `GET/DELETE /_form-builder/{formKey}/templates/{templateId}`.

### Submission pipelines, destinations, queued/deferred jobs & receipts

- **Pipelines (`SubmissionPipeline`):** Configure ordered middleware-style submission steps via `$config->pipeline([EnrichStep::class, AuditStep::class], transactional: true)`. Steps implement `SubmissionStepContract` (`handle(SubmissionContext $context, Closure $next)`), or can be closures/invokables.
- **Destinations (`DestinationManager`):** Route validated submissions to one or more targets via `$config->destination($driver, $config)` or `$config->destinations([...])`:
  - `eloquent`: default Eloquent persistence via `EloquentDestinationDriver`.
  - `webhook`: SSRF-hardened HTTP delivery via `WebhookDestinationDriver` + `WebhookUrlGuard` with HMAC-SHA256 signing (`X-Form-Builder-Signature`, `X-Form-Builder-Timestamp`, `Idempotency-Key`), configurable retries, and automatic exclusion of sensitive/redacted paths unless `include_sensitive => true`.
  - `mail`: summary or custom `Mailable` delivery via `MailDestinationDriver` (`to`, `cc`, `bcc`, `subject`, `reply_to` / `reply_to_field`, sensitive fields redacted by default).
- **Queued & deferred submissions (`ProcessDeferredSubmissionJob`):** Enable background execution with `$config->queued(queue: 'forms', maxAttempts: 3, backoff: [10, 60, 300])` or scheduled execution with `$config->deferred(scheduledForField: 'publish_at', ...)`. Submissions are stored in `form_deferred_submissions`, processed by `ProcessDeferredSubmissionJob`, and polled via `GET /_form-builder/{formKey}/submissions/{submissionId}/status`.
- **Receipt screen (`PostSubmitBehavior::ShowReceipt`):** Return `FormSubmissionResult::showReceipt(receipt: [...], message: '...')` to render `<FormReceiptView>` with reference number, summary items, sanitized action links, print button, "new submission" trigger, and automatic exponential-backoff polling of `receipt.statusEndpoint` while status is `queued` or `processing`.

## DX Tooling, Dev Inspector, Playground, Virtualization & Skeletons

- **Environment-gated dev tools (`config('form-builder.dev')`):** Both `inspector_enabled` (`FORM_BUILDER_INSPECTOR_ENABLED`) and `playground_enabled` (`FORM_BUILDER_PLAYGROUND_ENABLED`) default to `false` and are checked through `Eidos\Forms\Support\DevToolsGate` against `dev.environments` (default `['local', 'testing']`). **`'production'` and `'prod'` are always blocked**, even if added to `dev.environments`, and dev routes are not registered when disabled.
- **Separate dev bundle (`@eidos/laravel-forms/dev`):** Import `<FormDebugInspector>`, `<FieldPlayground>`, and redaction helpers (`redactValues`, `collectRedactedPaths`, `isPathRedacted`, `isEncryptedEnvelope`, `REDACTED_MASK`) from `@eidos/laravel-forms/dev` so production bundles exclude dev UI.
- **Playground & fake data:** When enabled, `GET /_form-builder/playground` renders your configured `dev.playground_inertia_component` (or a self-contained HTML summary / JSON for `Accept: application/json`), and `POST /_form-builder/{formKey}/dev/fake-data` generates deterministic sample payloads. Programmatically, call `MyForm::fakeData($seed, $overrides)` or `$form->generateFakeData(...)` (backed by `FakeDataGenerator`).
- **Static linter, TypeScript generator & component ejection:** See [`form-builder:check`, `form-builder:types`, and `form-builder:publish-component`](#artisan-commands) below.
- **Optional option-list virtualization (`@tanstack/vue-virtual`):** `useVirtualOptions` activates automatically whenever an option list exceeds `50` items (`DEFAULT_VIRTUAL_THRESHOLD = 50`; 50 items render standard DOM, 51+ virtualize). If `@tanstack/vue-virtual` is not installed, option fields fall back silently to standard DOM rendering (or register a custom adapter via `registerVirtualizer()`).
- **Loading skeletons (`<FormSkeleton>`):** Render `<FormSkeleton :schema="schema" />`, `<FormSkeleton :layout="hints" />`, or `<FormSkeleton :rows="4" :columns="12" density="comfortable" />` with `role="status"` and `aria-busy="true"` while lazy forms or modals load.

## Modular Ecosystem, Security & Scale

### Plugin architecture (`FormPluginContract`, `PluginRegistry`)

Package reusable fields, layouts, actions, option providers, and drivers by implementing `Eidos\Forms\Contracts\FormPluginContract` (`id()`, `register(FormBuilderRegistry $registry)`, `boot(FormBuilderRegistry $registry)`):

```php
use Eidos\Forms\Contracts\FormPluginContract;
use Eidos\Forms\FormBuilderRegistry;

final class BillingFormsPlugin implements FormPluginContract
{
    public function id(): string
    {
        return 'billing-forms';
    }

    public function register(FormBuilderRegistry $registry): void
    {
        $registry->registerField('tax-id', TaxIdField::class);
        $registry->registerMediaAdapter('custom-s3', fn ($app) => new CustomMediaAdapter);
    }

    public function boot(FormBuilderRegistry $registry): void {}
}
```

Register plugins in `config('form-builder.plugins')` or at boot via `FormBuilder::plugin()` / `FormBuilder::registerPlugin()` (`FormBuilder::getPlugins()`, `FormBuilder::pluginRegistry()`). `FormBuilderRegistry` also exposes driver extension hooks including `registerSchemaDriver()`, `registerSpamDriver()`, `registerPdfDriver()`, `registerTelemetryDriver()`, `registerMediaAdapter()`, `getMediaAdapters()`, and `mediaAdapterManager()`.

### Database schema driver & two-layer `SchemaCache`

- **Database-backed schemas (`form_schema_definitions`):** Set `schema.driver => 'database'` (`FORM_BUILDER_SCHEMA_DRIVER=database`) or call `$config->schemaDriver('database')` to load versioned (`draft`, `published`, `archived`) form definitions via `DatabaseSchemaDriver` and `SchemaDefinitionHydrator` (with tenant-to-global fallback controlled by `schema.allow_global_fallback`).
- **Two-layer Octane-safe `SchemaCache`:** Enable via `cache.enabled => true` (`FORM_BUILDER_CACHE_SCHEMA=true`) or `$config->cacheable()`. Layer 1 caches only static, user-agnostic `CompiledSchemaBlueprint` objects in `SchemaCache` (keyed by form class, generation, version, locale, and driver fingerprint; throws on forbidden runtime/user keys). Layer 2 evaluates per-request authorization (`canSee`/`canEdit`), feature flags, initial values, and context tokens fresh on every request.

### Feature flags (`FeatureFlagResolverContract`)

Gate individual fields or containers with `->whenFeature('beta_notes')` or `->unlessFeature('legacy_flow')`. `FeatureFlagGate` delegates to `Eidos\Forms\Contracts\FeatureFlagResolverContract`, defaulting to `PennantFeatureFlagResolver` (uses `laravel/pennant` when installed, or falls back to `config('form-builder.features.flags')`).

### History encryption & log redaction

- **Inertia v2 history encryption (`InertiaHistoryEncryptor`):** When `security.auto_encrypt_inertia_history` is `true` (default), `SchemaSerializer` automatically invokes Inertia history encryption on eligible Inertia/HTML web page requests whenever any visible node is marked sensitive, redacted, or encrypted (never firing on JSON/API endpoints).
- **Monolog redaction (`RedactingLogProcessor` & `FormLogRedactionTap`):** Attach `FormLogRedactionTap` to Laravel logging channels (`'tap' => [FormLogRedactionTap::class]`, gated by `security.redact_logs`, Octane-safe via per-request `reset()`). `RedactingLogProcessor` scrubs registered sensitive field paths and built-in sensitive keys — including `password`, `contexttoken`, `xformcontexttoken`, `xformguesttoken`, `guesttoken`, `handofftoken`, `authorization`, `cookie`, `setcookie`, `cfturnstileresponse`, `hcaptcharesponse`, `grecaptcharesponse`, `fbhptoken`, `spamtoken`, `xformbuildersignature`, `webhooksecret`, `accesstoken`, `refreshtoken`, `idtoken`, `clientsecret`, `privatekey`, `xapikey`, `xcsrftoken`, `xxsrftoken`, and `sessionid` — failing closed on exceptions.

### Spam protection

Configure globally via `spam.default` (`FORM_BUILDER_SPAM_DRIVER`: `'null'`, `'honeypot'`, `'turnstile'`, `'hcaptcha'`, `'recaptcha'`) or per form with `$config->spamProtection(['honeypot', 'turnstile'], failureMode: 'fail_closed')` (`SpamConfig`, `SpamGuard`, `<FormSpamField>`). The built-in `honeypot` driver pairs a hidden trap input (`_fb_hp_website`) with a signed time-trap token (`_fb_hp_token`, `min_fill_seconds => 2`, `max_age_seconds => 14400`). At most one CAPTCHA driver can be combined with `honeypot` per form.

### PDF export

Enable per form via `$config->pdfExport(enabled: true, driver: 'dompdf', options: [...])` and configure `pdf.driver` (`FORM_BUILDER_PDF_DRIVER`: `'null'`, `'dompdf'`, `'browsershot'`, `'gotenberg'`). Render programmatically via `$form->toPdf($values, $options, $request)` or via `POST /_form-builder/{formKey}/pdf` (`PdfExportController`). When `pdf.driver` is left at `'null'`, `NullPdfDriver` throws `PdfDriverNotConfiguredException` and `PdfExportController` returns a client-safe HTTP `500` JSON response (`{"error": "pdf_driver_not_configured", "message": "..."}`).

### Funnel telemetry

Enable with `telemetry.driver => 'database'` (`FORM_BUILDER_TELEMETRY_DRIVER=database`) and/or `$config->telemetry(enabled: true)`. `useFormTelemetry` batches client-side interaction events (max 50/batch, allowlisted keys only) to `POST /_form-builder/{formKey}/telemetry`, stored in `form_telemetry` by `DatabaseTelemetryDriver`. Query aggregated funnel metrics (`counts`, `avgDurationMs`, `stepDropOffs`, `topValidationFailures`) via `DatabaseTelemetryDriver::summarize($formKey, $tenantId, $since)` and prune old rows with `php artisan form-builder:prune-telemetry`.

## Tier 2 Plugin Fields & Media Adapters

### Subpath exports & bundle isolation

All 10 Tier 2 fields and the interactive image cropper are published as separate Vite entrypoints in `package.json#exports`, keeping `dist/index.js` free of Tier 2 plugin code unless explicitly imported:

| Subpath Export | Key Exports |
| --- | --- |
| `@eidos/laravel-forms/plugins` | `pluginFieldComponents`, `createPluginFields()`, plus all Tier 2 field, cropper, and sanitization exports |
| `@eidos/laravel-forms/plugins/inputs` | `inputPluginComponents`, `SliderField`, `RatingField`, `ColorPickerField`, `OtpInputField`, `KeyValueField`, `RankingField` |
| `@eidos/laravel-forms/plugins/rich-text` | `RichTextField`, `sanitizeHtml`, `MASTER_ALLOWED_TAGS`, `sanitizeLinkUrl`, `sanitizeImageUrl`, `sanitizeSignatureSvg` |
| `@eidos/laravel-forms/plugins/markdown` | `MarkdownEditorField`, `renderSafeMarkdown` |
| `@eidos/laravel-forms/plugins/matrix` | `matrixPluginComponents`, `MatrixField`, `computeMatrixSummary`, `formatMatrixSummary` |
| `@eidos/laravel-forms/plugins/signature` | `SignatureField`, `sanitizeSignatureSvg` |
| `@eidos/laravel-forms/plugins/cropper` | `cropperPluginComponents`, `ImageCropModal` |

### Tier 2 fields (10)

| PHP Field (`Eidos\Forms\Fields\*`) | Component Key | Vue Component | Subpath |
| --- | --- | --- | --- |
| `Slider` | `slider` | `SliderField` | `./plugins/inputs` |
| `Rating` | `rating` | `RatingField` | `./plugins/inputs` |
| `ColorPicker` | `color` | `ColorPickerField` | `./plugins/inputs` |
| `OtpInput` | `otp` | `OtpInputField` | `./plugins/inputs` |
| `KeyValue` | `key-value` | `KeyValueField` | `./plugins/inputs` |
| `RankingField` | `ranking` | `RankingField` | `./plugins/inputs` |
| `MatrixField` | `matrix` | `MatrixField` | `./plugins/matrix` |
| `RichText` | `rich-text` | `RichTextField` | `./plugins/rich-text` |
| `MarkdownEditor` | `markdown` | `MarkdownEditorField` | `./plugins/markdown` |
| `SignatureField` | `signature` | `SignatureField` | `./plugins/signature` |

Register all Tier 2 fields and `ImageCropModal` (or pick individual subpath exports) in `createFormBuilder()`:

```ts
import { createFormBuilder } from '@eidos/laravel-forms';
import { pluginFieldComponents } from '@eidos/laravel-forms/plugins';
import { cropperPluginComponents } from '@eidos/laravel-forms/plugins/cropper';

createFormBuilder({
    components: { ...cropperPluginComponents },
    fields: { ...pluginFieldComponents },
});
```

Server-side HTML, Markdown, and SVG signature sanitization is handled by `Eidos\Forms\Support\HtmlSanitizer` (powered by PHP's required `ext-dom` and `ext-libxml` extensions) and mirrored client-side in `sanitizeHtml`, `renderSafeMarkdown`, and `sanitizeSignatureSvg`.

### Media adapters & `ImageProcessor`

- Select a media adapter via `uploads.media_adapter` (`FORM_BUILDER_MEDIA_ADAPTER`: `'default'` or `'spatie'`), or register custom `MediaLibraryAdapterContract` implementations with `FormBuilder::registerMediaAdapter($name, $callback)` (inspectable via `FormBuilder::getMediaAdapters()` and `FormBuilder::mediaAdapterManager()`).
- **`DefaultStorageMediaAdapter`** writes promoted uploads to configured Laravel disks with active-file extension blocking and transactional rollback cleanup.
- **`SpatieMediaLibraryAdapter`** attaches uploads to persisted `Spatie\MediaLibrary\HasMedia` models (requires `spatie/laravel-medialibrary`; default collection `uploads.spatie_collection`).
- **`ImageProcessor`** enforces aspect ratios (`uploads.image_aspect_tolerance => 0.02`) and, when PHP `ext-gd` is installed, performs server-side resizing, EXIF stripping, and WebP conversion.

## Collaboration, Access Control, Compliance & Funnels

- **Availability windows & quotas (`AvailabilityGuard`, `<FormClosedView>`):** Restrict submissions with `$config->availableBetween($opensAt, $closesAt)`, `$config->maxSubmissions($max, scope: 'global' | 'per_user' | 'per_tenant')`, and `$config->closedView($title, $message)`. Counters live in `form_quota_counters`; closed or quota-exhausted forms render `<FormClosedView>`.
- **Signed guest links (`FormBuilder::signedGuestUrl()`):** Opt in with `$config->allowGuestLinks()` and generate signed URLs via `FormBuilder::signedGuestUrl($formClass, $expires, context: [...], singleUse: false, routeName: null)` served by `GuestFormController` at `GET /_form-builder/guest/{formKey}/{token}`. Responses emit strict `Referrer-Policy: no-referrer` and `Cache-Control: no-store` headers; redeemed `singleUse` links return `410 Gone`; signed `guestContext` metadata round-trips in context tokens across validation, uploads, handoffs, and submission.
- **Consent audit snapshots (`ConsentSnapshotRecorder`):** Enable per form (`$config->captureConsentSnapshot()`) and/or per checkbox (`Checkbox::make('tos')->captureConsentSnapshot()->consentText('I agree to...')`). `CheckboxField` renders `consentText` visibly and binds it via `aria-describedby`. On submit, `ConsentSnapshotRecorder` appends immutable rows (server-defined wording interpolated via `AnswerPiper`, salted HMAC-SHA256 IP digest using `compliance.ip_hash_salt`, truncated user-agent) to `form_consent_snapshots`.
- **Signed draft handoffs (`DraftHandoffStore`, `DraftHandoffController`):** Enable multi-stage handoffs with `$config->handoff(enabled: true, stages: [...], allowAnonymous: false)`. Mint transfer links via `POST /_form-builder/{formKey}/drafts/{draftId}/handoff` or `FormBuilder::signedDraftHandoffUrl(...)` and claim them at `GET /_form-builder/handoff/{formKey}/{token}` (`form_draft_handoffs`, strict `Referrer-Policy: no-referrer` and `Cache-Control: no-store`).
- **Field reviews & approval locks (`ReviewCommentStore`, `ReviewLockEnforcer`, `<FieldReviewBadge>`):** Enable with `$config->reviews(enabled: true, canReview: fn ($ctx) => ..., lockApprovedOnChangesRequested: true)`. Reviewers manage `approved` / `changes_requested` / `resolved` field threads via `/_form-builder/{formKey}/reviews` (`form_review_comments`). Fields display `<FieldReviewBadge>`, and when any field is flagged `changes_requested`, `ReviewLockEnforcer` locks already-approved fields and restores server-authoritative values on submit.
- **Comparison mode (`FormMode::Comparison`, `<FormComparisonView>`):** Pass `$form->compare($originalValues, $proposedValues)` with `FormMode::Comparison` to render side-by-side field diffs in `<FormComparisonView>`.
- **Real-time Echo presence (`PresenceChannelAuthorizer`, `useFormPresence`, `<FormPresenceBanner>`):** Enable via `presence.enabled` / `$config->presence(enabled: true, softLock: true)` and register authorization with `FormBuilder::registerPresenceChannel($authorizer)`. `PresenceChannelAuthorizer` creates tenant-scoped channel names with constant-time tenant verification; `useFormPresence` subscribes via Laravel Echo and `<FormPresenceBanner>` surfaces concurrent editors and soft-lock banners.
- **Partial submission capture (`PartialSubmissionStore`, `usePartialCapture`):** Enable via `partial_capture.enabled` / `$config->partialCapture(enabled: true, ttlDays: 14, fields: [...], onStepChange: true, onBlur: false)`. `usePartialCapture` posts incremental progress to `POST /_form-builder/{formKey}/partial` (`form_partial_submissions`), strictly capped at **256 KB** (`262,144` bytes) and cleaned up by `form-builder:prune-drafts`.

## AI / MCP Bridge

Expose selected forms to AI agents through a Model Context Protocol (MCP) JSON-RPC 2.0 server (`PROTOCOL_VERSION = '2025-06-18'`) that is **strictly draft-only** — it never invokes `AbstractForm::submit()` or `AbstractForm::handle()`.

- **Opt-in configuration:** Set `FORM_BUILDER_MCP_ENABLED=true` (`mcp.enabled`, default `false`) and opt in individual forms via `$config->exposeToMcp(true, description: '...')` (`McpConfig`).
- **Endpoint & classes:** `POST /_form-builder/mcp` (`McpController`, `EnsureMcpEnabled`, `McpFormServer`, `McpToolRegistry`, `McpDraftTool`, `McpSchemaInspector`).
- **Available tools (4):**
  - `forms_list` — Lists MCP-exposed forms accessible to the authenticated principal.
  - `forms_describe` — Exports Draft 2020-12 JSON Schema and field metadata from the **effective resolved schema & version** (including database-driver schemas and feature-flag pruning, omitting sensitive and hidden fields).
  - `forms_query_options` — Searches/hydrates remote `OptionProviderContract` fields.
  - `forms_create_draft` — Validates an allowlisted payload and persists a server-side draft (never submits).
- **Auth, middleware & limits:**
  - `mcp.middleware` (default `['auth']`) is registered **outside** `form-builder.middleware` (`web`/CSRF) so stateless Bearer/Sanctum tokens work without CSRF `419` errors. Unauthenticated requests receive `401 mcp_unauthenticated`; payloads over `mcp.max_body_bytes` (`262,144` bytes) receive `413 mcp_payload_too_large`; throttled by `security.rate_limits.mcp` (`'60,1'`).
  - Per-form `$form->getEffectiveMiddleware()` is enforced on all 4 MCP operations (`forms_list`, `forms_describe`, `forms_query_options`, `forms_create_draft`).
- **Route cache operational note:** When using `php artisan route:cache`, enabling `FORM_BUILDER_MCP_ENABLED=true` requires rebuilding the route cache so `POST /_form-builder/mcp` is registered. If `FORM_BUILDER_MCP_ENABLED` is later turned off while a cached route remains, `EnsureMcpEnabled` still fails closed with `404 mcp_disabled` before auth middleware runs.
- **Static manifest export:** Run `php artisan form-builder:mcp-manifest {--output=} {--compact}` (`McpManifestCommand`) to export the MCP server tool manifest JSON.

## Wave 4F Packages, Exports & Fail-Closed Capabilities

### `@eidos/form-builder-core` & `@eidos/laravel-forms` exports

- **`@eidos/form-builder-core@0.4.0`** (`packages/form-builder-core`) is a pure ES2022, framework-free, DOM-free workspace package with **zero runtime dependencies** and 4 subpath exports (`.`, `./browser`, `./testing`, `./embed-protocol`). Bundle purity, data-file parity, and the embed loader size budget are checked by `node scripts/check-core-boundaries.mjs --require-bundles`.
- **`@eidos/laravel-forms`** publishes **28** subpath exports in `package.json#exports`, including:
  - Core & UI: `.`, `./theme.css`, `./icons/lucide`, `./admin` (`<FormSubmissionInbox>`), `./pages`, `./dev`, `./offline/sw`
  - Embeds: `./embed` (`<eidos-form>` Web Component) and `./embed/loader` (standalone zero-dependency iframe loader built to `dist/embed/loader.js` at **`2,023 / 3,072 B`** gzip)
  - Testing: `./testing`, `./testing/vitest`, `./testing/playwright`
  - Optional field/media plugins (`16` subpaths): `./plugins`, `./plugins/{inputs,rich-text,markdown,matrix,signature,cropper,phone,address,location,payment-stripe,code-editor,recurrence,resumable,media-capture,annotator}`

### Key fail-closed defaults & policy flags

Every high-risk Wave 4F surface defaults to `enabled => false` in `config/form-builder.php`:

- **Disabled by default (`enabled => false`):** `admin`, `reminders`, `documents`, `signing`, `integrations.oauth`, `integrations.offline`, `embed`, `filter_presets`, `headless`, `analytics`, `experiments`, `dev_tooling.preview_as`, `ai`, and `submissions.lookup` (plus `observability.otel.enabled`, `http_cache.options.get_transport`, and `integrations.enabled`).
- **Key policy switches:**
  - `signing.record_ip` — `'encrypted'` (default) | `'hash'` (HKDF HMAC-SHA256) | `'none'`
  - `task_list.hidden_tasks` — `'omit'` (default) | `'not_applicable'`
  - `i18n.store` — `'lang_files'` (default) | `'database'` | `'both'`
  - `ai.pii_policy.default` — `'block'` (default; encrypted/sensitive/password fields are unconditionally blocked)

### Dedicated guides

- [Headless JSON API, `@eidos/form-builder-core`, and Embeds](docs/headless-and-embed.md)
- [Submissions Inbox, Draft Reminders, Documents, E-Signing & Integrations](docs/submissions-documents-signing.md)
- [Task List, Branding, i18n, Observability, Analytics & Octane](docs/ux-branding-i18n-analytics.md)
- [Dev Tooling, PHPStan, Rector, Opt-in AI & CLI Reference (58 Commands)](docs/cli-and-devtools.md)
- [Demo Application Showcase & Headless `curl` Walkthrough](demo/README.md)

## Configuration, Routes & Artisan Commands

### Configuration (`config/form-builder.php`)

| Key | Default | Description |
| --- | --- | --- |
| `route_prefix` | `'_form-builder'` | URL prefix for all package endpoints |
| `middleware` | `['web']` | Base middleware applied to package routes |
| `forms` | `[]` | Optional list or `key => FormClass::class` map pre-registered in `FormBuilderRegistry` |
| `defaults.mode` | `'single_page'` | Default `FormMode` (`single_page`, `multi_step`, `modal`, `slide_over`, `view`, `freeform`, `filter`, `bulk_edit`, `conversational`, `comparison`, `task_list`) |
| `defaults.columns` | `12` | Default grid column count (`1`–`12`) |
| `defaults.gap` | `4` | Default grid gap scale |
| `defaults.density` | `'comfortable'` | Default `Density` (`compact`, `comfortable`, `spacious`) |
| `defaults.theme` | `'default'` | Default `ThemePreset` (`default`, `minimal`, `bordered`) |
| `defaults.label_position` | `'top'` | Default `LabelPosition` (`top`, `left`, `hidden`) |
| `defaults.clear_when_hidden` | `'on_submit'` | Default `ClearWhenHidden` (`on_hidden`, `on_hidden_container`, `on_submit`, `never`) |
| `defaults.timezone` | `null` | Default display timezone (`null` falls back to `app.timezone`, then `'UTC'`) |
| `defaults.wizard_navigation` | `'linear'` | Default `WizardNavigation` (`linear`, `free`) |
| `defaults.error_display.strategy` | `'first'` | `ErrorDisplayStrategy` (`first`, `all`) |
| `defaults.error_display.placement` | `'inline'` | `ErrorPlacement` (`inline`, `tooltip`, `summary_only`) |
| `validation.mode` | `'on_submit'` | Default `ValidationMode` (`on_submit`, `on_blur`, `per_field`, `blur_then_live`, `per_step`) |
| `validation.use_precognition` | `true` | Enable Laravel Precognition requests |
| `validation.debounce_ms` | `350` | Debounce window for live Precognition validation |
| `validation.bail_by_default` | `false` | Prepend `bail` to field validation rules |
| `validation.soft_mode` | `'informational'` | Default `SoftValidationMode` (`informational`, `require_acknowledgement`) |
| `validation.precognition_feedback_max_bytes` | `4096` | Hard cap (`<= 4096`) in bytes on encoded `X-Form-Precognition-Feedback` header |
| `drafts.enabled` | `false` | Enable explicit drafts globally |
| `drafts.driver` | `env('FORM_BUILDER_DRAFT_DRIVER', 'database')` | Built-in drivers: `database`, `cache`, `session`, `null` |
| `drafts.ttl_days` | `30` | Default draft expiration in days |
| `drafts.table` | `'form_drafts'` | Database table name for `DatabaseDraftDriver` |
| `drafts.handoff_table` | `'form_draft_handoffs'` | Database table name for `DraftHandoffStore` |
| `drafts.handoff_ttl_hours` | `72` | Default signed draft handoff link lifetime in hours |
| `drafts.purge_on_submit` | `true` | Delete matching draft(s) after a successful submission |
| `autosave.enabled` | `false` | Enable autosave globally |
| `autosave.driver` | `env('FORM_BUILDER_AUTOSAVE_DRIVER', 'local_storage')` | Built-in drivers: `local_storage`, `session_storage`, `indexed_db`, `database`, `cache`, `null` |
| `autosave.debounce_ms` | `1500` | Debounce window before saving changes |
| `autosave.ttl_hours` | `72` | Autosave entry TTL in hours |
| `autosave.table` | `'form_autosaves'` | Database table name for `DatabaseAutosaveDriver` |
| `autosave.purge_on_submit` | `true` | Delete server autosave record after a successful submission |
| `autosave.offline_queue` | `false` | Buffer failed/offline autosaves and replay on reconnect |
| `autosave.cross_tab_sync` | `false` | Broadcast autosave state changes across same-origin tabs via `BroadcastChannel` |
| `uploads.temp_disk` | `env('FORM_BUILDER_TEMP_DISK', 'local')` | Filesystem disk for temporary uploads and `.meta.json` sidecars |
| `uploads.temp_directory` | `'form-builder/tmp'` | Directory on `temp_disk` for temporary uploads |
| `uploads.max_size_kb` | `10240` | Default upload limit in KB; enforced server-side and serialized as `props.maxFileSize` whenever a `FileUpload`/`ImageUpload` omits `->maxFileSize()` |
| `uploads.prune_after_hours` | `24` | Default retention age used by `form-builder:prune-uploads` |
| `uploads.preview_ttl_minutes` | `30` | Signed URL TTL for temporary upload previews |
| `uploads.media_adapter` | `env('FORM_BUILDER_MEDIA_ADAPTER', 'default')` | Built-in media adapters: `default` (`DefaultStorageMediaAdapter`), `spatie` (`SpatieMediaLibraryAdapter`) |
| `uploads.image_aspect_tolerance` | `0.02` | Tolerance used by `ImageProcessor` when validating image aspect ratios |
| `uploads.spatie_collection` | `'default'` | Default Spatie Media Library collection name |
| `security.context_ttl_minutes` | `240` | Context token lifetime in minutes |
| `security.idempotency` | `true` | Enable idempotent submission replay (requires a cache store supporting `LockProvider`) |
| `security.idempotency_ttl_seconds` | `86400` | Replay cache TTL in seconds |
| `security.idempotency_lock_seconds` | `30` | Atomic lock lease duration while a submission runs |
| `security.idempotency_wait_seconds` | `5` | Seconds a duplicate in-flight submission waits for the lock before returning `409` |
| `security.auto_encrypt_inertia_history` | `true` | Automatically invoke Inertia v2 history encryption when visible sensitive/redacted/encrypted nodes render |
| `security.redact_logs` | `true` | Enable `RedactingLogProcessor` via `FormLogRedactionTap` |
| `security.encrypt_eloquent_attributes` | `false` | Opt in to encrypting `->encrypted()` field values persisted on Eloquent models |
| `security.rate_limits` | `options: '120,1'`, `validate: '60,1'`, `autosave: '60,1'`, `drafts: '60,1'`, `uploads: '30,1'`, `templates: '60,1'`, `revisions: '60,1'`, `pdf: '15,1'`, `telemetry: '120,1'`, `guest: '30,1'`, `reviews: '60,1'`, `mcp: '60,1'` | Per-bucket `maxAttempts,decayMinutes` strings keyed by `tenant\|actor\|formKey` (or `actor\|formKey` in single-tenant mode) |
| `tenancy.resolver` | `NullTenantResolver::class` | Class-string implementing `TenantResolverContract` (or `null` for single-tenant mode; overridden by `FormBuilder::resolveTenantUsing()`) |
| `tenancy.strict` | `false` | Reject requests with `403 invalid_tenant_context` when a configured resolver returns `null` |
| `tenancy.allow_stateless_signed_previews` | `false` | Opt in to resolving signed temp upload preview URLs via `?ts=` when no request tenant is present |
| `shortcuts.enabled` | `true` | Enable form-scoped keyboard shortcuts globally |
| `shortcuts.submit` | `'Mod+Enter'` | Default submit / wizard next-step shortcut (`false` clears) |
| `shortcuts.save_draft` | `'Mod+S'` | Default save-draft shortcut (`false` clears; prevents browser default only when `drafts.enabled` is `true`) |
| `shortcuts.escape` | `'auto'` | Escape key policy: `'auto'` (delegate to Reka UI), `'cancel'` (trigger cancel action), or `false` |
| `chains.store` | `null` | Cache store name for `FormChain` state (`null` uses app default cache store) |
| `chains.ttl_minutes` | `120` | Default `FormChain` state TTL in minutes |
| `revisions.enabled` | `false` | Record form submission revisions globally |
| `revisions.table` | `'form_revisions'` | Database table for `RevisionStore` |
| `revisions.max_per_subject` | `100` | Maximum revisions retained per subject |
| `templates.enabled` | `false` | Enable reusable form templates globally |
| `templates.table` | `'form_templates'` | Database table for `TemplateStore` |
| `templates.allow_shared` | `false` | Allow tenant-wide shared templates |
| `templates.max_per_owner` | `50` | Maximum templates retained per owner |
| `deferred_submissions.table` | `'form_deferred_submissions'` | Database table for queued/deferred submissions |
| `deferred_submissions.queue_connection` | `env('FORM_BUILDER_QUEUE_CONNECTION')` | Queue connection for `ProcessDeferredSubmissionJob` |
| `deferred_submissions.queue` | `env('FORM_BUILDER_QUEUE')` | Queue name for `ProcessDeferredSubmissionJob` |
| `deferred_submissions.max_attempts` | `3` | Default max job attempts |
| `deferred_submissions.backoff` | `[10, 60, 300]` | Retry backoff schedule in seconds |
| `deferred_submissions.job_timeout_seconds` | `120` | Job timeout in seconds |
| `destinations.default` | `'eloquent'` | Default `DestinationManager` driver (`eloquent`, `webhook`, `mail`) |
| `destinations.webhook.*` | `signature_header: 'X-Form-Builder-Signature'`, `timestamp_tolerance_seconds: 300`, `timeout_seconds: 10`, `connect_timeout_seconds: 5`, `retries: 2`, `retry_delay_ms: 250`, `max_payload_bytes: 1_048_576`, `allow_http: false`, `allow_private_networks: false`, `allowed_ports: [443]`, `allowed_hosts: []`, `blocked_cidrs: []` | SSRF, signing, timeout, and retry defaults for `WebhookDestinationDriver` |
| `destinations.mail.mailer` | `null` | Laravel mailer name for `MailDestinationDriver` (`null` uses default mailer) |
| `dev.inspector_enabled` | `(bool) env('FORM_BUILDER_INSPECTOR_ENABLED', false)` | Enable `<FormDebugInspector>` metadata and `/{formKey}/dev/fake-data` in allowed non-production environments |
| `dev.playground_enabled` | `(bool) env('FORM_BUILDER_PLAYGROUND_ENABLED', false)` | Register `GET /_form-builder/playground` in allowed non-production environments |
| `dev.environments` | `['local', 'testing']` | Allowed non-production environments (`production` and `prod` are always rejected) |
| `dev.playground_inertia_component` | `null` | Optional Inertia page component name for browser visits to `/_form-builder/playground` |
| `plugins` | `[]` | List of `FormPluginContract` instances or class-strings registered and booted by `PluginRegistry` |
| `schema.driver` | `env('FORM_BUILDER_SCHEMA_DRIVER', 'php')` | Schema source driver: `'php'` or `'database'` |
| `schema.table` | `'form_schema_definitions'` | Database table for `DatabaseSchemaDriver` |
| `schema.allow_global_fallback` | `true` | Fall back to global (`tenant_id = null`) DB schema definitions when no tenant-specific definition exists |
| `cache.enabled` | `(bool) env('FORM_BUILDER_CACHE_SCHEMA', false)` | Enable Layer 1 static `CompiledSchemaBlueprint` caching in `SchemaCache` |
| `cache.store` | `env('FORM_BUILDER_CACHE_STORE')` | Cache store name for `SchemaCache` (`null` uses app default) |
| `cache.ttl` | `3600` | `SchemaCache` entry TTL in seconds |
| `cache.prefix` | `'fb:schema:'` | Key prefix for `SchemaCache` |
| `features.resolver` | `PennantFeatureFlagResolver::class` | `FeatureFlagResolverContract` implementation |
| `features.flags` | `[]` | Fallback static `feature => bool` map used when `laravel/pennant` is not installed |
| `spam.default` | `env('FORM_BUILDER_SPAM_DRIVER', 'null')` | Default spam driver: `null`, `honeypot`, `turnstile`, `hcaptcha`, `recaptcha` |
| `spam.failure_mode` | `'fail_closed'` | Behavior on upstream CAPTCHA errors (`fail_closed`, `fail_open`) |
| `spam.timeout_seconds` / `connect_timeout_seconds` | `5` / `3` | HTTP timeouts for external CAPTCHA verification |
| `spam.honeypot.*` | `field_name: '_fb_hp_website'`, `token_field: '_fb_hp_token'`, `min_fill_seconds: 2`, `max_age_seconds: 14400` | Honeypot field and signed time-trap settings |
| `spam.{turnstile,hcaptcha,recaptcha}.*` | `FORM_BUILDER_{TURNSTILE,HCAPTCHA,RECAPTCHA}_{SITE,SECRET}_KEY` | Provider keys, verification endpoints, and `recaptcha.{min_score: 0.5, version: 'v3'}` |
| `pdf.driver` | `env('FORM_BUILDER_PDF_DRIVER', 'null')` | PDF driver: `null`, `dompdf`, `browsershot`, `gotenberg` |
| `pdf.paper` / `orientation` / `timeout_seconds` / `max_pdf_bytes` | `'a4'` / `'portrait'` / `30` / `20_971_520` | Default PDF layout, timeout, and size cap (20 MB) |
| `pdf.{dompdf,browsershot,gotenberg}.*` | `dompdf.enable_remote: false`, `browsershot.*` (`FORM_BUILDER_{NODE_BINARY,NPM_BINARY,CHROME_PATH}`, `no_sandbox: false`), `gotenberg.*` (`FORM_BUILDER_GOTENBERG_URL`, SSRF guard defaults) | Per-driver PDF rendering and SSRF settings |
| `telemetry.driver` | `env('FORM_BUILDER_TELEMETRY_DRIVER', 'null')` | Telemetry driver: `null` or `database` |
| `telemetry.table` / `retention_days` | `'form_telemetry'` / `90` | Telemetry table and retention window for `form-builder:prune-telemetry` |
| `availability.table` | `'form_quota_counters'` | Database table for `AvailabilityGuard` submission counters |
| `compliance.consent_table` / `ip_hash_salt` | `'form_consent_snapshots'` / `env('FORM_BUILDER_CONSENT_SALT')` | Append-only consent snapshot table and IP HMAC salt |
| `guest.inertia_component` / `single_use_store` | `null` / `null` | Optional Inertia page component and cache store for single-use guest link redemption |
| `reviews.table` / `lock_approved_on_changes_requested` | `'form_review_comments'` / `true` | Review comment table and automatic lock policy for approved fields |
| `presence.enabled` / `channel_prefix` | `false` / `'form-builder.presence'` | Global Echo presence toggle and channel prefix |
| `partial_capture.enabled` / `table` / `ttl_days` | `false` / `'form_partial_submissions'` / `14` | Partial submission capture defaults |
| `mcp.enabled` | `(bool) env('FORM_BUILDER_MCP_ENABLED', false)` | Register and enable `POST /_form-builder/mcp` |
| `mcp.middleware` | `['auth']` | Middleware applied to MCP (decoupled from `form-builder.middleware` / `web`) |
| `mcp.max_body_bytes` | `262_144` | Max JSON-RPC request body size in bytes (256 KB) |
| `mcp.server_name` / `server_version` | `'eidos-laravel-forms'` / `'0.3.0'` | Server identity returned in MCP `initialize` and `form-builder:mcp-manifest` |
| `admin.enabled` / `prefix` | `(bool) env('FORM_BUILDER_ADMIN_ENABLED', false)` / `'form-builder/admin'` | Opt-in admin inbox, privacy, integrations, documents/signing, and analytics routes |
| `submissions.lookup.enabled` / `min_response_ms` | `false` / `400` | Opt-in anti-oracle submission lookup (`202` with constant-time padding) |
| `reminders.enabled` / `quiet_hours` | `(bool) env('FORM_BUILDER_REMINDERS_ENABLED', false)` / `null` | Opt-in database draft reminders with DST-aware quiet hours |
| `documents.enabled` / `default_driver` | `(bool) env('FORM_BUILDER_DOCUMENTS_ENABLED', false)` / `'null'` | Opt-in DOCX (`DocxDriver`) / AcroForm document generation |
| `signing.enabled` / `record_ip` | `(bool) env('FORM_BUILDER_SIGNING_ENABLED', false)` / `'encrypted'` | Opt-in e-signing envelopes; `record_ip` accepts `'encrypted' \| 'hash' \| 'none'` |
| `integrations.oauth.enabled` / `integrations.offline.enabled` | `false` / `false` | Opt-in OAuth S256 PKCE connect (`FORM_BUILDER_OAUTH_ENABLED`) and offline replay queue (`FORM_BUILDER_OFFLINE_ENABLED`) |
| `task_list.hidden_tasks` | `'omit'` | Hidden task handling in `FormMode::TaskList`: `'omit' \| 'not_applicable'` |
| `embed.enabled` / `allowed_origins` / `bundle_url` | `(bool) env('FORM_BUILDER_EMBED_ENABLED', false)` / `[]` / `env('FORM_BUILDER_EMBED_BUNDLE_URL')` | Opt-in iframe & `<eidos-form>` embed endpoints (`frame-ancestors` exact origin allowlist) |
| `branding.enabled` / `contrast.enforcement` | `true` / `'auto_fix'` | Runtime `FormBranding` OKLCH tokens with WCAG 4.5:1 text / 3.0:1 non-text enforcement (`'auto_fix' \| 'reject'`) |
| `i18n.store` / `rtl_locales` | `env('FORM_BUILDER_I18N_STORE', 'lang_files')` / `['ar', 'fa', 'he', 'ur']` | Translation store (`'lang_files' \| 'database' \| 'both'`) and RTL locales |
| `filter_presets.enabled` | `(bool) env('FORM_BUILDER_FILTER_PRESETS_ENABLED', false)` | Opt-in saved/shared filter presets (`form_filter_presets`) |
| `headless.enabled` / `prefix` / `guard` | `(bool) env('FORM_BUILDER_HEADLESS_ENABLED', false)` / `'api/_form-builder/v1'` / `'sanctum'` | Opt-in stateless headless JSON API (`X-Form-Context`) |
| `http_cache.options.get_transport` | `(bool) env('FORM_BUILDER_OPTIONS_GET_TRANSPORT', false)` | Opt-in cacheable `GET` public options with `ETag` / `304` and `Vary` |
| `octane.freeze_registries` | `(bool) env('FORM_BUILDER_FREEZE_REGISTRIES', true)` | Freeze `PluginRegistry`, `FormBuilderRegistry`, and `HeadlessFormRegistry` after boot outside `testing` |
| `observability.otel.enabled` | `(bool) env('FORM_BUILDER_OTEL_ENABLED', false)` | Opt-in `OpenTelemetryTracer` spans with sanitized exception events |
| `analytics.enabled` / `min_cohort_size` | `(bool) env('FORM_BUILDER_ANALYTICS_ENABLED', false)` / `10` | Opt-in daily field/funnel analytics with cohort privacy suppression |
| `experiments.enabled` / `alpha` / `srm_alpha` | `(bool) env('FORM_BUILDER_EXPERIMENTS_ENABLED', false)` / `0.05` / `0.001` | Opt-in A/B experiment reporting (Wilson CI, SRM, Bonferroni) |
| `dev_tooling.preview_as.enabled` | `(bool) env('FORM_BUILDER_PREVIEW_AS_ENABLED', false)` | Opt-in Preview-as-Subject endpoints (always hard-404 in `production`/`prod`) |
| `ai.enabled` / `driver` / `pii_policy.default` | `(bool) env('FORM_BUILDER_AI_ENABLED', false)` / `'null'` / `'block'` | Strictly opt-in AI classification, extraction, and blueprint scaffolding |

Transactional rollback cleanup for promoted uploads is always active in `FormTransactionManager` — there is no `uploads.transactional_cleanup` toggle. If a database transaction rolls back after promoting temporary files, every tracked target file is deleted automatically; if it commits, the temporary file and sidecar are deleted in `afterCommit()`.

### Package Routes (`routes/form-builder.php`)

Core web routes share `form-builder.route_prefix` (`_form-builder`), `form-builder.` route names, and `form-builder.middleware` (`['web']`). Conditional route groups mount outside `web`/CSRF when opted in: `form-builder.mcp` (`mcp.enabled`, `mcp.middleware`), `form-builder.embed.*` (`embed.enabled`, stateless), `form-builder.headless.*` (`headless.enabled`, `api/_form-builder/v1`, `headless.middleware`), and `form-builder.admin.*` (`admin.enabled`, `form-builder/admin`, `admin.middleware`). See [Headless JSON API & Embeds](docs/headless-and-embed.md) and [Submissions, Documents & Signing](docs/submissions-documents-signing.md) for the Wave 4F route maps.

| Method | URI | Route Name | Auth / Rate Limit | Purpose |
| --- | --- | --- | --- | --- |
| `POST` | `/_form-builder/mcp` | `form-builder.mcp` | `EnsureMcpEnabled`, `mcp.middleware`, `mcp` (registered only when `mcp.enabled === true`) | Draft-only MCP JSON-RPC 2.0 endpoint (`2025-06-18`) |
| `GET` | `/_form-builder/guest/{formKey}/{token}` | `form-builder.guest.show` | `signed`, `guest` | Render a signed guest form link (`410` once single-use redeemed) |
| `GET` | `/_form-builder/handoff/{formKey}/{token}` | `form-builder.handoff.show` | `signed`, `drafts` | Claim a signed draft handoff link |
| `GET` | `/_form-builder/{formKey}/schema` | `form-builder.schema` | `VerifyFormContextToken:schema_load`, `RunFormMiddleware`, `options` | Lazy-load a modal or slide-over schema |
| `POST` | `/_form-builder/{formKey}/validate` | `form-builder.validate` | `VerifyFormContextToken`, `RunFormMiddleware`, `validate` | Laravel Precognition validation |
| `POST` | `/_form-builder/{formKey}/fields/{field}/options` | `form-builder.options` | `VerifyFormContextToken`, `RunFormMiddleware`, `options` | Remote option search and selection hydration |
| `POST` | `/_form-builder/{formKey}/fields/{field}/lookup` | `form-builder.lookup` | `VerifyFormContextToken`, `RunFormMiddleware`, `options` | Field lookup provider execution (`mapsTo` auto-fill) |
| `GET` | `/_form-builder/{formKey}/drafts` | `form-builder.drafts.index` | `VerifyFormContextToken`, `RunFormMiddleware`, `drafts` | List drafts for current form/owner/subject |
| `POST` | `/_form-builder/{formKey}/drafts` | `form-builder.drafts.store` | `VerifyFormContextToken`, `RunFormMiddleware`, `drafts` | Create or update a draft |
| `GET` | `/_form-builder/{formKey}/drafts/{draftId}` | `form-builder.drafts.show` | `VerifyFormContextToken`, `RunFormMiddleware`, `drafts` | Load and hydrate a draft |
| `DELETE` | `/_form-builder/{formKey}/drafts/{draftId}` | `form-builder.drafts.destroy` | `VerifyFormContextToken`, `RunFormMiddleware`, `drafts` | Delete a draft |
| `POST` | `/_form-builder/{formKey}/drafts/{draftId}/handoff` | `form-builder.drafts.handoff` | `VerifyFormContextToken`, `RunFormMiddleware`, `drafts` | Create a signed multi-stage draft handoff link |
| `GET` | `/_form-builder/{formKey}/reviews` | `form-builder.reviews.index` | `VerifyFormContextToken`, `RunFormMiddleware`, `reviews` | List field-level review comments and derived locks |
| `POST` | `/_form-builder/{formKey}/reviews` | `form-builder.reviews.store` | `VerifyFormContextToken`, `RunFormMiddleware`, `reviews` | Create a review comment / decision (`approved`, `changes_requested`, `resolved`) |
| `PATCH` | `/_form-builder/{formKey}/reviews/{commentId}` | `form-builder.reviews.update` | `VerifyFormContextToken`, `RunFormMiddleware`, `reviews` | Update or resolve a review comment |
| `POST` | `/_form-builder/{formKey}/partial` | `form-builder.partial.store` | `VerifyFormContextToken`, `RunFormMiddleware`, `autosave` | Store a partial submission snapshot (max 256 KB) |
| `POST` | `/_form-builder/{formKey}/autosave` | `form-builder.autosave.store` | `VerifyFormContextToken`, `RunFormMiddleware`, `autosave` | Persist a server-side autosave snapshot |
| `DELETE` | `/_form-builder/{formKey}/autosave` | `form-builder.autosave.destroy` | `VerifyFormContextToken`, `RunFormMiddleware`, `autosave` | Clear a server-side autosave snapshot |
| `POST` | `/_form-builder/{formKey}/uploads/temp` | `form-builder.uploads.store` | `VerifyFormContextToken`, `RunFormMiddleware`, `uploads` | Store a temporary file upload |
| `GET` | `/_form-builder/{formKey}/uploads/temp/{token}/preview` | `form-builder.uploads.preview` | `signed`, `options` | Serve a temporary upload via signed URL |
| `DELETE` | `/_form-builder/{formKey}/uploads/temp/{token}` | `form-builder.uploads.destroy` | `VerifyFormContextToken`, `RunFormMiddleware`, `uploads` | Delete a temporary upload |
| `GET` | `/_form-builder/{formKey}/templates` | `form-builder.templates.index` | `VerifyFormContextToken`, `RunFormMiddleware`, `templates` | List saved templates for the current form/owner |
| `POST` | `/_form-builder/{formKey}/templates` | `form-builder.templates.store` | `VerifyFormContextToken`, `RunFormMiddleware`, `templates` | Save a reusable template |
| `GET` | `/_form-builder/{formKey}/templates/{templateId}` | `form-builder.templates.show` | `VerifyFormContextToken`, `RunFormMiddleware`, `templates` | Load and hydrate a saved template |
| `DELETE` | `/_form-builder/{formKey}/templates/{templateId}` | `form-builder.templates.destroy` | `VerifyFormContextToken`, `RunFormMiddleware`, `templates` | Delete a saved template |
| `GET` | `/_form-builder/{formKey}/revisions` | `form-builder.revisions.index` | `VerifyFormContextToken`, `RunFormMiddleware`, `revisions` | List submission revisions for the current subject |
| `GET` | `/_form-builder/{formKey}/revisions/{revisionId}` | `form-builder.revisions.show` | `VerifyFormContextToken`, `RunFormMiddleware`, `revisions` | Fetch a single revision snapshot and change diff |
| `GET` | `/_form-builder/{formKey}/submissions/{submissionId}/status` | `form-builder.submissions.status` | `VerifyFormContextToken`, `RunFormMiddleware`, `options` | Poll queued or deferred submission status |
| `POST` | `/_form-builder/{formKey}/pdf` | `form-builder.pdf` | `VerifyFormContextToken`, `RunFormMiddleware`, `pdf` | Render and download a form PDF |
| `POST` | `/_form-builder/{formKey}/telemetry` | `form-builder.telemetry` | `VerifyFormContextToken`, `RunFormMiddleware`, `telemetry` | Record single or batched (max 50) funnel telemetry events |
| `GET` | `/_form-builder/playground` | `form-builder.playground` | Registered only when `DevToolsGate::isPlaygroundEnabled()` | Dev field & form playground |
| `POST` | `/_form-builder/{formKey}/dev/fake-data` | `form-builder.dev.fake-data` | `VerifyFormContextToken`, `RunFormMiddleware`, `options` (registered only when `DevToolsGate::isInspectorEnabled()`) | Generate deterministic fake data for dev inspector autofill |

### Artisan Commands

`FormBuilderServiceProvider` registers **58** Artisan commands (`56` in all environments + `2` `local`/`testing` parity commands: `form-builder:engine-eval` and `form-builder:engine-registry`). Highlights:

- **`php artisan make:form {name} {--steps} {--modal} {--model=} {--dto=} {--prompt=} {--from-blueprint=} {--blueprint-out=} {--accept-ai-output} {--allow-regex} {--force}`** — Generates a form class under `app/Forms/`. `--steps` uses the multi-step wizard stub, `--modal` uses the modal stub, `--model=` adds a bound model comment, `--dto=` wires `->dto(...)`, and `--prompt=` / `--from-blueprint=` scaffold validated blueprints through `FormBlueprintValidator` and `PhpLiteral`.
- **`php artisan make:form-field {name} {--vue} {--options} {--force}`** — Generates a custom field under `app/Forms/Fields/`. `--options` extends `AbstractOptionField` instead of `AbstractField`; `--vue` also scaffolds `resources/js/components/forms/{Name}.vue`.
- **`php artisan make:option-provider {name} {--model=} {--force}`** — Generates a remote option provider under `app/Forms/OptionProviders/`.
- **`php artisan form-builder:check {--form=*} {--all} {--octane} {--i18n} {--json} {--strict}`** — Statically lints registered forms without database or HTTP calls, with `--octane` static-property safety checks and `--i18n` translation coverage checks.
- **`php artisan form-builder:types {--form=*} {--all} {--output=resources/js/types/forms.d.ts} {--stdout} {--exclude-sensitive} {--check}`** — Generates or verifies deterministic TypeScript payload and Inertia prop interfaces.
- **`php artisan form-builder:export-schema {form?} {--all} {--format=json-schema} {--output=} {--include-sensitive} {--exclude-sensitive} {--compact}`** — Exports Draft 2020-12 JSON Schema or OpenAPI 3.1.0 (`--include-sensitive` and `--exclude-sensitive` are mutually exclusive).
- **`php artisan form-builder:publish-component {component?} {--list} {--path=components/forms} {--force}`** — Ejects any of **52** allowlisted self-contained built-in Vue components into `resources/js/{path}` with imports rewritten to `@eidos/laravel-forms`.
- **Wave 4F snapshots, diffs, docs, signing, reminders, i18n, analytics & upgrades:** `form-builder:snapshot` (with `--manifest` for PHPStan), `form-builder:diff`, `form-builder:docs`, `form-builder:fixture`, `form-builder:cache`, `form-builder:upgrade`, `form-builder:verify-envelope`, `form-builder:process-signing`, `form-builder:document-fields`, `form-builder:send-draft-reminders`, `form-builder:check-sla`, `form-builder:translations:{export,import,status}`, `form-builder:aggregate-analytics`, `form-builder:experiment-report`, `form-builder:prune-exports`, and `form-builder:prune-ai-runs`.
- **Maintenance & MCP:** `form-builder:prune-uploads`, `form-builder:prune-drafts`, `form-builder:prune-telemetry`, and `form-builder:mcp-manifest`.

See the complete 58-command reference in [docs/cli-and-devtools.md](docs/cli-and-devtools.md#artisan-commands-reference-58).

## Security & Operational Notes

- **Context token headers (`X-Form-Context-Token` vs `X-Form-Context`):** On standard `/_form-builder/*` routes, `VerifyFormContextToken` accepts `X-Form-Context-Token` only via HTTP header on `GET` and `HEAD` endpoints (query params `?token=` / `?contextToken=` are rejected with `403 invalid_context_token`; mutating routes also accept `contextToken` / `_contextToken` in the request body). On stateless headless `/api/_form-builder/v1/*` routes, `HeadlessRequestGuard` and `VerifyHeadlessRequest` use **`X-Form-Context`** as the canonical header (accepting `X-Form-Context-Token` as a legacy fallback), and stateless `guest_headless:` tokens are rejected if replayed against standard web routes.
- **Octane safety:** Request-scoped state (`FormBuilderContext`, `SchemaCache`, `RedactingLogProcessor`, `AiAccessGate`, driver managers) uses `$app->scoped(...)`, registries freeze after boot outside `testing` (`octane.freeze_registries => true`), and `FormBuilder::enableAiUsing($closure)` persists on the singleton `FormBuilderRegistry` across worker resets. Run `php artisan form-builder:check --octane` and `php scripts/octane-smoke.php` to verify worker safety.
- **Dependency security & boundary gates:** `league/commonmark` is locked at `2.11.1` with zero advisories across `composer audit` and `pnpm audit`. CI enforces core package purity and the embed loader gzip ceiling (`2,023 / 3,072 B`) with `node scripts/check-core-boundaries.mjs --require-bundles`.
- **Signed guest & handoff link headers:** `GuestFormController` and `DraftHandoffController` always emit `Referrer-Policy: no-referrer` and `Cache-Control: no-store` so signed tokens do not leak via `Referer` headers or browser caches.
- **Upload XSS and active-file hardening:** `TempUploadStore::BLOCKED_EXTENSIONS` and `DefaultStorageMediaAdapter::BLOCKED_EXTENSIONS` reject `.svg`, `.svgz`, `.xml`, `.html`/`.htm`/`.xhtml`/`.shtml`, `.js`/`.mjs`/`.cjs`, PHP extensions, shell/script/binary extensions, and `.htaccess`/`.htpasswd`/`.user.ini`. Signed preview responses only serve raster images (`image/jpeg`, `image/png`, `image/gif`, `image/webp`, `image/avif`) with `Content-Disposition: inline`; all other types are forced to `attachment` with `Content-Security-Policy: sandbox`, `X-Content-Type-Options: nosniff`, and `Referrer-Policy: no-referrer`.
- **Scope-bound field encryption (`FieldEncryption`):** Fields marked `->encrypted()` are stored inside draft and autosave payloads as `{"__fb_enc": "..."}` ciphertexts containing a `__fb_ctx` / `__fb_val` envelope bound to `FieldEncryption::scopeContext($key->scopeHash())`. Ciphertexts cannot be replayed across users, forms, or records. If you have pre-existing un-enveloped rows from earlier local development, encrypted fields in those rows will decrypt to `null` until re-saved or cleared.
- **Optimistic locking (`OptimisticLockGuard`):** `OptimisticLockGuard::computeHash()` hashes the lock timestamp column (`updated_at` by default) together with the model's `version` attribute. On a newly created Eloquent model whose `version` column comes from a SQL default (e.g. `DEFAULT 1`), `version` is `null` in PHP memory until loaded. Either call `->refresh()` after `Model::create(...)` or declare `protected $attributes = ['version' => 1];` on the model so the initial token hash matches the database row.
- **Guest `ownerKey` derivation:** Authenticated users are scoped as `user:{authId}`. Guests are scoped as `guest:{hmac}` using `hash_hmac('sha256', $sessionId, config('app.key'))`. Raw session IDs are never embedded in context tokens or persisted to `form_drafts` / `form_autosaves`. Guest forms require an active session and a non-empty `app.key`.
- **Browser autosave storage (`local_storage` / `session_storage` / `indexed_db`):** Client-side autosave writes non-excluded values **unencrypted** to browser storage — `fb:autosave:{formId}` (or `fb:autosave:{storageScope}:{formId}` when tenant-scoped) for `local_storage`/`session_storage`, and `fb:idb:{storageScope|'default'}:{formId}:{subjectKey|'new'}` inside the `eidos_form_builder_autosave` IndexedDB store for `indexed_db`. `PasswordInput` (which sets `excludeFromAutosave(true)` automatically) and any field marked `->excludeFromAutosave()` are stripped before saving, including fields nested inside prefixed `Group`s within repeaters (`items.*.creds.secret`). Explicit drafts (`POST /_form-builder/{formKey}/drafts`) likewise strip `PasswordInput` and `excludeFromDrafts()` fields both client-side before sending and server-side in `DraftController::store()`. Use the `database` autosave driver with `->encrypted()` when autosaving sensitive data.
- **Browser storage error handling (`storageAutosaveDriver`):** Corrupt JSON or malformed stored entries are automatically removed on `load()`, and `QuotaExceededError` (or `NS_ERROR_DOM_QUOTA_REACHED`) pauses further storage writes until `clear()` runs while `useAutosave` transitions `status` to `'error'`.
- **Webhook & Gotenberg SSRF hardening (`WebhookUrlGuard`):** `WebhookDestinationDriver` (and `GotenbergPdfDriver`) enforces HTTPS (`allow_http: false`), allowlisted ports (`[443]` for webhooks, `[443, 3000]` for Gotenberg), and blocks loopback/private/link-local/metadata networks (`allow_private_networks: false`) by default. Install PHP `ext-curl` so outgoing requests pin resolved DNS IPs (`CURLOPT_RESOLVE`) with proxies disabled (`CURLOPT_PROXY`) to prevent DNS rebinding, and `ext-intl` for IDN/punycode normalization.
- **DevTools & MCP production guards (`DevToolsGate`, `EnsureMcpEnabled`):** Dev inspector, playground, and MCP flags all default to `false`, routes are omitted when inactive, and `'production'` / `'prod'` environments are hard-banned for dev tools regardless of `form-builder.dev.environments`. When using `php artisan route:cache`, toggling `FORM_BUILDER_MCP_ENABLED=true` requires rebuilding the route cache (while turning it off after caching still returns `404 mcp_disabled` before auth via `EnsureMcpEnabled`).

## Testing & Development

Run the full verification suite from the repository root:

```bash
# Backend (Pest, Larastan level 8, Pint, Octane smoke)
vendor/bin/pest
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/pint --test
php scripts/octane-smoke.php

# Frontend (vue-tsc, core typecheck, Vitest, library build, boundary & size check)
pnpm exec vue-tsc --noEmit
pnpm exec tsc -p packages/form-builder-core/tsconfig.json --noEmit
pnpm exec tsc -p packages/form-builder-core/tsconfig.browser.json --noEmit
pnpm run build
node scripts/check-core-boundaries.mjs --require-bundles
pnpm run test

# End-to-end (Playwright against demo/ with isolated SQLite DB)
pnpm --dir demo run build
pnpm run test:e2e
pnpm run test:e2e:ui
```

### Testing forms with `TestableForm`

Every `AbstractForm` exposes `::test()` (or call `FormBuilder::test(MyForm::class)`):

```php
use App\Forms\OnboardingWizardForm;
use App\Models\User;

it('validates steps, checks visibility, and submits cleanly', function (): void {
    $user = User::factory()->create();

    OnboardingWizardForm::test()
        ->actingAs($user)
        ->forTenant('tenant-acme')
        ->fill(['account_type' => 'personal'])
        ->assertFieldVisible('email')
        ->assertFieldHidden('company_name')
        ->fill(['account_type' => 'business', 'email' => 'not-an-email'])
        ->assertFieldVisible('company_name')
        ->validateStep('account')
        ->assertHasErrors(['email'])
        ->fill([
            'email' => 'founder@acme.test',
            'company_name' => 'Acme Inc',
        ])
        ->validateStep('account')
        ->assertHasNoErrors()
        ->submit()
        ->assertSuccessful()
        ->assertDraftCleared()
        ->assertAutosaveCleared();
});
```

`TestableForm` also supports `->forRecord($model)`, `->forTenant($tenantId)`, `->withDraft($draftId)`, `->set($path, $value)`, `->assertFieldReadonly($path)`, `->assertFieldOptionsAvailable($path, [...])`, `->validate([...])`, `->errors()`, and `->response()`, plus soft-validation and feedback assertions: `->acknowledgeWarnings(?array $tokens = null)`, `->assertHasWarnings($keysOrMessages)`, `->assertHasNoWarnings($keys)`, `->assertHasPositiveFeedback($keysOrMessages)`, `->assertHasInfoFeedback($keysOrMessages)`, and `->assertHasActionableError($key, $actionLabel, $actionUrl, $actionEvent, $messageContains)`. Generate deterministic fixture payloads for tests with `MyForm::fakeData($seed, $overrides)`.

### E2E Testing & CI

Playwright E2E tests live in `e2e/` (**16** specs: `compliance-availability-mcp.spec.ts`, `dx-inspector-and-playground.spec.ts`, `encrypted-drafts.spec.ts`, `modals-lazy-token.spec.ts`, `plugins-tier2.spec.ts`, `precognition.spec.ts`, `repeaters-focus.spec.ts`, `select-remote-a11y.spec.ts`, `shortcuts.spec.ts`, `wave4f-headless-analytics-devtools.spec.ts`, `wave4f-inbox-signing.spec.ts`, `wave4f-ux-reach.spec.ts`, `wizard-confirm.spec.ts`, `workflows-collaboration.spec.ts`, `a11y/focus-and-motion.spec.ts`, and `a11y/playground.spec.ts`).

- Before running `pnpm run test:e2e` (or `pnpm run test:e2e:ui`), build the demo frontend once with `pnpm --dir demo run build`.
- `playwright.config.ts` launches `scripts/e2e-setup.mjs` and serves `demo/` on `http://127.0.0.1:8099` (configurable via `E2E_PORT` / `E2E_DB_PATH`) backed by an isolated `demo/database/e2e.sqlite` database. `scripts/e2e-setup.mjs` runs `migrate:fresh --seed` on `e2e.sqlite` and refuses to modify `demo/database/database.sqlite`.
- GitHub Actions (`.github/workflows/ci.yml`) runs PHP `8.4` backend checks (`composer validate --strict`, `composer audit`, Pint, PHPStan, Pest), frontend checks (`pnpm audit`, `vue-tsc`, core DOM-free & browser `tsc`, `pnpm run build`, `node scripts/check-core-boundaries.mjs --require-bundles`, Vitest, pure-Node core tests), demo frontend checks (`pnpm --dir demo audit`, `vue-tsc`, build), cross-engine parity (`engine-parity` across `UTC`, `America/Los_Angeles`, `Asia/Kolkata`, plus deterministic fuzzer), Octane worker safety (`octane-smoke`), and Chromium E2E (`e2e`) on every push and PR. A cross-browser matrix (`e2e-cross-browser`: Chromium, Firefox, WebKit) and a non-blocking Inertia v3 compatibility probe run weekly on Mondays at 04:00 UTC and on demand via `workflow_dispatch`.

## Demo App (`demo/`)

The `demo/` directory contains a standalone Laravel 12 + SQLite showcase with **20** routes (`11` Phase 1–3 routes + `9` Wave 4F showcase routes) plus a standalone same-origin iframe host at `/embed-host.html`:

- **Phase 1–3 showcases (11):** `/demo/kitchen-sink`, `/demo/conditions-and-remote`, `/demo/wizard`, `/demo/validation-modes`, `/demo/modals`, `/demo/drafts-and-autosave`, `/demo/repeaters`, `/demo/view-and-freeform`, `/demo/workflows`, `/demo/extensibility`, `/demo/plugins`.
- **Wave 4F showcases (9):** `/demo/task-list`, `/demo/embed` (and `/embed-host.html`), `/demo/branding`, `/demo/i18n`, `/demo/headless`, `/demo/analytics`, `/demo/dev-tooling`, `/demo/ai-assist`, and `/demo/inbox`.

See [demo/README.md](demo/README.md) for full setup instructions, local opt-in `.env` toggles (`FORM_BUILDER_EMBED_ENABLED`, `FORM_BUILDER_HEADLESS_ENABLED`, `FORM_BUILDER_PREVIEW_AS_ENABLED`, `FORM_BUILDER_EMBED_BUNDLE_URL`), synthetic seeders (`demo:analytics-seed --fresh`, `demo:pulse-seed`), and a verified headless JSON API `curl` walkthrough.

## License & Current Limitations

Released under the [MIT License](LICENSE).

### Known limitations & follow-ups

- **Out of scope:** Visual drag-and-drop form builder UI (forms are defined in PHP classes or stored as JSON definitions via `DatabaseSchemaDriver`).
- **Minor non-blocking accessibility notes:**
  - Opt-in non-searchable remote `SelectField` (`remote` with explicit `searchable: false`) nests `<RemoteOptionsFooter>` inside Reka UI's `<SelectContent>` (`role="listbox"`).
  - Compact clear and chip-remove buttons meet WCAG 2.5.8 AA without using `fb-touch-target` on coarse pointers.
- **Operational caveats:** See [Security & Operational Notes](#security--operational-notes) for pre-existing un-enveloped dev `form_drafts` / `form_autosaves` rows (encrypted fields decrypt to `null`) and `OptimisticLockGuard` initialization on newly created models with SQL-default `version` columns (`->refresh()` or `protected $attributes = ['version' => 1];`).
