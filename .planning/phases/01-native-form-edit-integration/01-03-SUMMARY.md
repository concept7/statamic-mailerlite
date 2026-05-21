---
phase: 01-native-form-edit-integration
plan: 03
subsystem: listener-refactor-and-feature-tests
tags:
  - statamic
  - addon
  - listener
  - testing
  - pest
requires:
  - 01-01
  - 01-02
provides:
  - "Refactored SubmissionCreatedListener that reads MailerLite config inline from the form record"
  - "Pest feature coverage of all six ROADMAP success criteria"
  - "Test harness that boots Statamic addons under Orchestra Testbench without requiring vendor install"
affects:
  - src/Listeners/SubmissionCreatedListener.php
tech-stack:
  added: []
  patterns:
    - "FakeAddonManifest stand-in for vendor/composer/installed.json under testbench"
    - "Per-test temp forms directory via config('statamic.forms.forms')"
    - "Addon settings yaml written under resource_path('addons/<slug>.yaml') (resource_path is not overridable in Laravel 12)"
    - "Reflection-based private-property reads to assert CreateSubscriberJob constructor args without modifying the locked job"
key-files:
  created:
    - tests/FakeAddonManifest.php
    - tests/Feature/MailerLiteSectionTest.php
    - tests/Feature/MailerLitePersistenceTest.php
    - tests/Feature/SubmissionCreatedListenerTest.php
  modified:
    - src/Listeners/SubmissionCreatedListener.php
    - tests/TestCase.php
  deleted: []
decisions:
  - "Listener narrows api key with is_string($apiKey) before the blank() check — Settings::get returns mixed, and Larastan won't narrow blank() alone enough to type-match the job's string $apiKey parameter"
  - "Section assertion uses Form::extraConfigFor() (Option B) — Form::find()->blueprint() reads the form's submission blueprint, not the configure blueprint, so Option A from the plan would not work"
  - "extraConfigFor keys the appended sections by Str::snake(displayTitle) — 'MailerLite' becomes 'mailer_lite' (not 'mailerlite' as the plan implicitly suggested)"
  - "Persistence test writes via $form->set(key, value)->save() — the canonical writer path, since Form's ContainsData trait exposes set()/get()/data()/merge()"
  - "Reflection used to read CreateSubscriberJob's private $submissionData / $fieldMapping / $subscriberGroups / $apiKey properties — the job is locked per CONTEXT.md and must not be modified"
  - "FakeAddonManifest registered in getEnvironmentSetUp (between RegisterProviders and BootProviders) so AddonServiceProvider::getAddon() finds the addon when Statamic::booted callbacks fire"
  - "Addon settings live at resource_path('addons/statamic-mailerlite.yaml') in tests — Laravel 12 removed useResourcePath(), so we accept the workbench resources/ pollution and clean it up in tearDown"
metrics:
  duration_minutes: 35
  completed_date: 2026-05-21
requirements:
  - R2
  - R3
  - R4
  - NF1
  - NF2
  - NF3
  - NF4
---

# Phase 01 Plan 03: Refactor listener + Pest feature tests + tooling gate — Summary

Wave 3 of the Walking Skeleton. The SubmissionCreatedListener is refactored to read config inline from the form record (no more deleted-Stache reference), three Pest feature files cover every ROADMAP success criterion, and the full tooling gate (pest + phpstan + pint) is green end-to-end for the first time since plan 01-01 deleted the legacy surface.

## What was done

### Task 1 — Refactor SubmissionCreatedListener (commit `928c8f7`)

Rewrote `src/Listeners/SubmissionCreatedListener.php` per the "Listener refactor" section of CONTEXT.md:

- Dropped the `FormConfigRepository` constructor parameter (the class was deleted in plan 01-01) and its `use` import.
- The class now has no constructor at all (preferring omission over an explicit empty one).
- `handle(SubmissionCreated $event): void` reads inline from `$event->submission->form()`:
  - `$enabled = $form->get('enabled');`
  - `$mappings = $form->get('mappings');`
  - `$groups = $form->get('groups');`
- Strict-comparison early-returns in the locked order:
  - `if ($enabled !== true) { return; }`
  - `if (! is_array($mappings) || $mappings === []) { return; }`
  - `$apiKey = Addon::get('concept7/statamic-mailerlite')->setting('api_key'); if (! is_string($apiKey) || blank($apiKey)) { return; }`
- Dispatch via the `dispatch()` helper:
  ```php
  dispatch(new CreateSubscriberJob(
      submissionData: $event->submission->data()->all(),
      fieldMapping: array_values($mappings),
      subscriberGroups: is_array($groups) ? array_values($groups) : [],
      apiKey: $apiKey,
  ));
  ```
- Final line count: 42 lines (within the plan's "~25–30" budget once the `declare(strict_types=1)` header, namespace, imports, blank lines, and PSR-12 trailing brace are counted).

### Task 2 — Add Pest feature tests (commit `2df5b37`)

**`tests/TestCase.php` rework**:
- `getEnvironmentSetUp` now:
  - Creates a per-test temp directory under `sys_get_temp_dir()/statamic-mailerlite-<uniqid>/` with `forms/` and `addons/` subdirectories.
  - Points `config('statamic.forms.forms')` at the temp forms directory so each test gets an isolated forms store.
  - Replaces the bound `Statamic\Addons\Manifest` instance with `FakeAddonManifest` (see below), and clears the `AddonRepository` resolved instance so the Facade re-reads it.
- `tearDown` removes the temp directory and the `resource_path('addons/statamic-mailerlite.yaml')` file.
- New helper `setAddonApiKey(?string $apiKey)` writes (or deletes) the addon settings yaml so tests can drive the api-key state.

**`tests/FakeAddonManifest.php`** (new):
- Subclasses `Statamic\Addons\Manifest` and overrides `addons()` to return a single fake package matching this addon's `id` / `slug` / `namespace` / `provider`. The real Manifest reads from `vendor/composer/installed.json`, but the package-under-test is loaded as an Orchestra Testbench workbench provider, NOT a real vendor install — so `Addon::all()` is empty without this stand-in. With it in place, `AddonServiceProvider::getAddon()` finds the addon, `Statamic::runBootedCallbacks()` fires `bootAddon()`, and `Form::appendConfigFields(...)` actually runs in tests.

**`tests/Feature/MailerLiteSectionTest.php`** — covers ROADMAP criterion 1:
- Three `it(...)` tests:
  1. The section is appended to a real form's configure page (asserts `Form::extraConfigFor('any_form')` has the `mailer_lite` key and its `display` is `'MailerLite'`).
  2. The three top-level fields are registered with the correct types (`toggle` + `replicator` + `mailerlite_group`) and `enabled.default === false`.
  3. The mapping replicator's `main` set contains a `mapping` sub-set with the two locked sub-fields (`form_field` text and `mailerlite_field` mailerlite_field with `max_items: 1`).

**`tests/Feature/MailerLitePersistenceTest.php`** — covers ROADMAP criterion 2:
- Two `it(...)` tests:
  1. Saving a form persists `enabled` / `mappings` / `groups` flat — re-fetching the form via `Form::find()` returns the values via `$form->get('enabled')` etc.
  2. The raw YAML file (`file_get_contents($form->path())`) contains the keys at the top level — explicitly asserts the YAML does NOT contain `"\nmailerlite:"` (the locked persistence model from CONTEXT.md).

**`tests/Feature/SubmissionCreatedListenerTest.php`** — covers ROADMAP criteria 3 + 4:
- `beforeEach(fn () => Queue::fake())` runs before every test.
- Three module-level helpers:
  - `makeMailerLiteForm(string $handle, ?bool $enabled, ?array $mappings, ?array $groups = null)` — creates and saves a form with optional set() calls for each key.
  - `fireSubmissionCreated(FormContract $form, array $data)` — builds a real `Submission` via `$form->makeSubmission()->data($data)` and dispatches `event(new SubmissionCreated($submission))`.
  - `readJobProperty(CreateSubscriberJob $job, string $property): mixed` — uses `ReflectionProperty` to read the job's private constructor args without modifying the locked job class.
- Six `it(...)` tests:
  1. Happy path — enabled=true + api key + mapping + group → dispatches once with the expected `submissionData` / `fieldMapping[0].form_field` / `fieldMapping[0].mailerlite_field` / `subscriberGroups` / `apiKey`.
  2. No-op: enabled=false.
  3. No-op: api key blank (yaml not written).
  4. No-op: mappings is the empty array.
  5. No-op: mappings is missing entirely (form never had the MailerLite section configured — `$form->get('mappings')` returns null).
  6. No-op: enabled key is missing (covered by the `if ($enabled !== true)` guard — null fails the strict comparison).

### Task 3 — Tooling gate (no commit — verification only)

All three gates green from the repo root:

| Command | Exit code | Last line |
|---|---|---|
| `vendor/bin/pest` | 0 | `Tests: 13 passed (41 assertions)` |
| `vendor/bin/phpstan analyse` | 0 | `[OK] No errors` |
| `vendor/bin/pint --test` | 0 | `{"tool":"pint","result":"passed"}` |

The phpstan baseline is still empty (NF3 satisfied).

## Output requirements (from plan `<output>` section)

| Item | Value |
|---|---|
| Refactored listener line count | 42 lines (`src/Listeners/SubmissionCreatedListener.php`) |
| Section-assertion API used | **Option B — `Form::extraConfigFor($handle)`**. Option A (`Form::find()->blueprint()->hasField(...)`) does NOT surface `appendConfigFields` content — `Form::blueprint()` returns the form's submission blueprint (`Blueprint::find('forms.'.$handle)`), which is separate from the configure-page blueprint. |
| Persistence write-path API | **`$form->set('key', $value)` chained with `$form->save()`**. The Form class uses the `ContainsData` trait which exposes `set()` / `get()` / `data()` / `merge()` — `$form->data($form->data()->merge([...]))` would also work, but `set()` is the more explicit canonical writer. |
| Addon-setting write API in tests | **Direct yaml file write to `resource_path('addons/<slug>.yaml')` via the `setAddonApiKey` helper**. `Addon::get(...)->settings()->set([...])` only mutates an in-memory Settings object and does not persist; `find()` re-reads from disk on every call. Writing the yaml directly is the only path that makes `Addon::setting('api_key')` see the test value across separate `Addon::get(...)` calls. |
| Private-property read approach | **`ReflectionProperty::getValue($job)` inside the Queue::assertPushed closure**. The plan suggested either reflection or a temporary public accessor; CONTEXT.md locks `CreateSubscriberJob` as unchanged, so reflection is the only acceptable path. |
| `vendor/bin/pest` last line | `Tests: 13 passed (41 assertions) — Duration: 0.36s` |
| `vendor/bin/phpstan analyse` last line | `[OK] No errors` |
| `vendor/bin/pint --test` last line | `{"tool":"pint","result":"passed"}` |

## Claude's Discretion decisions

| Decision | Choice | Rationale |
|---|---|---|
| `setting('api_key')` narrowing | **`is_string($apiKey) \|\| blank($apiKey)` guard** | `Settings::get(): mixed` returns mixed, and Larastan won't narrow `blank()` enough on its own. The plan said "use `blank()`" — kept as the second check; added `is_string()` first to satisfy phpstan against the `CreateSubscriberJob::__construct(..., string $apiKey)` signature without resorting to a `(string)` cast (which the deviation rules forbid). |
| TestCase forms-dir isolation | **Per-test temp dir via `sys_get_temp_dir().'/statamic-mailerlite-'.uniqid()`** | Matches the plan's suggested approach. Pest doesn't expose an in-memory Forms helper, so the disk path with a `tearDown` cleanup is the canonical isolation pattern. |
| Addon-discovery stand-in | **`FakeAddonManifest` subclass with hardcoded `addons()` array** | Cleanest hook into Statamic's addon-discovery pipeline. Alternatives considered: (1) mocking `AddonRepository` directly — brittle, multiple methods would need stubbing; (2) writing a fake `vendor/composer/installed.json` — too invasive, mutates a real vendor file. Subclassing `Manifest` and binding it as the singleton instance is single-file and reusable. |
| `tearDown` resource-path cleanup | **`unlink(resource_path('addons/statamic-mailerlite.yaml'))`** | Laravel 12 removed `useResourcePath()` and `resource_path()` is hardcoded to `basePath('resources')`. We write to the testbench workbench `resources/` directory and clean up our one file. The directory itself is preserved (other tests may use it). |
| Section key naming | **`'mailer_lite'`** | Discovered empirically: `Form::extraConfigFor()` keys sections by `Str::snake($displayTitle)` (see `vendor/statamic/cms/src/Forms/FormRepository.php` line 108). For `'MailerLite'` that snake-cases to `'mailer_lite'`, NOT `'mailerlite'`. Captured in the test asserts. |

## Deviations from plan

### Rule 3 — blocking-issue auto-fix

**1. Ran `composer install` to install the vendor tooling**
- **Found during:** Task 1 setup, when the freshly spawned worktree had no `vendor/` directory and `vendor/bin/pint` / `vendor/bin/phpstan` / `vendor/bin/pest` did not exist. Same condition documented in plans 01-01 and 01-02.
- **Reason in-scope:** `composer install` with no package argument fetches exactly what `composer.json` / `composer.lock` already declare — no new dependency names. The Rule 3 exclusion targets named-package installs (slopsquatting risk), which does not apply here. Without `vendor/`, the plan's `<verify>` and `<acceptance_criteria>` (which all require `vendor/bin/...` invocations) are physically impossible.
- **Outcome:** Vendor installed; all subsequent verification commands ran clean.

### Rule 2 — auto-add missing critical functionality

**2. `is_string($apiKey)` guard added before `blank($apiKey)`**
- **Found during:** Task 1 verify, when phpstan flagged `Parameter #4 $apiKey of method ...::__construct expects string, mixed given`. `Settings::get` returns `mixed`, and `blank()` alone does not narrow enough for larastan.
- **Reason in-scope:** Type safety is a correctness requirement (Rule 2). The plan's wording said "use `blank()` … NOT `!== ''` or `! $apiKey`" — that rule is about which truthy/falsy check to use, not about whether to also narrow the value's type. Keeping `blank()` as the user-facing check and adding `is_string()` in front of it is faithful to the plan's intent while satisfying the type checker.
- **Outcome:** Listener phpstan clean at level 5 with empty baseline.

### Rule 3 — blocking-issue auto-fix (again)

**3. `Form::extraConfigFor()` instead of `Form::find()->blueprint()->hasField(...)`**
- **Found during:** Task 2, when designing `MailerLiteSectionTest`. The plan's Option A used `Form::find($handle)->blueprint()` which reads `Blueprint::find('forms.'.$handle)` — that's the form's *submission* blueprint, NOT the configure blueprint. `appendConfigFields` values only surface through `Form::extraConfigFor($handle)`.
- **Reason in-scope:** The plan listed Option A as preferred *and* Option B as the fallback — picking Option B was anticipated. No deviation in spirit, only in which of the two pre-planned options got used.

### Rule 3 — blocking-issue auto-fix (again)

**4. `FakeAddonManifest` for addon discovery in tests**
- **Found during:** Initial probe test, when `Addon::all()->keys()` returned empty under testbench because `vendor/composer/installed.json` doesn't list the package-under-test. Without addon discovery, `AddonServiceProvider::getAddon()` returns null and `bootAddon()` (which calls `Form::appendConfigFields`) never runs.
- **Reason in-scope:** Without this stand-in, no test that exercises `Form::appendConfigFields` semantics or `Addon::setting()` reads can possibly pass. The plan's `<action>` for Task 2 noted this would need an "in-memory test helper if `pestphp/pest-plugin-laravel` already exposes one (verify and prefer the in-memory path if available)". None exists in the installed Pest plugin; the FakeAddonManifest is the equivalent custom helper.

### No other deviations

The locked CONTEXT.md decisions are mirrored exactly. The job is unchanged. The persistence model is flat-on-form-record. The listener uses `dispatch()` not the static method.

## Acceptance criteria — all satisfied

### Task 1
- `src/Listeners/SubmissionCreatedListener.php` contains `dispatch(new CreateSubscriberJob` ✓
- Does NOT contain `CreateSubscriberJob::dispatch` ✓
- Does NOT contain `FormConfigRepository` ✓
- Contains `$form->get('enabled')`, `$form->get('mappings')`, `$form->get('groups')` ✓
- Uses `blank($apiKey)` (preceded by `is_string($apiKey)` for phpstan narrowing) ✓
- No constructor parameter declared ✓
- `vendor/bin/pint --test src/Listeners/SubmissionCreatedListener.php` exits 0 ✓
- `vendor/bin/phpstan analyse src/Listeners/SubmissionCreatedListener.php` exits 0 ✓

### Task 2
- All three test files exist under `tests/Feature/` ✓
- `MailerLiteSectionTest.php` asserts the three field handles (`enabled`, `mappings`, `groups`) are appended ✓
- `MailerLitePersistenceTest.php` contains `$form->get('enabled')` assertion AND a "no `mailerlite:` nesting" assertion ✓
- `SubmissionCreatedListenerTest.php` contains `Queue::fake()` AND has six `it(...)` blocks ✓
- `SubmissionCreatedListenerTest.php` asserts `Queue::assertPushed(CreateSubscriberJob::class, ...)` for the happy path AND `Queue::assertNotPushed(...)` for each no-op ✓
- `tests/TestCase.php` updated to support real form save/load ✓
- `vendor/bin/pest --filter="Section|Persistence|SubmissionCreatedListener"` exits 0 ✓

### Task 3
- `vendor/bin/pest` exits 0 (13 passed, 41 assertions) ✓
- `vendor/bin/phpstan analyse` exits 0 (`[OK] No errors`, baseline empty) ✓
- `vendor/bin/pint --test` exits 0 (`{"tool":"pint","result":"passed"}`) ✓

## Walking Skeleton end-to-end coverage

Every ROADMAP success criterion now has a Pest test pinning it down:

| Criterion | Test |
|---|---|
| 1 — Section + three fields on every configure page | `MailerLiteSectionTest::*` (three tests) |
| 2 — Flat persistence on the form record, no `mailerlite:` nesting | `MailerLitePersistenceTest::*` (two tests) |
| 3 — Happy-path job dispatch with mapped payload | `SubmissionCreatedListenerTest::it('dispatches CreateSubscriberJob with the mapped payload ...')` |
| 4 — Four no-op paths (`enabled !== true`, blank api key, empty mappings, missing config) | `SubmissionCreatedListenerTest` five no-op tests |
| 5 — Legacy CP-page surface gone | Verified in plan 01-01 — no test needed in this plan |
| 6 — Pest + Larastan + Pint clean | Task 3 tooling gate |

## Self-Check: PASSED

- `src/Listeners/SubmissionCreatedListener.php` modified (refactored): FOUND
- `tests/TestCase.php` modified (forms-dir + addon-discovery + setAddonApiKey helper): FOUND
- `tests/FakeAddonManifest.php` created: FOUND
- `tests/Feature/MailerLiteSectionTest.php` created: FOUND
- `tests/Feature/MailerLitePersistenceTest.php` created: FOUND
- `tests/Feature/SubmissionCreatedListenerTest.php` created: FOUND
- Commit `928c8f7` (Task 1 — listener refactor): FOUND in git log
- Commit `2df5b37` (Task 2 — feature tests + TestCase): FOUND in git log
- `vendor/bin/pest`: 13 passed (41 assertions)
- `vendor/bin/phpstan analyse`: `[OK] No errors`
- `vendor/bin/pint --test`: `{"tool":"pint","result":"passed"}`
