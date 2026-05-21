# Roadmap — statamic-mailerlite

## Overview

A paid Statamic 6 addon that syncs Statamic form submissions to MailerLite. Editors configure the integration on the native form edit page; submissions are queued and pushed to MailerLite. Roadmap starts with a single vertical-slice MVP and iterates from there.

## Phases

- [x] **Phase 1: Native form-edit MailerLite integration** — Inject a MailerLite tab on the native Statamic form edit page; persist config into `resources/forms/{handle}.yaml`; refactor the SubmissionCreated listener to read from there. (completed 2026-05-21)

## Phase Details

### Phase 1: Native form-edit MailerLite integration
**Goal**: As a Statamic site editor configuring a form, I want to enable MailerLite sync and pick groups + map fields directly on the form's edit page, so visitors who submit get subscribed without ever leaving the native Forms UI.
**Mode**: mvp
**Depends on**: Nothing (first phase)
**Requirements**: R1, R2, R3, R4, NF1, NF2, NF3, NF4
**Success Criteria** (what must be TRUE):
  1. Editor sees a "MailerLite" section on every Statamic Form configure page with three fields — `enabled` (toggle), `mappings` (replicator with one `mapping` set containing `form_field` text + `mailerlite_field` live-fetch select), and `groups` (live-fetch multi-select). Field shapes match the reference addon exactly.
  2. Saving the form via the native form edit page persists the three values flat on the form record (Statamic stores them at the top level of the form data via `Form::appendConfigFields` semantics — not nested under a `mailerlite:` key).
  3. Submitting an enabled, mapped form dispatches `CreateSubscriberJob` (via the `dispatch()` helper) with the correctly mapped payload.
  4. No-op paths: `enabled !== true`, missing API key, or empty/missing mappings result in no dispatch.
  5. The standalone CP page, the Stache trio, the `Nav::extend(...)` block, and the FormConfig routes are gone.
  6. Pest, Larastan, and Pint are clean.
**Plans**: 3 plans
Plans:
- [x] 01-01-PLAN.md — Remove the legacy CP-page surface (Stache trio, controller, routes, Vue page) and slim the service provider
- [x] 01-02-PLAN.md — Add the two live-fetch fieldtypes and inject the native MailerLite section via Form::appendConfigFields
- [x] 01-03-PLAN.md — Refactor SubmissionCreatedListener to read inline from the form record, add Pest feature tests, and run the tooling gate

## Future phases (sketch, not committed)

- Phase 2 — Retry UI / activity log / failed-job surfacing.
- Phase 3 — Subscriber update + delete on form re-submission / record deletion.
- Phase 4 — Multi-tenant scoping if needed.
- Phase 5 — Marketplace assets, README polish, license enforcement (release prep).
