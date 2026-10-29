---
phase: 02-core-soundness
plan: 04
subsystem: output-and-paths
tags: [api-07, api-03, harness-deletion, path-rejection]
status: complete
dependency_graph:
  requires:
    - "02-02 — PathInput's rejection rules and the client's put()"
    - "02-03 — every regression file off the v1 harness"
  provides:
    - "API-07's runtime proof (a silent output buffer) and its static half (a clean src/ grep)"
    - "API-03's rejection matrix"
    - "Tests/Support removed; phpstan analyses src, tests/Fakes, tests/Regression"
  affects:
    - "Phase 3 owns removing bootstrapFiles from phpstan.neon (P-05)"
    - "Phase 4 owns PSR-12 reformat and untracking telegramStorage.php"
tech_stack:
  added: []
  patterns:
    - "buffer-capture assertion paired with a JSON round-trip so the consequence is proven, not assumed"
    - "message assertions split by whether an input can appear in a message at all"
key_files:
  created:
    - tests/Unit/PathNormalisationTest.php
  modified:
    - tests/Regression/DebugOutputTest.php
    - tests/Regression/PathHandlingTest.php
    - tests/Regression/GetFileTest.php
    - tests/Fakes/InMemoryStore.php
    - src/CredentialedUrl.php
    - src/PathInput.php
    - phpstan.neon
  deleted:
    - tests/Support/LegacyStorageHarness.php
    - tests/Support/README.md
decisions:
  - "Empty and blank bodies are CONTENT, not rejections. 02-04's matrix listed ''/'   ' as rejections, which contradicts 02-02's ratified testEmptyBodyRoundTrips; resolved in favour of content, because a zero-byte file is real and rejecting it would make the Core Value fail for zero-byte files. The NUL case is asserted as content too, with the label pinned to the constant 'body' so a NUL can never become a filename component."
  - "The plan's 'unnameable input' message-class assertion was therefore dropped along with the two rows it covered; the remaining nine path-shaped rejections all name their input verbatim."
  - "PHPStan 2.2 did NOT error on the removed tests/Support path — the line was deleted in the same edit, so the missing-path behaviour was never exercised. Recorded here so Phase 4 does not re-probe: removing a path is safe, and the line must go in the same change as the directory."
metrics:
  duration: "~55 min"
  completed: "2026-10-29"
  tasks: 3
  commits: 1
  plan_head_before: "72575a0bf7b4ad061d1fb5dc31525c33a8e1672d"
actuals:
  tokens: 28000
  tasks: 3
  commits: 1
---

# Phase 02 Plan 04: Silent no more Summary

**The library writes nothing to a caller's output buffer, every ambiguous path shape is rejected, and the v1 harness is gone.**

## What was built

- **API-07, both halves.** `DebugOutputTest` asserts the output buffer is `''` around `put()` and
  `get()` separately, and proves the *consequence* rather than only the emptiness: a response array
  carrying the captured buffer still round-trips through `json_encode`/`json_decode`. The static
  half (`grep` over `src/` for `echo`/`print`/`var_dump`/`print_r`/`printf`/`var_export`/`die`/`exit`)
  is clean, as is `error_log`/`fwrite(STD…)`.
- **API-03, by rejection.** The tilde, the trailing separator and the Windows separator are all
  typed `StorageException`s. The `is_file('~/img.png')` fact is pinned separately, because it is a
  fact about PHP that explains why the shipped `engine.php` example could never work.
- **The harness is deleted**, with the `tests/Support` path removed from `phpstan.neon` in the same
  change and no file left referencing it.

## Requirement traceability

| Req | Proved by |
|---|---|
| API-03 | `PathNormalisationTest` (14 tests: 9 path-shaped rejections naming their input, the `..`-resolves case, `md5('')` never a key, empty/blank/NUL content), `PathHandlingTest` (4 tests) |
| API-07 | `DebugOutputTest` (both methods) + the static grep, which is a verification step rather than a shelling-out test because a subprocess test is the part that goes flaky |

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 4 - Architectural, resolved with the user] An empty body cannot be both content and rejected**
- **Found during:** Task 2, three failures in `PathNormalisationTest`
- **Issue:** 02-04's matrix required `''`, `'   '` and a NUL-bearing value to throw, but 02-02 had
  already shipped and ratified `testEmptyBodyRoundTrips` — `put('k-empty', '')` must be accepted and
  round-trip as `''`, and that is the reason `getOrNull(): ?string` cannot be the default. The two
  plans are irreconcilable on this input.
- **Fix:** asked the user, who chose "empty body is content". A zero-byte file is real content (an
  empty sitemap, an empty cache file), and rejecting it would make the Core Value fail for
  zero-byte files. The matrix now asserts `''` and `'   '` are accepted as content, and asserts the
  NUL case as content *with a pinned label* so a NUL can never reach a filename component.
- **Files modified:** `tests/Unit/PathNormalisationTest.php`
- **Commit:** e486e1d

**2. [Rule 3 - Blocking] Four gate greps matched documentation rather than code**
- **Found during:** Task 1, Task 3, Wave-4 gate
- **Issue:** `var_export` in `CredentialedUrl`'s docblock, `LeaksToken` in `GetFileTest`'s
  explanation of its own rename, and `LegacyStorageHarness`/`lastKeyUsed` in docblocks and in
  `InMemoryStore`'s commentary each tripped a literal source grep while being prose about what the
  code deliberately avoids.
- **Fix:** reworded `src/CredentialedUrl.php` ("PHP's object-export facility"), `GetFileTest`'s
  docblock, `src/PathInput.php`, and `InMemoryStore`'s two commentary blocks. `RED-BASELINE.md`
  keeps its citation — it is a dated Phase-1 record of what existed then, not a live reference.
- **Files modified:** `src/CredentialedUrl.php`, `src/PathInput.php`, `tests/Fakes/InMemoryStore.php`,
  `tests/Regression/GetFileTest.php`
- **Commit:** e486e1d

## Notes carried forward

- **PHPStan did not error on the removed `tests/Support` path** — the line went in the same edit as
  the directory, so PHPStan never saw a configured path pointing at nothing. Recorded so Phase 4
  does not re-probe: removal is safe, and the two must move together.
- **`bootstrapFiles: [vendor/api/autoload.php]` is untouched.** Phase 3 (03-01) removes it when it
  replaces the vendored SDK — P-05's instruction, and the plan's own gate re-checks that it is still
  present.
- **`telegramStorage.php` and its `classmap` entry both survive.** 04-03 removes them together; this
  phase must not touch either, and the gate asserts both.
- **The red suite carries no warnings and no deprecations now.** All seven characterizations are
  flipped, so nothing in it reproduces a v1 defect any more.
- **Red-suite arithmetic:** 15 tests today, not 14. 02-02 replaced `KeyIdentityTest`'s two methods
  with two (`testDifferentContentUnderOneKeyReturnsTheNewerContent` and
  `testDistinctKeysKeepDistinctContent`) while deleting `testPathAndBasenameProduceSameKey`; 02-04
  then split `PathHandlingTest`'s tilde case into the rejection plus the separate PHP fact, taking
  that file from 3 to 4. Net 14 → 15.
- **Three Wave-4 gate greps are narrower than the code.** `assertSame(1, ` in
  `StoreDurabilityTest` and `assertStringNotContainsString(self::TOKEN, $result)` in `GetFileTest`
  match a multi-line / message-argument form, so the literal greps report 0 while the assertions are
  present and passing. Verified by reading the lines rather than trusting the count.

## Known Stubs

None.

## Threat Flags

None.

## Self-Check: PASSED

- `tests/Unit/PathNormalisationTest.php` — FOUND
- `tests/Support/` — DELETED (`test ! -e` passes)
- Commit e486e1d — present in `git log`
- `phpunit -c phpunit.xml.dist` — 128 tests, 242 assertions, 0 failures, 0 errors (6 skipped)
- `phpunit -c phpunit-red.xml.dist` — 15 tests, exit 0, no warnings
- `composer test:regression` — same suite through the documented entry point, exit 0
- `composer stan` — `[OK] No errors`; `composer lint` — exit 0
- All twelve cross-cutting prohibition greps clean
