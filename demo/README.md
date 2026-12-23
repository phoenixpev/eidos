# Eidos Laravel Forms — Demo Application

Standalone Laravel 12 + SQLite showcase application demonstrating `eidos/laravel-forms`, `@eidos/laravel-forms`, and `@eidos/form-builder-core` across **20** routes (`11` Phase 1–3 showcases + `9` Wave 4F showcases).

## Setup

### POSIX (macOS / Linux)

```bash
cp demo/.env.example demo/.env
touch demo/database/database.sqlite

composer install --working-dir=demo
pnpm --dir demo install

php demo/artisan key:generate
php demo/artisan migrate --seed
pnpm --dir demo run build

php demo/artisan serve
```

### Windows PowerShell

```powershell
Copy-Item demo\.env.example demo\.env
New-Item -ItemType File -Force demo\database\database.sqlite

composer install --working-dir=demo
pnpm --dir demo install

php demo/artisan key:generate
php demo/artisan migrate --seed
pnpm --dir demo run build

php demo/artisan serve
```

Use `pnpm --dir demo run dev` alongside `php demo/artisan serve` for Vite HMR. The demo does not depend on `laravel/pail`; run `php demo/artisan serve` directly.

> **Worktree note (Windows):** `demo/composer.json` links the root package via a local path repository (`"symlink": true`). Never NTFS-junction a shared `vendor/` directory across git worktrees — run `composer install --working-dir=demo` independently per worktree.

Default seeded demo user (`demo/database/seeders/DatabaseSeeder.php`): `alex@eidos.dev` / `demo-password-not-for-prod`.

---

## Local Opt-in `.env` Toggles

All high-risk Wave 4F surfaces default to `false` in `demo/.env.example` (fail-closed). To exercise interactive embeds, headless JSON routes, and Preview-as-Subject locally, set these toggles in `demo/.env`:

```dotenv
APP_ENV=local

# Live /_form-builder/{formKey}/embed iframe & /embed-host.html
FORM_BUILDER_EMBED_ENABLED=true

# Optional: URL to a built ES module mount bundle for live interactive rendering
# inside /_form-builder/{formKey}/embed (see note below).
FORM_BUILDER_EMBED_BUNDLE_URL=

# Live /api/_form-builder/v1/* headless JSON API
FORM_BUILDER_HEADLESS_ENABLED=true

# Live /_form-builder/{formKey}/dev/preview-as (hard-404 in production)
FORM_BUILDER_PREVIEW_AS_ENABLED=true
```

If you previously cached routes, run `php demo/artisan route:clear` after changing `FORM_BUILDER_EMBED_ENABLED` or `FORM_BUILDER_HEADLESS_ENABLED` so conditionally registered routes take effect.

### Note on `FORM_BUILDER_EMBED_BUNDLE_URL`

`GET /_form-builder/{formKey}/embed` renders `resources/views/embed/frame.blade.php` with `<main id="fb-embed-root" data-fb-bootstrap="...">`, exact-origin `Content-Security-Policy: frame-ancestors`, and `Referrer-Policy: no-referrer`. That template only injects `<script type="module" src="...">` when `FORM_BUILDER_EMBED_BUNDLE_URL` (`config('form-builder.embed.bundle_url')`) is set. Leave it blank to inspect the bootstrap document and headers without a live frame script, or point `FORM_BUILDER_EMBED_BUNDLE_URL` at your built embed mount bundle URL to mount the live form runtime inside the iframe.

---

## Seeding Synthetic Analytics & Pulse Data

Two demo Artisan commands populate deterministic offline datasets without any external network calls:

```bash
# Seed 14 days of synthetic field/funnel analytics + A/B experiment rows
# (includes a tiny cohort < 10 sessions for `rare_coupon_code` to show privacy suppression)
php demo/artisan demo:analytics-seed --fresh

# Optional flags:
#   --days=14                      Daily buckets to seed (1-90)
#   --form=onboarding-wizard-form  Target form key
#   --experiment=onboarding_v2     Experiment key
#   --tenant=                      Optional tenant identifier
#   --fresh                        Delete previously seeded rows for the target form first

# Seed synthetic telemetry rows (and Laravel Pulse entries if laravel/pulse tables exist)
php demo/artisan demo:pulse-seed

# Optional flags:
#   --count=25                     Events per series (1-200)
#   --form=kitchen-sink-form       Target form key
#   --tenant=                      Optional tenant identifier
#   --fresh                        Delete previously seeded demo-pulse rows first
```

---

## Showcase Routes

### Wave 4F Showcase Routes (9)

| Route | Form / Focus | What it demonstrates |
| --- | --- | --- |
| `/demo/task-list` | `TaskListClaimForm` | `FormMode::TaskList`, `Task` / `TaskGroup` progress, Check-your-answers, SHA-256 `validatedHash` invalidation, and signed `/_form-builder/{formKey}/print/blank` link |
| `/demo/embed` | `EmbedContactForm` | Origin-locked iframe & `<eidos-form>` snippet generator, `@eidos/form-builder-core/embed-protocol` v1 origin/redirect validator, and link to `/embed-host.html` (pre-allowlists `http://127.0.0.1:{8000,8080,8097,5173}` and matching `localhost` origins) |
| `/demo/branding` | `BrandingShowcaseForm` | Live `FormBranding` presets (`?preset=...`), OKLCH color parsing, `--color-fb-foreground` derivation, and WCAG 4.5:1 / 3.0:1 contrast enforcement |
| `/demo/i18n` | `I18nShowcaseForm` | Runtime locale switcher (`?locale=...`), RTL direction (`dir="rtl"`), and locale string overlays |
| `/demo/headless` | `HeadlessContactForm` | Live `@eidos/form-builder-core` v2 formula/condition sandbox, honeypot-gated headless form (`headless-contact-form`), and `/api/_form-builder/v1` endpoint reference |
| `/demo/analytics` | `onboarding-wizard-form` | Field dwell/error metrics with `min_cohort_size => 10` suppression, step drop-off funnel, and `onboarding_v2` A/B experiment report (Wilson 95% CI, SRM, Bonferroni); reads seeded DB rows after `demo:analytics-seed --fresh` or falls back to a deterministic preview |
| `/demo/dev-tooling` | `DevToolingShowcaseForm` | `SchemaSnapshotter` metadata, `DependencyGraph` (`<FormDependencyGraph>` SVG + table grid), persona switching (`?persona=guest\|reviewer\|admin`), and `/_form-builder/playground` JSON payload |
| `/demo/ai-assist` | `AiAssistShowcaseForm` | Opt-in AI classification & extraction preview running strictly against local `FakeAiDriver` (zero external network calls), with `AiSourcePolicy` default `'block'` blocking `national_id` |
| `/demo/inbox` | `WorkflowReviewForm` | `<FormSubmissionInbox>` layout, `SubmissionWorkflow` states/transitions, search/status/date/overdue filters, signed blank-print link, and optimistic-lock conflict demo |

### Standalone Same-Origin Embed Host (`/embed-host.html`)

Visit `http://127.0.0.1:8000/embed-host.html?form=embed-contact-form` (served directly from `demo/public/embed-host.html`) with `FORM_BUILDER_EMBED_ENABLED=true` and `APP_ENV=local`. It mounts a sandboxed `<iframe>` (`sandbox="allow-scripts allow-forms allow-same-origin"`, `referrerpolicy="no-referrer"`) pointing at `/_form-builder/embed-contact-form/embed` and verifies every `postMessage` event against exact `event.origin`, `event.source`, `source: "vendor-form-builder"`, `version: 1`, `formKey`, and `instance`. Optional query parameters: `form`, `instance`, and `locale`.

### Phase 1–3 Showcase Routes (11)

| Route | Focus |
| --- | --- |
| `/demo/kitchen-sink` | All 21 Tier 1 fields and 5 display elements |
| `/demo/conditions-and-remote` | Cross-group/nested conditions, cascading remote options, lookups |
| `/demo/wizard` | 4-step wizard (`OnboardingWizardForm`) with confirmation |
| `/demo/validation-modes` | Precognition modes and isolated per-form error bags |
| `/demo/modals` | Preloaded and lazy modals / slide-overs |
| `/demo/drafts-and-autosave` | Database drafts and `local_storage` autosave |
| `/demo/repeaters` | Repeaters, table repeaters, and nested relative conditions |
| `/demo/view-and-freeform` | Read-only `view` mode and `freeform` layout |
| `/demo/workflows` | Availability/quotas, signed guest links, consents, handoffs, reviews, comparison, partial capture |
| `/demo/extensibility` | Custom plugin field (`DemoShowcasePlugin`), feature flag (`?beta_notes=0\|1`), spam, PDF, telemetry |
| `/demo/plugins` | All 10 Tier 2 plugin fields and `ImageCropModal` |

---

## Headless JSON API `curl` Walkthrough

Ensure `FORM_BUILDER_HEADLESS_ENABLED=true` is set in `demo/.env`, routes are not stale (`php demo/artisan route:clear`), and the demo server is running on `http://127.0.0.1:8000`.

The demo registers `HeadlessContactForm` under form key `headless-contact-form` with `guest: true` and local `honeypot` bot detection (`min_fill_seconds => 2`).

### 1. Fetch schema, context token, and honeypot nonce

```bash
SCHEMA_JSON=$(curl -sS -H "Accept: application/json" \
  http://127.0.0.1:8000/api/_form-builder/v1/headless-contact-form/schema)

echo "$SCHEMA_JSON" | jq '{schemaFormat, id: .form.id, links}'

CONTEXT_TOKEN=$(echo "$SCHEMA_JSON" | jq -r '.form.contextToken')
HONEYPOT_NONCE=$(echo "$SCHEMA_JSON" | jq -r '.form.botDetection.detectors[] | select(.name == "honeypot") | .nonce')
```

Response headers include `X-Form-Schema-Format: 1` and `Cache-Control: no-store`.

### 2. Validate partial or full input

Pass the token in **`X-Form-Context`** (canonical headless header; **`X-Form-Context-Token`** is also accepted as a legacy fallback):

```bash
curl -sS -X POST \
  http://127.0.0.1:8000/api/_form-builder/v1/headless-contact-form/validate \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "X-Form-Context: $CONTEXT_TOKEN" \
  -d '{
    "values": {
      "email": "not-an-email"
    },
    "only": ["email"]
  }' | jq .
```

Expect HTTP `200` with `{"valid": false, "errors": {"email": [...]}, "warnings": {}, "positive": {}, "info": {}}` (or send `Precognition: true` for standard Laravel Precognition `204` / `422` responses).

### 3. Submit the form

Wait at least `2` seconds after fetching `/schema` so the honeypot time-trap passes, then post `values` and `_fb_bot` (with an empty decoy `value` and the nonce from step 1):

```bash
sleep 3

curl -i -sS -X POST \
  http://127.0.0.1:8000/api/_form-builder/v1/headless-contact-form/submit \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "X-Form-Context: $CONTEXT_TOKEN" \
  -H "Idempotency-Key: demo-headless-001" \
  -d "{
    \"values\": {
      \"full_name\": \"Robin Chen\",
      \"email\": \"robin@example.test\",
      \"topic\": \"api\",
      \"message\": \"Testing the Wave 4F headless JSON API end to end.\"
    },
    \"_fb_bot\": {
      \"detectors\": {
        \"honeypot\": {
          \"nonce\": \"${HONEYPOT_NONCE}\",
          \"value\": \"\"
        }
      }
    }
  }"
```

- Synchronous forms like `headless-contact-form` return HTTP **`201`** with `{"status": "completed", "result": ...}`.
- Forms configured with `$config->queued(...)` or `$config->deferred(...)` return HTTP **`202`** with:

```json
{
  "status": "queued",
  "statusUrl": "http://127.0.0.1:8000/api/_form-builder/v1/{formKey}/submissions/{submissionId}/status"
}
```

### 4. Poll queued or deferred submission status

For queued or deferred forms, poll the `statusUrl` returned in the `202` envelope using the same `X-Form-Context` token:

```bash
curl -sS \
  "http://127.0.0.1:8000/api/_form-builder/v1/{formKey}/submissions/{submissionId}/status" \
  -H "Accept: application/json" \
  -H "X-Form-Context: $CONTEXT_TOKEN" | jq .
```

Stateless guest tokens (`guest_headless:<tokenId>`) are deterministically mapped to the 40-character guest session ID and `guest:<hmac>` owner key on both submit and status poll, so guests can poll their own deferred submissions without cookies while cross-owner lookups return `404 record_not_found`.
