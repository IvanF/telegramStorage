---
phase: 02-core-soundness
plan: 02
subsystem: api-contract
tags: [api, token-safety, key-identity, sdk-seam, path-input]
status: complete
dependency_graph:
  requires:
    - "02-01 — MetadataStore, Record, JsonFileStore, client skeleton with the injected store"
  provides:
    - "TelegramStorage::put/get/getOrNull/getUrl — the whole Phase-2 retrieval contract"
    - "TelegramStorage\\CredentialedUrl — the typed, redacting credentialed-URL return"
    - "TelegramStorage\\PathInput + ResolvedBody — the D-04 body resolver"
    - "TelegramStorage\\Telegram\\{TelegramGateway,ByteFetcher,SdkTelegramGateway,HttpByteFetcher}"
    - "TelegramStorage\\Telegram\\{UploadedFile,LocatedFile} — SDK-free value objects"
  affects:
    - "02-03 builds orphan recovery and response validation on put()'s upload path and the gateway seam"
    - "02-04 flips PathHandlingTest and deletes LegacyStorageHarness"
tech_stack:
  added: []
  patterns:
    - "typed credentialed return with private state + __debugInfo/__serialize redaction, no __toString"
    - "single-file SDK seam catching \\Throwable and chaining $previous (D-13)"
    - "transport warning scrubbed by discarding its text, never by reading error_get_last"
    - "path-vs-content discriminated by absoluteness or filesystem existence (D-04)"
key_files:
  created:
    - src/CredentialedUrl.php
    - src/ResolvedBody.php
    - src/PathInput.php
    - src/Exception/TokenExposureNotAcknowledgedException.php
    - src/Telegram/TelegramGateway.php
    - src/Telegram/UploadedFile.php
    - src/Telegram/LocatedFile.php
    - src/Telegram/ByteFetcher.php
    - src/Telegram/SdkTelegramGateway.php
    - src/Telegram/HttpByteFetcher.php
    - tests/Fakes/FakeByteFetcher.php
    - tests/Fixtures/payload.txt
    - tests/Unit/PutContractTest.php
    - tests/Unit/GetReturnsBytesTest.php
    - tests/Unit/ConstructorContractTest.php
    - tests/Unit/KeyContractTest.php
    - tests/Unit/CredentialedUrlTest.php
  modified:
    - src/TelegramStorage.php
    - tests/Fakes/FakeTelegramGateway.php
    - tests/Regression/KeyIdentityTest.php
    - tests/Regression/GetFileTest.php
    - tests/Regression/StoreDurabilityTest.php
    - phpstan.neon
decisions:
  - "Both one-way doors ratified at the run's two checkpoints as written: D-05 (getUrl returns CredentialedUrl) and D-14 (get() throws NotFoundException, getOrNull() is the silent form). No override recorded."
  - "PutContractTest constructs with a token of valid shape whose secret part CONTAINS the probe constant: the plan requires const TOKEN = 'SECRET_BOT_TOKEN_abc123' unchanged, but API-05's rule rejects a colon-less token. Keeping the probe for assertions while constructing with '123456789:' . TOKEN satisfies both constraints."
  - "FakeByteFetcher gained bytesByPath (per-file-path bytes) after testDistinctKeysKeepDistinctContent exposed that a single shared $bytes made every key resolve to the latest body — a fake that could not represent two distinct stored files."
  - "ResolvedBody lives in its own file src/ResolvedBody.php. The plan names the return type in prose but omits it from files_modified; co-locating it in PathInput.php failed autoload (PSR-4 is one class per file), verified by class_exists returning false."
  - "HttpByteFetcher catches RuntimeException raised by its own error handler rather than a bare \\Throwable, so the only path into the scrub is the transport failure it installs the handler for."
  - "SdkTelegramGateway::download() throws rather than fetching bytes: the byte fetch belongs to HttpByteFetcher and having both would create a third token-bearing URI composition site."
metrics:
  duration: "~120 min"
  completed: "2026-10-29"
  tasks: 7
  commits: 2
  plan_head_before: "74aca30873db2543bff67673e896610e497ce27d"
actuals:
  tokens: 52000
  tasks: 7
  commits: 2
---

# Phase 02 Plan 02: Honest API contract Summary

**A caller-chosen key, bytes back out, and a credentialed URL that cannot be leaked by accident.**

## What was built

`put()`, `get()`, `getOrNull()` and `getUrl()` now exist on the client, with the two one-way
doors ratified at checkpoints before any code was written against them.

- **The key is the caller's.** No `md5`, no `basename` of a key, no content hash anywhere in
  `src/` — the only match for a hash function is `put()`'s docblock recipe
  (`$client->put(hash_file('sha256', $path), $path)`). A-01's basename-collision class is gone by
  construction, not by a better hash.
- **`get()` returns bytes and cannot return a URL.** The two composition sites for a
  token-bearing URI are exactly `HttpByteFetcher` (the fetch) and `getUrl()` (the returned value);
  `grep -rn 'file/bot' src/` lists exactly those two.
- **`getUrl()` is gated and typed.** Without `allowTokenExposure: true` it throws before touching
  the store or gateway (`callCount === 0`), and with it returns a `CredentialedUrl` whose only
  accessor is `reveal()`.
- **The SDK is behind a one-file seam.** `SdkTelegramGateway` is the sole importer of
  `Telegram\Bot\…`; every public method catches `\Throwable`, rethrows a hand-written library
  type and chains the original.

## Requirement traceability

| Req | Proved by |
|---|---|
| SND-01 | `KeyContractTest::testSameKeyTwiceKeepsTheNewerContent`, `KeyIdentityTest::testDifferentContentUnderOneKeyReturnsTheNewerContent` + `testDistinctKeysKeepDistinctContent` |
| SND-04 | `CredentialedUrlTest` (6 serialisation paths + serialize + the explicit `var_export` escape), `testTransportFailureMessageCarriesNoToken` (real unreachable fetch, positive control on the raw warning), `testSdkExceptionMessageIsScrubbed` (positive control on the `$previous` chain), `GetFileTest::testJsonEncodeOfResultDoesNotLeakToken` |
| API-01 | `GetReturnsBytesTest::testPutPathThenGetReturnsThoseBytes`, `GetFileTest::testReturnsBytesNotUrl` (both A-02 clauses in one method) |
| API-02 | `PutContractTest` (path/stream/string/slash-bearing literal, two required params), `KeyContractTest::testTheLibraryNeverDerivesAKey` |
| API-04 | `ConstructorContractTest::testChannelIsRequired` (`\ArgumentCountError`), `testChannelIsSentAsChatId` (C-03) |
| API-05 | `ConstructorContractTest` malformed-token data provider, `testMessageDoesNotContainTheToken`, and the two accept methods proving no length bound |

## Deviations from Plan

### Auto-fixed Issues

**1. [Rule 1 - Bug] `assertNull(filter_var(...))` could never hold**
- **Found during:** Task 3 tracer
- **Issue:** the plan's assertion is `assertNull(filter_var($bytes, FILTER_VALIDATE_URL))`, but
  `filter_var` returns **`false`** (not `null`) when the value is not a URL, so the assertion
  failed on correct code.
- **Fix:** `assertFalse(filter_var(...))` with a comment stating the actual semantics.
- **Files modified:** `tests/Unit/GetReturnsBytesTest.php`
- **Commit:** 19687f1

**2. [Rule 3 - Blocking] `ResolvedBody` did not autoload**
- **Found during:** Task 3
- **Issue:** the plan names `ResolvedBody` as the return type but omits it from `files_modified`.
  Co-locating it in `PathInput.php` made `class_exists('TelegramStorage\ResolvedBody')` return
  `false` — PSR-4 is one class per file.
- **Fix:** its own file `src/ResolvedBody.php`. Both classes verified loadable.
- **Files modified:** `src/ResolvedBody.php`, `src/PathInput.php`
- **Commit:** 19687f1

**3. [Rule 3 - Blocking] The mandated probe token fails API-05's own rule**
- **Found during:** Task 3
- **Issue:** the plan requires `const TOKEN = 'SECRET_BOT_TOKEN_abc123'` unchanged, and also
  requires the constructor to reject any token without exactly one `:`. That constant has zero
  colons, so constructing with it raises `StorageException`.
- **Fix:** the constants are kept (TOKEN is the assertion probe) and the client is constructed with
  `'123456789:' . TOKEN` — a token of valid shape whose secret part contains the probe. Every
  `assertStringContainsString(self::TOKEN, …)` still has something to find, and construction
  exercises the real rule.
- **Files modified:** `tests/Unit/GetReturnsBytesTest.php`, `tests/Regression/GetFileTest.php`
- **Commit:** 19687f1, 9089f9d

**4. [Rule 1 - Bug] `FakeByteFetcher` could not represent two distinct stored files**
- **Found during:** Task 7, `testDistinctKeysKeepDistinctContent` failed
- **Issue:** the fake returned one `$bytes` for every path, so both keys resolved to the most
  recently configured body — the test could not distinguish "two keys kept distinct pointers" from
  "both keys point at one upload".
- **Fix:** added `bytesByPath`, keyed by the provider path; the test now writes two real files and
  registers bytes per `documents/FAKE_FILE_N`.
- **Files modified:** `tests/Fakes/FakeByteFetcher.php`, `tests/Regression/KeyIdentityTest.php`
- **Commit:** 9089f9d

**5. [Rule 3 - Blocking] 02-01's tests used a token the new rule rejects**
- **Found during:** Wave-2 gate
- **Issue:** `StoreDurabilityTest::testOneConnectionPerClient` and
  `StoreTracerTest::testClientHoldsOneStoreForItsLifetime` constructed with `'TOKEN'`, which has no
  colon. API-05's rule is new in this plan, so those call sites had to move.
- **Fix:** both now use `'123456789:secret'`.
- **Files modified:** `tests/Regression/StoreDurabilityTest.php`, `tests/Unit/StoreTracerTest.php`
- **Commit:** 9089f9d

**6. [Rule 3 - Blocking] 02-01's PHPStan ignore became unmatched**
- **Found during:** Task 6, `composer stan`
- **Issue:** 02-01 suppressed "property is only written" for `$token`/`$channel`/
  `$allowTokenExposure` with a comment saying to drop the block once 02-02 reads them. This plan
  reads all three, so PHPStan reported `ignore.unmatched`.
- **Fix:** removed the ignore block, exactly as its own comment instructed. `[OK] No errors`
  confirms the properties are genuinely read now.
- **Files modified:** `phpstan.neon`
- **Commit:** 9089f9d

**7. [Rule 3 - Blocking] Four gate greps matched their own documentation**
- **Found during:** Task 5, Task 6, Wave-2 gate
- **Issue:** `md5('')`, `explode()/strrpos()/preg_split`, `var_dump/print_r` and `InMemoryStore`/
  `md5(` in `KeyIdentityTest` each appeared only inside docblocks explaining what is *not* done.
  The gates are literal source greps.
- **Fix:** reworded the prose in `src/PathInput.php`, `src/CredentialedUrl.php` and
  `tests/Regression/KeyIdentityTest.php`. Every gate now returns zero, with the rationale intact.
- **Files modified:** `src/PathInput.php`, `src/CredentialedUrl.php`, `tests/Regression/KeyIdentityTest.php`
- **Commit:** 19687f1, 9089f9d

## Notes carried forward

- **Red-suite test count is 14, not the plan's predicted 12.** Task 7 both deletes
  `testPathAndBasenameProduceSameKey` and *adds* `testDistinctKeysKeepDistinctContent`, so
  `KeyIdentityTest` stays at 2 methods. Actual per-class counts: KeyIdentity 2, GetFile 2,
  StoreDurability 3, ResponseValidation 1, DeletedFile 1, DebugOutput 2, PathHandling 3 = 14.
  The plan's arithmetic assumed the add was a rename.
- **`SdkTelegramGateway::download()` throws rather than fetching.** The byte fetch belongs to
  `HttpByteFetcher`; implementing both would create a third token-bearing URI composition site,
  which success criterion 7 forbids. 02-03 must keep that split.
- **`PathInput`'s path-vs-content rule is "absolute OR existing file".** This is what makes
  `'chapter 1/2 notes'` content and `/var/www/missing.png` a rejected path. A relative
  non-existent name is therefore content, not a rejected path — recorded so 02-04's
  `PathNormalisationTest` does not assert the opposite.
- **`SdkTelegramGateway` is not yet exercised by a real upload.** The SDK is only reachable
  through `vendor/api/autoload.php` (loaded by `tests/bootstrap.php`), and no test performs a live
  call. Its `\Throwable` scrub is proven through the fake carrying the same chain shape.

## Known Stubs

None.

## Threat Flags

None beyond the plan's register. Two are worth citing at verification: T-02-09 (six paths asserted,
`var_export` documented as open) and T-02-11 (transport warning + SDK message both proven with a
positive control showing the token really was on the path).

## Self-Check: PASSED

- `src/CredentialedUrl.php`, `src/PathInput.php`, `src/Telegram/SdkTelegramGateway.php`,
  `src/Telegram/HttpByteFetcher.php` — all FOUND
- Commits 19687f1, 9089f9d — present in `git log`
- `phpunit -c phpunit.xml.dist` — 104 tests, 186 assertions, 0 failures, 0 errors (6 skipped: the pdo_sqlite contract)
- `phpunit -c phpunit-red.xml.dist` — 14 tests, exit 0
- `composer stan` — `[OK] No errors`
- `grep -rl -- 'Telegram\\Bot' src/` — exactly `src/Telegram/SdkTelegramGateway.php`
- `grep -rn 'file/bot' src/` — exactly the two named composition sites
