# Concerns — finding-to-anchor index

Bridges `.planning/research/AUDIT-v1.md` (prose findings) to executable tests (plan 01-03).
Every audit ID appears exactly once. Where a finding has no single `file:line`, the *search*
that establishes it is recorded instead.

## Index

| ID | Anchor | One-line claim | Proving test (plan 01-03) | Closed by |
|---|---|---|---|---|
| A-01 | `telegramStorage.php:33-38`, `:75-79` | Identity is `md5(basename(path))` — no content hash, so edited files and same-basename files resolve to the wrong content | `KeyIdentityTest::testDifferentContentSameBasenameCollides` | 02-02 |
| A-02 | `telegramStorage.php:20-30`, `:25` | Docblock promises content; returns a URL with the bot token embedded | `GetFileTest::testReturnsTokenBearingUrl` | 02-02 |
| A-03 | `telegramStorage.php:23-29` | No liveness check; a `null` `file_path` yields `.../bot<TOKEN>/` and is returned as success | `DeletedFileTest::testMissingTelegramFileReturnsRootUrl` | 02-03 |
| A-04 | `telegramStorage.php:35-36` | `sendDocument` response never validated; missing `document` key throws *after* the upload | `ResponseValidationTest::testMissingDocumentKeyIsNotDetected` | 02-03 |
| B-01 | `telegramStorage.php:48-57`, `:69-73` | Pointer lives only in volatile Memcached; restart/eviction orphans files permanently | `StoreDurabilityTest::testPointerLostWhenStoreRestarts` | 02-01 |
| B-02 | `telegramStorage.php:70` | `ext-memcached` undeclared; absent on reference host, so it fails *after* upload | — (proven by suite-wide absence of ext-memcached; see RED-BASELINE.md) | 02-01 |
| B-03 | `telegramStorage.php:32-39`; `readme.md:2` | No size guard, no chunking, despite the stated limit | — (phase 4) | 04-01 |
| B-04 | `telegramStorage.php:43`, `:50` | `echo` inside a library corrupts every consumer's output | `DebugOutputTest::testLibraryWritesToStdout` | 02-04 |
| B-05 | `telegramStorage.php:20-39` (whole public surface) | No error handling; raw SDK/Guzzle exceptions reach the caller | — (phase 4) | 04-01 |
| C-01 | `telegramStorage.php:15-18`; `engine.php:3` | Token never validated; empty token committed | — (phase 4) | 04-02 |
| C-02 | `telegramStorage.php:75-79`; `engine.php:6` | `~` not expanded, Windows separators and trailing `/` unhandled; URL and local path collide on key | `PathHandlingTest::testTildeIsNotExpanded` | 02-04 |
| C-03 | `telegramStorage.php:12` | `chat_id` hardcoded to a foreign public channel, not overridable | — (phase 2, asserted via `FakeTelegramClient::$capturedSendParams`) | 02-02 |
| C-04 | `telegramStorage.php:2`; `engine.php:4` | CWD-relative `include`, not `require_once __DIR__` | — (phase 3) | 03-03 |
| D-01 | repo-wide: `git ls-files vendor \| wc -l` → 314 of 317 | `vendor/` committed | — (phase 3) | 03-03 |
| D-02 | `vendor/api/composer/installed.json` | Guzzle 6.3.3, Illuminate 5.4.36, SDK 2.2.0 — all EOL | — (phase 3) | 03-01 |
| D-03 | repo-wide: no root `composer.json` | Not a Composer package | — (phase 3) | 03-03 |
| E-01 | repo-wide: no `tests/` dir, no `phpunit.xml` | Zero tests | `tests/Regression/*` — this plan creates the suite | 01-03 |
| E-02 | repo-wide: no `.github/workflows/`, no `.travis.yml` | No CI | — (phase 5) | 05-01 |
| E-03 | `.mimocode/.gitignore` only; no root `.gitignore` | Wrong ignore file (Node artifacts in a PHP repo) | — (phase 3) | 03-03 |
| E-04 | repo-wide: no `LICENSE` at root | No licence while redistributing BSD-3/MIT code | — (phase 4) | 04-03 |
| E-05 | `telegramStorage.php:82`; `engine.php:13` | Closing `?>` followed by newline | — (phase 4) | 04-02 |
| E-06 | `telegramStorage.php` throughout | Tabs, no strict types, no type declarations, `sizeof()` | — (phase 4) | 04-02 |
| E-07 | `telegramStorage.php:41-79` | Misleading names (`prepareFileName`, `getFile($localpath)`, `memcached*`) | — (phase 2/4) | 04-02 |
| E-08 | `readme.md:1-5` | 5 lines; claims Redis/MongoDB, no install/usage/config | — (phase 5) | 05-02 |

24 of 24 findings indexed.

## Behavioural quirks to preserve as test fixtures

Three facts that plan 01-03 encodes. All are probe results, not inferences.

### 1. `$tData['document']['file_id']` works only because `Message` extends `Collection`

`Api::sendDocument()` returns `new Message(...)` (`Api.php:993`), and
`BaseObject extends Collection` (`BaseObject.php:10`). `$tData['document']` hits
`Collection::offsetGet` (`Collection.php:1561`) and returns a **raw array**; `['file_id']`
then applies to that array.

The documented route `->getDocument()->getFileId()` also works, via
`BaseObject::__call` (`:118-138`).

**Fixture requirement:** tests must assert on the *library's contract* — "a saved id is
retrievable" — never on which access path is used. Asserting `['document']['file_id']`
literally would break at Phase 3's SDK swap for no correctness reason.

### 2. A trailing slash collapses to the empty filename

`prepareFileName('/var/www/a/b/')` → `""`, therefore key = `md5("")` =
`d41d8cd98f00b204e9800998ecf8427e`.

Every directory-style path shares one key. Real probe output.

### 3. `~` is not expanded, so two different inputs share a key

`prepareFileName('~/img.png')` → `"img.png"`; the real file `img.png` yields
`md5("img.png")` = `d10c88f869301b1238f53cfdff8e9d7c`.

`~/img.png` and `img.png` therefore collide. `is_file("~/img.png") === false` — verified.
This is why the shipped `engine.php:6` example cannot work.

## What this map does NOT cover

The Telegram Bot API's own behaviour — rate limits, the current per-method upload ceiling,
the requirement that the bot be an admin of the target channel — is **out of scope** for a
code map. Those live in `PROJECT.md` under Constraints. The code makes no attempt to model
any of them, which is itself the finding (B-03, B-05).
