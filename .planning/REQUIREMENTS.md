# Requirements — statamic-mailerlite

## Actors

- **Site editor** — configures a Statamic form to sync to MailerLite (Statamic CP user, control-panel only).
- **Visitor** — submits the form on the public site. Never sees CP.

## Functional requirements (MVP)

### R1 — Native form-edit integration
- The MailerLite integration MUST be configurable on Statamic's native Form edit page (not a standalone CP page).
- An additional "MailerLite" tab MUST appear on every Form edit blueprint, injected at runtime via the appropriate Statamic 6 event (e.g. `FormBlueprintFound` — confirm during planning).
- The tab MUST contain three fields:
  - `enabled` — toggle.
  - `subscriber_groups` — uses the existing `mailer_lite_groups` fieldtype (multi-select).
  - `field_mapping` — grid: `form_field` → `mailerlite_field`.

### R2 — Inline persistence
- Saving a form via the native form edit endpoint MUST persist the MailerLite tab values into `resources/forms/{handle}.yaml` under a top-level `mailerlite:` key.
- No separate Stache store. The form's own YAML is the source of truth.

### R3 — Submission sync (queued)
- On `Statamic\Events\SubmissionCreated`, the listener MUST:
  - Read the form's `mailerlite:` config block.
  - No-op if the block is missing, `enabled` is false, the global API key is missing, or the field mapping is empty.
  - Otherwise dispatch `CreateSubscriberJob` (via the `dispatch()` helper) with the mapped payload, the configured groups, and the API key.
- `CreateSubscriberJob` calls `MailerLite::subscribers->create(...)` and is unchanged from the current scaffold.

### R4 — Global API key
- The API key lives on the addon's native Statamic 6 settings page (`resources/blueprints/settings.yaml`, read via `Addon::setting('api_key')`).
- No per-form API key. No `.env` requirement for the addon itself.

## Non-functional requirements

### NF1 — Vertical slice
- Phase 1 must touch ~6–8 files. No abstractions added for hypothetical future requirements.

### NF2 — Tests (Pest)
- Blueprint injection: form edit blueprint contains a `mailerlite` tab with the three required fields.
- Persistence: saving a form via the form edit endpoint stores the `mailerlite:` block in `resources/forms/{handle}.yaml`.
- Listener happy path: enabled + valid api_key + valid mapping → `CreateSubscriberJob` dispatched with the correctly mapped payload.
- Listener no-op paths: disabled config, missing api_key, missing `mailerlite:` block → no dispatch.

### NF3 — Tooling clean
- `vendor/bin/pest` green.
- `vendor/bin/phpstan analyse` green at the configured level (existing baseline is empty — keep it empty).
- `vendor/bin/pint --test` clean.

### NF4 — Style
- All user-visible CP strings use `__()` keys.
- Job dispatch uses the `dispatch()` helper, not `JobClass::dispatch()`.

## Removals (must happen in Phase 1)

- `Nav::extend(...)` block in `StatamicMailerliteServiceProvider`.
- `FormConfigController::{index,create,store,destroy}` and their routes in `routes/cp.php`.
- `resources/js/pages/FormConfig/Index.vue`.
- `src/Stache/{FormConfigRepository,FormConfigStore,FormConfigEntry}.php` and any service-provider registrations of them.

## Deferred (NOT this phase)

- Multi-tenant scoping.
- Retry UI / activity log / dashboard / health summary.
- Marketplace assets, README polish, license enforcement.
- Subscriber update or delete flows.
