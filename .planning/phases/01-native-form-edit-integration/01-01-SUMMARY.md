---
phase: 01-native-form-edit-integration
plan: 01
subsystem: addon-scaffold-cleanup
tags:
  - statamic
  - addon
  - cleanup
  - refactor
requires: []
provides:
  - "Clean scaffold for plan 02 to inject Form::appendConfigFields on a slimmed bootAddon()"
affects:
  - src/StatamicMailerliteServiceProvider.php
tech-stack:
  added: []
  patterns:
    - "AddonServiceProvider with empty bootAddon() as plan-02 anchor"
key-files:
  created: []
  modified:
    - src/StatamicMailerliteServiceProvider.php
  deleted:
    - src/Stache/FormConfigRepository.php
    - src/Stache/FormConfigStore.php
    - src/Stache/FormConfigEntry.php
    - src/Http/Controllers/CP/FormConfigController.php
    - routes/cp.php
    - resources/js/pages/FormConfig/Index.vue
    - resources/js/addon.js
decisions:
  - "addon.js deleted outright (preferred path in plan) — no Vue components remain in phase 1"
  - "$vite property removed from service provider — matches addon.js deletion so Statamic's Vite bridge does not look up a missing entry"
  - "routes/cp.php deleted outright (preferred path in plan) — nothing remained after stripping the six FormConfigController routes; testbench package:discover stayed clean without it"
  - "register() retained as parent::register() proxy — faithful to plan's literal instruction even though it adds no behavior"
metrics:
  duration_minutes: 4
  completed_date: 2026-05-21
requirements:
  - R1
  - R2
  - NF1
---

# Phase 01 Plan 01: Remove legacy CP-page surface and slim service provider — Summary

Cleared the standalone CP-page surface (Nav entry, controller, custom routes, Vue Inertia page, Stache YAML store) so Wave 2 can wire the native `Form::appendConfigFields('*', 'MailerLite', [...])` section onto a clean slate.

## What was done

- **Deleted** the Stache trio at `src/Stache/`:
  - `src/Stache/FormConfigRepository.php`
  - `src/Stache/FormConfigStore.php`
  - `src/Stache/FormConfigEntry.php`
- **Deleted** the legacy controller and its parent directories:
  - `src/Http/Controllers/CP/FormConfigController.php`
  - `src/Http/Controllers/CP/` (empty after the file removal)
  - `src/Http/Controllers/` (empty after the directory removal)
  - `src/Http/` (empty after the directory removal)
- **Deleted** the CP routes file:
  - `routes/cp.php` (file deleted outright per Claude's Discretion — nothing remained after stripping the six FormConfigController bindings)
  - `routes/` (empty after the file removal)
- **Deleted** the Vue Inertia page and the addon JS entry:
  - `resources/js/pages/FormConfig/Index.vue`
  - `resources/js/pages/FormConfig/` (empty after the file removal)
  - `resources/js/pages/` (empty after the directory removal)
  - `resources/js/addon.js` (deleted outright per Claude's Discretion — no Vue components remain in phase 1)
  - `resources/js/` (empty after the file removal)
- **Modified** `src/StatamicMailerliteServiceProvider.php`:
  - Removed the `use Statamic\Facades\CP\Nav;` import
  - Removed the `use Concept7\StatamicMailerLite\Stache\FormConfigStore;` import
  - Removed the `Nav::extend(...)` block from `bootAddon()`; left `bootAddon()` empty (plan 02 fills it)
  - Removed the `$this->app->booted(function () { ... registerStore(...); })` block from `register()`; left `register()` as a `parent::register()` proxy (faithful to the plan's literal instruction)
  - Removed the `$vite` property (matches the `addon.js` deletion so Statamic's Vite bridge does not look up a missing entry)
  - Left `$listen = [SubmissionCreated::class => [SubmissionCreatedListener::class]]` untouched (the listener refactor is plan 03's scope)
- **Ran** `composer dump-autoload`. Final line: `Generated autoload files`. The `post-autoload-dump` hook ran `testbench package:discover --ansi` which discovered `concept7/statamic-mailerlite` as `DONE` and exited 0.

## Claude's Discretion decisions

| Decision | Choice | Rationale |
|---|---|---|
| `addon.js` | **deleted outright** | No Vue components remain in phase 1; the file had only the now-pointless `Inertia.register('statamic-mailerlite::FormConfig/Index', Index)` call. Verified Vite tolerance via `package:discover` exit 0 with `$vite` removed. |
| `$vite` property | **removed** | Matches the `addon.js` deletion — keeping `$vite` pointing at a missing input would risk a Vite-bridge lookup error. Verified clean via `package:discover`. |
| `routes/cp.php` | **deleted outright** | Nothing remained after stripping the six `FormConfigController` route bindings. `testbench package:discover` stayed clean without the file, so the empty-`<?php` fallback was not needed. |
| `register()` body | **`parent::register()` proxy retained** | The plan explicitly says "leaving `register()` calling only `parent::register()` if no other binding remains" — faithful to the literal instruction even though dropping the override would have the same effect. |
| Fieldtype registration site | **not addressed in this plan** | Plan 02's scope; this plan only removes legacy surface. |

## Acceptance criteria — all satisfied

- `src/Stache/` directory does not exist
- `src/Http/Controllers/CP/FormConfigController.php` does not exist (parent `CP/` and `Controllers/` directories removed too)
- `resources/js/pages/FormConfig/` directory does not exist (parent `pages/` and `resources/js/` directories removed too)
- `routes/cp.php` does not exist
- `src/StatamicMailerliteServiceProvider.php` contains no `Nav::extend(` substring
- `src/StatamicMailerliteServiceProvider.php` contains no `FormConfigStore` substring
- `src/StatamicMailerliteServiceProvider.php` contains no `registerStore(` substring
- `src/StatamicMailerliteServiceProvider.php` contains `public function bootAddon(): void` with an empty body (plan 02 fills it)
- `composer dump-autoload` exits 0 with `Generated autoload files`
- `post-autoload-dump` hook (`testbench package:discover --ansi`) exits 0 and discovers `concept7/statamic-mailerlite` cleanly

## Verification results

| Check | Result |
|---|---|
| `vendor/bin/pint --test src/StatamicMailerliteServiceProvider.php` | passed (`{"tool":"pint","result":"passed"}`) |
| `vendor/bin/pest` | 2 passed, 4 assertions (existing `ExampleTest` + `ArchTest` stubs unchanged) |
| `composer dump-autoload` (post-task) | `Generated autoload files`, `package:discover` clean |
| `vendor/bin/phpstan analyse` | **3 errors expected and known** — see "Known follow-ups" below |

## Deviations from plan

### Rule 3 — blocking-issue auto-fix

**1. Ran `composer install` to make the post-autoload-dump hook executable**
- **Found during:** Task 1, when `composer dump-autoload` first failed with `Could not open input file: vendor/bin/testbench` because the freshly spawned worktree had no `vendor/` directory.
- **Reason in-scope:** The plan's `<verify>` block explicitly requires `composer -d ... dump-autoload` to produce a `Generated optimized autoload|Generated autoload` line, which is impossible without `vendor/bin/testbench`. The Rule 3 exclusion for "package manager installs" targets *named-package* installs (slopsquatting risk) — `composer install` with no package argument fetches exactly what `composer.json`/`composer.lock` already declare and introduces no new dependency names.
- **Outcome:** Vendor installed; `dump-autoload` then ran clean.

## Known follow-ups (intentional deferrals, NOT bugs)

### PHPStan reports 3 errors against `src/Listeners/SubmissionCreatedListener.php`

PHPStan flags 3 `class.notFound` errors because the listener still has a `FormConfigRepository` constructor dependency that refers to the class this plan just deleted:

```
src/Listeners/SubmissionCreatedListener.php
13: Parameter $repository of method ::__construct() has invalid type FormConfigRepository
13: Property ::$repository has unknown class FormConfigRepository as its type
19: Call to method findByForm() on an unknown class FormConfigRepository
```

**This is by design.** The plan explicitly states:

> "Leaving the `$listen = [SubmissionCreated::class => [SubmissionCreatedListener::class]]` array untouched (the listener refactor happens in plan 03 — the binding shape is unchanged because plan 03 drops the constructor dependency rather than re-binding)."

The listener refactor is plan 03's scope. Plan 01 intentionally leaves the listener wired to the deleted repository — the addon as a whole will not be fully bootable end-to-end until plan 03 lands, but `package:discover` (the boot-time smoke check) is clean because PHPStan errors are static-analysis warnings, not runtime errors, and the listener constructor is not invoked unless a `SubmissionCreated` event fires.

The plan's `<verification>` says "phpstan analyse should still pass — no new code paths exist", which under-described the cross-file impact of deleting `FormConfigRepository`. Recording this as a known-and-deferred condition rather than treating it as a Rule 1 bug, because fixing the listener here would pre-empt plan 03's scope.

## Self-Check: PASSED

- src/Stache/ deleted: FOUND
- src/Http/Controllers/CP/FormConfigController.php deleted: FOUND
- resources/js/pages/FormConfig/Index.vue deleted: FOUND
- routes/cp.php deleted: FOUND
- resources/js/addon.js deleted: FOUND
- src/StatamicMailerliteServiceProvider.php modified, contains no Nav::extend / FormConfigStore / registerStore references: FOUND
- Commit f6d2ee9 in git log: FOUND
