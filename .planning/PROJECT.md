# Project — statamic-mailerlite

**Version:** 0.x (pre-1.0)
**Owner:** Concept7 (Jurn Spijksma)
**Repo:** `concept7/statamic-mailerlite` (paid Statamic 6 addon)
**Working dir:** `/Users/jurn/Sites/packages/statamic-mailerlite`

## What it is

A paid Statamic 6 addon that syncs Statamic form submissions to MailerLite. Site editors configure the integration directly on the native form edit page — pick MailerLite groups, map form fields to MailerLite subscriber fields. On submission, a queued job creates/updates the subscriber.

## Why it exists (fresh-fork rationale)

This repo is a clean re-cut of an earlier 100-file implementation that worked but was un-reviewable in scope. The earlier effort lives archived at `/Users/jurn/Sites/mailerlite-addon/.planning-archive-2026-05-21/backups/addon-2026-05-20-pre-simplification/` — reference only, not to be lifted wholesale. Goal here: vertical-slice MVP first, iterate.

Host site (`/Users/jurn/Sites/mailerlite-addon`) consumes this fork via a composer path repository (`../packages/statamic-mailerlite`, symlinked).

## Tech stack

- PHP 8.4+
- Statamic 6
- Laravel queues (queued job dispatch)
- `mailerlite/mailerlite-php` ^1.0 (official SDK)
- Pest (tests)
- Larastan (static analysis)
- Pint (formatting)
- Vite (CP JS bundling — addon entry only)

## Architecture (post-Phase 1)

- `src/StatamicMailerliteServiceProvider.php` — `AddonServiceProvider` with empty `bootAddon()` plus `Form::appendConfigFields()` registration that injects the native MailerLite section onto every form configure page.
- `src/Jobs/CreateSubscriberJob.php` — queued, maps fields, calls `MailerLite::subscribers->create()`.
- `src/Listeners/SubmissionCreatedListener.php` — reads MailerLite config inline from the form record (no Stache repo).
- `src/Fieldtypes/MailerLiteGroupFieldtype.php` (handle `mailerlite_group`) — live-fetch multi-select.
- `src/Fieldtypes/MailerLiteFieldFieldtype.php` (handle `mailerlite_field`) — live-fetch single-select for mapping rows.
- `resources/blueprints/settings.yaml` — global addon settings page (API key lives here via `Addon::setting('api_key')`).

Removed in Phase 1:
- `src/Stache/{FormConfigRepository,FormConfigStore,FormConfigEntry}.php`
- `src/Http/Controllers/CP/FormConfigController.php` + `routes/cp.php`
- `resources/js/pages/FormConfig/Index.vue` + `resources/js/addon.js`
- The `Nav::extend('MailerLite')` block under Tools and the Stache store registration.

## Constraints

- PHP `^8.4`, Statamic 6 only.
- Pest + Larastan + Pint must stay clean.
- Concept7 style rules apply: `__()` translate strings, `dispatch()` helper for jobs, no Filament / Saloon needed here.
- API key lives on the addon's native settings page (`resources/blueprints/settings.yaml` + `Addon::setting('api_key')`) — confirmed preference, do not move it.
- MR descriptions must include a `## Test path` checklist (global CLAUDE.md rule).

## Out of scope (deferred beyond MVP)

- Multi-tenant scoping (single-tenant only for now).
- Retry UI, activity log, dashboard, health summary.
- Marketplace assets, README polish, license check.
- Subscriber update / delete flows (create-only on form submission for MVP).

## Phase history

- Phase 1 — Native form-edit MailerLite integration (completed 2026-05-21). All 6 success criteria verified. Code review surfaced 2 BLOCKERs + 6 WARNINGs in `01-REVIEW.md` for follow-up.

_Last updated: 2026-05-21_
