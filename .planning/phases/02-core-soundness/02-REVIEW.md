---
phase: 02-core-soundness
phase_number: "02"
reviewed_at: "2026-10-29"
depth: standard
files_reviewed: 54
status: issues_found
findings:
  critical: 1
  warning: 1
  info: 2
  total: 4
---

# Code Review — Phase 02: Core soundness

**Depth:** standard | **Files reviewed:** 54 (25 under `src/`, 29 tests/fixtures/config)
**Scope:** the whole phase diff, `a270a6c^..HEAD`

## Findings

### CR-01 — A numeric-string caller key makes the entire store unreadable
**Severity:** Critical (fixed during review)
**File:** `src/Metadata/JsonFileStore.php` — `commit()`, `load()`

A PHP array whose keys are `"0"`, `"1"`, `"2"` … *in order* is a list, so plain
`json_encode($rows)` emitted a **JSON list** rather than an object. Since `load()` correctly
rejects a list (T-02-04), the store became permanently unreadable the moment a caller used such a
key — and a caller key is any string, including a numeric one. The write appeared to succeed; every
subsequent `get()`/`has()`/`put()` on that store threw `InvalidResponseException`.

This was introduced by my own fix for the JSON-list acceptance problem earlier in the phase: the
`isObjectMap()` key-sequence heuristic was unsound in both directions — it *rejected* legal
`{"0":…}` stores and it existed only because the writer emitted a list in the first place.

**Fix:** `commit()` now encodes with `JSON_FORCE_OBJECT`, so the map always serialises as a JSON
object; `load()` discriminates the shape with a non-associative decode (`$shape instanceof
\stdClass`) instead of inspecting key sequences. Both directions are covered by
`JsonFileStoreTest::testNumericStringKeysRoundTripThroughAReopenedStore`, and the four existing
malformed-store tests still pass.

### WR-01 — `HttpByteFetcher` let a non-`RuntimeException` escape the scrub
**Severity:** Warning (fixed during review)
**File:** `src/Telegram/HttpByteFetcher.php` — `fetch()`

The error handler always throws `RuntimeException`, so `catch (RuntimeException)` covered the
transport path it installs. But any *other* throwable from `file_get_contents` would have escaped
the `try` unscrubbed, carrying a message that may contain the credentialed URI — exactly the leak
the class exists to prevent.

**Fix:** added a `catch (\Throwable $e)` arm rethrowing a `StorageException` with the same
hand-written literal. The `finally { restore_error_handler(); }` already guaranteed the handler was
restored, so no change was needed there.

### IN-01 — A relative path resolves against the process working directory
**Severity:** Info (by design, documented)
**File:** `src/PathInput.php` — `resolve()`

A string is treated as a path when it is absolute or names an existing file; `is_file()` resolves a
relative name against the process CWD. So `put('k', 'a-b.png')` uploads that file when it exists in
the CWD and stores the literal text `'a-b.png'` as content when it does not. This is inherent to
using existence as the discriminator and is the mechanism that makes `'chapter 1/2 notes'` work as
content. Callers who want a path should pass an absolute one. Worth a line in the Phase-5 README
rather than a code change.

### IN-02 — `replayOrphans()` writes the pointer before forgetting the orphan
**Severity:** Info (acceptable, idempotent)
**File:** `src/TelegramStorage.php` — `replayOrphans()`

If `forgetOrphan()` throws after a successful `put()`, the pointer exists *and* the orphan row
remains. A second `replayOrphans()` then rewrites the same pointer (idempotent, last-write-wins by
`put()`'s contract) and retries the delete. No data is lost and no duplicate pointer can exist — the
key is the identity. The alternative (forget first) would risk losing the only recovery row if the
pointer write then failed, which is strictly worse.

## Areas checked and found sound

- **Token safety.** Six serialisation paths asserted with positive controls; the transport warning
  and the SDK exception message both proven with a control showing the token really was on the path.
  `var_export` is correctly documented as an open escape rather than claimed safe.
- **SDK containment.** Exactly one file imports `Telegram\Bot\…`; no `catch (\Telegram` or
  `catch (\Guzzle` anywhere; every seam chains `$previous`.
- **Key identity.** No `md5`/`sha1`/`hash_file` call in library code — the single `hash_file` match
  is `put()`'s docblock recipe.
- **SQL injection.** `SqliteStore` interpolates only its literal DDL table names; every value binds
  through `execute()`. No `query()` call exists.
- **Atomic write.** `tempnam` → short-write-checked `fwrite` loop → `fflush` → `fsync` → `rename`,
  with the `realpath(dirname($tmp)) === realpath($dir)` guard; forced-rename-failure test proves the
  previous file stays byte-identical.
- **Reserved prefix.** Declared once, used only through the interface constant, guarded in both
  directions with assertions on each.
- **Output silence.** Buffer asserted `''` around both `put()` and `get()`, plus a JSON round-trip
  proving the consequence.
- **No rollback theatre.** No `deleteMessage`/`rollBack`/`undoUpload` symbol pretends to undo an
  upload.

## Verification after fixes

- `vendor/bin/phpunit -c phpunit.xml.dist` — 129 tests, 245 assertions, 0 failures, 0 errors
- `vendor/bin/phpunit -c phpunit-red.xml.dist` — 15 tests, 0 failures, 0 errors
- `composer stan` — `[OK] No errors`
- `composer lint` — exit 0
