---
phase: 01-native-form-edit-integration
reviewed: 2026-05-21T13:44:15Z
depth: standard
files_reviewed: 9
files_reviewed_list:
  - src/Fieldtypes/MailerLiteFieldFieldtype.php
  - src/Fieldtypes/MailerLiteGroupFieldtype.php
  - src/Listeners/SubmissionCreatedListener.php
  - src/StatamicMailerliteServiceProvider.php
  - tests/FakeAddonManifest.php
  - tests/Feature/MailerLitePersistenceTest.php
  - tests/Feature/MailerLiteSectionTest.php
  - tests/Feature/SubmissionCreatedListenerTest.php
  - tests/TestCase.php
findings:
  critical: 2
  warning: 6
  info: 5
  total: 13
status: issues_found
---

# Phase 1: Code Review Report

**Reviewed:** 2026-05-21T13:44:15Z
**Depth:** standard
**Files Reviewed:** 9
**Status:** issues_found

## Summary

The slice delivers the locked walking-skeleton: a `MailerLite` section appended onto every form, two live-fetch fieldtypes that gracefully degrade, and a listener that early-returns on missing config. The contract with `CreateSubscriberJob` is preserved.

However, the review surfaces two **BLOCKER** issues — both are nil-dereference / chain-on-null hazards on `Addon::get('concept7/statamic-mailerlite')` and on `$event->submission->form()`. In production both will manifest as `Error: Call to a member function setting() on null` / `... on null` rather than the graceful degradation the rest of the code carefully implements. The listener's `is_string($apiKey)` guard also rejects valid YAML-parsed numeric keys.

The remaining warnings cluster around Concept7 PHP/Laravel conventions: `Throwable` imported as FQN, `dispatch()` call style nits, and a `Container::get()` lookup that never validates that the addon record exists.

## Narrative Findings (AI reviewer)

## Critical Issues

### CR-01: Unchecked `Addon::get()` returns null when the addon is not registered — fatal dereference

**File:** `src/Listeners/SubmissionCreatedListener.php:29`
**Issue:** `Addon::get('concept7/statamic-mailerlite')->setting('api_key')` chains `->setting()` directly onto the result of `Addon::get()`. Statamic's `AddonRepository::get($id)` returns `?Addon` — it returns `null` when the addon manifest does not contain that id (which is exactly the failure mode the `FakeAddonManifest` in tests is wallpapering over, and exactly the failure mode that will occur in any environment where the addon is loaded as a workbench/path repository or where `composer dump-autoload` was skipped after install). In that case `->setting('api_key')` raises `Error: Call to a member function setting() on null`, which is an **uncaught fatal inside the SubmissionCreated event chain** — the visitor's form submission will 500 even though the listener was supposed to no-op.

The same nil-dereference hazard exists at `src/Fieldtypes/MailerLiteFieldFieldtype.php:78` and `src/Fieldtypes/MailerLiteGroupFieldtype.php:96` — in those paths a fatal in the CP would break the form-edit page entirely (the very page this phase exists to deliver).

**Fix:**
```php
$addon = Addon::get('concept7/statamic-mailerlite');

if ($addon === null) {
    return;
}

$apiKey = $addon->setting('api_key');

if (! is_string($apiKey) || blank($apiKey)) {
    return;
}
```

Apply the same guard pattern in both fieldtypes' `fetchFields()` / `fetchGroups()` — return the baseline (`[$this->emailBaseline()]` / `[]`) when `Addon::get()` is null, matching the existing "empty key is configuration state, not error" semantic. A shared helper (`private function apiKey(): ?string`) would dry this up across all three call sites.

### CR-02: `is_string($apiKey)` guard rejects valid YAML-parsed numeric API keys, silently no-ops

**File:** `src/Listeners/SubmissionCreatedListener.php:31`
**Issue:** The guard `if (! is_string($apiKey) || blank($apiKey)) return;` is over-tight. A MailerLite API key consisting only of digits (rare but legal — `mailerlite/mailerlite-php` casts to `(string)` internally and accepts any non-empty value) will be parsed by Symfony YAML as an `int`, not a string. The guard then silently `return`s — no log, no exception — and the visitor's submission is dropped on the floor. The user's only signal that the integration is broken is "subscriber never appears in MailerLite". The fieldtypes do not have this bug because they cast (`(string) $apiKey`) at the point of use; the listener does not.

The fact that all listener tests pass `'test-key-abc'` masks this — there is no test for a digit-only key.

**Fix:**
```php
$apiKey = $addon->setting('api_key');

if (blank($apiKey)) {
    return;
}

$apiKey = (string) $apiKey;
```

Then pass `$apiKey` (now guaranteed string) into the `CreateSubscriberJob` constructor. Add a regression test that sets the api key to a digit-only value and asserts dispatch still occurs.

## Warnings

### WR-01: `Throwable` referenced as FQN — violates Concept7 import convention

**File:** `src/Fieldtypes/MailerLiteFieldFieldtype.php:94`, `src/Fieldtypes/MailerLiteGroupFieldtype.php:114`
**Issue:** Both fieldtypes use `catch (\Throwable $exception)` inline. The Concept7 global rule is "Always import classes with `use` statements — never use fully qualified class names inline". `\Throwable` is a class reference and counts.
**Fix:** Add `use Throwable;` to each file's imports and change to `catch (Throwable $exception)`.

### WR-02: Listener does not import `Addon` consistently with the rule about FQN-vs-helper

**File:** `src/Listeners/SubmissionCreatedListener.php:9, 29`
**Issue:** The listener imports `Statamic\Facades\Addon` correctly, but the broader Concept7 rule prefers helpers over facades where one exists. Statamic does not ship an `addon()` helper, so the facade is acceptable here — but the matching `Addon::get(...)->setting(...)` chain is repeated verbatim across three files (this listener + both fieldtypes). The repetition is a maintenance hazard: when CR-01 is fixed, the fix must be applied identically in three places, and any future change to the addon-id string `'concept7/statamic-mailerlite'` has to be hunted down.
**Fix:** Extract a single helper — e.g. a `Concept7\StatamicMailerLite\Support\AddonSettings::apiKey(): ?string` — and call it from all three sites. Hardcode the addon id in exactly one place. Keep using the `Addon` facade inside the helper.

### WR-03: Form may be null on a freshly-built submission — second nil-dereference hazard

**File:** `src/Listeners/SubmissionCreatedListener.php:15-19`
**Issue:** `$event->submission->form()` returns the submission's attached form. Statamic's `Submission::form()` is documented as returning `Form` (non-null) in the happy path, but its `fluentlyGetOrSet` plumbing will return `null` if the submission was built without a form attached (e.g. through a hand-crafted event in a third-party integration test or extension). The four immediately following `$form->get(...)` calls would then fatal. The check is cheap; the listener is otherwise defensive about every other input.
**Fix:**
```php
$form = $event->submission->form();

if ($form === null) {
    return;
}
```
Add a unit test that fires `SubmissionCreated` with a formless submission and asserts no dispatch + no exception.

### WR-04: `array_values($mappings)` does not normalise the row shape — bad rows pass through unfiltered

**File:** `src/Listeners/SubmissionCreatedListener.php:37`
**Issue:** CONTEXT.md states the replicator output shape is `array<int, array{form_field: string, mailerlite_field: string, type: 'mapping'}>`, but if an editor saves a mapping row with one field blank (e.g. fills in `form_field` but leaves the `mailerlite_field` relationship unselected) Statamic still persists the row — typically as `['form_field' => 'email', 'type' => 'mapping']` with `mailerlite_field` absent or `null`. The listener forwards that malformed row to `CreateSubscriberJob`, which then dereferences `$mapping['form_field']` and `$mapping['mailerlite_field']` (line 35–36 of the job) — the latter throws a PHP 8.4 "Undefined array key" warning at minimum, and on the strictest configurations a fatal.

The job is locked per CONTEXT.md, so the normalisation must happen here.
**Fix:**
```php
$mappings = collect($mappings)
    ->filter(fn (array $mapping): bool => filled($mapping['form_field'] ?? null)
        && filled($mapping['mailerlite_field'] ?? null))
    ->values()
    ->all();

if ($mappings === []) {
    return;
}
```

Add a test for a half-filled mapping row.

### WR-05: Fieldtype per-request cache is `static` — leaks across Pest tests in the same PHP process

**File:** `src/Fieldtypes/MailerLiteFieldFieldtype.php:47`, `src/Fieldtypes/MailerLiteGroupFieldtype.php:45`
**Issue:** `private static array $cache = []` survives between Pest tests in the same PHP process. A test that sets api key `'key-A'` and triggers a fetch (hitting a mock or, worse, the real SDK) writes a cache entry under `sha256('key-A')`; the next test in the same file that uses `'key-A'` again will get the prior test's cached payload — including a payload that was an empty fallback caused by a network error. The two persistence/section tests do not exercise this path today, but as soon as a future phase adds a fieldtype-integration test the contamination will surface as flaky failures.

There's also a small CP-side risk: the `static` is per-PHP-FPM-worker, not per-request, so a long-lived FPM worker that handles requests for two different Statamic installations (e.g. multi-tenant) would leak group/field lists across tenants until the worker recycles. The sha256 key partitions by api key, so the leak is bounded to "same api key, different tenant" — narrow but real.
**Fix:** Add `public static function flushCache(): void { self::$cache = []; }` to both fieldtypes and call it from `TestCase::tearDown()`. Document the multi-tenant edge case in a class-level docblock, or move the cache off `static` into the request lifecycle (`app()->instance(...)` keyed in the container, which the framework flushes per request).

### WR-06: `MailerLiteGroupFieldtype::preProcessIndex` return type signature is misleading and may break table-column rendering

**File:** `src/Fieldtypes/MailerLiteGroupFieldtype.php:80-89`
**Issue:** The override returns `string|array`: an empty `array` when `$data` is falsy, otherwise a `string` (comma-joined titles). The parent `Relationship::preProcessIndex` (Statamic 6) returns a `Collection` of `['id'=>…, 'title'=>…, 'edit_url'=>…, 'status'=>…]` rows — that contract is what Statamic's CP table renderer expects. Returning a scalar `string` works in the listing column because Statamic falls back to `(string) $value`, but returning an `array` for the empty case is wrong (the table will render `Array` or an empty cell depending on Statamic version). It should return `''` for the empty case so the table consistently shows nothing.

There's also a subtler issue: `toItemArray($id)['title']` triggers a live SDK call (via `fetchGroups()`) every time the form-submissions table renders — every row, every refresh. The phase's prompt explicitly flags "N+1 / unbounded SDK calls in fieldtypes" as a concern; this is the cleanest reproduction of it. The per-request static cache softens the cost to one SDK call per index render, but it's still an SDK call inside a CP listing page that has no business hitting the network. The submissions table for a form that uses groups will be slower than the addon settings page suggests.
**Fix:**
```php
public function preProcessIndex($data): string
{
    if (! $data) {
        return '';
    }

    return collect($data)
        ->map(fn (string $id): string => $this->toItemArray($id)['title'])
        ->join(', ');
}
```
Longer term: render the raw id (or a cached "last-known title" stored alongside the id when the form was saved) so the submissions table never hits the SDK. Track in a follow-up phase.

## Info

### IN-01: `MailerLiteFieldFieldtype::emailBaseline()` and the inline `'email'` literal in `toItemArray` duplicate the same array

**File:** `src/Fieldtypes/MailerLiteFieldFieldtype.php:60-61, 122-125`
**Issue:** The email baseline is defined once in `emailBaseline()` but the early-return in `toItemArray($id === 'email')` constructs it inline a second time. If the baseline label changes the two copies must be edited together — the second one is easy to miss.
**Fix:** `if ($id === 'email') { return $this->emailBaseline(); }`.

### IN-02: `MailerLiteGroupFieldtype::getColumns` is missing `->translateLabel()` chain (Concept7 Filament rule, applied here for consistency)

**File:** `src/Fieldtypes/MailerLiteGroupFieldtype.php:73`
**Issue:** `Column::make('title')->label(__('Name'))` — the Concept7 standard mandates chaining `->translateLabel()` after `->label()` on Filament components. Statamic's `Statamic\CP\Column` is not Filament, so this is strictly not a violation of the letter of the rule — but the spirit (every user-facing string travels through the translation pipeline) is the same. The `__('Name')` already runs through Laravel's translator, so the column label IS translated; the chain is redundant here. Flagging only because the prompt asks to check Concept7 conventions.
**Fix:** No change required; document in the class docblock that Statamic `Column` is not Filament so the chain rule does not apply.

### IN-03: `MailerLiteFieldFieldtype::fetchFields()` uses `array_merge` to prepend a single item — `array_unshift` is the idiomatic choice but `array_merge` is fine

**File:** `src/Fieldtypes/MailerLiteFieldFieldtype.php:114`
**Issue:** `array_merge([$this->emailBaseline()], $items)` reindexes the entire result. For 100 SDK rows this is fine; the comment is here so future review doesn't flag it as a perf bug — the constant-factor cost is negligible compared to the SDK call itself.
**Fix:** No change.

### IN-04: `TestCase::tearDown()` only deletes a single addon settings file — two tests writing to the same file will collide if Pest decides to parallelise

**File:** `tests/TestCase.php:75-79`
**Issue:** The teardown removes `resource_path('addons/statamic-mailerlite.yaml')`. If Pest is ever invoked with `--parallel`, two workers writing to the same file path race each other (the file path is global per-PHP process group, not per-test). Today the suite is serial so this is not a bug — but `setAddonApiKey()` writing into `resource_path()` (an app-global location) is a global side effect that future contributors will trip over.
**Fix:** Use a per-test directory: bind `resource_path('addons')` to a temp dir via `$app->useResourcePath()` if Statamic's settings loader honours it, or stub `Addon::get(...)->setting(...)` with a fake addon instance bound to the container. Either way, stop writing to `resource_path()` from tests.

### IN-05: `dispatch()` helper call uses named arguments — fine but inconsistent with the rest of the codebase

**File:** `src/Listeners/SubmissionCreatedListener.php:35-40`
**Issue:** Named-argument constructor invocation (`submissionData: …, fieldMapping: …, ...`) is idiomatic and self-documenting. Just noting the codebase otherwise uses positional args — keep the named form here because the four arguments are easily mis-ordered and the named form is locked by CONTEXT.md.
**Fix:** No change.

---

_Reviewed: 2026-05-21T13:44:15Z_
_Reviewer: Claude (gsd-code-reviewer)_
_Depth: standard_
