# Engine v2 Cross-Language Parity Corpus (`fb-parity/1`)

Shared deterministic fixture corpus executed identically against both PHP Engine v2 (`src/Testing/Parity/ParityRunner.php`) and TypeScript Engine v2 (`resources/js/engine/*`).

## Layout

- `registry.json` — canonical sorted manifest of `engineVersion`, `operators` (29), `quantifiers` (4), `combinators` (5), `functions` (28), and `errorCodes` (11). Regenerate with `node scripts/engine-registry.mjs --write` and verify parity with `php scripts/engine-registry.php --check` and `node scripts/engine-registry.mjs --check`.
- `types.ts` — strict TypeScript contract for `fb-parity/1` fixtures and evaluation responses.
- `fixtures/values/` — T-set normalization (`normalization.json`) and ECMAScript shortest round-trip canonical numbers (`numbers-canonical.json`).
- `fixtures/conditions/` — leaf operators, coercion, canonical equality, strings, portable regex, repeater quantifiers, dates/DST, Unicode code-point length, relative paths, effective-value hidden masking, and `server` nodes.
- `fixtures/formulas/` — IEEE-754 arithmetic, decimal-string half-away-from-zero rounding, all 28 built-in functions, Unicode strings, `format_number`/`format_date` across shared locales, date arithmetic, `lookup`/`lookup_range`, and all 11 `FormulaErrorCode` compile errors.
- `fixtures/regressions/` — minimized regression fixtures written automatically by `fuzz.parity.ts` when a divergence is detected.

## Fixture Format (`fb-parity/1`)

Each JSON file declares:

- `format`: `'fb-parity/1'`
- `suite`: non-empty suite identifier
- `engineVersion`: positive integer (`2`)
- `defaults`: optional `ParityEnv` merged underneath each case's `env`
- `cases`: list of uniquely-identified cases (`condition`, `formula`, `normalize`, or `canonical_number`)

No real PII email addresses may appear in any fixture (use `@example.com` / `@example.test` / `@example.org` / `@example.net`).

## Minimum Coverage Thresholds

- `>= 1,100` unique cases across the corpus
- `>= 5` cases per leaf operator (29), quantifier (4), combinator (5), and formula function (28)
- `>= 1` case per `FormulaErrorCode` (11)
- `>= 60` quantifier cases, `>= 120` date/DST cases (`Europe/London`, `America/New_York`, `Australia/Lord_Howe`), `>= 30` length/code-point cases
- `>= 80` arithmetic cases, `>= 150` function cases, `>= 40` unicode string cases, `>= 60` format cases across `>= 8` locales, `>= 40` error cases
- Zero `skip` entries

## Running

```powershell
# PHP parity suite (runs under Pacific/Auckland to assert host-tz independence)
vendor\bin\pest --group=parity

# TS parity suite (run under multiple TZ values in CI)
pnpm exec vitest run tests/Frontend/parity/parity.spec.ts

# Deterministic cross-engine fuzzer (spawns php scripts/engine-eval.php)
$env:FB_FUZZ_SEED='20261220'
pnpm run test:fuzz

# Registry parity checks
php scripts\engine-registry.php --check
node scripts\engine-registry.mjs --check
```
