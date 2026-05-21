---
phase: 01-native-form-edit-integration
plan: 02
subsystem: fieldtypes-and-section-injection
tags:
  - statamic
  - addon
  - fieldtype
  - blueprint
requires:
  - 01-01
provides:
  - "Live-fetch mailerlite_group / mailerlite_field fieldtypes with sha256-keyed per-request cache"
  - "Native MailerLite section appended to every Statamic form's configure page via Form::appendConfigFields"
affects:
  - src/StatamicMailerliteServiceProvider.php
tech-stack:
  added: []
  patterns:
    - "Live-fetch Relationship fieldtype with per-request sha256(api_key) cache and graceful API-error degradation"
    - "Direct \\MailerLite\\MailerLite SDK calls from fieldtypes (no service-abstraction layer)"
    - "Form::appendConfigFields('*', 'MailerLite', [...]) for native section injection on every form"
key-files:
  created:
    - src/Fieldtypes/MailerLiteGroupFieldtype.php
    - src/Fieldtypes/MailerLiteFieldFieldtype.php
  modified:
    - src/StatamicMailerliteServiceProvider.php
  deleted:
    - src/Fieldtypes/MailerLiteGroups.php
decisions:
  - "Fieldtypes call the MailerLite SDK directly via `new MailerLite(['api_key' => $apiKey])` — the reference addon's MailerLiteServiceInterface abstraction was intentionally NOT adopted (plan instruction)"
  - "Fieldtype registration relies on Statamic's auto-discovery — no manual Fieldtype::register() in bootAddon()"
  - "Form::appendConfigFields(...) called raw inside bootAddon() — no Statamic::booted() wrap was needed (parent AddonServiceProvider::boot() already runs after Statamic facade binding; package:discover stayed clean)"
  - "Resolved SDK fields resource is `$mailerLite->fields` (confirmed by inspecting `vendor/mailerlite/mailerlite-php/src/MailerLite.php` line 47 — `public Field $fields;`)"
  - "MailerLite SDK fields response shape: `['body' => ['data' => [['id' => string, 'key' => string, 'name' => string, ...], ...]]]` — `name` key is used as the Relationship `title` with `key` as fallback"
  - "Email baseline literal kept as `__('Email (built-in)')` — wrapped in __() per Concept7 global rule"
metrics:
  duration_minutes: 18
  completed_date: 2026-05-21
requirements:
  - R1
  - R4
  - NF1
  - NF4
---

# Phase 01 Plan 02: Add live-fetch fieldtypes and inject native MailerLite form section — Summary

Wave 2 of the walking skeleton. The two MailerLite fieldtypes (`mailerlite_group` rename + new `mailerlite_field`) now live in `src/Fieldtypes/` with per-request `sha256(api_key)` caches and graceful API-error degradation, and the service provider's `bootAddon()` injects the locked `MailerLite` section onto every Statamic form's configure page via `Form::appendConfigFields('*', 'MailerLite', [...])`.

## What was done

### Task 1 — Add the two live-fetch fieldtypes (commit `3488072`)

- **Created** `src/Fieldtypes/MailerLiteGroupFieldtype.php`:
  - Namespace `Concept7\StatamicMailerLite\Fieldtypes`; `final class` extending `Statamic\Fieldtypes\Relationship`.
  - `protected static $handle = 'mailerlite_group';`
  - `$component = 'relationship'`, `$indexComponent = 'text'` (ported from the legacy `MailerLiteGroups`).
  - `$canCreate = false`, `$canEdit = false`, `$canSearch = false`, `$statusIcons = false`.
  - Per-request `private static array $cache = []` keyed by `hash('sha256', (string) $apiKey)`.
  - Private `fetchGroups(): array` reads `Addon::get('concept7/statamic-mailerlite')->setting('api_key')`. Empty key returns `[]` **without logging**. Cache short-circuit on hit. On success: `(new MailerLite(['api_key' => $apiKey]))->groups->get(['limit' => 100, 'sort' => 'name'])`; maps SDK `{id, name}` to Statamic `{id, title}`. On `\Throwable`: `Log::warning('MailerLite group fetch failed', ['message' => $exception->getMessage()])` and returns `[]`.
  - `getIndexItems(): Collection` returns `collect($this->fetchGroups())->values()`.
  - `toItemArray($id): array` linear-scans the cache, falling back to `['id' => (string) $id, 'title' => (string) $id]`.
  - Ported `getColumns()` and `preProcessIndex($data)` from the legacy `MailerLiteGroups.php` so the CP table rendering and the indexed-listing collapse to a comma-joined string of titles continue to work.

- **Created** `src/Fieldtypes/MailerLiteFieldFieldtype.php`:
  - Same namespace, `final` class, extends `Relationship`. Same flag defaults and component pair.
  - `protected static $handle = 'mailerlite_field';`
  - Same per-request `sha256(api_key)` cache pattern.
  - `fetchFields(): array`:
    - Empty API key → returns ONLY the email baseline `[['id' => 'email', 'title' => __('Email (built-in)')]]` **without logging** (configuration state, not error).
    - Cache hit → returns stored merged result (baseline included).
    - Calls `(new MailerLite(['api_key' => $apiKey]))->fields->get(['limit' => 100])`. SDK resource resolves to `$mailerLite->fields` (verified in `vendor/mailerlite/mailerlite-php/src/MailerLite.php` line 47). Response shape `['body' => ['data' => [...]]]`. Each row mapped from `{id, key, name}` to `{id: (string)id, title: name ?? key}`.
    - On `\Throwable`: `Log::warning('MailerLite field fetch failed', ...)` and returns ONLY the email baseline (FT-05 / D-17).
    - Success path stores `array_merge([emailBaseline], $items)` in cache.
  - `toItemArray($id)` short-circuits on `'email'` (returns the baseline row), then linear-scans the cache.

- **Deleted** `src/Fieldtypes/MailerLiteGroups.php` — replaced by `MailerLiteGroupFieldtype.php`.
- **Ran** `composer dump-autoload` — final line `Generated autoload files`, post-autoload `testbench package:discover` exit 0.

### Task 2 — Inject the MailerLite section via Form::appendConfigFields (commit `a4e7381`)

- **Modified** `src/StatamicMailerliteServiceProvider.php`:
  - Added `use Statamic\Facades\Form;`.
  - Populated `bootAddon()` with a single `Form::appendConfigFields('*', 'MailerLite', [...])` call matching the locked CONTEXT.md field shape byte-for-byte:
    - `enabled` → `toggle`, default `false`.
    - `mappings` → `replicator` with the `'main'` set containing the `'mapping'` set with two fields: `form_field` (`text`) and `mailerlite_field` (`mailerlite_field`, `max_items: 1`).
    - `groups` → `mailerlite_group`.
  - All `display` / `instructions` strings wrapped in `__()`.
  - `Form::appendConfigFields(...)` runs raw — no `Statamic::booted(...)` wrap was needed; `package:discover` and `vendor/bin/pest` stayed clean.
  - `Nav::extend(` and `Stache` substrings remain absent (no accidental re-introduction).
  - The `$listen` array stays untouched (the listener refactor is plan 03's scope).

## Claude's Discretion decisions

| Decision | Choice | Rationale |
|---|---|---|
| Service abstraction in fieldtypes | **NOT adopted** | The plan explicitly says "no service abstraction — this matches the current scaffold and avoids adding the `MailerLiteServiceInterface` layer that the reference addon used". Direct `new MailerLite(['api_key' => $apiKey])` calls are used in both fieldtypes. |
| Fieldtype registration site | **auto-discovery only** | `vendor/bin/testbench package:discover` and `vendor/bin/pest` stayed clean after Task 2, so no manual `Fieldtype::register(...)` calls were needed inside `bootAddon()`. Manual registration would risk duplicate-registration warnings. |
| `Statamic::booted()` wrap for `appendConfigFields` | **NOT used** | `vendor/bin/testbench package:discover` stayed clean without it, confirming the parent `AddonServiceProvider::boot()` already runs after Statamic's facade is bound. Adding the wrap would be unnecessary indirection. |
| SDK fields resource name | **`$mailerLite->fields`** | Verified at `vendor/mailerlite/mailerlite-php/src/MailerLite.php` line 47 — `public Field $fields;`. The plan's note suggested confirming this; no alternate resource name (e.g. `customFields`) was needed. |
| SDK fields response `title` key | **`name` with `key` fallback** | The SDK's `Endpoints/Field.php` `get()` proxies the raw HTTP body, and MailerLite's `/api/fields` returns `{id, key, name, type, ...}` per the v1 API. The fieldtype prefers `name` (human-readable) and falls back to `key` if absent. `id` is cast to string for parity with Statamic Relationship convention. |
| `Email (built-in)` label | **wrapped in `__()`** | Concept7 global rule: all user-visible strings use `__()`. Stored as `__('Email (built-in)')` and surfaced via the `emailBaseline()` private helper for DRYness across the empty-key, success, and API-error code paths. |

## Acceptance criteria — all satisfied

### Task 1
- `src/Fieldtypes/MailerLiteGroups.php` does not exist
- `src/Fieldtypes/MailerLiteGroupFieldtype.php` exists, has the canonical handle, extends `Relationship`, and lives in the `Concept7\StatamicMailerLite\Fieldtypes` namespace
- `src/Fieldtypes/MailerLiteFieldFieldtype.php` exists with the canonical handle and the same namespace
- Both files contain `hash('sha256'` exactly once (per-request cache key)
- `MailerLiteFieldFieldtype.php` contains the literal `'Email (built-in)'` AND prepends the baseline both on success and on API failure
- Neither file calls `Log::warning(` when the API key is empty
- `MailerLiteGroupFieldtype.php` contains no `MailerLiteServiceInterface` reference — calls `new MailerLite([...])` directly
- `composer dump-autoload` exits 0
- `vendor/bin/testbench package:discover --ansi` exits 0
- `vendor/bin/pint --test src/Fieldtypes/` exits 0 (`{"tool":"pint","result":"passed"}`)
- `vendor/bin/phpstan analyse src/Fieldtypes/` exits 0 (`[OK] No errors`)

### Task 2
- `src/StatamicMailerliteServiceProvider.php` contains `Form::appendConfigFields('*', 'MailerLite', [`
- Contains `'type' => 'mailerlite_field'` AND `'max_items' => 1` (on the same field)
- Contains a top-level `'groups'` field with `'type' => 'mailerlite_group'`
- Contains a top-level `'enabled'` field with `'type' => 'toggle'` and `'default' => false`
- Every user-visible label / instruction uses `__('...')`
- Imports `Statamic\Facades\Form`
- Does NOT contain `Nav::extend(` substring
- Does NOT contain `Stache` substring
- `vendor/bin/pint --test src/StatamicMailerliteServiceProvider.php` exits 0
- `vendor/bin/phpstan analyse src/StatamicMailerliteServiceProvider.php` exits 0
- `vendor/bin/testbench package:discover --ansi` exits 0

## Verification results

| Check | Result |
|---|---|
| `vendor/bin/pint --test src/` | passed (`{"tool":"pint","result":"passed"}`) |
| `vendor/bin/phpstan analyse src/Fieldtypes/ src/StatamicMailerliteServiceProvider.php` | `[OK] No errors` |
| `vendor/bin/phpstan analyse src/` (full tree) | **3 errors expected and known** — the same listener-class-not-found errors that plan 01-01's SUMMARY documented; see "Known follow-ups" below |
| `vendor/bin/testbench package:discover --ansi` | exit 0, `concept7/statamic-mailerlite ... DONE` |
| `vendor/bin/pest` | 2 passed, 4 assertions (existing stubs unchanged — plan 03 adds real feature tests) |

## Deviations from plan

### Rule 3 — blocking-issue auto-fix

**1. Ran `composer install` before Task 1's verify**
- **Found during:** Task 1, when the spawned worktree had no `vendor/` directory and `vendor/bin/pint` / `vendor/bin/phpstan` did not exist. Same condition documented in plan 01-01's SUMMARY ("Ran `composer install` to make the post-autoload-dump hook executable").
- **Reason in-scope:** `composer install` with no package argument fetches exactly what `composer.json` / `composer.lock` already declare — no new dependency names. The Rule 3 exclusion targets named-package installs (slopsquatting risk), which does not apply here. Without `vendor/`, the plan's `<verify>` and `<acceptance_criteria>` (which both require `vendor/bin/...` invocations) are physically impossible.
- **Outcome:** Vendor installed; all subsequent verify commands ran clean.

### No other deviations

The plan was executed exactly as written. The locked field shape from CONTEXT.md (lines 39–82) was mirrored byte-for-byte, the per-request sha256 cache is in both fieldtypes, the email baseline is prepended on every code path of `MailerLiteFieldFieldtype::fetchFields()` (empty key, success, API error), and no `MailerLiteServiceInterface` indirection was introduced.

## Known follow-ups (intentional deferrals, NOT bugs)

### PHPStan still reports 3 errors on `src/Listeners/SubmissionCreatedListener.php`

These are the same 3 `class.notFound` errors that plan 01-01's SUMMARY documented:

```
src/Listeners/SubmissionCreatedListener.php
13: Parameter $repository of method ::__construct() has invalid type FormConfigRepository
13: Property ::$repository has unknown class FormConfigRepository as its type
19: Call to method findByForm() on an unknown class FormConfigRepository
```

**This is by design.** The CONTEXT note for this wave explicitly says:

> "The SubmissionCreatedListener still references the deleted FormConfigRepository — this is intentionally deferred to plan 01-03."

Plan 01-02's scope is strictly: (1) the two new fieldtypes and (2) `Form::appendConfigFields` in `bootAddon()`. Touching the listener here would pre-empt plan 03's scope. The errors remain non-blocking because (a) the listener constructor is not invoked unless a `SubmissionCreated` event fires, and (b) `testbench package:discover` is clean — so the addon's boot path is uncontaminated.

## Self-Check: PASSED

- `src/Fieldtypes/MailerLiteGroupFieldtype.php` (handle `mailerlite_group`): FOUND
- `src/Fieldtypes/MailerLiteFieldFieldtype.php` (handle `mailerlite_field`): FOUND
- `src/Fieldtypes/MailerLiteGroups.php` deleted: FOUND
- `src/StatamicMailerliteServiceProvider.php` modified with `Form::appendConfigFields('*', 'MailerLite', [...])`: FOUND
- Commit `3488072` (Task 1 — fieldtypes): FOUND in git log
- Commit `a4e7381` (Task 2 — appendConfigFields): FOUND in git log
- `vendor/bin/pint --test src/`: passed
- `vendor/bin/phpstan analyse src/Fieldtypes/ src/StatamicMailerliteServiceProvider.php`: `[OK] No errors`
- `vendor/bin/testbench package:discover`: exit 0
- `vendor/bin/pest`: 2 passed, 4 assertions
