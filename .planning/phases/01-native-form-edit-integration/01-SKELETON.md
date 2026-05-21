# Walking Skeleton — statamic-mailerlite

**Phase:** 1
**Generated:** 2026-05-21

## Capability Proven End-to-End

> A Statamic site editor can open `/cp/forms/{handle}/edit`, see a native "MailerLite" section with three fields, toggle sync on, map `email → email`, save the form, and have a public visitor's submission queue a `CreateSubscriberJob` that calls `MailerLite::subscribers->create()` with the mapped payload.

## End-to-End Path (the skeleton)

1. Editor visits `/cp/forms/{handle}/edit`.
2. Sees a "MailerLite" section (injected by `Form::appendConfigFields('*', 'MailerLite', [...])` in `bootAddon()`) with three fields:
   - `enabled` — toggle
   - `mappings` — replicator (one `mapping` set: `form_field` text + `mailerlite_field` live-fetch single-select with `max_items: 1`)
   - `groups` — `mailerlite_group` live-fetch multi-select
3. Editor toggles `enabled`, adds one `mappings` row (`email → email`), optionally picks a group, saves the form.
4. Form YAML now contains `enabled: true`, `mappings: [...]`, `groups: [...]` at the **top level** of the form's own record (NOT nested under `mailerlite:`).
5. Visitor submits the form on the public site.
6. `Statamic\Events\SubmissionCreated` fires.
7. `SubmissionCreatedListener::handle()` reads `$enabled`, `$mappings`, `$groups` from `$event->submission->form()`, reads `$apiKey` from `Addon::get('concept7/statamic-mailerlite')->setting('api_key')`, early-returns on any falsy gate.
8. Listener dispatches `CreateSubscriberJob` via the `dispatch()` helper with `submissionData`, `fieldMapping = array_values($mappings)`, `subscriberGroups = is_array($groups) ? array_values($groups) : []`, `apiKey`.
9. Job runs in the queue → calls `$mailerLite->subscribers->create(['email' => ..., 'fields' => [...], 'groups' => [...]])`.

If this end-to-end happy path runs (verified by `Listener happy path` Pest test in Plan 03), the slice succeeds.

## Architectural Decisions

| Decision | Choice | Rationale |
|---|---|---|
| Section injection API | `Form::appendConfigFields('*', 'MailerLite', [...])` in `bootAddon()` | Canonical Statamic 6 API; the reference addon uses this exact call. HANDOFF.md's `FormBlueprintFound` is superseded. |
| Persistence model | Flat on the form record (top-level `enabled` / `mappings` / `groups` keys) | Statamic 6 auto-persists `appendConfigFields` values onto the form record. NO `mailerlite:` nesting. NO separate Stache store. |
| Field shape | Byte-for-byte match to the reference addon (locked in CONTEXT.md "Field shapes — exact match to the reference addon") | User directive: "this mailerlite section inside the form config needs to work exactly like the reference addon". |
| Fieldtype handles | `mailerlite_group` (rename) + `mailerlite_field` (new) | Match the reference addon's handles so the field shape strings resolve to the right classes. |
| Mapping fieldtype `max_items` | `1` on the `mailerlite_field` field | Forces `Statamic\Fieldtypes\Relationship::process()` to return a scalar string, matching `CreateSubscriberJob`'s typed `array{form_field: string, mailerlite_field: string}` mapping shape. |
| API key storage | `resources/blueprints/settings.yaml` → `Addon::get('concept7/statamic-mailerlite')->setting('api_key')` | Single global key, native Statamic 6 addon settings page. NO `.env`, NO per-form key. |
| Job dispatch | `dispatch(new CreateSubscriberJob(...))` helper | Concept7 global rule: never static `JobClass::dispatch(...)`. |
| Per-request cache key (fieldtypes) | `sha256(api_key)` | A tenant switch within a single CP request misses the cache; prevents cross-tenant leak. |
| Graceful degradation (fieldtypes) | API errors return baseline (empty for groups, email-only for fields), never throw | UI must render even when MailerLite is unreachable; empty API key is configuration state, not an error. |
| Test framework | Pest 4 Feature tests under `tests/Feature/` | Existing stubs in `tests/` remain. |

## Stack Touched in Phase 1

- [x] Project scaffold — already in place (composer, Pest, Pint, Larastan, Vite addon entry). NO new bootstrap needed.
- [x] Routing — all CP routes removed (`routes/cp.php` is deleted; the new section lives inside Statamic's native form edit page, no custom routes).
- [x] Database — N/A (Statamic file-based; persistence is form YAML, exercised by the persistence Pest test).
- [x] UI — native Statamic form configure page renders the injected section using only native fieldtypes (`toggle`, `replicator`, `text`, `mailerlite_field`, `mailerlite_group`); no Vue/Inertia page.
- [x] Deployment — the host site (`/Users/jurn/Sites/mailerlite-addon`) consumes this fork via a composer path repo; run `composer update concept7/statamic-mailerlite` in the host. Phase 1 leaves the addon in a state where the host's `php artisan serve` exercises the full stack.

## Out of Scope (Deferred to Later Slices)

- Retry UI / failed-job re-dispatch UI / activity log / per-form health summary (Phase 2 sketch).
- Subscriber update + delete on form re-submission / record deletion (Phase 3 sketch).
- Multi-tenant scoping (per-site API key, per-form override) (Phase 4 sketch).
- Marketplace assets, README polish, license enforcement (Phase 5 sketch).
- Caching MailerLite group/field lookups across requests (per-request only for now).
- Custom Vue components on the form configure page (native fieldtypes only).

## Subsequent Slice Plan

Each later phase adds one vertical slice on top of this skeleton without altering its architectural decisions:

- Phase 2: Retry UI / activity log / failed-job surfacing.
- Phase 3: Subscriber update + delete on form re-submission / record deletion.
- Phase 4: Multi-tenant scoping (per-site or per-form API key override).
- Phase 5: Marketplace assets, README polish, license enforcement (release prep).
