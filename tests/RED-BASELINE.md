# RED baseline — v1's defects, pinned as executable tests

**Recorded**: 2026-02-14
**Command**: `vendor/bin/phpunit -c phpunit-red.xml.dist`
**Result**: `OK, but there were issues! Tests: 14, Assertions: 32, Warnings: 2, Deprecations: 7.`

## The convention: characterization, not red

These are **characterization tests**. Each one asserts v1's *actual, wrong* behaviour and
names the defect in its method name.

Why not a genuinely failing suite? A red suite blocks CI indefinitely and trains everyone to
ignore red. A characterization suite is green from day one, runs in CI immediately, and when
Phase 2 fixes a defect the test must be **flipped** to the correct assertion — a one-line
diff per test that cannot be faked. The green state *is* the evidence that v1 is broken in
exactly the named way.

## Environment

```
PHP 8.1.2-1ubuntu2.28
PHPUnit 10.5.66
ext-memcached: ABSENT
```

`ext-memcached` is absent, and the suite still runs end to end. That is the point: v1 cannot
start at all without the extension (`telegramStorage.php:70`), so a fake store is not a
convenience — it is the only way to execute v1's logic on this machine or any stock PHP
build.

## The 7 defects

| Audit ID | Test method | v1's wrong behaviour | Flipped by |
|---|---|---|---|
| A-01 | `KeyIdentityTest::testDifferentContentSameBasenameCollides` | Two files sharing a basename share one key; the later save silently wins for both paths | 02-02 |
| A-02 | `GetFileTest::testReturnsTokenBearingUrl` | `getFile()` returns a URL with the bot token embedded, not file content | 02-02 |
| A-03 | `DeletedFileTest::testMissingTelegramFileReturnsRootUrl` | A missing `file_path` yields `.../botTOKEN/` and is returned as success | 02-03 |
| A-04 | `ResponseValidationTest::testMissingDocumentKeyIsNotDetected` | A response with no `document` key writes an **empty-string pointer** and returns `''` as success | 02-03 |
| B-01 | `StoreDurabilityTest::testPointerLostWhenStoreRestarts` | A store restart permanently orphans every uploaded file | 02-01 |
| B-04 | `DebugOutputTest::testLibraryWritesToStdout` | `echo` inside the class writes to the consumer's output buffer on every call | 02-04 |
| C-02 | `PathHandlingTest::testTildeIsNotExpanded` | `~` is never expanded; `~/img.png` and `img.png` collide on one key | 02-04 |

Supporting tests in the same classes, also green:

- `KeyIdentityTest::testPathAndBasenameProduceSameKey`
- `GetFileTest::testJsonEncodeOfResultLeaksToken`
- `DebugOutputTest::testOutputWouldCorruptJsonResponse`
- `StoreDurabilityTest::testEvictionLosesPointer`
- `StoreDurabilityTest::testConnectionOpenedPerCall` (DUR-03)
- `PathHandlingTest::testTrailingSlashCollapsesToEmptyKey`
- `PathHandlingTest::testWindowsSeparatorIsNotSplit`

## Correction to the audit: A-04 is worse than recorded

The audit (`.planning/research/AUDIT-v1.md`, A-04) predicted a PHP 8 `Error` on the missing
`document` key. **Probe result: it does not throw.**

Measured behaviour with the `document` key absent:

```
returned:        ''                                    ← saveFile() reports success
store contents:  {"32d3ca5e23f4ccf1e4c8660c40e75f33":""}
subsequent get:  false
```

Mechanism: `Illuminate\Support\Collection::offsetGet` (`Collection.php:1563`) raises an
*undefined array key* **warning**, which evaluates to `null`. Casting `null` to string in
`memcachedSet($key, (string) $file_id)` writes `""`. So:

- the upload **did** happen,
- the pointer is a dead empty string,
- `saveFile()` returns `""` as though it had worked,
- the file is permanently unretrievable, and
- **nothing throws, so no caller notices.**

This is strictly worse than a crash. Silent data loss with a success return value. The test
asserts the measured behaviour, not the predicted one, and `AUDIT-v1.md` should be read
alongside this correction.

The two warnings reported by the run come from this single test and *are* the defect:

```
Collection.php:1563   Undefined array key "document"
LegacyStorageHarness.php:54   Trying to access array offset on value of type null
```

## The 7 deprecations are Phase 3's, not ours

All originate from `vendor/api/illuminate/support/Collection.php` lines 1477, 1508, 1529,
1550, 1561, 1573, 1588 — `ArrayAccess` offset methods whose signatures predate PHP 8. They
are the concrete symptom of running Illuminate **5.4.36** on PHP 8.1.

`failOnDeprecation="false"` is therefore deliberate in Phase 1. **Plan 03-01 flips it** after
the dependency swap (`PKG-02`). So is `failOnWarning="false"`: A-04's assertion *requires*
the warning to occur.

## How Phase 2 flips these

One sentence per test — the inverted assertion:

- **KeyIdentityTest**: instead of asserting the second save wins for the first path, assert
  that each distinct content gets its own key and the first path still resolves to the first
  file.
- **GetFileTest**: instead of asserting the token is in the result, assert the result is the
  file's bytes and contains no credential.
- **DeletedFileTest**: instead of asserting a bare-root URL is returned, assert a typed
  not-found result.
- **ResponseValidationTest**: instead of asserting `''` is written as a pointer, assert a
  typed exception is raised **and** no pointer is written — with the upload treated as a
  recoverable orphan, not a silent success.
- **StoreDurabilityTest**: instead of asserting `false` after a restart, assert the pointer
  survives it; and assert one connection per client, not per call.
- **DebugOutputTest**: instead of asserting on captured output, assert the output buffer is
  empty.
- **PathHandlingTest**: instead of asserting `~` collides with `img.png`, assert `~` is
  either expanded or rejected, and that a trailing slash and a Windows separator are handled
  explicitly rather than collapsing to `md5("")`.
