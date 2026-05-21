---
phase: 01-native-form-edit-integration
fixed_at: 2026-05-21T14:06:00Z
review_path: .planning/phases/01-native-form-edit-integration/01-REVIEW.md
iteration: 1
findings_in_scope: 8
fixed: 8
skipped: 0
status: all_fixed
---

# Phase 01: Code Review Fix Report

**Fixed at:** 2026-05-21T14:06:00Z
**Source review:** `.planning/phases/01-native-form-edit-integration/01-REVIEW.md`
**Iteration:** 1

**Summary:**
- Findings in scope: 8 (2 critical + 6 warning; 5 info findings excluded per fix_scope=critical_warning)
- Fixed: 8
- Skipped: 0
- Post-fix gate: 17 tests pass (was 13 baseline — added 4 regression tests), pint clean, phpstan clean

## Fixed Issues

### CR-01 + WR-02: Unchecked `Addon::get()` returns null + duplicated chain across 3 call sites

**Files modified:** `src/Support/AddonSettings.php` (new), `src/Listeners/SubmissionCreatedListener.php`, `src/Fieldtypes/MailerLiteFieldFieldtype.php`, `src/Fieldtypes/MailerLiteGroupFieldtype.php`, `phpstan.neon.dist`
**Commit:** 911e118
**Applied fix:** Extracted `Concept7\StatamicMailerLite\Support\AddonSettings::apiKey()` as the single source of truth for the addon id `concept7/statamic-mailerlite` and the `Addon::get()` null-guard. All three call sites now delegate to the helper and branch on a single `$apiKey === null` check, which removes the nil-dereference hazard the reviewer flagged in both production paths (listener + CP form-edit page).

PHPStan complained on the null-guard because Statamic's facade docblock claims `Addon::get()` returns non-nullable `Addon` (despite the underlying implementation returning null when the addon id is missing). The two-line fix was to set `treatPhpDocTypesAsCertain: false` in `phpstan.neon.dist` — the PHPStan-documented escape hatch for exactly this upstream type-hint scenario, recommended in the error message itself. The setting was added with a comment explaining why so future contributors do not flip it back.

The helper also performs the `(string)` cast required for CR-02 (digit-only YAML-parsed keys), so callers always receive `?string`.

### CR-02: `is_string($apiKey)` guard rejected valid YAML-parsed numeric API keys

**Files modified:** `tests/Feature/SubmissionCreatedListenerTest.php`
**Commit:** 539e30c
**Applied fix:** The string cast in `AddonSettings::apiKey()` (commit 911e118) already fixes the silent-drop behaviour: a numeric YAML value passes the `blank()` check, gets cast to string, and reaches the dispatch. This commit adds a regression test (`dispatches with a digit-only api key`) that writes `api_key: 123456789` (unquoted) and asserts `CreateSubscriberJob::$apiKey === '123456789'`.

### WR-01: `Throwable` referenced as FQN in fieldtypes

**Files modified:** `src/Fieldtypes/MailerLiteFieldFieldtype.php`, `src/Fieldtypes/MailerLiteGroupFieldtype.php`
**Commit:** b9bbfaf
**Applied fix:** Added `use Throwable;` to both fieldtypes and replaced `catch (\Throwable $exception)` with `catch (Throwable $exception)` per Concept7's import-statement standard.

### WR-03: `$event->submission->form()` may be null — second nil-dereference

**Files modified:** `src/Listeners/SubmissionCreatedListener.php`, `tests/Feature/SubmissionCreatedListenerTest.php`
**Commit:** db0e8dc
**Applied fix:** Added `if ($form === null) { return; }` immediately after `$form = $event->submission->form();`. Added a regression test (`does not dispatch (and does not throw) when the submission has no form attached`) that constructs a `new Submission` without a form and fires `SubmissionCreated` to confirm no dispatch + no exception.

### WR-04: `array_values($mappings)` did not normalise the row shape

**Files modified:** `src/Listeners/SubmissionCreatedListener.php`, `tests/Feature/SubmissionCreatedListenerTest.php`
**Commit:** a53ff54
**Applied fix:** Added a `collect($mappings)->filter(...)` pipeline that drops rows where either `form_field` or `mailerlite_field` is blank/missing before passing the array to `CreateSubscriberJob`. Also dropped the now-redundant `array_values()` on the dispatch call (the collection's `->values()` already reindexes). Two regression tests cover the half-filled-rows path (valid row survives) and the all-malformed path (no dispatch).

### WR-05: Fieldtype per-request cache is `static` — leaks across Pest tests

**Files modified:** `src/Fieldtypes/MailerLiteFieldFieldtype.php`, `src/Fieldtypes/MailerLiteGroupFieldtype.php`, `tests/TestCase.php`
**Commit:** 7fc0b2b
**Applied fix:** Exposed `flushCache()` static methods on both fieldtypes (with class-level docblocks documenting they're test-only escape hatches) and call them from `TestCase::tearDown()`. The cache leak is now bounded to per-test scope. The multi-tenant FPM-worker edge case the reviewer flagged was left out of scope of this fix per the review's "narrow but real" framing — track in a follow-up phase if multi-tenant ever becomes a real deployment.

### WR-06: `preProcessIndex` return type signature is misleading

**Files modified:** `src/Fieldtypes/MailerLiteGroupFieldtype.php`
**Commit:** 3444a99
**Applied fix:** Tightened the return type from `string|array` to `string`, returning `''` (not `[]`) for the no-data branch so the CP table cell consistently shows nothing. Added a `string` type hint on the `map()` closure parameter to match Concept7 standards. The longer-term suggestion (render the raw id / cached title to avoid SDK calls in the listing) was not addressed here — it requires phase-level scope changes to the data model and is appropriately tracked as a follow-up.

## Verification

All three gates pass after every commit and at the final tip:

- `vendor/bin/pest` — 17 passed (47 assertions); baseline was 13 tests
- `vendor/bin/pint --test` — passed
- `vendor/bin/phpstan analyse` — no errors

New regression tests added:
1. `it('dispatches with a digit-only api key (YAML parses as int, must not be rejected)')` — CR-02
2. `it('does not dispatch (and does not throw) when the submission has no form attached')` — WR-03
3. `it('filters out malformed mapping rows missing form_field or mailerlite_field')` — WR-04
4. `it('does not dispatch when all mapping rows are malformed')` — WR-04

## Skipped Issues

None.

## Out-of-Scope Info Findings

Per `fix_scope: critical_warning`, the 5 Info findings (IN-01 through IN-05) were not addressed in this iteration. None block the phase; all are pure-style or no-op-by-design notes. Track in a follow-up if the team wants them swept up.

---

_Fixed: 2026-05-21T14:06:00Z_
_Fixer: Claude (gsd-code-fixer)_
_Iteration: 1_
