---
phase: 02-core-soundness
plan: 03
subsystem: failure-handling
tags: [orphan-recovery, liveness, snd-03, snd-05, snd-02]
status: complete
dependency_graph:
  requires:
    - "02-01 — MetadataStore orphan surface (putOrphan/orphans/forgetOrphan), OrphanRecord, non-final JsonFileStore"
    - "02-02 — put()'s upload path, the gateway seam, the byte fetcher"
  provides:
    - "TelegramStorage::replayOrphans()/orphans() and the private recordOrphan()"
    - "TelegramStorage\\Exception\\MetadataWriteFailedException with getFileId()"
    - "InMemoryStore::$failNextPut, FakeTelegramGateway::$failNextLocate"
  affects:
    - "02-04 deletes LegacyStorageHarness — no regression file needs it now"
    - "InMemoryStore::all() has no remaining caller"
tech_stack:
  added: []
  patterns:
    - "validate-before-write ordering: the primary keyspace is never touched on an unreadable response"
    - "record-then-throw: the orphan is durable before MetadataWriteFailedException is raised"
    - "single-pass replay with per-orphan liveness re-validation, no retry loop"
key_files:
  created:
    - src/Exception/MetadataWriteFailedException.php
    - tests/Unit/OrphanRecoveryTest.php
    - tests/Unit/LivenessTest.php
  modified:
    - src/TelegramStorage.php
    - tests/Fakes/FakeTelegramGateway.php
    - tests/Fakes/InMemoryStore.php
    - tests/Regression/ResponseValidationTest.php
    - tests/Regression/DeletedFileTest.php
    - tests/Unit/GetReturnsBytesTest.php
decisions:
  - "An A-04 orphan (no document.file_id) carries fileId === '' and is deliberately NOT replayable: there is nothing to point at. replayOrphans() skips it and leaves the row, which is the honest outcome. The tracer asserts replay returns 0 for this case rather than the plan's expected 1."
  - "The plan's tracer wanted heal-then-replay returning 1 for the A-04 flow, but an A-04 orphan has no id to replay. The replayable path is the store-failure flow, where the upload DID yield an id — that is where the heal test now lives, and it is the branch SND-05 can actually satisfy."
  - "02-02's testDocumentKeyPresenceDecidesTheFileId was retargeted at the gateway rather than the client: since this plan the client turns an empty file id into an orphan plus a throw, so it no longer yields '' at all. The plan anticipated this and required the gateway's value."
  - "get()'s ordering comment records that locate() runs before fetch(), so a gone file's NotFoundException from the gateway wins and the failure type is stable across layers."
metrics:
  duration: "~70 min"
  completed: "2026-10-29"
  tasks: 4
  commits: 1
  plan_head_before: "b958d3924fe18914116e32fc209863863f76fecb"
actuals:
  tokens: 34000
  tasks: 4
  commits: 1
---

# Phase 02 Plan 03: No silent failures Summary

**An unreadable response and a failed pointer write both become a durable orphan plus a typed throw; a gone file is a typed not-found on every retrieval path.**

## What was built

`put()` is now an explicit ordered sequence with a documented point of no return:

1. validate the key (non-empty, no `ORPHAN_PREFIX`)
2. resolve the body
3. **upload** — nothing can undo this (D-15)
4. validate `fileId` **before** touching the primary keyspace → orphan + `InvalidResponseException`
5. write the pointer; on store failure → orphan + `MetadataWriteFailedException` carrying `fileId` (D-18)
6. return

`replayOrphans()` lives on the client (D-20) because it needs the gateway: it re-validates each
orphan with `locate()` and only then writes, so a file the provider has dropped keeps its row and
is counted as failed. It is single-pass by construction.

## Requirement traceability

| Req | Proved by |
|---|---|
| SND-02 | `LivenessTest` (4 tests: `get()` throws, `getOrNull()` null without mutating metadata, no `false`/`''`, `getUrl()` throws the same type), `DeletedFileTest::testMissingTelegramFileThrowsNotFound` (plus the no-credentialed-URL-in-message half) |
| SND-03 | `OrphanRecoveryTest::testUnreadableResponseRecordsAnOrphanAndThrows`, `ResponseValidationTest::testMissingDocumentKeyRaisesAndWritesNoPointer` |
| SND-05 | `OrphanRecoveryTest::testStoreFailureThrowsAfterRecordingTheOrphan`, `::testOrphanSurvivesWhenTheRecoveryWriteIsTheOnlyWrite` (orphan readable through a second plain store instance), `::testReplayKeepsTheOrphanWhenTheFileIsGone`, `::testSecondReplayIsANoOp` |

SND-05's **"rolled back"** branch is unimplementable, not unimplemented: D-15 records that the
Telegram Bot API offers no delete-from-history, so only the "recorded in a recovery log" branch
applies. A test asserting the absence of a rollback method would be theatre; this paragraph is its
documented replacement, as the plan requires.

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 1 - Bug] An A-04 orphan has no file id, so it cannot be replayed**
- **Found during:** Task 1 tracer — `replayOrphans()` returned 0 where the plan expected 1
- **Issue:** the plan's tracer heals the gateway and expects a replay to write the pointer. But the
  A-04 orphan was recorded with `fileId === ''` (the response never yielded one), and
  `replayOrphans()` correctly skips an id-less orphan rather than writing a blind row. The plan's
  expected `1` is unachievable for that flow.
- **Fix:** the tracer now asserts the honest outcome for an A-04 orphan — replay returns `0`, the
  row is retained — and the heal-then-replay-returns-1 case moved to the store-failure flow
  (`testSecondReplayIsANoOp`), where the upload genuinely produced an id and SND-05's recovery path
  is actually satisfiable.
- **Files modified:** `tests/Unit/OrphanRecoveryTest.php`
- **Commit:** 5585c68

**2. [Rule 3 - Blocking] 02-02's document-guard test asserted the client's now-removed behaviour**
- **Found during:** Wave-3 gate — `testDocumentKeyPresenceDecidesTheFileId` errored with
  `InvalidResponseException`
- **Issue:** 02-02's test called `put()` with `omitDocumentKey` and expected an `UploadedFile` with
  an empty `fileId`. This plan's orphan policy turns that into a typed throw, so the client no
  longer yields `''` at all. The plan foresaw this: "it asserts the *gateway's* return value, not
  the client's exception."
- **Fix:** the test now calls `$this->gateway->upload(...)` directly, asserting the seam's
  guarded read in both directions — which is what A-04's mechanism actually is.
- **Files modified:** `tests/Unit/GetReturnsBytesTest.php`
- **Commit:** 5585c68

## Notes carried forward

- **The red suite's `Warnings: 2` are gone.** Those two warnings were v1's A-04 mechanism firing
  (`Undefined array key "document"` in the vendored Collection, plus the null-offset read in the old
  harness). With `ResponseValidationTest` no longer driving the v1 harness, the suite is warning-free
  — the fix is visible in the warning count, not only in the assertions.
- **`InMemoryStore::all()` now has no caller.** `grep -rn -- '->all()' tests/` returns nothing.
  02-01 Task 5's justification ("ResponseValidationTest asserts on it literally") is superseded by
  "no remaining consumer — shape retained for v1 fidelity, and changing a public method's return type
  is outside this phase's scope". The shape stays `array<string,string>`; it must not be migrated to
  `array<string,Record>` on invented grounds.
- **No regression file references `LegacyStorageHarness` any more**, so 02-04's deletion is unblocked.
- **`HttpByteFetcher` already mapped an empty/`false` read to `NotFoundException`** (02-02), so no
  change was needed to keep the failure type stable across layers.
- **Exception count is now five**, all under `StorageException`: `StorageException`,
  `NotFoundException`, `InvalidResponseException`, `TokenExposureNotAcknowledgedException`,
  `MetadataWriteFailedException`. Do not reduce to D-12's "three".

## Known Stubs

None.

## Threat Flags

None beyond the plan's register. Worth citing at verification: T-02-16 (validate-before-write is
asserted as an absent primary key plus a present orphan) and T-02-21 (replay of a dead pointer keeps
the row and writes nothing).

## Self-Check: PASSED

- `src/Exception/MetadataWriteFailedException.php` — FOUND, `getFileId(): ?string` verified by reflection
- `tests/Unit/OrphanRecoveryTest.php`, `tests/Unit/LivenessTest.php` — FOUND
- Commit 5585c68 — present in `git log`
- `phpunit -c phpunit.xml.dist` — 113 tests, 215 assertions, 0 failures, 0 errors (6 skipped)
- `phpunit -c phpunit-red.xml.dist` — 14 tests, exit 0, `Warnings` now 0 (was 2)
- `composer stan` — `[OK] No errors`
- `grep -rln -- 'Telegram\\Bot' src/` — exactly `src/Telegram/SdkTelegramGateway.php`
- `grep -ro -- '__orphan__:' src/ | wc -l` — 1
- `grep -rn -- '->all()' tests/` — no output
