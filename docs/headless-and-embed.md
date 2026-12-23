# Headless JSON API, `@eidos/form-builder-core`, and Embeddable Forms

This guide covers stateless integrations: the headless JSON API (`/api/_form-builder/v1/*`), the framework-free `@eidos/form-builder-core` package, batched option hydration, cacheable public options, and origin-locked embeddable forms.

## `@eidos/form-builder-core`

`@eidos/form-builder-core` (`packages/form-builder-core`, version `0.4.0`) extracts the pure ES2022 form engine from Vue and Inertia with **zero runtime dependencies**.

| Subpath | Runtime target | Contents |
| --- | --- | --- |
| `@eidos/form-builder-core` | Pure Node / Edge / Browser (DOM-free) | Condition v1/v2 evaluators, formula v1/v2 parser and evaluator, path helpers, `clearHidden`, `interpolate`, date/number/unit/recurrence helpers, `DependencyGraph`, pure ES2022 `sha256HexSync`, `createValidationCoalescer`, engine registry & limits |
| `@eidos/form-builder-core/browser` | Browser | Browser-safe adapters |
| `@eidos/form-builder-core/testing` | Test harnesses | Shared core test utilities |
| `@eidos/form-builder-core/embed-protocol` | Host & frame JS | Protocol v1 constants (`EMBED_MESSAGE_SOURCE`, `EMBED_PROTOCOL_VERSION`), message builders, and origin/redirect validators |

### Boundary enforcement

CI and local builds enforce core purity, data parity (`locale-data.json`, `units.json`), bundle isolation (no `plugins/`, `admin`, `pages`, or `testing/` leaks into `dist/index.js`), and the embed loader gzip budget via:

```bash
pnpm run build
node scripts/check-core-boundaries.mjs --require-bundles
```

`--require-bundles` fails if any expected build artifact (`dist/index.js`, `dist/embed/loader.js`, or any of the 4 `packages/form-builder-core/dist/**` bundles) is missing.

---

## Headless JSON API

The headless API is **fail-closed by default** (`headless.enabled => false`, `FORM_BUILDER_HEADLESS_ENABLED=false`). Enabling it mounts stateless JSON routes under `headless.prefix` (default `api/_form-builder/v1`) using `headless.middleware` (default `['api']`, outside `web` CSRF middleware).

### Opting in a form

Enable headless access globally in `config/form-builder.php` (or `.env`) and explicitly opt in each form via `FormConfig::headless()` (or `headless.forms`):

```php
use Eidos\Forms\BotDetection\BotDetectionStack;
use Eidos\Forms\Forms\FormConfig;

public function configure(FormConfig $config): void
{
    $config
        ->headless(
            enabled: true,
            guard: 'sanctum',
            abilities: ['forms:submit'],
            guest: false,
        );
}
```

For guest-accessible headless forms (`guest: true`), bot detection is **required and fails closed** (`422 bot_check_failed` with `reason: 'bot_detection_not_configured'` unless a detector stack such as `BotDetectionStack::make()->use('honeypot')` is configured or explicitly disabled on the form).

> **Route cache note:** Because headless routes are conditionally registered when `headless.enabled === true`, run `php artisan route:clear` (or rebuild `route:cache`) after toggling `FORM_BUILDER_HEADLESS_ENABLED`. To cache headless form discovery in production, run `php artisan form-builder:cache` (`--clear` to remove).

### Context headers: `X-Form-Context` vs `X-Form-Context-Token`

| Transport | Canonical header | Notes |
| --- | --- | --- |
| Inertia / web routes (`/_form-builder/*`) | `X-Form-Context-Token` | Verified by `VerifyFormContextToken` (header-only on `GET`/`HEAD`; body `contextToken`/`_contextToken` also accepted on mutating routes) |
| Headless JSON API (`/api/_form-builder/v1/*`) | `X-Form-Context` | Verified by `HeadlessRequestGuard` and `VerifyHeadlessRequest`; `X-Form-Context-Token` is accepted as a legacy fallback |

Stateless guest headless tokens carry owner keys prefixed with `guest_headless:<tokenId>` and `meta.transport = 'headless'`. They are rejected (`403 invalid_context_token`) if replayed against standard `/_form-builder/*` web routes. When submitting or polling deferred submission status as a stateless guest, `HeadlessSubmitController` and `HeadlessSubmissionStatusController` normalize the guest session ID to 40 lowercase hex characters (`substr(hash('sha256', $tokenId), 0, 40)`) and derive the matching `guest:<hmac>` owner key so submission records and status polling remain scope-bound without cookies.

### Endpoints

| Method | URI | Purpose |
| --- | --- | --- |
| `GET` | `/api/_form-builder/v1/forms` | List opted-in headless forms (only when `headless.discovery_endpoint => true`) |
| `GET` | `/api/_form-builder/v1/{formKey}/schema` | Fetch schema (`schemaFormat: 1`), `form.contextToken`, and `links`; optional `?subject=` (requires `subjectResolver`) and `?draft=` |
| `POST` | `/api/_form-builder/v1/{formKey}/validate` | Validate `{"values": {...}, "only": [...], "acknowledgedWarnings": [...]}`; supports Precognition headers |
| `POST` | `/api/_form-builder/v1/{formKey}/submit` | Submit `{"values": {...}}` (plus `_fb_bot` when bot detection is active); supports `Idempotency-Key` (rejects `client:` prefix reserved for offline replay) |
| `GET` | `/api/_form-builder/v1/{formKey}/submissions/{submissionId}/status` | Poll queued or deferred submission status |
| `POST` | `/api/_form-builder/v1/{formKey}/fields/{field}/options` | Query remote options |
| `POST` | `/api/_form-builder/v1/{formKey}/options/hydrate` | Batched selection hydration |
| `POST` | `/api/_form-builder/v1/{formKey}/fields/{field}/lookup` | Execute a field lookup provider |
| `POST` / `DELETE` | `/api/_form-builder/v1/{formKey}/uploads/temp[/{token}]` | Temporary uploads (`VerifyHeadlessRequest:uploads`) |
| `GET` / `POST` / `DELETE` | `/api/_form-builder/v1/{formKey}/drafts[/{draftId}]` | Draft CRUD (`VerifyHeadlessRequest`) |
| `GET` | `/api/_form-builder/v1/{formKey}/i18n/{locale}` | Fetch locale overlay (`VerifyHeadlessRequest`) |
| `POST` | `/api/_form-builder/v1/{formKey}/context/refresh` | Refresh expiring context token (`VerifyHeadlessRequest:refresh`) |

### Response envelopes & schema format negotiation

- Every headless response sends `X-Form-Schema-Format: 1` and `Cache-Control: no-store`. Requesting an unsupported format via `X-Form-Schema-Format` returns `406 unsupported_schema_format` with `details.supported`.
- Synchronous submissions return HTTP **`201`** with `{"status": "completed", "result": ..., "submission"?: {"id", "reference"}, "receipt"?: ..., "next"?: ...}`.
- Queued or deferred submissions return HTTP **`202`** with `{"status": "queued", "statusUrl": "/api/_form-builder/v1/{formKey}/submissions/{id}/status"}`.
- Oversized JSON bodies exceeding `headless.max_payload_kb` (default `1024` KB) return `413 payload_too_large`.
- For a runnable `curl` walkthrough against the demo app, see [`demo/README.md`](../demo/README.md#headless-json-api-curl-walkthrough).

---

## Batched Option Hydration & Cacheable Public Options

- **Batched hydration (`BatchResolvesSelected`):** Implement `Eidos\Forms\Contracts\BatchResolvesSelected` on an option provider so `POST /_form-builder/{formKey}/options/hydrate` (and `/api/_form-builder/v1/{formKey}/options/hydrate`) resolves selected labels across multiple fields in a single round-trip. Guarded by `batching.hydrate.enabled` (`true`), `max_fields` (`50`), and `max_values_per_field` (`200`).
- **Cacheable public `GET` options (`CacheableOptionProvider`):** Opt in with `http_cache.options.get_transport => true` (`FORM_BUILDER_OPTIONS_GET_TRANSPORT=true`) and implement `Eidos\Forms\Contracts\CacheableOptionProvider` on public, non-personalized providers. `GET /_form-builder/{formKey}/fields/{field}/options` computes weak/strong ETags, returns `304 Not Modified` on matching `If-None-Match`, caps `Cache-Control` `max-age` by `http_cache.options.public_max_age_cap` (`3600` seconds), and always emits `Vary: X-Form-Locale, Accept-Language`.

---

## Embeddable Forms

Embeddable forms are **fail-closed by default** (`embed.enabled => false`, `FORM_BUILDER_EMBED_ENABLED=false`). When enabled, three stateless routes are registered outside `web`/CSRF middleware:

- `GET /_form-builder/{formKey}/embed` — Serves the iframe host document (`resources/views/embed/frame.blade.php`) with exact-origin `Content-Security-Policy: frame-ancestors {origin}`, `Referrer-Policy: no-referrer`, and `data-fb-bootstrap` payload.
- `POST /_form-builder/{formKey}/embed/session` — Mints or refreshes cookieless embed session tokens (`X-Form-Embed-Session`).
- `OPTIONS /_form-builder/{formKey}/embed/session` — CORS preflight returning exact validated `Access-Control-Allow-Origin` (never `*`, never `Access-Control-Allow-Credentials`).

### Security invariants

- **Exact origin matching:** Both `embed.allowed_origins` and per-form `->embeddable(true, ['allowedOrigins' => [...]])` validate exact `scheme://host[:port]` origins via `OriginValidator`. Wildcard origins (`*`) and `null` origins are rejected (`403 origin_not_allowed`).
- **Session binding:** Context tokens minted inside `EmbedController` bind their owner key to `embed:{sessionId}` (`ContextSigner::EMBED_OWNER_PREFIX`) instead of ambient cookies.
- **Iframe bundle script (`FORM_BUILDER_EMBED_BUNDLE_URL`):** `resources/views/embed/frame.blade.php` renders `<main id="fb-embed-root" data-fb-bootstrap="...">` and only injects `<script type="module" src="...">` when `embed.bundle_url` (`FORM_BUILDER_EMBED_BUNDLE_URL`) is non-empty. Configure `FORM_BUILDER_EMBED_BUNDLE_URL` to your built frontend embed mount bundle when serving live interactive iframes.

### Host-side integration

1. **Standalone iframe loader (`@eidos/laravel-forms/embed/loader`):** Built from `resources/js/embed/loader.ts` to `dist/embed/loader.js` (`2,023 / 3,072 B` gzip budget verified by `check-core-boundaries.mjs`). Strictly validates exact origins, `event.source`, instance IDs, and `http:`/`https:` redirects.
2. **Custom element (`@eidos/laravel-forms/embed`):** Registers `<eidos-form>` via `registerFormEmbedElement()` (Vue 3.5 custom element with Shadow DOM portal support for Reka UI popovers and dialogs).
