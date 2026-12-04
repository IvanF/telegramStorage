---
phase: 01-baseline-harness
verified: 2026-02-14T14:20:00Z
status: passed
score: 9/9 must-haves verified
covered_files:
  - tests/Regression/DebugOutputTest.php
  - tests/Regression/DeletedFileTest.php
  - tests/Regression/GetFileTest.php
  - tests/Regression/KeyIdentityTest.php
  - tests/Regression/PathHandlingTest.php
  - tests/Regression/ResponseValidationTest.php
  - tests/Regression/StoreDurabilityTest.php
  - tests/Fakes/FakeTelegramClient.php
  - tests/Fakes/InMemoryStore.php
  - tests/Support/LegacyStorageHarness.php
  - tests/Support/README.md
  - .planning/codebase/ARCHITECTURE.md
  - .planning/codebase/CONCERNS.md
  - .planning/codebase/CONVENTIONS.md
  - .planning/codebase/STACK.md
  - composer.json
  - phpunit.xml.dist
  - phpunit-red.xml.dist
  - phpstan.neon
  - tests/bootstrap.php
  - tests/RED-BASELINE.md
  - telegramStorage.php
  - engine.php
  - .planning/phases/01-baseline-harness/01-01-PLAN.md
  - .planning/phases/01-baseline-harness/01-01-SUMMARY.md
  - .planning/phases/01-baseline-harness/01-02-PLAN.md
  - .planning/phases/01-baseline-harness/01-02-SUMMARY.md
  - .planning/phases/01-baseline-harness/01-03-PLAN.md
  - .planning/phases/01-baseline-harness/01-03-SUMMARY.md
covered_digest: "v1:sha256:7567f643317f0848947d3fdd203fb346be337e760a002fd1caa6c0f3319563fa"
behavior_unverified: 0
---

# Phase 1: Baseline & harness Verification Report

**Phase Goal:** A trustworthy starting point — the existing behaviour is mapped, and the
audit's findings exist as executable, currently-failing tests rather than prose.
**Verified:** 2026-02-14
**Status:** passed

## Goal Achievement

### Observable Truths

| # | Truth | Status | Evidence |
|---|---|---|---|
| 1 | A reader can trace `saveFile()` end to end from the map alone | ✓ VERIFIED | `ARCHITECTURE.md` § Call graph carries the full chain; 11 hits across `prepareFileName` / `memcachedSet` / `sendDocument` |
| 2 | The SDK object model is documented with the exact `Message extends Collection` claim, cited to file:line | ✓ VERIFIED | `ARCHITECTURE.md` cites `BaseObject.php:10` (twice) and `Api.php:993`; all four line numbers re-read and corrected during mapping (see 01-01-SUMMARY) |
| 3 | Every audit finding A-01..E-08 has a file:line anchor in the map | ✓ VERIFIED | `CONCERNS.md` indexes 24/24 — loop over all 24 IDs confirmed zero misses |
| 4 | `vendor/bin/phpunit` runs on PHP 8.1 with zero failures, exit code 0 | ✓ VERIFIED | `Tests: 14, Assertions: 32`, exit 0 |
| 5 | Suite runs with no network and with `ext-memcached` absent | ✓ VERIFIED | `class_exists('Memcached')` → `bool(false)`; suite still green. No HTTP client is ever constructed |
| 6 | A test can drive v1's `saveFile()`/`getFile()` end to end against fakes | ✓ VERIFIED | `LegacyStorageHarness` + both fakes; exercised by all 14 tests |
| 7 | Seven named test classes pin the reproducible defects | ✓ VERIFIED | 7 classes / 14 tests; all 7 `CONCERNS.md` method names present verbatim |
| 8 | Assertions are written from the outside and will need flipping in Phase 2 | ✓ VERIFIED | Characterization convention documented in `RED-BASELINE.md` § "How Phase 2 flips these", one inversion per test |
| 9 | The baseline is recorded with real output, not asserted from memory | ✓ VERIFIED | `Red-BASELINE.md` pastes `Tests: 14, Assertions: 32, Warnings: 2, Deprecations: 7.` — matches a live run exactly |

**Score:** 9/9 truths verified (0 present, 0 behavior-unverified)

### Required Artifacts

| Artifact | Expected | Status | Details |
|---|---|---|---|
| `.planning/codebase/ARCHITECTURE.md` | call graph + SDK model | ✓ VERIFIED | 6 sections, corrected line numbers |
| `.planning/codebase/STACK.md` | 9-package inventory | ✓ VERIFIED | versions parsed from `installed.json` |
| `.planning/codebase/CONVENTIONS.md` | style reality + target | ✓ VERIFIED | ends with "Conventions Phase 2+ must establish" |
| `.planning/codebase/CONCERNS.md` | 24/24 anchored | ✓ VERIFIED | plus 3 probe-backed fixtures |
| `composer.json` | PHP≥8.1, phpunit 10.5 | ✓ VERIFIED | `composer validate` passes |
| `phpunit.xml.dist` | 10.x schema, bootstraps | ✓ VERIFIED | no schema warning on run |
| `phpunit-red.xml.dist` | regression-only suite | ✓ VERIFIED | `--list-tests` shows 14 |
| `phpstan.neon` | level 5, SDK reachable | ✓ VERIFIED | `[OK] No errors` |
| `FakeTelegramClient` | returns real `Message`/`File` | ✓ VERIFIED | A-03/A-04 seams present |
| `InMemoryStore` | restart/flush/connects | ✓ VERIFIED | all three used by tests |
| `LegacyStorageHarness` | v1 transcribed bug-for-bug | ✓ VERIFIED | deletion warning in `tests/Support/README.md` |
| `tests/Regression/` | 7 classes | ✓ VERIFIED | 7 files |
| `tests/RED-BASELINE.md` | convention + real output + flip plan | ✓ VERIFIED | all 5 required sections |

### Key Links

| Link | Status | Evidence |
|---|---|---|
| ARCHITECTURE.md SDK section ↔ audit A-04 | ✓ VERIFIED | the `Collection` quirk is named as an accident, not an API guarantee |
| CONCERNS.md ↔ AUDIT-v1.md, no finding dropped | ✓ VERIFIED | 24/24 loop |
| CONCERNS.md test names ↔ actual test files | ✓ VERIFIED | 7/7 verbatim match |
| `InMemoryStore::restart()` ↔ `StoreDurabilityTest` | ✓ VERIFIED | B-01 asserts `false` after restart |

### Source Integrity

| Check | Result |
|---|---|
| `git diff --stat -- telegramStorage.php engine.php` | empty — v1 sources untouched |
| `git diff --name-only` (all tracked files) | empty |
| `git ls-files vendor/api \| wc -l` | 314 — vendored SDK byte-identical |
| `ls LICENSE` | absent — `E-04` deliberately still open for Phase 4 |

## Corrections made during execution

Two claims in the plans were wrong and were corrected against source rather than carried forward:

1. **SDK line numbers** (plan 01-01): `BaseObject.php:11` → `:10`; `getRawResult` `:96` → `:95`;
   `__call` `:120` → `:118`; `snake_case()` call at `:123`. Recorded in 01-01-SUMMARY.
2. **A-04 failure mode** (plan 01-03): the audit predicted a thrown `Error`. Measured behaviour
   is worse — no throw, an empty-string pointer is written, `saveFile()` returns `''` as
   success, and the file becomes permanently unretrievable. `ResponseValidationTest` asserts
   the measured behaviour; the correction is documented in `tests/RED-BASELINE.md` and
   01-03-SUMMARY.

Also corrected: `illuminate/support` declares only `ext-mbstring` — `ext-json` and `ext-xml`
are used at runtime but undeclared by the manifest.

## Gaps

None blocking.

## Notes for Phase 2

- Phase 2's definition of done is mechanical: flip the 7 assertions listed in
  `tests/RED-BASELINE.md` § "How Phase 2 flips these".
- **Plan 02-04 must delete `tests/Support/LegacyStorageHarness.php`.** Its own README states
  this, and a v1-shaped harness is exactly what gets mistaken for the new implementation.
- **Plan 03-01 must flip `failOnDeprecation` to `true`** in both PHPUnit configs once the
  dependency swap lands. The 7 current deprecations all originate from
  `vendor/api/illuminate/support/Collection.php` and are `PKG-02`'s to fix.
