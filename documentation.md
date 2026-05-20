# Concept7 Statamic MailerLite — Code Reference

> Compact lookup for short-codes referenced in code comments and planning docs.
> Code comments should reference these by ID instead of repeating the rationale inline.
> Codes are phase-scoped — e.g. D-11 in Phase 2 is different from D-11 in Phase 4.

## Index

- [Phase 1 — Storage Foundation](#phase-1--storage-foundation)
  - [Decisions (D-XX, Phase 1)](#decisions-d-xx-phase-1)
  - [Requirements (STOR-XX)](#requirements-stor-xx)
- [Phase 2 — Core Sync Pipeline](#phase-2--core-sync-pipeline)
  - [Decisions (D-XX, Phase 2)](#decisions-d-xx-phase-2)
  - [Requirements (SYNC-XX)](#requirements-sync-xx)
  - [Code Review Findings (CR-XX, WR-XX, Phase 2)](#code-review-findings-cr-xx-wr-xx-phase-2)
- [Phase 3 — CP Settings + Fieldtypes](#phase-3--cp-settings--fieldtypes)
  - [Decisions (D-XX, Phase 3)](#decisions-d-xx-phase-3)
  - [Requirements (SET-XX, FORM-XX, FT-XX)](#requirements-set-xx-form-xx-ft-xx)
  - [UAT Items (UAT-XX, Phase 3)](#uat-items-uat-xx-phase-3)
- [Phase 4 — Activity Log + CP Forms UI](#phase-4--activity-log--cp-forms-ui)
  - [Decisions (D-XX, Phase 4)](#decisions-d-xx-phase-4)
  - [Requirements (CP-XX)](#requirements-cp-xx)
  - [Code Review Findings (WR-XX, Phase 4)](#code-review-findings-wr-xx-phase-4)
- [Phase 5 — Multi-Tenant Storage](#phase-5--multi-tenant-storage)
  - [Decisions (D-XX, Phase 5)](#decisions-d-xx-phase-5)
  - [Requirements (TEN-XX)](#requirements-ten-xx)
- [Phase 5.1 — CP Styling Refresh](#phase-51--cp-styling-refresh)
  - [Decisions (D-XX, Phase 5.1)](#decisions-d-xx-phase-51)
  - [SPEC Requirements (SPEC-RX)](#spec-requirements-spec-rx)
- [Phase 6 — Test Suite + Distribution](#phase-6--test-suite--distribution)
  - [Decisions (D-XX, Phase 6)](#decisions-d-xx-phase-6)
  - [Requirements (DIST-XX)](#requirements-dist-xx)
- [Threats (T-XX) — cross-phase](#threats-t-xx--cross-phase)
- [How to use this doc](#how-to-use-this-doc)

---

## Phase 1 — Storage Foundation

Source: `.planning/phases/01-storage-foundation/01-CONTEXT.md`

### Decisions (D-XX, Phase 1)

| ID | Title | Decision | Reference |
|---|---|---|---|
| D-01 | Per-form YAML layout | Per-form config persists via `Addon::setting('forms')`; no dedicated `content/mailerlite/` directory, no Stache store. | 01-CONTEXT.md §Per-form YAML layout |
| D-02 | `forms` keyed by handle | The `forms` array is keyed by form handle (not indexed list): `array<string, array{enabled: bool, groups: array<string>, fields: array<int, array{form_field, mailerlite_field}>}>`. O(1) lookup. | 01-CONTEXT.md §Per-form YAML layout |
| D-03 | Auto-flush verification gate | Before AddonYamlDriver implementation, researcher must confirm `Addon::get()->set()` auto-flush semantics. | 01-CONTEXT.md §Per-form YAML layout |
| D-04 | API key persistence handle | API key persists in same Statamic addon-settings store under `Addon::setting('api_key')`. One persistence mechanism for the whole driver. | 01-CONTEXT.md §API key persistence |
| D-05 | SUPERSEDED — Encryption boundary internal | Originally: `saveApiKey()` calls `Crypt::encryptString` before persisting; `getApiKey()` calls `Crypt::decryptString`. SUPERSEDED by Phase 6 [[D-02]] (native-blueprint adoption) — Statamic's native settings UI writes plaintext to `resources/addons/`, so the driver mirrors that for round-trip consistency. Host operators lock down storage permissions; documented in README. | 01-CONTEXT.md §API key persistence |
| D-06 | SUPERSEDED — Decrypt-fail graceful fallback | Originally: lenient decrypt-fail on rotated `APP_KEY` / manual edit. SUPERSEDED by Phase 6 [[D-02]] — no decryption step. `getApiKey()` returns the raw stored string. | 01-CONTEXT.md §API key persistence |
| D-07 | No env-var fallback for API key | STOR-04 requires "encrypted at rest" — env vars can't be encrypted by `Crypt::encryptString`. Single source of truth: CP-entered key. | 01-CONTEXT.md §API key persistence |
| D-08 | Real interface-presence detection in Phase 1 | `TenancyDetector::resolveStorageMode()` returns `StorageMode::Yaml` whenever `class_exists(\Spatie\Multitenancy\Multitenancy::class)` is false. Phase 5 expansion is additive only. | 01-CONTEXT.md §TenancyDetector seed |
| D-09 | StorageMode backed enum | `enum StorageMode: string { Yaml = 'yaml'; SpatieFile = 'spatie-file'; SpatieDatabase = 'spatie-db'; }`. Resolver uses exhaustive `match()`. | 01-CONTEXT.md §TenancyDetector seed |
| D-10 | Container resolver via enum match | `match (TenancyDetector::resolveStorageMode()) { ... }` bound `scoped()` per [[STOR-03]]. Fresh instance per request/job. | 01-CONTEXT.md §TenancyDetector seed |
| D-11 | No config-file override | No `mailerlite.storage_mode` config knob — host environment alone drives the mode. | 01-CONTEXT.md §TenancyDetector seed |
| D-12 | Lenient read semantics | `getApiKey: ''`, `getFormConfig: []`, `allFormConfigs: []` on miss. No nullables, no exceptions on read path. | 01-CONTEXT.md §Method return semantics |
| D-13 | Loud-write semantics | Write methods return `void` and throw `MailerLiteStorageException` on failure. "Fail soft on read, loud on write." | 01-CONTEXT.md §Method return semantics |
| D-14 | No driver-side schema validation on write | Larastan level 5 + typed array shape from [[D-02]] is the contract; runtime validation lives in Phase 3 repository/fieldtype layer. | 01-CONTEXT.md §Method return semantics |

### Requirements (STOR-XX)

| ID | Description |
|---|---|
| STOR-01 | Addon resolves a single `StorageDriverInterface` via the container with three concrete drivers (`AddonYamlDriver`, `SpatieFileDriver`, `SpatieDatabaseDriver`). |
| STOR-02 | `TenancyDetector` returns the active storage mode (`yaml | spatie-file | spatie-db`) from host environment without requiring `spatie/laravel-multitenancy` in the addon's composer require. |
| STOR-03 | `StorageDriverInterface` is bound `scoped()` (not `singleton()`) so queue workers re-resolve per request/job and do not leak tenant context across jobs. |
| STOR-04 | SUPERSEDED — Originally: API key is encrypted at rest in all three modes (`Crypt::encryptString` for YAML, `'encrypted'` Eloquent cast for DB). SUPERSEDED by Phase 6 [[D-02]] — v1.0 stores plaintext via Statamic's native settings store; host operators lock down `resources/addons/` file permissions. README documents the requirement. |
| STOR-05 | Per-form config (enabled flag, field mappings, group IDs) reads and writes through the same `StorageDriverInterface` contract regardless of mode. |
| STOR-06 | Driver contract exposes `getApiKey`, `saveApiKey`, `getFormConfig`, `saveFormConfig`, `allFormConfigs` methods. |

---

## Phase 2 — Core Sync Pipeline

Source: `.planning/phases/02-core-sync-pipeline/02-CONTEXT.md`

### Decisions (D-XX, Phase 2)

| ID | Title | Decision | Reference |
|---|---|---|---|
| D-01 | Listener namespace location | Listeners live at `src/Listeners/`. Two files: `FormSubmittedListener.php` (captures IP per SYNC-01) and `SubmissionCreatedListener.php` (dispatches job per SYNC-02). | 02-CONTEXT.md §Listener wiring |
| D-02 | Explicit Event::listen wiring | Listeners wired via `Event::listen(...)` in service provider `boot()`. NOT auto-registered via `$listen` array (AddonServiceProvider doesn't expose that). Later resolved to auto-discovery — see provider source. | 02-CONTEXT.md §Listener wiring |
| D-03 | FormSubmitted mutates pre-persist | `FormSubmittedListener` attaches `ip_address` BEFORE submission persists (FormSubmitted fires pre-persist). | 02-CONTEXT.md §Listener wiring |
| D-04 | Thin SubmissionCreated listener | Listener reads handle, calls `getFormConfig`, early-returns if `enabled !== true`, dispatches `SyncSubscriberJob` with IDs only. No mapping/API logic. | 02-CONTEXT.md §Listener wiring |
| D-05 | Job constructor IDs only | `__construct(public readonly string $submissionId, public readonly ?string $tenantId = null)`. NO API key, NO mappings serialized into payload (SYNC-04). | 02-CONTEXT.md §SyncSubscriberJob shape |
| D-06 | Job ShouldQueue only in Phase 2 | `implements ShouldQueue` in Phase 2; `TenantAware` added additively in Phase 5 (FQCN `Spatie\Multitenancy\Jobs\TenantAware`). | 02-CONTEXT.md §SyncSubscriberJob shape |
| D-07 | Job resolves dependencies inside handle() | Inside `handle()`: `app(StorageDriverInterface::class)`, `getApiKey()`, `getFormConfig()`, `app(MailerLiteService)`. Never reads these from the constructor — Phase 5 tenant-leak prevention. | 02-CONTEXT.md §SyncSubscriberJob shape |
| D-08 | Empty API key → permanent failure | Empty API key short-circuits with `permanent_failure` activity log entry and `$this->fail()` — no SDK call. | 02-CONTEXT.md §SyncSubscriberJob shape |
| D-09 | Retry policy: 3 tries, [60, 300, 900] | `tries = 3`, `backoff = [60, 300, 900]`. **Amended by [[UAT-02]] (2026-05-04):** ALL 4xx (not just 422) → `MailerLiteValidationException` permanent; only 5xx + network → transient. | 02-CONTEXT.md §SyncSubscriberJob shape + STATE.md UAT-02 |
| D-10 | MailerLiteService boundary | `MailerLiteService` lives at `src/MailerLite/MailerLiteService.php`. Single Phase 2 public method: `upsertSubscriber(string $apiKey, string $email, array $fields, array $groupIds, ?string $ipAddress)`. | 02-CONTEXT.md §MailerLiteService boundary |
| D-11 | Service is stateless | Fresh `\MailerLite\MailerLite($apiKey)` SDK client per call. NO singleton, NO caching. Zero tenant-leakage surface in workers handling multiple tenants sequentially. | 02-CONTEXT.md §MailerLiteService boundary |
| D-12 | Two addon-namespace exception types | `MailerLiteValidationException` (4xx — permanent) and `MailerLiteHttpException` (5xx/network — transient). Service catches SDK exceptions, re-throws addon-typed equivalents. | 02-CONTEXT.md §MailerLiteService boundary |
| D-13 | Upsert via subscribers->create() | `$client->subscribers->create([...])` — MailerLite's `create()` is upsert-by-email per SYNC-06. NOT `update()` (404 on new), NOT find-then-create (race). | 02-CONTEXT.md §MailerLiteService boundary |
| D-14 | Empty-string filter at Job level | Empty-string filtering happens in Job `handle()` before calling Service. `array_filter($mappedFields, fn ($v) => $v !== '')`. Service stays thin SDK wrapper. | 02-CONTEXT.md §Field filtering |
| D-15 | Mapping logic in handle() | Reads `$config['fields']` typed shape from Phase 1 [[D-02]] and produces `$mappedFields = [mailerlite_field => $submission->data[$form_field] ?? '']`. | 02-CONTEXT.md §Field filtering |
| D-16 | SUPERSEDED — ActivityLogEntry Eloquent + migration | Originally: activity log persisted to `mailerlite_activity_log` DB table via Eloquent model. SUPERSEDED by Phase 6 [[D-04]] (POPO + JSONL — itself superseded), now Phase 6 [[D-05]] (read-side DTO over Statamic Submission `mailerlite_sync.attempts[]` annotation). v1.0 marketplace ships zero migrations and zero separate stores. | 02-CONTEXT.md §Activity log persistence |
| D-17 | AMENDED — Append-only log schema | Originally DB columns: `id (uuid)`, `tenant_id`, `form_handle`, `submission_id`, `status (enum)`, `payload (json)`, `error_message`, `created_at`. **AMENDED by Phase 6 [[D-05]]:** field shape projected from each attempt entry inside `mailerlite_sync.attempts[]` on the submission YAML. `tenant_id` dropped (Phase 6 [[D-01]]). `created_at` derived from `attempts[].attempted_at`. `form_handle` + `submission_id` derived from the submission's form + id. Append-only semantics preserved — each `log()` call appends a new attempt to the array. | 02-CONTEXT.md §Activity log persistence |
| D-18 | PayloadRedactor minimal Phase 2 | Strip array entries whose key matches `/password|token|secret|card|cvv/i` (case-insensitive) BEFORE JSON-encoding. Phase 4 [[CP-07]] may expand pattern set. | 02-CONTEXT.md §Activity log persistence |
| D-19 | finally-block log invariant | Job wraps work in `try { ... } catch (...) { ... } finally { $this->logger->log(...) }` — entry exists whether success, transient or permanent (SYNC-09). | 02-CONTEXT.md §Activity log persistence |
| D-20 | Singleton bindings for service + logger | `MailerLiteService` and `ActivityLogger` are bound `singleton()` (stateless). Only `StorageDriverInterface` needs `scoped()`. | 02-CONTEXT.md §Container bindings |
| D-21 | SUPERSEDED — loadMigrationsFrom in boot() | Originally: provider `boot()` called `loadMigrationsFrom(__DIR__.'/../database/migrations/landlord')`. SUPERSEDED by Phase 6 [[D-04]] (JSONL — itself superseded), now Phase 6 [[D-05]] — no migration shipped; activity log lives on the submission YAML. Both the `loadMigrationsFrom()` call and the `database/migrations/` directory are removed. | 02-CONTEXT.md §Container bindings |

### Requirements (SYNC-XX)

| ID | Description |
|---|---|
| SYNC-01 | `FormSubmittedListener` captures `ip_address` onto the submission before it persists. |
| SYNC-02 | `SubmissionCreatedListener` is thin — validates form has MailerLite enabled, then dispatches `SyncSubscriberJob` with submission ID and tenant ID. |
| SYNC-03 | `SyncSubscriberJob implements ShouldQueue` and additionally `Spatie\Multitenancy\Jobs\TenantAware` when multitenancy is present. |
| SYNC-04 | API key resolution happens INSIDE `SyncSubscriberJob::handle()` after Spatie's `EnsureJobHasCorrectTenant` middleware activates the tenant — never serialized into job payload. |
| SYNC-05 | `MailerLiteService` is stateless and accepts the API key as a method parameter; it does not read from storage. |
| SYNC-06 | Job upserts subscriber via `subscribers->create()` (MailerLite's upsert) with email, mapped custom fields, group IDs, and IP address. |
| SYNC-07 | Job filters out empty-string field values from the payload before calling the SDK. |
| SYNC-08 | Job differentiates `MailerLiteValidationException` (HTTP 4xx — permanent, no retry per [[UAT-02]] amendment) from other `MailerLiteHttpException` (transient — retries per queue config). |
| SYNC-09 | Job writes an activity log entry in a `finally` block regardless of success, transient failure, or permanent failure. |

### Code Review Findings (CR-XX, WR-XX, Phase 2)

Source: `.planning/phases/02-core-sync-pipeline/02-REVIEW.md`, `02-REVIEW-FIX.md`

| ID | Severity | Issue | Fix landed |
|---|---|---|---|
| CR-01 | Blocker | Hardcoded `email` form-field name silently corrupts payload when host form's email handle differs (e.g. `email_address`). Sends `email: ''`, MailerLite 422s. | Resolved via `email_field` config key (default `'email'`); empty email → MailerLiteValidationException + `$this->fail()` + throw. See `src/Sync/SyncSubscriberJob.php`. |
| CR-02 | Blocker | `mapFields()` raw array access throws `ErrorException` on malformed config row (missing `form_field`/`mailerlite_field`). Misclassified as transient + retried 3x. | `mapFields()` validates each row shape; raises `MailerLiteValidationException` on malformed — classified permanent. |
| WR-01 | Warning | `MailerLiteService` success path not test-covered (only reflection tests). | Service now accepts optional `?Closure $clientFactory = null` constructor parameter; behavior tests added. |
| WR-02 | Warning | `Schema::drop('mailerlite_activity_log')` mid-test corrupts isolation. | Test rewritten to mock `ActivityLogEntry::create` failure path. |
| WR-03 | Warning | Table name `mailerlite_activity_log` lacks vendor prefix — marketplace collision risk. | Accepted/documented; revisit in Phase 6 DIST work if collision surfaces. |
| WR-04 | Warning | `$this->fail()` is silent when called outside a queue worker context (e.g., direct `handle()` call from Phase 4 retry). | `throw $e` added after each `$this->fail($e)` so direct callers see failure. |
| WR-05 | Warning | `is_array($groups)` / `is_string(...)` defensive checks unreachable per type hints. | Narrowed upstream assignment lines; service call site passes typed values without defensive checks. |
| WR-06 | Warning | `$config['enabled'] !== true` rejects bare `true` from YAML deserialization edge cases. | Loosened check to truthy comparison so `true`/`'1'`/`1` accepted. |
| WR-07 | Warning | Service-provider docblock claims auto-discovery; integration test only verifies `Event::hasListeners` (not which listener). | Test now asserts specific listener classes are bound. |

---

## Phase 3 — CP Settings + Fieldtypes

Source: `.planning/phases/03-cp-settings-fieldtypes/03-CONTEXT.md`

### Decisions (D-XX, Phase 3)

| ID | Title | Decision | Reference |
|---|---|---|---|
| D-01 | SUPERSEDED — Inertia/Vue settings page | Originally: settings rendered as Inertia/Vue page on a Statamic-registered route. SUPERSEDED by Phase 6 [[D-02]] — `resources/blueprints/settings.yaml` is auto-discovered by Statamic and rendered under Tools → Addons → MailerLite. No custom controller, no Vue page. | 03-CONTEXT.md §Settings UI tech |
| D-02 | SUPERSEDED — Route namespacing | Originally: `cp/mailerlite/{settings, settings/update, settings/test-connection}` routes registered under `statamic.cp.authenticated`. SUPERSEDED by Phase 6 [[D-02]] — all three settings routes removed; route file now carries only the Phase 4 dashboard / activity / retry routes. | 03-CONTEXT.md §Settings UI tech |
| D-03 | SUPERSEDED — Sidebar nav under "Tools" | Originally: dedicated "MailerLite" nav under Tools (Phase 3); Phase 4 [[D-13]] promoted to top-level. SUPERSEDED by Phase 6 [[D-02]] for the settings reachability — settings now lives at Statamic's standard Tools → Addons location; the top-level MailerLite nav (Phase 4) still surfaces the dashboard. Settings link in dashboard header removed. | 03-CONTEXT.md §Settings UI tech |
| D-04 | Form-tab injection research-deferred | Researcher MUST verify `Form::appendConfigFields` tab-vs-section semantics against `vendor/statamic/cms/src/Forms/Form.php` before planner commits. | 03-CONTEXT.md §Form-tab injection |
| D-05 | Provider boot() is wiring point | Form-config injection registered in `boot()` — alongside `loadMigrationsFrom` + listener auto-discovery. NOT a new bootstrapper class. | 03-CONTEXT.md §Form-tab injection |
| D-06 | Three-field MailerLite section | Order: (1) `enabled` toggle, (2) `mappings` replicator (grid: `form_field` + `mailerlite_field`), (3) `groups` multi-select. Toggle first so admin can disable without clearing mappings. | 03-CONTEXT.md §Field-mapping shape |
| D-07 | DEFERRED — form_field dropdown | Originally specified `form_field` dropdown sourced from parent form blueprint. Spike 03-00 proved Statamic 6's `Form::blueprint()` does not call `setParent($form)` → ships as `text` input. See `03-00-SPIKE-RESULT.md`. | 03-CONTEXT.md §Deferred Ideas |
| D-08 | Storage shape unchanged | Phase 3 stores the array shape from Phase 1 [[D-02]] — no migration. Driver contract is source of truth. | 03-CONTEXT.md §Field-mapping shape |
| D-09 | SUPERSEDED — SettingsController::update | Originally: custom controller with `min:32` (later `max:4096`) validation; `:attribute`-only error messages to mitigate [[T-API-KEY-LEAK-IN-VALIDATION-ERROR]]. SUPERSEDED by Phase 6 [[D-02]] — `SettingsController` deleted; Statamic's native settings form owns validation. | 03-CONTEXT.md §Settings persistence |
| D-10 | SUPERSEDED — testConnection() reads unsaved key | Originally: `testConnection()` action POSTed unsaved key to `MailerLiteService::ping(string $apiKey): bool`. SUPERSEDED by Phase 6 [[D-02]] — feature dropped in pre-distribution refactor. `MailerLiteService::ping()` itself stays (still used by other paths); only the CP action is gone. | 03-CONTEXT.md §Settings persistence |
| D-11 | SUPERSEDED — Test-connection rate limit | Originally: 5/min per user via `RateLimiter::for('mailerlite-test-connection', ...)`. SUPERSEDED by Phase 6 [[D-02]] — limiter + its registration removed in `StatamicMailerLiteServiceProvider::boot()`. Phase 4 retry limiter (separate name `mailerlite-retry`) remains. | 03-CONTEXT.md §Settings persistence |
| D-12 | configure mailerlite permission | Permission registered via Statamic's permission system in `boot()`. Super-users bypass automatically. Middleware on route group enforces — controllers stay clean. **Phase 6 [[D-02]] amendment:** permission still gates Phase 4 CP routes (dashboard, activity, retry); the settings-route group was removed, but the addon-settings page under Tools → Addons inherits Statamic's standard `access cp` + super-user gate. | 03-CONTEXT.md §Settings persistence |
| D-13 | Fieldtypes extend Relationship | Both fieldtypes extend Statamic's `Relationship`. Override `toItemArray($id)` and `getIndexItems($request)` to live-fetch from MailerLite. Buys CP UI affordances (search, multi-select) for free. | 03-CONTEXT.md §Fieldtypes |
| D-14 | API key via StorageDriverInterface | `app(StorageDriverInterface::class)->getApiKey()` — NEVER `Addon::setting('api_key')` (foot-gun for multi-tenancy, bypasses encryption boundary). | 03-CONTEXT.md §Fieldtypes |
| D-15 | Per-request fieldtype cache | Wrap SDK call in static-property cache keyed by `sha256(api_key) + endpoint` (mitigates [[T-FT-CACHE-CROSS-TENANT]]). NO cross-request Laravel Cache (admins expect new MailerLite fields/groups to appear without TTL wait). | 03-CONTEXT.md §Fieldtypes |
| D-16 | email synthetic baseline | `MailerLiteFieldFieldtype` prepends `['id' => 'email', 'title' => 'Email (built-in)']` to live-fetched list at position 0. MailerLite reserves `email` keyword → no collision risk. | 03-CONTEXT.md §Fieldtypes |
| D-17 | Graceful-degrade fieldtypes | Wrap SDK call in `try { ... } catch (MailerLiteValidationException|MailerLiteHttpException $e) { Log::warning(...); return []; }`. Empty API key short-circuits without log entry (configuration state, not error). | 03-CONTEXT.md §Fieldtypes |
| D-18 | Fieldtype registration | Both fieldtypes registered via service provider — Statamic auto-discovers fieldtypes from `src/Fieldtypes/` (verified). Explicit `Fieldtype::register(...)` is the safe fallback. | 03-CONTEXT.md §Fieldtypes |
| D-19 | FormSavedListener wires storage | `FormSaved` listener calls `$driver->saveFormConfig($form->handle(), $extracted)`. Auto-discovered per Phase 2 [[D-02]]. | 03-CONTEXT.md §Form-config persistence |
| D-20 | FORM-05 no-config early return | Listener early-returns when MailerLite section absent or `enabled !== true`. Driver's read path returns empty default config so [[SYNC-02]] early-returns and FORM-05 is satisfied. | 03-CONTEXT.md §Form-config persistence |
| D-21 | saveFormConfig called exactly once | Pest test pins `Mockery::times(1)` so saving doesn't re-fire on every CP page render. | 03-CONTEXT.md §Form-config persistence |
| D-22 | No new container bindings | Phase 3 adds NO new container bindings. SettingsController auto-resolved by Laravel; fieldtypes resolved by Statamic. | 03-CONTEXT.md §Container bindings |
| D-23 | Service provider boot() additive | boot() gains: `Form::appendConfigFields(...)`, `RateLimiter::for(...)`, CP nav extender, permission registration. All additive. Phase 4 mirrors this pattern. | 03-CONTEXT.md §Container bindings |

### Requirements (SET-XX, FORM-XX, FT-XX)

| ID | Description |
|---|---|
| SET-01 | CP settings screen where an admin enters the MailerLite API key. *(Phase 6 [[D-02]]: delivered via Statamic's native settings blueprint at `resources/blueprints/settings.yaml`, rendered under Tools → Addons → MailerLite. Originally Inertia/Vue per Phase 3 [[D-01]] — superseded.)* |
| SET-02 | SUPERSEDED — Originally: Settings save action persists the encrypted API key via the current `StorageDriverInterface`. SUPERSEDED by Phase 6 [[D-02]] — Statamic's native settings save writes plaintext; `StorageDriverInterface::saveApiKey` remains for programmatic callers but no longer encrypts. |
| SET-03 | SUPERSEDED — Originally: "Test connection" action. SUPERSEDED by Phase 6 [[D-02]] — feature dropped; admins verify the key by submitting a real form. |
| SET-04 | SUPERSEDED — Originally: 5/min rate limit on test-connection endpoint. SUPERSEDED by Phase 6 [[D-02]] — endpoint removed; no limiter required. |
| SET-05 | Settings page is guarded by `configure mailerlite` permission; Statamic super-users bypass. *(Phase 6 [[D-02]] amendment: the native blueprint inherits Statamic's standard CP gate. `configure mailerlite` continues to gate Phase 4 dashboard/activity/retry routes.)* |
| FORM-01 | Statamic's native form edit screen gains a "MailerLite" section via `Form::appendConfigFields('*', 'MailerLite', [...])`. |
| FORM-02 | The MailerLite section contains an enable toggle, a field-mapping repeater, and a groups multi-select. |
| FORM-03 | Each field-mapping row is a pair of (form field handle, MailerLite subscriber field) where both sides are dropdown fieldtypes. *(Note: form_field is `text` input per Phase 3 [[D-07]] deferral.)* |
| FORM-04 | Saving the form persists the per-form MailerLite config via `StorageDriverInterface` — never bypasses by writing direct YAML/Stache. |
| FORM-05 | A form with no MailerLite config renders and submits normally; the addon never breaks unconfigured forms. |
| FT-01 | `MailerLiteFieldFieldtype` (Relationship subclass) lists MailerLite subscriber custom fields by live-fetching from the API using the resolved tenant API key. |
| FT-02 | `MailerLiteGroupFieldtype` (Relationship subclass) lists MailerLite groups by live-fetching. |
| FT-03 | Both fieldtypes resolve the API key via `StorageDriverInterface` injection — never `Addon::setting('api_key')`. |
| FT-04 | Both fieldtypes degrade gracefully when API key missing/invalid/unreachable — empty list, warning logged, no exception leaks to CP. |
| FT-05 | `email` is always available as a baseline mapping target in `MailerLiteFieldFieldtype` alongside live-fetched custom fields. |

### UAT Items (UAT-XX, Phase 3)

Source: `.planning/phases/03-cp-settings-fieldtypes/03-HUMAN-UAT.md`

| ID | Description | Status |
|---|---|---|
| UAT-01 | Live test-connection success path — paste sandbox token, expect inline "Connection successful." | Passed 2026-05-04. **Obsoleted by Phase 6 [[D-02]]** — test-connection feature dropped; UAT no longer reproducible in current build. |
| UAT-02 | Live test-connection error feedback — paste invalid key, expect "Invalid API key — double-check the value and try again." **Triggered the Phase 2 [[D-09]] retry-policy amendment (4xx → permanent, not just 422)** since MailerLite returns 401 for invalid bearer tokens. See `.planning/debug/resolved/uat-02-invalid-key-copy.md`. | Passed 2026-05-04 after service-adapter rewrite. **Obsoleted by Phase 6 [[D-02]]** — test-connection feature dropped. (The retry-policy amendment to Phase 2 [[D-09]] still applies — drove a real service-adapter fix that benefits the form-submit path.) |
| UAT-03 | MailerLite section renders on form edit screen — toggle, mapping repeater (`form_field` as text input per Phase 3 [[D-07]]), groups multi-select with live test group. | Passed 2026-05-04 |
| UAT-04 | Form save persistence round-trip — enable, add mapping, save, reload → config restored; submit form → subscriber lands in sandbox account. | Passed 2026-05-04 |

---

## Phase 4 — Activity Log + CP Forms UI

Source: `.planning/phases/04-activity-log-cp-forms-ui/04-CONTEXT.md`

### Decisions (D-XX, Phase 4)

| ID | Title | Decision | Reference |
|---|---|---|---|
| D-01 | Dashboard default sort | Default sort = failure count DESC (problems first), stable secondary sort by form name ASC. | 04-CONTEXT.md §Dashboard semantics |
| D-02 | Failure count = combined statuses | "Failure" in 24h count = permanent + transient combined. Single number, simple mental model. | 04-CONTEXT.md §Dashboard semantics |
| D-03 | Rolling 24-hour window | `WHERE created_at >= NOW() - INTERVAL 24 HOUR AND status IN ('permanent_failure', 'transient_failure')`. Never misleading-zero just past midnight. | 04-CONTEXT.md §Dashboard semantics |
| D-04 | No pagination v1 | Most Statamic sites have 5–20 forms total. Render all rows server-side, sortable client-side. Defer paginator until >50 forms reported. | 04-CONTEXT.md §Dashboard semantics |
| D-05 | Status badge palette | Green/amber/red for success / transient_failure / permanent_failure. Reuse Statamic's existing Badge component variants. | 04-CONTEXT.md §Activity log UX |
| D-06 | Truncated payload + modal | Truncated inline summary (~80 chars) + click-to-expand modal with full pretty-printed JSON. CP-07 redaction enforced at write-time — no re-redaction at read-time. | 04-CONTEXT.md §Activity log UX |
| D-07 | Inline retry button | Retry button inline at end of every failure row (both transient + permanent). No kebab menu. Success rows show no Retry button. | 04-CONTEXT.md §Activity log UX |
| D-08 | No confirm dialog on Retry | Click dispatches immediately; toast feedback. Retry is idempotent (upsert) and adds at most one new activity log row. | 04-CONTEXT.md §Activity log UX |
| D-09 | Dashboard empty state | Friendly empty state with "No MailerLite-enabled forms yet" + primary CTA linking to `/cp/forms`. | 04-CONTEXT.md §Empty states |
| D-10 | Activity log empty state | "No sync activity yet — submit a form to populate this view." Tells admin the table is empty by design. | 04-CONTEXT.md §Empty states |
| D-11 | Retry rate limit | 5/min per authenticated CP user via `RateLimiter::for('mailerlite-retry', ...)`. Mirrors Phase 3 [[D-11]] test-connection limiter. Mitigates [[T-04-RETRY-STAMPEDE]]. | 04-CONTEXT.md §Empty states |
| D-12 | 90-day auto-prune | Auto-prune activity log rows older than 90 days via scheduled Artisan command (`mailerlite:prune-activity-log`) registered via `Schedule::command(...)->daily()`. | 04-CONTEXT.md §Empty states |
| D-13 | Top-level MailerLite nav | Single top-level "MailerLite" CP nav entry lands on forms dashboard. Settings reachable from dashboard header link. Phase 3 nav under "Tools" is promoted. | 04-CONTEXT.md §CP nav structure |
| D-14 | Single configure mailerlite permission | Permission carries forward Phase 3 [[D-12]] — single permission for dashboard view, activity log view, retry, settings edit. View-only split deferred. | 04-CONTEXT.md §CP nav structure |
| D-15 | Hash-fragment focus pulse | Click-through from dashboard row → `/cp/forms/{form}/edit#mailerlite` + Vue `onMounted` watches `window.location.hash`, runs `scrollIntoView` + 1.5s `ring-2 ring-blue-500 ring-offset-2 rounded-md transition-all` pulse. Phase 5.1 updates the ring classes. | 04-CONTEXT.md §CP nav structure |
| D-16 | Nav icon `mailing-list` | Reuses Phase 3 Settings nav icon for visual continuity. | 04-CONTEXT.md §CP nav structure |

### Requirements (CP-XX)

| ID | Description |
|---|---|
| CP-01 | Top-level "MailerLite" CP nav item registered via `Nav::extend()`. |
| CP-02 | Forms list view shows every Statamic form with: name, enabled status, configured groups, last-sync timestamp, 24h failure count. |
| CP-03 | Clicking a form row opens that form's Statamic edit screen, focused on the MailerLite section added by `Form::appendConfigFields()`. |
| CP-04 | Per-form activity log view shows every sync attempt with timestamp, status, redacted payload, error message, and a retry button on failure rows. |
| CP-05 | Retry action dispatches a new `SyncSubscriberJob` using the activity log row's stored payload — does not re-run field mapping against potentially changed submission data. |
| CP-06 | All CP routes guarded by the `configure mailerlite` permission; super-users bypass. |
| CP-07 | Activity log payload writer redacts fields whose handles match `/password|token|secret|card|cvv/i` before persistence. |

### Code Review Findings (WR-XX, Phase 4)

Source: `.planning/phases/04-activity-log-cp-forms-ui/04-REVIEW.md`, `04-REVIEW-FIX.md`

| ID | Severity | Issue | Fix landed |
|---|---|---|---|
| BL-01 | Blocker | `last_sync` rendering treats UTC datetime as local time → wrong "X min ago" for any non-UTC operator. | `FormHealthSummary` normalizes `last_sync` to ISO-8601 UTC via `Carbon::parse(..., 'UTC')->toIso8601String()`. |
| WR-01 | Warning | Dashboard secondary sort direction inverts incorrectly under `desc` primary sort (default "failures DESC" case is the broken one). | Direction applied only to primary axis; stable secondary always-ASC by name. |
| WR-02 | Warning | Sortable table headers have no keyboard handler — keyboard-only users cannot sort. | Added `role="button" tabindex="0"` + `@keydown.enter`/`.space` handlers + `aria-sort`. |
| WR-03 | Warning | Payload truncation `<span>` is click-only with no keyboard/role — modal unreachable via keyboard. | Replaced with `<button type="button">` to gain native keyboard activation. |
| WR-04 | Warning | Retry endpoint dispatches the job even when the form's MailerLite sync is currently disabled — bypasses kill-switch contract. | RetryController honors current `$config['enabled']` flag and returns 422 if disabled. Also `throw $e` added after `$this->fail($e)` so direct callers see failure. |
| WR-05 | Warning | Activity log query has no LIMIT — single-form scan returns all rows since beginning of time. | `->limit(500)` cap on the ActivityController query to bound Inertia payload size. |
| WR-06 | Warning | Inconsistent `groups` validation between primary-sync and post-mapped retry paths — primary forwards malformed ints to SDK; retry silently drops them. | Both paths now use `array_values(array_filter($groupsRaw, 'is_string'))`. |
| WR-07 | Warning | `$row->submission_id ?? 'retry-'.$row->id` does not handle empty-string original IDs (`??` only triggers on null). | Replaced with `! empty($row->submission_id) ? ... : 'retry-'.$row->id`. |

---

## Phase 5 — Multi-Tenant Storage

Source: `.planning/phases/05-multi-tenant-storage/05-CONTEXT.md`

### Decisions (D-XX, Phase 5)

| ID | Title | Decision | Reference |
|---|---|---|---|
| D-01 | SUPERSEDED — Drivers dropped | Originally: ship both `SpatieDatabaseDriver` + `SpatieFileDriver` per ROADMAP TEN-01. SUPERSEDED by [[D-15]] + [[D-16]] — Phase 5 ships **neither** Spatie driver; all three enum cases resolve to `AddonYamlDriver`. | 05-CONTEXT.md §Driver scope |
| D-02 | Discrimination heuristic research-deferred | Researcher must verify Spatie v4's canonical "is multitenancy active" idiom (candidate: `config('multitenancy.tenant_database_connection_name')`). Resolved with [[D-13]]. | 05-CONTEXT.md §Driver scope |
| D-03 | SUPERSEDED — DB driver schema | Originally per-tenant `mailerlite_settings` table with `UsesTenantConnection`. SUPERSEDED by [[D-15]] — addon delegates to host's Statamic settings stack. | 05-CONTEXT.md §Storage location (SUPERSEDED) |
| D-04 | SUPERSEDED — First-write semantics | Originally `updateOrCreate`/`firstOrCreate` on every write. Moot per [[D-15]]. | 05-CONTEXT.md §Storage location (SUPERSEDED) |
| D-05 | Activity log per-tenant DB (TENTATIVE) | In Spatie DB mode, `mailerlite_activity_log` moves to per-tenant DB. `ActivityLogEntry` uses `UsesTenantConnection` trait dynamically (only when Spatie active). Migration split: `landlord/` + `tenant/`. Researcher confirmed (Option A) mode-aware routing. | 05-CONTEXT.md §Activity log connection |
| D-06 | ensureCurrentTenant() guard | Phase 4 controllers (`Dashboard`, `Activity`, `Retry`) gain defensive `ensureCurrentTenant()` guard at method entry — `if (! Tenant::current()) { abort(403); }`. Belt-and-braces; short-circuits in non-Spatie mode. | 05-CONTEXT.md §Activity log connection |
| D-07 | SUPERSEDED — File driver layout | Originally `SpatieFileDriver` per-tenant files at `storage/app/tenants/{id}/mailerlite/`. SUPERSEDED by [[D-16]]. | 05-CONTEXT.md §Storage layout (SUPERSEDED) |
| D-08 | SUPERSEDED — Symfony Yaml parsing | Moot per [[D-16]] — addon writes via Statamic's native settings facade, not direct file I/O. | 05-CONTEXT.md §Storage layout (SUPERSEDED) |
| D-09 | Job implements TenantAware | `SyncSubscriberJob` adds `implements TenantAware` (FQCN `Spatie\Multitenancy\Jobs\TenantAware`) alongside existing `ShouldQueue`. Additive change per Phase 2 [[D-06]]. | 05-CONTEXT.md §Job + tenant lifecycle |
| D-10 | Listener tenant-ID resolution | `SubmissionCreatedListener` resolves `tenantId` via `Tenant::current()?->id` when Spatie active, `null` otherwise. Single line change. | 05-CONTEXT.md §Job + tenant lifecycle |
| D-11 | spatie/laravel-multitenancy in require-dev | Add `spatie/laravel-multitenancy: ^4.0` to addon's `require-dev`. Tests boot real Spatie in Testbench with two tenant rows. Also drives the polyfill at `src/Compat/spatie-tenant-aware-polyfill.php` — optional-dep guarantee for hosts without Spatie installed. | 05-CONTEXT.md §Test harness |
| D-12 | Test base separation | Keep current `AddonTestCase` for Phase 1-4 / Mode A regressions; add `MultitenantTestCase` for Phase 5 tenant-aware tests. Prevents accidental Mode A regression under Spatie-boot context. | 05-CONTEXT.md §Test harness |
| D-13 | Detector heuristic refinement | With Spatie installed as dev-dep, `class_exists(Multitenancy::class)` returns true in EVERY test. Researcher verified canonical Spatie v4 "is multitenancy active" check; detector uses verified idiom against v4.1.1 vendor source. | 05-CONTEXT.md §Test harness |
| D-14 | No migration command v1.0 | No `mailerlite:migrate-to-multitenancy` command. README documents upgrade path: "set the API key + form configs per-tenant via the CP." | 05-CONTEXT.md §Onboarding |
| D-15 | PIVOT — Delegate DB mode to host | In Spatie DB mode, addon delegates per-tenant API key + form configs to host's Statamic settings stack via `AddonYamlDriver` (which writes via `Statamic\Facades\Addon::get(...)->settings()`). Host MUST install `statamic/eloquent-driver` + tenant-aware bindings (e.g. `concept7/statamic-multitenancy-eloquent`). | 05-CONTEXT.md §DB-mode delegation |
| D-16 | SpatieFileDriver dropped | `SpatieFileDriver` also dropped. All three enum cases resolve to `AddonYamlDriver`. Pure file-mode multi-tenant Spatie hosts NOT supported in v1.0 — documented limitation. | 05-CONTEXT.md §File-mode dropped |

### Requirements (TEN-XX)

| ID | Description |
|---|---|
| TEN-01 | When `spatie/laravel-multitenancy` is detected at boot, the addon resolves the matching storage driver automatically — host installs no addon-side switch. |
| TEN-02 | API key, per-form configs, and activity log entries are tenant-scoped — Tenant A's data is never readable from Tenant B's request or job context. |
| TEN-03 | `SyncSubscriberJob` re-applies tenant context inside `handle()` via Spatie's `TenantAware` middleware so storage reads resolve under the correct tenant. |
| TEN-04 | Addon installs and runs on plain Statamic with no `spatie/laravel-multitenancy` present — graceful fallback to `AddonYamlDriver`, no missing-class errors. |

---

## Phase 5.1 — CP Styling Refresh

Source: `.planning/phases/05.1-cp-styling-concept7-branding/05.1-CONTEXT.md`, `05.1-SPEC.md`

### Decisions (D-XX, Phase 5.1)

| ID | Title | Decision | Reference |
|---|---|---|---|
| D-01 | Statamic-shipped palette only | No custom CSS file, no addon Tailwind JIT, no CSS custom properties. Statamic CP's compiled CSS does not contain `indigo`/`violet`/`emerald`/`slate`/`zinc`. SPEC.md "indigo" choice superseded. | 05.1-CONTEXT.md §Accent delivery |
| D-02 | Accent palette = `purple` | Statamic CP ships `purple` with `light #e0b7ff`, DEFAULT `#c471ed`, dark `#a855cd`. Lavender-violet — closest "indigo-flavored" option. Vivid, distinct from Statamic's default `blue` (#43a9ff) and from semantic green/amber/red status badges. | 05.1-CONTEXT.md §Accent delivery |
| D-03 | Scope = `resources/js/cp/**/*.{vue,js}` | Faithful 1:1 swap across Vue + JS files. **Includes `cp/index.js`** (D-15 fragment-focus pulse). No new accent splashes, no accent removed. SPEC R1 acceptance grep widens to `*.{vue,js}`. | 05.1-CONTEXT.md §Accent delivery |
| D-04 | Token mapping table | `text-blue-600 → text-purple`, `dark:text-blue-400 → dark:text-purple-light`, `bg-blue-600 → bg-purple`, `hover:bg-blue-700 → hover:bg-purple-dark`, `border-blue-600 → border-purple`, `ring-blue-500 → ring-purple` (light) / `dark:ring-purple-light` (dark), `focus:ring-blue-500/{20,30,40} → focus:ring-purple/{20,30,40}`, `focus:border-blue-500 → focus:border-purple`, `focus:outline-blue-500 → focus:outline-purple`. D-15 pulse classes update; 1.5s duration unchanged. | 05.1-CONTEXT.md §Accent delivery |
| D-05 | Two ghost tokens, not one | SPEC.md flagged only `gray-850`; scout reveals `gray-50` also missing. Statamic's gray scale: `100, 200, 300, 400, 500, 600, 700, 750, 775, 800, 900, 950`. | 05.1-CONTEXT.md §Token cleanup |
| D-06 | `gray-50 → gray-100` | Used at 6 sites (table headers, table row hover, Settings Test connection button gradient stop, Activity payload modal `<pre>`). Closest semantic match. | 05.1-CONTEXT.md §Token cleanup |
| D-07 | `gray-850 → gray-800` + `gray-900` pair on Test button | Settings Test connection button uses `bg-gradient-to-b dark:from-gray-850 dark:hover:to-gray-850`. Cleanup: `dark:from-gray-800` for base + `dark:hover:to-gray-900` for hover — preserves "darker-on-hover" direction. | 05.1-CONTEXT.md §Token cleanup |
| D-08 | Light-mode hover delta correction | When `to-gray-50 → to-gray-100`, existing `hover:to-gray-100` collapses (no visible delta). Adjust hover `to-gray-100 → hover:to-gray-200`. Preserves visible darken-on-hover symmetrically with [[D-07]]. | 05.1-CONTEXT.md §Token cleanup |
| D-09 | Inter already loaded by Statamic | `vendor/statamic/cms/resources/css/core/fonts.css` self-hosts Inter Variable; Tailwind `font-sans` resolves to `['Inter var', '-apple-system', ...]`. **SPEC R2 satisfied without explicit work.** No Google Fonts import, no `@font-face`, no `font-sans` class additions. | 05.1-CONTEXT.md §Inter font |
| D-10 | Full planner latitude within SPEC | Planner fixes additional inconsistencies (mixed border weights, irregular padding, inconsistent shadow tokens) discovered during implementation, within SPEC R4–R7. Per-file atomic commits. | 05.1-CONTEXT.md §Planner latitude |

### SPEC Requirements (SPEC-RX)

Source: `.planning/phases/05.1-cp-styling-concept7-branding/05.1-SPEC.md`

| ID | Requirement | Acceptance |
|---|---|---|
| SPEC-R1 | Accent color swap: all `*-blue-*` Tailwind tokens in the three Vue files replaced with `*-purple-*` equivalents (CONTEXT [[D-02]] supersedes the SPEC's original "indigo"). | `grep -rE 'text-blue-|bg-blue-|ring-blue-|border-blue-|from-blue-|to-blue-|outline-blue-|focus:.*-blue-' addons/concept7/statamic-mailerlite/resources/js/cp/` returns 0 lines (scope widened to `*.{vue,js}` per [[D-03]]). |
| SPEC-R2 | Inter font applied: the three CP pages render with Inter as their primary font. | DevTools Computed panel for body shows `font-family` resolving to `Inter` on each page. **Satisfied without work per [[D-09]] — Statamic CP self-hosts Inter Variable.** |
| SPEC-R3 | Color token cleanup: all ad-hoc shades outside Statamic's gray scale replaced with on-scale tokens. | `grep -rE '(from|to|via|bg|text|border|ring|outline)-gray-850' returns 0 lines; same grep against any other off-scale shade returns 0. Includes `gray-50` per [[D-05]]. |
| SPEC-R4 | Typography hierarchy unified: heading and body sizes/weights/tracking consistent across the three pages. | Reviewer samples two H1-equivalent headings and two body paragraphs per page (6 H1 + 6 body samples across 3 pages); each role's three samples render identical font-size + weight + letter-spacing in DevTools Computed view. |
| SPEC-R5 | Borders, radius, and shadow refined: container borders soften, radii bump to `≥ rounded-lg`, card shadows layer. | Every top-level card/table wrapper across the three pages uses one chosen radius token (≥ `rounded-lg`) and one chosen shadow token; no card uses `rounded-md` + bare `shadow-sm` after the change. |
| SPEC-R6 | Spacing scale normalized: padding inside cards, table cells, page headers uses uniform scale. | Reviewer samples outermost page container, first top-level card, and first table cell on each of the three pages; the three corresponding samples across pages use the same Tailwind padding utility classes. |
| SPEC-R7 | Dark mode parity: every visual change preserves both light and dark mode at equal polish. | Every screenshot in the 26-screenshot verification set captured in BOTH light and dark mode; reviewer signs off both modes per surface. |
| SPEC-R8 | Build pipeline produces fresh manifest: `npm run build` from addon dir rebuilds Vite bundle AND republishes into host's `public/vendor/statamic-mailerlite/build/`. | After build, `diff <(jq . addons/concept7/statamic-mailerlite/public/build/manifest.json) <(jq . public/vendor/statamic-mailerlite/build/manifest.json)` returns 0; host CP loads new bundle (no stale-bundle white-screen / Inertia component-not-found error). |

---

## Phase 6 — Test Suite + Distribution

Source: `.planning/REQUIREMENTS.md` §Distribution & Quality, `.planning/ROADMAP.md` §Phase 6

### Decisions (D-XX, Phase 6)

Pre-distribution refactor decisions captured during the Phase 6 readiness pass (Commits A "drop multi-tenancy", B "use Statamic's native addon-settings blueprint", D "file-backed activity log", and E "submissions-as-source-of-truth activity log" against the marketplace target repo `f/js/gsd-mailerlite`).

| ID | Title | Decision | Reference |
|---|---|---|---|
| D-01 | Drop multi-tenancy from v1.0 | Phase 5's multi-tenant pivot (TEN-01..04, all Phase 5 D-XX, `TenancyDetector`, `StorageMode` enum, `EnsuresCurrentTenant` trait, polyfill, `MultitenantTestCase`, tenant migrations directory) is removed from the marketplace build. Single-mode addon shipping `AddonYamlDriver` only. Rationale: scope tightening for a v1.0 marketplace release; Spatie multi-tenant deployments are a v1.x feature. | Commit A on `concept7/statamic-mailerlite#3` (`c3ee0ed refactor: drop multi-tenancy support`) |
| D-02 | Statamic native addon-settings blueprint | Custom Inertia/Vue settings page (Phase 3 [[D-01]]) replaced by `resources/blueprints/settings.yaml` — Statamic auto-discovers this and renders the API-key field under Tools → Addons → MailerLite. Removed: `SettingsController.php`, `EditPage.vue`, three settings routes, `mailerlite-test-connection` rate limiter + registration, the `Crypt::encryptString`/`decryptString` boundary in `AddonYamlDriver`. Field uses `input_type: password` for visual masking only — values persist plaintext (see [[T-PLAINTEXT-API-KEY]]). Per colleague review: a Statamic addon should use the framework's standard pattern. | Commit B on `concept7/statamic-mailerlite#3` (per Commit B's message); `https://statamic.dev/addons/building-an-addon#settings` |
| D-03 | Plaintext API key at rest | Driver's `saveApiKey()` / `getApiKey()` write/read raw values; no encryption layer. Consequence of [[D-02]] — Statamic's native settings UI does not encrypt, and round-trip consistency forces the driver to match. Supersedes Phase 1 [[D-05]], [[D-06]], and [[STOR-04]]. Mitigation is operational, not code-level: README documents the requirement to lock down `resources/addons/` file permissions. | Commit B message; [[T-PLAINTEXT-API-KEY]] |
| D-04 | SUPERSEDED — File-backed activity log (JSONL) | Originally: `mailerlite_activity_log` DB table replaced by JSON Lines at `storage/app/concept7/mailerlite/activity-log.jsonl`; `ActivityLogStore` owned file I/O (append with `LOCK_EX`, rewrite-for-prune); `PruneActivityLogCommand` scheduled daily for retention. SUPERSEDED by [[D-05]] — per colleague review: a Statamic addon should derive activity state from existing Submission records, not maintain a parallel store. The intermediate JSONL state never reached customers (landed and superseded within the same pre-distribution pass). | Commit D superseded by Commit E on `concept7/statamic-mailerlite#3` |
| D-05 | Submissions-as-source-of-truth activity log | Activity log persisted as a `mailerlite_sync.attempts[]` block on each Statamic form Submission YAML (Multi-attempt — Option B). Schema per attempt: `{id, attempted_at, status, payload, error_message}`. Removed: `ActivityLogStore`, `PruneActivityLogCommand`, the provider's `schedule()` method, the `storage/app/concept7/mailerlite/activity-log.jsonl` file path. `ActivityLogEntry` becomes a read-side projection DTO with `forSubmission()`, `forForm()`, `all()`, and `find($id, $formHandle = null)` factories that iterate Statamic form/submission API. `ActivityLogger::log()` writes via `Form::find($formHandle)->submission($submissionId)->set('mailerlite_sync', ...)->save()`. Five consumers refactored: `ActivityLogger`, `FormHealthSummary` (groupBy now flattens cross-form submission iteration), `ActivityController` (uses `forForm()` for efficiency), `RetryController` (uses `find($id, $formHandle)` scoped lookup — also hardens [[T-04-IDOR]] structurally), `SyncSubscriberJob` finally block (call site unchanged; logger absorbs the storage swap). **Design constraint:** forms with `store: false` get no activity log entries (no on-disk submission to annotate); logger warns and skips. Supersedes Phase 6 [[D-04]] and Phase 2 [[D-16]], [[D-17]] (amended again — `tenant_id` dropped at D-01, then in-attempt schema at D-05), [[D-21]]. | Commit E on `concept7/statamic-mailerlite#3`; colleague's review (2026-05-20: "use submissions"); [[T-LOG-WRITE-FAILURE]] |

### Requirements (DIST-XX)

| ID | Description |
|---|---|
| DIST-01 | Pest 4 test suite covers all three storage drivers, `MailerLiteService`, `SyncSubscriberJob`, listeners, fieldtypes, CP routes, and a tenant-isolation integration test asserting Tenant A's key is never used in Tenant B's job. |
| DIST-02 | Larastan / PHPStan passes clean at level 5. |
| DIST-03 | Pint-formatted PSR-12 across `src/` and `tests/`. |
| DIST-04 | README replaces the Spatie skeleton placeholder with installation, configuration, multi-tenant setup, and screenshots. |
| DIST-05 | `composer.json` `extra.statamic` block populated for Marketplace listing (name, description, marketing copy). |
| DIST-06 | Marketplace license check stub exists at a known integration point — no enforcement yet, but the seam is in place to wire actual validation in v1.x. |
| DIST-07 | `composer.json` set to `minimum-stability: stable` (currently `dev` in skeleton) before any Marketplace submission. |

---

## Threats (T-XX) — cross-phase

Source: phase CONTEXT.md `<threats>` blocks + phase PLAN.md threat tables

| ID | Threat | Mitigation | Phase | File(s) where mitigation lives |
|---|---|---|---|---|
| T-04-IDOR | A retry call references an activity log entry whose `form_handle` belongs to a different form (URL parameter tampering). | `RetryController` asserts `$entry->form_handle === $formHandle` before dispatch; mismatched → 404. | Phase 4 | `src/CP/RetryController.php` |
| T-04-NAV-LEAK | Top-level "MailerLite" nav entry visible to users without the `configure mailerlite` permission — leaks addon presence + invites permission-check tampering. | Nav entry gated by `Nav::extend(...)->can('configure mailerlite')` so it doesn't render for unauthorized users. | Phase 4 | `src/StatamicMailerLiteServiceProvider.php` (registerCpNav) |
| T-04-RETRY-STAMPEDE | Rage-clicking Retry during MailerLite outages floods the queue with redundant jobs and burns MailerLite quota. | `RateLimiter::for('mailerlite-retry', ...)` 5/min/user ([[D-11]] Phase 4) + route `throttle:mailerlite-retry` middleware. Returns 429 with toast copy. | Phase 4 | `src/StatamicMailerLiteServiceProvider.php`, `src/CP/RetryController.php` |
| T-API-KEY-IN-INERTIA-PROP | OBSOLETED by Phase 6 [[D-02]] — no Inertia settings page ships in v1.0; Statamic's native settings UI is the entry point. Original mitigation: Vue page's input empty on load; controller never sent `apiKey` as Inertia prop. | n/a | Phase 3 | (removed in Commit B — `SettingsController.php` + `EditPage.vue` deleted) |
| T-API-KEY-LEAK-IN-VALIDATION-ERROR | OBSOLETED by Phase 6 [[D-02]] — custom Laravel validation rule deleted with `SettingsController`. Statamic's native settings form owns validation; messages do not echo submitted values. | n/a | Phase 3 | (removed in Commit B) |
| T-DECRYPT-FAIL-LEAK | OBSOLETED by Phase 6 [[D-02]] — no decryption step; `getApiKey()` returns raw stored string. Rotated-`APP_KEY` / manual-edit failure modes no longer exist. | n/a | Phase 1 | (no Crypt call in `AddonYamlDriver.php` after Commit B) |
| T-FT-CACHE-CROSS-TENANT | Per-request cache in fieldtypes (Phase 3 [[D-15]]) keyed only by endpoint would leak prior tenant's fields/groups into second tenant's CP on a tenant-switch mid-request. | Cache key includes `sha256(api_key)` so different keys produce different cache buckets. Phase 5 multi-tenant work hardens further. | Phase 3 | `src/Fieldtypes/MailerLiteFieldFieldtype.php`, `src/Fieldtypes/MailerLiteGroupFieldtype.php` |
| T-MASS-ASSIGNMENT | `FormSavedListener` persisting full form data collection allows operator-controlled keys to bleed into addon storage → injection / unexpected storage schema. | Listener extracts only the MailerLite-section subset (`enabled`, `fields`, `groups`); persisting the full form data collection is prohibited. Phase 3 [[D-19]] + [[D-20]]. | Phase 3 | `src/Listeners/FormSavedListener.php` |
| T-TEST-CONNECTION-LOCKOUT | OBSOLETED by Phase 6 [[D-02]] — test-connection endpoint removed; no quota-burn surface remains. The Phase 4 retry limiter (`mailerlite-retry`, [[T-04-RETRY-STAMPEDE]]) is a separate mitigation and stays. | n/a | Phase 3 | (limiter + registration removed in Commit B) |
| T-PLAINTEXT-API-KEY | API key stored plaintext in `resources/addons/{slug}.yaml` after the Phase 6 [[D-02]] encryption removal — any process / user with read access to that file can exfiltrate the key. | **Operational, not code-level:** README documents the requirement to lock down `resources/addons/` file permissions (`chmod 600` + correct owner). No runtime mitigation — it's an explicit v1.0 tradeoff to use Statamic's native settings stack. | Phase 6 (accepted) | `README.md` (security notes), `resources/blueprints/settings.yaml` (uses `input_type: password` for visual masking only) |
| T-FIELDTYPE-EXCEPTION-LEAK | A network blip during CP page render would render form-edit screen with 500 error if fieldtype SDK calls weren't caught. | Both fieldtypes wrap SDK call in `try { ... } catch (MailerLiteValidationException|MailerLiteHttpException $e) { Log::warning(...); return []; }`. Phase 3 [[D-17]] / [[FT-04]]. | Phase 3 | `src/Fieldtypes/MailerLite*Fieldtype.php` |
| T-PERMISSION-BYPASS-VIA-DIRECT-ROUTE | If route registration forgets the `configure mailerlite` permission middleware, regular CP user could hit `/cp/mailerlite/settings` and read the API key. | Middleware on route group enforces; integration test asserts 403 for non-permitted user. Phase 3 [[D-12]]. | Phase 3 | `routes/cp.php`, `src/StatamicMailerLiteServiceProvider.php` |
| T-FIELDTYPE-EAGER-FETCH-ON-LIST-PAGE | If `getIndexItems()` runs on every form-list page render, each list-page load makes a MailerLite API call → quota burn. | Researcher verified Relationship fieldtypes are NOT eager-fetched in list views — only on form-edit screen. No further mitigation needed. | Phase 3 | (research verdict — see 03-RESEARCH.md) |
| T-TENANT-LEAK-VIA-SINGLETON | `singleton()` binding of `StorageDriverInterface` would survive across requests/jobs → Tenant A's driver instance reads Tenant B's data. | `scoped()` binding ([[STOR-03]]) — `forgetScopedInstances()` produces fresh instance between requests/jobs. ContainerBindingTest pins this. | Phase 1 | `src/StatamicMailerLiteServiceProvider.php` (register) |
| T-FACADE-CACHE-LEAK | A future Facade over the storage driver would cache the resolved instance across jobs (laravel/framework#43151) and leak tenant context. | Structural absence: no Facade exists for `StorageDriverInterface`. Driver resolved via `app(...)` or constructor injection only. Test asserts no `abstractAliases` entry. | Phase 1 | `src/Storage/` (no Facades subdir) |
| T-WRITE-FAILURE-SILENT | `saveApiKey` / `saveFormConfig` silently swallowing persistence errors → operator sees nothing while writes vanish. | [[D-13]] loud-write: `catch (Throwable $e)` re-throws as `MailerLiteStorageException` with `previous: $e`. | Phase 1 | `src/Storage/AddonYamlDriver.php`, `src/Storage/Exceptions/MailerLiteStorageException.php` |
| T-SHAPE-VALIDATION-BYPASS | `saveFormConfig` accepting malformed `$data` → bad data persisted, breaks downstream consumers. | Accepted at storage layer per [[D-14]] — Phase 3 repository/fieldtype layer owns runtime validation. Phase 2 [[CR-02]] adds defensive check in `mapFields()`. | Phase 1 (accepted) / Phase 2 (defensive) | `src/Sync/SyncSubscriberJob.php` (mapFields) |
| T-DETECTOR-FALSE-POSITIVE-IN-TESTS | With Spatie installed as dev-dep, `class_exists(Multitenancy::class)` returns true in EVERY test → routes Mode A tests through Spatie branch and breaks Phase 1-4 regression coverage. | Researcher verified canonical Spatie v4 "is multitenancy active" check; detector uses verified idiom (not `class_exists`). Phase 5 [[D-13]]. | Phase 5 | `src/Storage/TenancyDetector.php` |
| T-TENANT-LEAK-VIA-CONTAINER-CACHE | Driver instance survives across tenant boundaries inside queue worker handling Tenant A then Tenant B in sequence. | `scoped()` binding ([[STOR-03]]) verified by two-tenant fixture integration test asserting no API-key bleed. | Phase 5 | `src/StatamicMailerLiteServiceProvider.php` |
| T-MISSING-TENANT-MIGRATION | Operators forget `tenants:artisan migrate` after addon install → activity log table absent on tenant DB. | README documents the command; `SpatieDatabaseDriver` lenient-read returns `''` when table missing. *(Moot after [[D-15]] pivot — no addon-side Spatie driver ships; lenient-read continues via `AddonYamlDriver`.)* | Phase 5 (moot) | n/a |
| T-FILE-DRIVER-PATH-TRAVERSAL | `Tenant::current()->id` contains `../` → file path escapes tenant directory. | Moot per [[D-16]] — no SpatieFileDriver ships in v1.0. | Phase 5 (moot) | n/a |
| T-FILE-MODE-SETTINGS-LEAK | On pure-file-mode multi-tenant Spatie hosts (no eloquent-driver, no per-tenant Statamic boot), settings write to shared `resources/addons/{slug}.yaml` and leak across tenants. | Accepted as v1.0 limitation per [[D-16]]; documented in README. Not detected at runtime. | Phase 5 (accepted) | README (Phase 6 deferred) |
| T-ENCRYPTED-CAST-FALLBACK | If `'encrypted'` Eloquent cast misbehaves (APP_KEY rotation between writes/reads), reads must degrade to `''` not throw. | Same lenient-read promise as [[D-06]] for the DB-cast path. *(Moot after [[D-15]] pivot — addon delegates to host's settings stack.)* | Phase 5 (moot) | n/a |
| T-ACTIVITY-LOG-DOUBLE-MIGRATION | OBSOLETED by Phase 6 [[D-04]] / [[D-05]] — no migration ships in v1.0; activity log lives on the submission YAML. The whole migrations-discovery question goes away. | n/a | Phase 5 (moot) | (database/ directory removed in Commit D; standalone activity store removed in Commit E) |
| T-LOG-WRITE-FAILURE | Activity log write fails mid-`finally`-block (Submission `save()` raises — disk full, host gone, permissions changed at runtime) — the exception would propagate to the HTTP form-submit response and the submitter would see a 500. | `SyncSubscriberJob` wraps the logger call in a try/catch inside the existing finally — on failure, emits `Log::warning('MailerLite activity log write failed — submission sync outcome not persisted', $context)` with `form_handle`, `submission_id`, `sync_status`, `log_error`. Submitter still sees success. Same degrade-arm worked DB-backed (Phase 2), file-backed JSONL (Phase 6 [[D-04]]), and now submission-annotation (Phase 6 [[D-05]]). Regression covered by two Pest tests in `SyncSubscriberJobTest.php` that throw on the FakeSubmission's `save()`. | Phase 6 | `src/Sync/SyncSubscriberJob.php` (finally arm), `tests/Sync/SyncSubscriberJobTest.php` (two regression tests) |

### Plan-level threat IDs (Phase 1)

These appear in Phase 1 plan threat tables but are scoped to individual plans rather than reused cross-phase:

| ID | Origin | Disposition |
|---|---|---|
| T-PHASE1-PLAN01-01..04 | `01-01-PLAN.md` plan-01 threat table | Plan-scoped — composer.json integrity, auth tokens, symlink loops, skeleton stache override. All accepted or mitigated within plan-01 acceptance criteria. |
| T-PHASE1-PLAN02-01..03 | `01-02-PLAN.md` plan-02 threat table | Plan-scoped — interface contract drift (mitigated by `InterfaceContractTest`), exception message info leak (accepted), DoS via TenancyDetector throw (accepted as intended). |

---

## How to use this doc

In code comments, replace verbose explanations with short references. **Always cite the phase** because codes reset per phase (D-11 in Phase 2 is unrelated to D-11 in Phase 4).

```diff
- // D-11 stateless: a fresh SDK client is constructed per call. NO instance state.
- // Constructing the SDK client only sets headers/endpoints (cheap); zero benefit to
- // caching. Phase 5 multi-tenant workers handle Tenant A's job followed by Tenant
- // B's job in the same process — no client persists between calls so no leakage
- // surface exists.
+ // Stateless per call — see documentation.md § Phase 2 D-11.
```

```diff
- // mitigates T-04-RETRY-STAMPEDE: a frustrated admin rage-clicking Retry on 50
- // failure rows during a MailerLite outage would otherwise dispatch 50 redundant
- // jobs in seconds, burning the queue + MailerLite API quota.
+ // Mitigates T-04-RETRY-STAMPEDE — see documentation.md § Threats.
```

```diff
- // D-09 + T-API-KEY-LEAK-IN-VALIDATION-ERROR — Laravel ships :input replacement
- // in validation error messages, which would echo the submitted API key back to
- // the user in the error toast → key surfaces in browser dev tools / screenshots.
- // Use :attribute (the field name) only, NEVER :input (the submitted value).
+ // See documentation.md § Phase 3 D-09 + § Threats T-API-KEY-LEAK-IN-VALIDATION-ERROR.
```

### Cross-references and aliases

- `[[D-XX]]` style intra-document links point to decisions within the **same phase context** unless the link sits inside a `Phase 5` row and explicitly says "Phase 1 [[D-02]]" etc.
- Requirement codes (`STOR-XX`, `SYNC-XX`, `SET-XX`, `FT-XX`, `FORM-XX`, `CP-XX`, `TEN-XX`, `DIST-XX`) are globally unique across phases and do not reset.
- Threat codes (`T-XX`) are globally unique and listed together in the §Threats section.
- SPEC requirements (`SPEC-RX`) only exist for Phase 5.1.
- Code review findings (`CR-XX`, `WR-XX`, `BL-XX`) are phase-scoped — always cite the phase.

### Adding new codes

When a new decision, threat, requirement, or review finding is captured in a phase CONTEXT.md / SPEC.md / REVIEW.md, add a single-line row here referencing the phase artifact. Keep this doc strictly as a lookup — multi-paragraph rationale stays in the canonical planning files.
