---
phase: 02-core-soundness
phase_number: "02"
verified_at: "2026-10-29"
status: passed
score: 7/7
verifier: inline (gsd-verifier not installed in this runtime)
plans_verified: [02-01, 02-02, 02-03, 02-04]
requirements_verified: [SND-01, SND-02, SND-03, SND-04, SND-05, DUR-01, DUR-02, DUR-03, DUR-04, DUR-05, API-01, API-02, API-03, API-04, API-05, API-07]
---

# Phase 02 Verification: Core soundness

**Goal:** The Core Value holds. A key always resolves to the content that was saved under it, or
fails loudly. The pointer survives a restart.

**Score:** 7/7 success criteria verified against the codebase, not against SUMMARY claims.

## Success criteria

| # | Criterion | Status | Evidence |
|---|---|---|---|
| 1 | Saving different content under the same key returns the newer content (A-01 green) | ✓ PASSED | `KeyIdentityTest::testDifferentContentUnderOneKeyReturnsTheNewerContent` + `::testDistinctKeysKeepDistinctContent`, `KeyContractTest::testSameKeyTwiceKeepsTheNewerContent` |
| 2 | A key whose Telegram file was deleted returns a typed not-found (A-03 green) | ✓ PASSED | `DeletedFileTest::testMissingTelegramFileThrowsNotFound` (also asserts no `/bot` in the message), `LivenessTest` ×4, and `getUrl()` raises the same type |
| 3 | A missing `document.file_id` raises and writes nothing (A-04 green) | ✓ PASSED | `ResponseValidationTest::testMissingDocumentKeyRaisesAndWritesNoPointer` — asserts throw + `has()` false + `get()` throws `NotFoundException` + orphan present |
| 4 | Killing and recreating the store leaves every key resolvable (B-01 green) | ✓ PASSED | `StoreDurabilityTest::testPointerSurvivesRestart`, `StoreTracerTest::testRecordSurvivesAProcessBoundary` (real `proc_open` child), `JsonFileStoreTest::testSecondInstanceOnSamePathResolvesEveryKey` |
| 5 | `get()` returns bytes; the URL path never returns the raw token | ✓ PASSED | `GetReturnsBytesTest`, `GetFileTest::testReturnsBytesNotUrl` (both clauses in one method), `CredentialedUrlTest` (6 serialisation paths + serialize, each with a positive control) |
| 6 | Grepping the library for `echo\|print\|var_dump` outside tests returns nothing | ✓ PASSED | `grep -rEn "\b(echo\|print\|var_dump)\b" src/` → no output; runtime half in `DebugOutputTest` (buffer asserted `''`) |
| 7 | A failed metadata write after a successful upload leaves a recorded recovery entry | ✓ PASSED | `OrphanRecoveryTest::testStoreFailureThrowsAfterRecordingTheOrphan` (orphan asserted present *before* the throw), `::testOrphanSurvivesWhenTheRecoveryWriteIsTheOnlyWrite` (readable through a second plain store) |

## Requirement traceability

All 16 IDs from the ROADMAP frontmatter are accounted for and checked `[x]` in
`.planning/REQUIREMENTS.md`. `API-06` (autoloader discipline) and `API-08` (one exception
hierarchy across all failures) are Phase 3/4 scope and correctly remain open.

| Req | Primary proof |
|---|---|
| SND-01 | `KeyContractTest::testSameKeyTwiceKeepsTheNewerContent`, `KeyIdentityTest` (both halves) |
| SND-02 | `LivenessTest` ×4, `DeletedFileTest` |
| SND-03 | `OrphanRecoveryTest` tracer, `ResponseValidationTest` |
| SND-04 | `CredentialedUrlTest`, `GetFileTest`, `testTransportFailureMessageCarriesNoToken`, `testSdkExceptionMessageIsScrubbed` |
| SND-05 | `OrphanRecoveryTest` (4 orphan/replay tests) |
| DUR-01 | `StoreTracerTest` (process boundary), `StoreDurabilityTest::testPointerSurvivesRestart` |
| DUR-02 | `class_implements` for `SqliteStore` running on this host + the shared contract across 4 implementations |
| DUR-03 | `StoreTracerTest::testClientHoldsOneStoreForItsLifetime`, `StoreDurabilityTest::testOneConnectionPerClient` |
| DUR-04 | `DurabilityReportingTest` (3 distinct cases, `CacheBacked` observably not `Durable`) |
| DUR-05 | `BackendSelectionTest` (injectable detector; sqlite fails loudly naming both backend and extension) |
| API-01 | `GetReturnsBytesTest`, `GetFileTest::testReturnsBytesNotUrl` |
| API-02 | `PutContractTest` (path/stream/string/slash-bearing literal, 2 required params), `KeyContractTest::testTheLibraryNeverDerivesAKey` |
| API-03 | `PathNormalisationTest` (14 tests), `PathHandlingTest` (4 tests) |
| API-04 | `ConstructorContractTest::testChannelIsRequired` (+ `\ArgumentCountError`), `::testChannelIsSentAsChatId` |
| API-05 | `ConstructorContractTest` malformed-token provider + zero-call tripwire |
| API-07 | `DebugOutputTest` (both methods) + the static grep |

## Audit findings closed

A-01 (key identity), A-02 (token-bearing URL), A-03 (bare-root-URL success value), A-04
(unvalidated response), B-01 (pointer lost on restart), B-04 (stdout debug output), C-01
(no token validation), C-02 (path handling), C-03 (hardcoded channel). The `.planning/research/
AUDIT-v1.md` Critical set is closed.

## Honest limitations carried forward

These are recorded, not hidden — none of them blocks the phase goal:

1. **`SqliteStore`'s happy path has never executed here.** `PDO::getAvailableDrivers()` is `[]` on
   this host. Its contract suite is written, inherited from `MetadataStoreContractTestCase`, and
   gated per-method on `pdo_sqlite`; DUR-02 is proven structurally (`class_implements`) as the plan
   requires. **The first green CI run on a `pdo_sqlite` host is the real proof** (05-01).
2. **`var_export()` publishes a `CredentialedUrl` verbatim** and cannot be intercepted. SND-04 is
   scoped to the six serialisation paths plus the two transport paths; this seventh is asserted as
   an open escape by `testVarExportLeaksAndIsDocumentedAsOutOfScope` so nobody later "discovers" it
   and concludes the guarantee was overstated.
3. **SND-05's "rolled back" branch is unimplementable.** D-15 records that the Bot API offers no
   delete-from-history. Only the "recorded in a recovery log" branch applies and is proven.
4. **`get()` loads the whole body into memory** (≤50 MB accepted by the workload). A streaming
   `stream()` is out of scope.
5. **Orphan-map growth is unbounded** — accepted as a low denial risk; TTL/GC is v3.
6. **PHPStan level 5 is not a safety net.** It reports `[OK] No errors` for `json_decode` into
   `: array`, `mixed` offsets and an unguarded `flock`. Every guard in this phase is proven by a
   test, never by static analysis. No later phase should claim otherwise.

## Code review outcome

`02-REVIEW.md` records 1 Critical, 1 Warning and 2 Info findings. Both defects were **fixed during
the review**, not deferred:

- **CR-01** — a numeric-string caller key (`"0"`, `"1"`, …) made the entire store unreadable,
  because `json_encode` emitted a JSON list which `load()` correctly rejects. Fixed with
  `JSON_FORCE_OBJECT` plus a non-associative shape check, with a regression test.
- **WR-01** — `HttpByteFetcher` caught only `RuntimeException`, so another throwable could escape
  the token scrub. Fixed with a `\Throwable` arm.

## Final gate results

| Gate | Result |
|---|---|
| `composer lint` | exit 0 |
| `composer stan` | `[OK] No errors` |
| `vendor/bin/phpunit -c phpunit.xml.dist` | 129 tests, 245 assertions, 0 failures, 0 errors (6 skipped: gated `pdo_sqlite` contract) |
| `vendor/bin/phpunit -c phpunit-red.xml.dist` | 15 tests, 0 failures, 0 errors, no warnings |
| `composer test:regression` | same suite via the documented entry point, exit 0 |
| Regression gate (Phase 1) | passed, no cross-phase regressions |
| `grep -rln -- 'Telegram\Bot' src/` | exactly `src/Telegram/SdkTelegramGateway.php` |
| `grep -ro -- '__orphan__:' src/ \| wc -l` | 1 (the interface constant) |
| `grep -rn 'LegacyStorageHarness\|tests/Support' tests/ src/ phpstan.neon` | no code/config match |

## Verdict

**PASSED.** The Core Value holds: a key resolves to the content saved under it, or fails loudly,
and the pointer survives a restart. All seven success criteria are proven by tests that would fail
if the behaviour regressed.
