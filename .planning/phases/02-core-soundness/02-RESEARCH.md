# Phase 2: core-soundness — Research

**Researched:** 2026-10-29
**Domain:** PHP 8.1 library soundness rewrite (`telegramStorage` v1 → v2 `src/`)
**Confidence:** HIGH on validation architecture, harness mechanics, atomic-store mechanics,
`CredentialedUrl` leak surface, SDK seam, and pitfalls (all probed on the reference host).
MEDIUM on SQLite/CacheBacked store internals (not executable here). LOW on nothing blocking;
each LOW is flagged inline.

Every claim about existing code below was re-read or re-probed on the reference host during
this session. Probe commands and their literal output are quoted where the result is
surprising — a planner should be able to skip re-deriving them.

---

## Summary

1. **The host cannot run SQLite, Redis, or Memcached.** Re-probed: `extension_loaded('json')`
   `true`, `extension_loaded('pdo_sqlite')` `false`, `class_exists('SQLite3')` `false`,
   `class_exists('Redis')` `false`, `class_exists('Memcached')` `false`,
   `PDO::getAvailableDrivers()` `[]`. The **zero-extension JSON file store is the only
   backend that executes here**, so it is the one that must carry the Core Value in tests.
   This is not a re-litigation of a known fact — it is the fact that decides the whole
   validation table.
2. **The seven regression tests are characterization tests that are currently GREEN,** with
   exactly one structurally-wrong assertion each. Flipping them is a one-diff-per-test edit;
   all 14 tests currently pass (`Tests: 14, Assertions: 32, Warnings: 2, Deprecations: 7`,
   exit 0 — re-ran `vendor/bin/phpunit -c phpunit-red.xml.dist` this session).
3. **Each regression test loads `LegacyStorageHarness`, not the library.** `tests/bootstrap.php:5`
   requires `vendor/autoload.php` and `tests/bootstrap.php:9-12` requires
   `vendor/api/autoload.php`. Nothing in either bootstrap file knows about `src/`. Adding
   `src/` to the PSR-4 map is enough for autoloading **only after `composer dump-autoload`** —
   Composer 2.2.6 is on the host and that is a required, not optional, execution step.
4. **`CredentialedUrl` needs a custom exception to its own rule.** `json_encode()` yields `{}`
   (probed) and `var_dump()` honours `__debugInfo()` (probed), so D-05 works. But
   `serialize()` publishes the token verbatim and `var_export()`/`print_r(..., true)` publishes
   it too — probed. Only `__serialize()` stops the first; the other two cannot be stopped and
   are out of SND-04's testable scope. **The SND-04 proof must be scoped to
   `json_encode`, `var_dump`, `print_r` (to screen), `(string)` and `get_object_vars`** — not
   "no serialisation path ever".
5. **`rename(2)` + `flock` are subtly independent.** `flock` is per-*inode*, not per-path
   (probed: after `rename()` over a locked file, an already-open handle still reads the old
   bytes). The correct D-09 read path therefore re-`fopen()`s after taking the lock, never
   before, and the writer must **ignore** the reader lock and rely on `rename` alone.
6. **The vendored SDK's `uploadFile()` copies absent keys into the multipart as `''`,** which
   is why A-04 is worse than the audit said. `Api.php:976-984`: a missing `document` key means
   the loop never emits a `document` part at all — but a **null** one is `continue`d
   (`Api.php:977-979`) while **any non-resource scalar** is stringified (`Api.php:983`). The
   seam must validate its own inputs, because the SDK won't.

---

## Standard Stack

Everything is already installed and pinned by `composer.lock`; Phase 2 adds no dependency.

| Item | Version | Evidence |
|---|---|---|
| PHP | `8.1.2-1ubuntu2.28` (NTS, CLI) | `php -v` |
| PHPUnit | `10.5.66` | `vendor/bin/phpunit --version` |
| PHPStan | `2.3.4`, level 5 | `vendor/bin/phpstan --version`, `phpstan.neon:5` |
| Composer | `2.2.6` | `composer --version` — **relevant: `dump-autoload` is required, see § Harness** |
| ext available | `json`, `mbstring`, `curl`, `openssl`, `hash`, `posix`, `pcntl`, `fileinfo` | `php -m` |
| ext absent | `pdo_sqlite`, `sqlite3`, `redis`, `memcached`, `pdo_mysql` | `php -m`, and `PDO::getAvailableDrivers() → []` |
| Vendored SDK | `irazasyed/telegram-bot-sdk` v2.2.0 under `vendor/api/` | `vendor/api/composer/installed.json` |

**`ext-posix` being present matters**: `posix_geteuid()` is available, which lets a JSON-store
test skip the permissions-based failure case when running as root. `ext-pcntl` present means a
true "kill mid-write" test is *possible* (a child process `SIGKILL`ed between `fsync` and
`rename`) but is **not recommended** — see § Atomic JSON store mechanics for the cheaper
in-process simulation.

### Functions confirmed present with the signatures needed (probed by Reflection)

```
tempnam              (string $directory, string $prefix): string|false
rename               (string $from, string $to, $context=): bool
flock                ($stream, int $operation, $would_block=): bool
fflush               ($stream): bool
fsync                ($stream): bool
file_put_contents    (string $filename, mixed $data, int $flags=, $context=): int|false
fopen                ($stream …, string $mode, bool $use_include_path=, $context=)   ← no return type declared
fwrite               ($stream, string $data, ?int $length=): int|false
ftruncate            ($stream, int $size): bool
basename             (string $path, string $suffix=): string
realpath             (string $path): string|false
hash_file            (string $algo, string $filename, bool $binary=, array $options=): string|false
stream_copy_to_stream($from, $to, ?int $length=, int $offset=): int|false
json_decode          (string $json, ?bool $associative=, int $depth=, int $flags=): mixed
```

`fopen()` has **no declared return type** in PHP 8.1 — PHPStan level 5 treats the result as
`resource|false`. Every `fopen` needs an explicit `if ($fh === false) { throw … }` guard, not
`assert()`.

---

## Architecture Patterns

### Suggested `src/` layout (planner's call; this shape minimises coupling)

```
src/
  TelegramStorage.php              # the client: put/get/getOrNull/getUrl/durability/replayOrphans
  CredentialedUrl.php              # D-05 value object
  Durability.php                   # D-11 enum: Durable | CacheBacked | Volatile
  Metadata/Record.php              # D-08 rich record value object
  Metadata/MetadataStore.php       # the interface (owns ORPHAN_PREFIX, D-16)
  Metadata/JsonFileStore.php       # D-09 zero-extension, runs here
  Metadata/SqliteStore.php         # durable default, needs pdo_sqlite, skip-gated here
  Metadata/CacheBackedStore.php    # wraps a volatile PSR-16-ish cache, reports CacheBacked
  Exception/StorageException.php   # base, extends \RuntimeException (D-12)
  Exception/NotFoundException.php
  Exception/InvalidResponseException.php
  Exception/MetadataWriteFailedException.php   # required by D-18 — see Pitfall P-01
  Exception/TokenExposureNotAcknowledgedException.php  # required by D-06
```

Namespace: the ROADMAP defers namespace *finalisation* to 04-02, but PSR-4 autoloading
*requires* a namespace in this phase (`composer.json` cannot PSR-4-map a global class). The
pragmatic reading — used throughout this document — is: pick `TelegramStorage\` now, treat
04-02 as "finalise + `strict_types` + PSR-12", and note the choice in the plan. Confirm with
the user if it feels like scope creep; the alternative (Phase 2 keeps `classmap`) defeats DUR-02.

### Layering rule that makes D-13 hold mechanically

```
TelegramStorage (client)  →  TelegramGateway (interface, library-owned)
                          →  MetadataStore   (interface, library-owned)
```

`TelegramGateway` is a **library-defined interface** with library-typed returns
(`put(): UploadedFile` / `locate(): LocatedFile`), not SDK types. The SDK implementation
(`SdkTelegramClient` in Phase 2; replaced wholesale in Phase 3) is the only file allowed to
`use Telegram\Bot\…`. A single grep — `grep -rn 'Telegram\\Bot' src/` — then proves D-13:
exactly one file may match. That is a cheap, mechanical verification line the planner can
put in the plan's verification step.

---

## Don't Hand-Roll

| Temptation | Use instead | Why |
|---|---|---|
| A hand-written `explode('/')` basename | `basename()` + an explicit separator check | API-03 names `basename()`/`SplFileInfo`; `basename()` on Linux does **not** split `\`, so Windows separators need an explicit `str_contains($path, '\\')` rejection (probed: `basename('C:\\img\\photo.jpg')` → `'C:\img\photo.jpg'`) |
| `file_put_contents($f, $json, LOCK_EX)` | `tempnam`→`fwrite`→`fflush`→`fsync`→`rename` | D-10: `LOCK_EX` leaves a truncated file on crash, taking every key with it |
| A hand-rolled CRC/atomicity marker inside the JSON file | `rename(2)` | POSIX guarantees atomicity; anything else is a second mechanism that can disagree |
| `__get`/`__set` magic to hide the token | `private` property + `reveal()` + `__debugInfo()` | Probed: `private` + `__debugInfo` already covers `var_dump`, `print_r`, `json_encode` (as `{}`). Magic accessors add attack surface, not security |
| `finally` blocks that swallow after throwing | Record-then-throw, no `catch` in the library | D-18: catch only at the two seams (SDK + store), and only to rethrow a library type |
| A custom `assert()`-based precondition | `if (…) throw new StorageException(…)` | `zend.assertions` is `-1` in production builds; `assert` compiles to nothing |

---

## Common Pitfalls

### P-01 · D-12 lists three exceptions; D-06 and D-18 force two more

`02-CONTEXT.md:99-101` says "exactly three exception types", but `02-CONTEXT.md:63`
(`TokenExposureNotAcknowledgedException`) and `02-CONTEXT.md:127`
(`MetadataWriteFailedException`) both name a fourth and a fifth *by type*. Phase 4's plan
04-01 adds `TooLarge`, `Auth`, `RateLimit`, `Transport` as **siblings under the same base**.
Resolution that satisfies every decision: **five classes in Phase 2, all under
`StorageException`** — the three D-12 names plus the two D-06/D-18 names. `StorageException`
is the only class a caller needs to `catch`. Write this reconciliation into the plan so the
executor does not "fix" it back to three and break D-06/D-18.

### P-02 · `Message` extends `Collection`, so `->getDocument()` is not what you think

`BaseObject::get()` (`vendor/api/irazasyed/telegram-bot-sdk/src/Objects/BaseObject.php:36-46`)
re-wraps array items in `new static(...)`, and `BaseObject::__call` (`:118-138`) routes
`getDocument` through `snake_case()`. So **both** `$message['document']['file_id']` and
`$message->getDocument()->getFileId()` work — but the first returns a **raw array** and the
second returns a `Document` object. `Message::relations()` (`Objects/Message.php:41-60`) lists
`'document' => Document::class`.

Trap: `new Document($rawArray)` internally runs `getRawResult($rawArray)` →
`array_get($data, 'result', $data)`. If the raw document payload ever contains a `result` key,
the `Document` object silently loses everything else. **Do not rely on either access path in
the library.** The seam should read the response through the interface the fake already
provides (see § SDK seam) and the *tests* must assert on library behaviour, per
`CONCERNS.md:52-54`. Any assertion that depends on `getDocument()` breaks in Phase 3 for no
correctness reason.

### P-03 · `getUrl()` is the ONLY place the token may appear, and `__toString` is a leak

D-05 says `CredentialedUrl::reveal()` is the only accessor. Two escapes remain that the value
object cannot close, probed:

- `serialize($url)` → `O:…:"…":1:{s:…:"\0Class\0url";s:…:"https://api.telegram.org/file/botSECRET/…"}` — **leaks** unless `__serialize()` is defined.
- `var_export($url)` → `Class::__set_state(array('url' => 'https://…botSECRET…'))` — **leaks, unblockable**.
- `print_r($url, true)` → honoured `__debugInfo`, shows `[redacted]` (probed).
- `(new ReflectionProperty(…))->getValue($url)` → leaks, obviously, by design.

Therefore: add `__serialize()`/`__unserialize()` that redact, and **scope the SND-04 test to
`json_encode`, `var_dump`, `print_r`, `print_r(…, true)`, `(string)` and `get_object_vars`** —
six named paths, each one an assertion. Do not write a test that says "the token never
escapes"; that test cannot be written truthfully.

### P-04 · `__debugInfo` breaks `var_dump`-in-debugger expectations but not `===`

Two `CredentialedUrl` instances built from the same URL are `==` but not `===`. If a test
needs "same URL means same value", compare `reveal()`, not the objects. And `in_array()` /
`array_unique()` on a list of `CredentialedUrl` will use `__toString` if it exists — so either
do **not** define `__toString` (safer for SND-04: a missing cast throws `Error`, a present cast
returns a redaction that might fool a caller into logging it) or define it and test it. Pick
one, state it in the plan, test the chosen behaviour.

### P-05 · `phpstan.neon`'s `bootstrapFiles` must stay and must not grow

`phpstan.neon:14-15` loads `vendor/api/autoload.php` solely so PHPStan can resolve
`Telegram\Bot\Objects\Message` when `tests/Fakes/FakeTelegramClient.php` is analysed.
Phase 3 (03-01) deletes it. **Do not add any new `vendor/api/` type to any Phase 2 file** —
that would put a Phase-3 obligation on a file Phase 3 does not own. Probed consequence: with
`paths: [src]` and no `bootstrapFiles`, PHPStan level 5 is clean on the `src/`-shaped code
below. If `src/` ever imports an SDK type, the plan is wrong.

Probed level-5 tolerance on representative `src/` code (a scratch project, `level: 5`, no
bleedingEdge):

| Construct | PHPStan 2.3.4 level 5 |
|---|---|
| `return json_decode($json, true);` declared `: array` | **no error** (level 5 does not police `mixed`→`array`) |
| `return $d['file_id'];` on `mixed` declared `: string` | **no error** |
| `$fh = fopen(...); flock($fh, LOCK_SH);` with no `false` guard | **no error** |
| `foreach ($map as $k => $v)` over `array<string,mixed>` | **no error** |

So level 5 will **not** catch the mistakes that matter here. Add `checkMissingIterableValueType`
if-and-only-if the repo already uses it (it does not), and instead write the runtime guards by
hand. If the planner wants real value from static analysis, note that bumping to level 6+ is
Phase 4/5 scope, not this phase's.

### P-06 · Adding `src/` to `composer.json` requires `composer dump-autoload`

`vendor/composer/autoload_psr4.php` currently contains exactly three roots:
`TelegramStorage\Tests\`, `PhpParser\`, `DeepCopy\`. A new `autoload.psr-4` entry in
`composer.json` has **no effect until `composer dump-autoload` runs** — and `vendor/` is
partially tracked in git (314 files, `PROJECT.md:53-55`), so the regenerated
`vendor/composer/autoload_*.php` files will appear as a diff. That is expected and correct in
this phase; 03-03 untracks vendor. Put `composer dump-autoload` in the plan as an explicit
step **before** any test run, or every `src/` test will fail with a class-not-found.

### P-07 · `composer.json`'s `classmap: ["telegramStorage.php"]` must survive

`vendor/composer/autoload_classmap.php:1178` maps the global `TelegramStorage` →
`$baseDir/telegramStorage.php`. If `src/` gains `TelegramStorage\TelegramStorage`, both exist
and there is **no name collision** (different FQNs), so the classmap entry can stay through
Phase 2 and is removed in 04-03 as planned. Two consequences to state in the plan:

1. Do not delete `telegramStorage.php` in this phase — `classmap` pointing at a missing file
   makes Composer's autoloader warn on a hot path.
2. Do NOT write a test that instantiates the v1 global class; keep the two worlds disjoint.

### P-08 · Tabs stay; tests use 4 spaces. Do not "fix" either.

`CONVENTIONS.md:13-15` and `CONVENTIONS.md:126-131`: library source **keeps tabs** in Phase 2
(PSR-12 reformat is 04-02); **tests** already use 4 spaces and `declare(strict_types=1)`.
`tests/Regression/*.php:1-5` shows the test shape to copy: `declare(strict_types=1)`, PSR-4
`TelegramStorage\Tests\…`, `#[Test]` attributes, `final class`, 4-space indent. `src/` files
should mirror the test convention *except* indentation, which stays tabs. An executor that
runs a formatter over `src/` in this phase destroys the phase's attributable diff.

### P-09 · `phpunit.xml.dist` and `phpunit-red.xml.dist` both scan `tests/`; the red config scans `tests/Regression` only

`phpunit.xml.dist:12-15` → `<directory>tests</directory>`. `phpunit-red.xml.dist:12-15` →
`<directory>tests/Regression</directory>`. Two separate cache dirs
(`.phpunit.cache` vs `.phpunit.cache-red`). Consequence: **new Phase-2 unit tests placed under
`tests/Unit/` run in `composer test` but not in `composer test:regression`** — which is
exactly right, and it means the regression config only ever runs the seven flip tests.
If the planner wants the red config to keep working *after* `LegacyStorageHarness.php` is
deleted (required by `01-baseline-harness-VERIFICATION.md:124`), the flipped tests must no
longer reference the harness — see § Test-harness mechanics.

### P-10 · `failOnNotice="true"` is the live risk, not `failOnWarning`

Both configs set `failOnWarning="false"` (deliberate: A-04's warning *is* the defect) but
`failOnNotice="true"` (`phpunit.xml.dist:8`, `phpunit-red.xml.dist:8`). Phase 2 code that
triggers a `tempnam()` notice will **fail the suite**. Probed: `tempnam('/nonexistent_dir', 'x')`
emits `PHP Notice: tempnam(): file created in the system's temporary directory` and returns a
path in `/tmp` — silently *not* in the intended directory, which would also break D-09's
"same directory" requirement. **Always validate the target directory exists and is writable
before calling `tempnam()`**, and convert the failure to a library exception rather than
letting the notice fire.

### P-11 · `beStrictAboutOutputDuringTests="false"` is on; do not flip it in this phase

Flipping it would make `API-07`'s proof redundant and would obscure the DebugOutputTest
inversion. Flip in a later phase if at all.

### P-12 · A "missing key" and an "empty record" must be distinguishable

The D-08 record is `{file_id, byte_size, created_at, chat_id}`. `json_decode('{}', true)` is
`[]`, and `isset($data['file_id'])` is `false` — so `get()` on an empty record must raise
`InvalidResponseException`, not `NotFoundException`. Mirror the A-04 defect at the store layer
and the bug just moves down. Assert this in a store contract test (see V-14).

### P-13 · The orphan prefix is two-way

D-16 says the interface **rejects caller keys beginning with `__orphan__:`**. It also has to
**permit its own writes** under that prefix. A single `Record` type with no marker cannot tell
"caller wrote `__orphan__:x`" from "store wrote `__orphan__:x`", so the guard belongs on the
*public* path (`put()`) and the internal path (`putOrphan()`) must bypass it. Implement as two
methods on the store (`put(Record)`, `putOrphan(OrphanRecord)`) rather than one method plus a
flag — a boolean flag is exactly the kind of thing a later refactor flips.

---

## Validation Architecture

**This is the section a planner should build the plans from.** Each requirement gets one
concrete proof. Where a proof cannot execute on the reference host, that is stated with the
fallback.

Legend for "Runs here?": **YES** = executes on this host, green assertion proves the
requirement. **GATED** = executes only where `pdo_sqlite` exists; on this host it is *skipped*
(PHPUnit reports it as skipped, not passed — see § Skip mechanics), so the requirement is
carried by an alternative proof. **STATIC** = proven by grep/config, not by PHPUnit.

### Requirements → Proof

| Req | Proof | Test file | Runnable on this host? |
|---|---|---|---|
| **SND-01** | Save `A` under key `K`, save `B` under `K`, `get(K)` returns `B`'s bytes and **not** `A`'s. Inversion of `KeyIdentityTest::testDifferentContentSameBasenameCollides`: assert `assertSame($secondBytes, …)` and `assertNotSame($firstBytes, …)` against two distinct keys chosen by the caller. | `tests/Regression/KeyIdentityTest.php` (flipped) + `tests/Unit/KeyContractTest.php` | **YES** — JsonFileStore + FakeTelegramClient |
| **SND-02** | `FakeTelegramClient::$filePathIsNull = true`; `get()` throws `NotFoundException`; `getOrNull()` returns `null`; the bytes returned are never `false` and never a URL. Inversion of `DeletedFileTest::testMissingTelegramFileReturnsRootUrl`. | `tests/Regression/DeletedFileTest.php` (flipped) | **YES** |
| **SND-03** | `FakeTelegramClient::$omitDocumentKey = true`; `put()` throws `InvalidResponseException`; `assertSame([], $store->all())` — **no pointer written**; `$telegram->capturedSendParams` has 1 entry (upload happened) **and** the store has an orphan row under `__orphan__:<key>`. Inversion of `ResponseValidationTest::testMissingDocumentKeyIsNotDetected`: the current `assertSame('', $returned, …)` and `assertSame(['32d3ca…' => ''], $store->all(), …)` both invert. | `tests/Regression/ResponseValidationTest.php` (flipped) | **YES** |
| **SND-04** | `getUrl()` without `allowTokenExposure` throws `TokenExposureNotAcknowledgedException`. With the flag: `json_encode($url) === '{}'`; `json_encode(['url' => $url]) === '{"url":{}}'`; captured `var_dump` output contains `[redacted]` and **not** the token; `print_r($url, true)` likewise; `(string)` if `__toString` is defined. Inversion of `GetFileTest::testJsonEncodeOfResultLeaksToken` — the current `assertStringContainsString(self::TOKEN, $serialised, …)` becomes `assertStringNotContainsString(self::TOKEN, $serialised, …)` **plus** `assertSame('{}', (string) json_encode($url))`. | `tests/Regression/GetFileTest.php` (flipped) + `tests/Unit/CredentialedUrlTest.php` | **YES** — all six leak paths probed |
| **SND-05** | `InMemoryStore::$failNextSet = true` (already exists, `tests/Fakes/InMemoryStore.php:23`) → `put()` throws `MetadataWriteFailedException`; the exception message carries the `file_id`; **an orphan row exists** in the store under `__orphan__:<key>` carrying `file_id`, `byte_size`, `chat_id`, `failed_at`, `reason`; and `replayOrphans()` on a healed store writes the real pointer. "Rolled back" is rejected by D-15, so the assertion is on the log only. | **new** `tests/Unit/OrphanRecoveryTest.php` | **YES** |
| **DUR-01** | `JsonFileStore` writes to a real file in a `sys_get_temp_dir()` subdir; a **second** store instance constructed on the same path (i.e. a simulated process restart — new object, new handle, no shared memory) resolves every key. Stronger: spawn a separate PHP process via `proc_open`/`shell_exec` that reads and prints — this is the only proof that survives a real restart. Inversion of `StoreDurabilityTest::testPointerLostWhenStoreRestarts` (`assertFalse` → resolve-success) and `testEvictionLosesPointer`. | `tests/Regression/StoreDurabilityTest.php` (flipped) + `tests/Unit/JsonFileStoreContractTest.php::testSurvivesNewInstance` | **YES** |
| **DUR-02** | The interface exists and **three** classes implement it. Probed mechanically: `assertTrue(interface_exists(MetadataStore::class))` and `assertContains(MetadataStore::class, class_implements(JsonFileStore::class))` etc. For `SqliteStore`, `class_implements()` works **without instantiating**, so this assertion runs even on a host with no `pdo_sqlite`. | `tests/Unit/MetadataStoreContractTest.php::testAllImplementationsSatisfyInterface` | **YES** (as a `class_implements` assertion — it does *not* need the extension) |
| **DUR-03** | One store per client, not per call. `InMemoryStore::$connects` is the existing counter; for the new code the equivalent is a store spy that counts `put`/`get` **without** counting a "connection", so the honest assertion is on the client: `$client->durability()` twice must not re-resolve the backend, and a fake store that counts `connect()` must show `1` after construct + 5 puts. Inversion of `StoreDurabilityTest::testConnectionOpenedPerCall` (`assertGreaterThanOrEqual(2, …)` → `assertSame(1, …)`). | `tests/Regression/StoreDurabilityTest.php` (flipped, `testConnectionOpenedPerCall`) + `tests/Unit/ClientWiringTest.php::testOneStorePerClient` | **YES** |
| **DUR-04** | `$client->durability()` returns the `Durability` enum. `assertSame(Durability::Durable, …)` for SqliteStore-backed, `Durability::CacheBacked` for the cache impl, `Durability::Volatile` for the in-memory test double. Enum, not bool, per D-11: assert `assertNotSame(Durability::Durable, $cacheBacked->durability())` — a boolean would fail this. | **new** `tests/Unit/DurabilityReportingTest.php` | **YES** — the enum accessor needs no extension; only the *SQLite-backed* client needs one (GATED, see below) |
| **DUR-05** | (a) The zero-extension store is constructed and passes its full contract suite here — the whole JsonFileStore test file is the proof it works with no extension. (b) **Backend selection fails at construct**: `assertSame(1, count($store->all()))` after a `put` on a healthy client → then a client constructed with a bogus backend name/`sqlite` on this host throws `StorageException` **before** `$telegram->callCount` becomes 1. Inversion of the B-02 shape: currently no early failure exists. | **new** `tests/Unit/BackendSelectionTest.php` | **PARTLY YES** — the JSON path and the fail-at-construct path both run here. The `SqliteStore` happy path is **GATED** (`#[RequiresPhpExtension('pdo_sqlite')]`). |
| **API-01** | Two halves. (a) `get()` returns bytes: `assertSame($expectedBytes, $client->get($key))` where the fake's byte source is a fixture file. (b) `getUrl()` exists and returns a `CredentialedUrl` (`assertInstanceOf`). The token-free branch is satisfied by D-05/D-06: `assertNotContains($token, json_encode($url))`. | `tests/Unit/GetReturnsBytesTest.php` + `tests/Regression/GetFileTest.php` (flipped) | **YES** |
| **API-02** | `put()` accepts **path | stream | string content** and the key is explicit. `assertSame($bytes, $client->get('caller-chosen-key'))` after `$client->put('caller-chosen-key', '/path/file.png')`; same for `fopen('php://temp')` and for a literal string. Negative: there is **no** `put($path)`-only overload — `assertSame(2, (new ReflectionMethod(Client::class, 'put'))->getNumberOfRequiredParameters())`. | **new** `tests/Unit/PutContractTest.php` | **YES** |
| **API-03** | Tilde, Windows separator, trailing separator, URL and empty input each raise a distinct, named `StorageException` with a message naming the input. Inversion of `PathHandlingTest::testTildeIsNotExpanded` (assert `~` is rejected **or** expanded — pick one and document it), `testTrailingSlashCollapsesToEmptyKey` (assert exception, not `md5('')`), `testWindowsSeparatorIsNotSplit` (assert explicit handling). `assertStringNotContainsString('d41d8cd98f00b204e9800998ecf8427e', $keyUsed)` is the single-line diff that kills the v1 class of bug. | `tests/Regression/PathHandlingTest.php` (flipped) + `tests/Unit/PathNormalisationTest.php` | **YES** |
| **API-04** | `channel` is a required constructor parameter with no default. Probed mechanically: `assertGreaterThanOrEqual(2, (new ReflectionMethod(Client::class, '__construct'))->getNumberOfRequiredParameters())`, **and** `new Client($token)` throws `\ArgumentCountError` (not a `StorageException` — it is a language-level contract). Also assert the client refuses an empty channel string with a `StorageException` before I/O (C-03's "fails before network"). | **new** `tests/Unit/ConstructorContractTest.php` | **YES** |
| **API-05** | Empty/malformed token throws `StorageException` at construct, **before** any network call: `assertSame(0, $telegram->callCount)` after the throw. Data-provide `['', ' ', 'not-a-token', 'abc:def']` (the last is malformed: a real Bot API token is `<digits>:<35 url-safe chars>`; probe the exact shape before asserting — see Open Questions). | **new** `tests/Unit/ConstructorContractTest.php::testRejectsMalformedToken` | **YES** |
| **API-07** | Two proofs. (a) Inversion of `DebugOutputTest::testLibraryWritesToStdout`: `ob_start(); $client->put(...); $client->get(...); assertSame('', (string) ob_get_clean());`. (b) STATIC grep: `grep -rEn '\b(echo\|print\|var_dump\|print_r\|printf\|var_export)\b' src/` returns nothing. Do (b) as a documented plan verification step, not a PHPUnit test — a test that shells out to grep is flaky across environments. | `tests/Regression/DebugOutputTest.php` (flipped) + plan verification `grep` | **YES** |

### Requirements that need an explicit GATED/fallback decision

| Requirement | The gap | Fallback proof that must be in the plan |
|---|---|---|
| **DUR-01 / DUR-02 / DUR-04, SQLite path** | `SqliteStore`'s *happy path* cannot execute: `extension_loaded('pdo_sqlite')` is `false` (probed). | `.claude/CLAUDE.md`-less; the roadmap's own mitigation (`ROADMAP.md:163`) is that the JSON fallback is exercised. Plan must (i) gate SQLite tests with `#[RequiresPhpExtension('pdo_sqlite')]` so they are **skipped**, never failing; (ii) prove the *interface* compliance via `class_implements()` (runs here); (iii) prove the *default-is-durable* claim via `Durability` reporting on a mock that claims `Durable`; (iv) add a plan-level verification note: "SQLite happy path is unproven on the reference host — first green CI run on a `pdo_sqlite` host is the real proof (05-01)". |
| **DUR-05, "SQLite is the default"** | Cannot be observed here. | Prove the *selection logic* against a stub `extension_loaded()` (inject a "which backend would you choose" resolver) rather than the real thing. If the resolver is a private static, that is a design smell the plan should call out — make the backend choice injectable so it is testable without the extension. |
| **SND-05 "rolled back" branch** | D-15: Telegram has no delete-from-history API. | Not implementable — proven by *absence*: a test asserting `assertFalse(method_exists($telegram, 'deleteFromHistory'))` is theatre; instead, document in the plan that only the "recorded in a recovery log" branch applies and cite `02-CONTEXT.md:115-117`. |
| **SND-04, `var_export` / `serialize`** | `var_export` cannot be intercepted (probed); `serialize` only with `__serialize`. | Scope the test as in P-03. Add `__serialize`/`__unserialize` that redact. Document `var_export` as an unfixable escape in the class docblock — that is honesty, not a gap. |

### Skip mechanics (PHPUnit 10.5.66, verified by reading the source)

- `PHPUnit\Framework\Attributes\RequiresPhpExtension` exists
  (`vendor/phpunit/phpunit/src/Framework/Attributes/RequiresPhpExtension.php`) and is
  `TARGET_CLASS | TARGET_METHOD | IS_REPEATABLE`. Constructor: `(string $extension, ?string $versionRequirement = null)`.
- Evaluation lives in `vendor/phpunit/phpunit/src/Metadata/Api/Requirements.php:64-75`: it calls
  `extension_loaded($metadata->extension())` and, if the extension is missing, records
  `'PHP extension %s is required.'`. **This produces a SKIP, not a failure.**
- Use the **attribute form**, matching the repo's existing `#[Test]` style
  (`tests/Regression/KeyIdentityTest.php:7`). The old `TestCase::requiresExtension()` method
  **does not exist in PHPUnit 10** (grep for `requiresExtension` across `vendor/phpunit/phpunit/src/`
  returns nothing in `TestCase.php`). An executor who writes `$this->requiresExtension('pdo_sqlite')`
  will get `Error: Call to undefined method`.
- `markTestSkipped()` remains available and is the right tool for non-extension conditions
  (e.g. "running as root, so the permission-failure branch is unprovable"). `posix_geteuid()`
  is available to detect that.

### Test-file placement rule

`phpunit.xml.dist:12-15` runs `tests/` (everything). `phpunit-red.xml.dist:12-15` runs
`tests/Regression` only. So:

- **Flipped characterizations** stay in `tests/Regression/` (they must remain the "proof of the
  fix" artifact).
- **New contract tests** go in `tests/Unit/` and reach only `composer test`.
- **Store contract tests** should be a single abstract base class
  (`tests/Unit/MetadataStoreContractTestCase.php`) extended by one thin class per backend
  (`JsonFileStoreTest`, `SqliteStoreTest` with `#[RequiresPhpExtension('pdo_sqlite')]`,
  `CacheBackedStoreTest`, `InMemoryStoreTest`). That is how DUR-02 gets *real* coverage: all
  four share one contract, three of which run here.

---

## Test-harness mechanics

### What the seven tests are today

Every regression test shares this shape (verified across all seven files):

1. `declare(strict_types=1)` + `namespace TelegramStorage\Tests\Regression;`
2. `use PHPUnit\Framework\Attributes\Test;` and `use PHPUnit\Framework\TestCase;`
3. `use TelegramStorage\Tests\Support\LegacyStorageHarness;` — **the class under test**
4. `use TelegramStorage\Tests\Fakes\{FakeTelegramClient, InMemoryStore};` — the two seams
5. `final class XTest extends TestCase`
6. `setUp()` builds `new LegacyStorageHarness($telegram, $store, 'TOKEN')`
7. Each call is wrapped in `ob_start()` / `ob_end_clean()` because v1 `echo`s
   (`telegramStorage.php:43`, `:50`) — the wrapper is needed *only* because of B-04.

The test **never touches `telegramStorage.php`**, and never touches the vendored `Api` class
directly: `FakeTelegramClient` returns real `Telegram\Bot\Objects\{Message,File}` objects
(`tests/Fakes/FakeTelegramClient.php:56-90`).

### What each inversion requires — file by file

| File | Test(s) | What the flip needs |
|---|---|---|
| `KeyIdentityTest.php` | `testDifferentContentSameBasenameCollides` (:34), `testPathAndBasenameProduceSameKey` (:65) | Replace `saveFile(path)` with `put($key, $path)` twice under one key; assert the second `get($key)` equals the second content. `testPathAndBasenameProduceSameKey` loses its point once keys are caller-supplied — fold it into a "the key is whatever the caller passed" assertion, or delete it and say so in the plan. **Do not keep asserting `md5('img.png')`.** |
| `GetFileTest.php` | `testReturnsTokenBearingUrl` (:35), `testJsonEncodeOfResultLeaksToken` (:55) | Rename both (a test called `…LeaksToken` that asserts *no* leak is a lie in the test list). `testReturnsTokenBearingUrl` → `testReturnsBytesNotUrl`. Keep `const TOKEN` (:21) — it is the probe string. `assertNotFalse(filter_var(...))` (:46) must invert to `assertNull(filter_var($result, FILTER_VALIDATE_URL))` only if `get()` returns bytes; if bytes are binary, `filter_var` is meaningless — use `assertSame($fixtureBytes, $result)`. |
| `DeletedFileTest.php` | `testMissingTelegramFileReturnsRootUrl` (:22) | `$telegram->filePathIsNull = true` (:25) stays. `assertStringEndsWith('/botTOKEN/', $result, …)` (:38-42) → `$this->expectException(NotFoundException::class)` **before** the call. Keep the "upload happened" note. Rename to `testMissingTelegramFileThrowsNotFound`. |
| `ResponseValidationTest.php` | `testMissingDocumentKeyIsNotDetected` (:27) | The strongest inversion in the suite. Keeps `assertCount(1, $telegram->capturedSendParams)` (:40) — that stays true. `assertSame('', $returned)` (:43-47) → `expectException(InvalidResponseException::class)`. `assertSame(['32d3…' => ''], $store->all())` (:48-52) → **must move to a `try/catch`** because `expectException` stops the method: wrap the `put()` in `try { … } catch (InvalidResponseException $e) { $thrown = $e; }` then assert `assertSame([], $store->all())` **and** `assertNotNull($thrown)`. The "so the file can never be fetched again" tail (:54-62) becomes the orphan assertion. |
| `StoreDurabilityTest.php` | `testPointerLostWhenStoreRestarts` (:22), `testEvictionLosesPointer` (:51), `testConnectionOpenedPerCall` (:70) | Restart test: invert `assertFalse($after)` (:43) to `assertSame($expectedBytes, $after)`. `testEvictionLosesPointer` proves **nothing** about a durable store — it becomes a `CacheBackedStore`-specific test asserting `Durability::CacheBacked` and that eviction therefore *does* lose the pointer (that is the cache backend's honest contract). `testConnectionOpenedPerCall`: `assertGreaterThanOrEqual(2, $store->connects)` (:83-87) → `assertSame(1, $store->connects)`. |
| `DebugOutputTest.php` | `testLibraryWritesToStdout` (:21), `testOutputWouldCorruptJsonResponse` (:47) | `assertMatchesRegularExpression('/set key: …/', $onSave)` (:29-33) → `assertSame('', $onSave)`. Same for `$onGet` (:39-43). `testOutputWouldCorruptJsonResponse` (:57-62) → `assertStringNotContainsString('set key:', $leaked)` **and** `assertSame('', $leaked)`. |
| `PathHandlingTest.php` | `testTildeIsNotExpanded` (:30), `testTrailingSlashCollapsesToEmptyKey` (:55), `testWindowsSeparatorIsNotSplit` (:69) | All three currently rely on `$storage->lastKeyUsed()` (`tests/Support/LegacyStorageHarness.php:81-84`) — **that accessor disappears with the harness.** Replace with `expectException(StorageException::class)` per input. The trailing-slash test's `assertSame('d41d8…', …)` (:62-65) inverts to `expectException`. The Windows test's `assertSame(md5('C:\\img\\photo.jpg'), …)` (:75-79) inverts to `expectException`. Keep `assertFalse(is_file('~/img.png'))` (:48-51) — it is a *fact about PHP*, still worth pinning. |

### The `lastKeyUsed()` problem — the one thing that makes the flip non-mechanical

`LegacyStorageHarness::lastKeyUsed()` (`tests/Support/LegacyStorageHarness.php:81-84`) is the
only way `KeyIdentityTest` and `PathHandlingTest` observe the key. `InMemoryStore::all()`
gives the same view for `KeyIdentityTest` (assert on `array_keys($store->all())`) and
`ResponseValidationTest` (already does). `PathHandlingTest` loses the accessor entirely, which
is fine because the flipped assertions are all "throws". **Plan 02-04 must therefore flip
`PathHandlingTest` and `KeyIdentityTest` at the same time as it deletes the harness**, or the
suite is red in between. Sequence the plans accordingly — a plan that deletes the harness
before flipping all seven is a broken intermediate state.

### Autoloading `src/` for both PHPUnit configs

Current state (probed):

- `vendor/composer/autoload_psr4.php` → `TelegramStorage\Tests\ => tests/`, plus `PhpParser`, `DeepCopy`.
- `vendor/composer/autoload_classmap.php:1178` → `'TelegramStorage' => $baseDir . '/telegramStorage.php'`.
- `tests/bootstrap.php:5` → `require_once __DIR__ . '/../vendor/autoload.php';`
- `tests/bootstrap.php:9-12` → `require_once __DIR__ . '/../vendor/api/autoload.php';` (guarded by `is_file`)

**Both configs use the same bootstrap** (`phpunit.xml.dist:4`, `phpunit-red.xml.dist:4`), so a
single change serves both. The required steps:

1. `composer.json` gains `"autoload": { "psr-4": { "TelegramStorage\\": "src/" }, "classmap": ["telegramStorage.php"] }`
   — **both** entries. Removing `classmap` now breaks P-07.
2. Run `composer dump-autoload` (Composer 2.2.6 present). This regenerates
   `vendor/composer/autoload_psr4.php` and `autoload_static.php`. Until it runs, **no `src/`
   class resolves** and both suites fail with "Class not found". Put this in the plan as an
   explicit task with a verification step (`php -r 'require "vendor/autoload.php"; var_dump(class_exists("TelegramStorage\\TelegramStorage"));'`).
3. `tests/bootstrap.php` needs **no change**: `vendor/autoload.php` will already carry the
   `TelegramStorage\` prefix. Do not add a second `require` of `src/` — that is exactly the
   `include`-vs-`require_once` smell API-06 warns about.
4. The red suite keeps working because it only ever referenced `TelegramStorage\Tests\Support\LegacyStorageHarness`,
   which is autoloaded by the unchanged `tests/` PSR-4 root. Once 02-04 deletes the harness,
   the flipped tests must reference `src/` classes and therefore the *same* autoload step
   covers both suites.
5. `phpstan.neon` needs `src` added to `paths` (`phpstan.neon:6-9`) — and **`bootstrapFiles`
   must stay** because `tests/Fakes/FakeTelegramClient.php:7-8` still imports SDK types.

**Verified:** the root `.gitignore` contains `/vendor/` (plus `/build/`, `.phpunit.result.cache`,
`.phpunit.cache/`, `.phpunit.cache-red/`). So the regenerated `vendor/composer/autoload_*.php`
files are **invisible to `git status`** — `composer dump-autoload` is a local execution step,
not a committable artifact. Consequence for the plan: a fresh clone has the *stale* autoloader
until someone runs `composer dump-autoload` (or `composer install`), so **the plan must make
that step explicit and must not assume a checked-in autoloader**. Note the tension with
`03-03`, which untracks `vendor/` properly and adds a committed `composer.lock`; until then
`vendor/` exists on disk but is untracked, and the committed `composer.lock` is the only
record of the tree.

---

## `MetadataStore` interface design

### Minimum shape the 16 requirements force

```php
interface MetadataStore
{
    public const ORPHAN_PREFIX = '__orphan__:';   // D-16: owned here, not by callers

    /** @throws StorageException on any backend failure */
    public function put(string $key, Record $record): void;   // rejects keys starting with ORPHAN_PREFIX

    /** @throws NotFoundException when absent, InvalidResponseException when present-but-malformed */
    public function get(string $key): Record;

    public function has(string $key): bool;

    public function durability(): Durability;                  // D-11

    // D-16 orphan surface — separate methods so the prefix guard cannot be bypassed accidentally
    public function putOrphan(string $key, OrphanRecord $orphan): void;
    /** @return array<string, OrphanRecord> */
    public function orphans(): array;
    public function forgetOrphan(string $key): void;

    /** Bind once per client (DUR-03). */
    public function connect(): void;                           // or a constructor contract
}
```

`Record` (D-08, no content hash): `file_id: string`, `byte_size: int`, `created_at: int`
(Unix timestamp — match `FakeTelegramClient`'s `'date' => 1700000000` at
`tests/Fakes/FakeTelegramClient.php:58`), `chat_id: string`. Serialise with explicit keys, not
`get_object_vars()`, so a future property addition cannot silently change the on-disk format.

`OrphanRecord` (D-16): `file_id`, `byte_size`, `chat_id`, `failed_at`, `reason` (+ the original
`Record`'s fields so `replayOrphans()` can reconstruct the write).

### Serialisation contract that both SQLite and JSON can honour

`Record::toArray(): array{file_id:string,byte_size:int,created_at:int,chat_id:string}` and
`Record::fromArray(array $data): self` throwing `InvalidResponseException` on a missing or
wrong-typed field. **One** serialisation path, two storage encodings (SQL columns vs JSON
object). This is what makes the shared contract test in § Validation actually mean something:
the same `Record` round-trips through three backends identically.

### Keep the un-runnable implementations honest

| Impl | Runs here? | How to keep it honest |
|---|---|---|
| `JsonFileStore` | **yes** | Full contract suite + crash-simulation tests. This is the reference implementation. |
| `SqliteStore` | no (`pdo_sqlite` absent) | `#[RequiresPhpExtension('pdo_sqlite')]` on the test class; `class_implements()` assertion runs anyway (DUR-02); contract suite is inherited, so first green CI run on a `pdo_sqlite` host executes it unchanged. |
| `CacheBackedStore` | yes, **without** Redis/Memcached — back it with a PSR-16-shaped interface and test against an array-cache test double | Contract suite + a `durability() === CacheBacked` assertion + an explicit "eviction loses the key" test. That test *documents* the tradeoff D-11 exists to express. |
| `InMemoryStore` (test fake) | yes | Stays in `tests/Fakes/`, retrofitted to implement `MetadataStore` (it already has `set`/`get`/`restart`/`flush`/`failNextSet`/`connects` at `tests/Fakes/InMemoryStore.php:20-78`). **Do not fork it** (`02-CONTEXT.md:195-199`). |

---

## Atomic JSON store mechanics (D-09)

### The exact writer sequence

```
1. ensure parent dir exists + is_dir() + is_writable()      ← prevents the tempnam() NOTICE (P-10)
2. $tmp = tempnam($dir, '.store-');   if ($tmp === false) throw StorageException
                                      + verify dirname($tmp) === realpath($dir)   ← tempnam can silently
                                        fall back to /tmp; probed with a nonexistent dir
3. $fh = fopen($tmp, 'wb');           if ($fh === false) { @unlink($tmp); throw }
4. loop fwrite() until all bytes written; check the return each time (fwrite can short-write)
5. fflush($fh)                        → true
6. fsync($fh)                         → true   (probed on PHP 8.1.2: bool(true))
7. fclose($fh)
8. rename($tmp, $target)              → true   (atomic on POSIX; same filesystem because same dir)
                                      on false: @unlink($tmp); throw StorageException
```

Probed end to end in `/tmp/probe2`: `fflush`→`true`, `fsync`→`true`, `rename`→`true`,
`file_get_contents` reads back the new bytes.

**Notes that a planner would otherwise get wrong:**

- `tempnam()` creates the file with mode `0600` and owner = the process euid (probed:
  `decoct(fileperms())` → `100600`). A store shared across users therefore loses readability
  after the first `rename`. If cross-user access is a requirement, `chmod(0644)` between
  `fclose` and `rename`. Not a requirement here — but state the decision.
- `tempnam($directory, …)` **silently ignores** `$directory` if it is not usable and writes to
  `sys_get_temp_dir()` instead, emitting a **notice** (probed: `tempnam(): file created in the
  system's temporary directory`, returning `/tmp/st_5nYxfq`). With
  `failOnNotice="true"` (`phpunit.xml.dist:8`) this fails the test suite, and silently the
  store stops being atomic (different filesystem ⇒ `rename` is not atomic, it is copy+delete).
  **The `realpath(dirname($tmp)) === realpath($dir)` check in step 2 is not optional.**
- `fsync()` on a read-only or non-file stream warns and returns `false` (probed:
  `fsync(): Can't fsync this stream!` on `STDOUT`). Never call `fsync` on the reader handle.
- `fsync` on a `fopen($dir, 'r')` directory handle returned `true` (probed). Durability purists
  fsync the directory too so the `rename` itself is durable. Optional for this workload —
  state the choice; a crashed host may lose the rename but never sees a half file, which is
  the actual guarantee D-09 claims.

### The reader sequence — and why `flock` is subtler than it looks

`flock` is **per inode**, not per path. Probed: open `$f`, lock it `LOCK_SH`, then `rename()`
a new file over `$f` — the already-open handle still `fread()`s the **old** bytes. So:

```
1. $fh = fopen($target, 'rb');        if ($fh === false) throw NotFoundException   ← absent file
2. flock($fh, LOCK_SH)                (blocking)
3. re-stat/read through THIS handle — you may be reading the pre-rename inode, which is
   INTACT (rename did not truncate it), so the read is safe and consistent
4. json_decode($contents, true, 512, JSON_THROW_ON_ERROR)
5. flock($fh, LOCK_UN); fclose($fh)
```

Two consequences worth writing into the plan:

- **Because `rename` never truncates the old inode, the shared lock is belt-and-braces, not the
  load-bearing mechanism.** The atomicity comes from `rename`. `flock` protects against a
  *second writer* doing something non-atomic, so use `LOCK_SH` on read and **no lock at all on
  write** (the writer's temp file is private and unnamed to anyone else). Do not take
  `LOCK_EX` on the writer's target path — it would serialise writers needlessly and could
  deadlock a reader that upgraded.
- Reading an inode that has been renamed away is *fine* and *is* the atomicity property. Do
  not "fix" this by `clearstatcache()`+`stat()` before/after — that reintroduces the
  read-then-reopen race.

### How a test simulates a crash mid-write — cheapest first

1. **Preferred: inject the failure, don't kill anything.** Give `JsonFileStore` a seam — an
   optional `callable $afterWrite` (test-only, defaulted) or a `protected function commit(string $tmp, string $target): bool`
   that a test subclass overrides to return `false`/throw. Then assert: the target file is
   **byte-identical to before** and the store still resolves every prior key. Zero flakiness,
   runs everywhere.
2. **Second: a real `EACCES`.** `chmod(0555, $dir)` so `tempnam()` cannot create a temp file,
   then `put()` must throw `StorageException` and the previous file must be untouched. Skip
   when `posix_geteuid() === 0` (root ignores mode bits) — this is where `markTestSkipped()`
   earns its keep, not the extension gate.
3. **Third (use only if (1) and (2) are judged insufficient): a killed child.** `ext-pcntl` is
   present, so `proc_open` a PHP script that writes half a file then `posix_kill(getmypid(), SIGKILL)`.
   Then assert the target file is unchanged. Correct but slow and platform-sensitive; also
   proves nothing more than (1). **Recommendation: (1) + (2); do not do (3).**

**B-01 is the requirement this protects** (`DUR-01`); the crash test's real assertion is
"a crash during a write leaves every *other* key readable", which is exactly the sentence
D-10 uses to reject `LOCK_EX`.

---

## `CredentialedUrl` value object (D-05) — probed behaviour, all six paths

Probe class: `private string $url`, `reveal()`, `__debugInfo(): ['url' => '[redacted]']`,
optionally `__toString()` returning `[redacted]`.

| Path | Result | Safe? |
|---|---|---|
| `json_encode($u)` | `{}` | ✅ |
| `json_encode(['url' => $u])` | `{"url":{}}` | ✅ |
| `json_encode($u, JSON_THROW_ON_ERROR)` | `{}` | ✅ |
| `var_dump($u)` | `object(U)#1 (1) { ["url"]=> string(10) "[redacted]" }` | ✅ (via `__debugInfo`) |
| `print_r($u)` | `U Object ( [url] => [redacted] )` | ✅ (via `__debugInfo`) |
| `print_r($u, true)` | same, as string | ✅ |
| `(string) $u` | `[redacted]` if `__toString` defined; `Error` otherwise | ✅ / irrelevant |
| `get_object_vars($u)` (from outside) | `[]` | ✅ |
| `$u->url` / `$u->url = 'x'` | `Error: Cannot access private property` | ✅ |
| `serialize($u)` | `O:…{s:…:"\0U\0url";s:…:"https://…botSECRET…"}` | ❌ **leaks** |
| `serialize()` with `__serialize()` | `O:…{s:3:"url";s:10:"[redacted]"}` | ✅ |
| `var_export($u)` / `var_export($u, true)` | `U::__set_state(array('url' => 'https://…botSECRET…'))` | ❌ **leaks, unblockable** |
| `ReflectionProperty::getValue()` | leaks | ❌ by design |

**Implementation decision the plan must state:**

- Implement `__serialize(): array { return ['url' => self::REDACTED]; }` and
  `__unserialize(array $d): void { $this->url = self::REDACTED; }` — a round-tripped
  `CredentialedUrl` is deliberately *useless*. That is the correct failure mode: a caller who
  serialises a credential should get garbage, not a working token.
- **Do not** implement `__set_state()` — it would resurrect the `var_export` path with a
  working object. Leaving it undefined means `var_export` output is not even reconstable by
  the class itself, which is a mild mitigant.
- Decide `__toString`: **recommend omitting it**, so `"…" . $url` is a fatal `Error` rather
  than a plausible-looking `[redacted]` that a caller might ship to users. If the plan prefers
  convenience, define it and add the assertion.
- The token itself **must never be in `StorageException`'s message** (`PROJECT.md:74-75`).
  A `getUrl()` failure path that does `sprintf('could not build URL for %s', $url)` would
  string-cast and, with `__toString` absent, throw `Error` — wrap that in the client only if
  `__toString` exists. Write the exception messages by hand, never by interpolating the value.

---

## SDK seam (D-13 / D-07 / A-03 / A-04)

### `Api::sendDocument()` → what comes back

- `Api::sendDocument(array $params)` at `vendor/api/irazasyed/telegram-bot-sdk/src/Api.php:423-426`
  → `$this->uploadFile('sendDocument', $params)`.
- `uploadFile()` at `Api.php:972-994`. The interesting loop (`Api.php:976-989`): a `null`
  param is **skipped** (`:977-979`); a non-resource, non-`url` param is `is_file()`-checked,
  then `filter_var(…, FILTER_VALIDATE_URL)`-checked, then `(new InputFile($contents))->open()`
  if either, else `(string) $contents` (`:981-984`). So a stray scalar becomes a **string
  form part**, never an error.
- `Api.php:993` → `return new Message($response->getDecodedBody());`
- `BaseObject::__construct` (`Objects/BaseObject.php:22-27`) → `getRawResult()` (`:95-98`) →
  `array_get($data, 'result', $data)` — **the `{ok, result}` envelope is stripped**, so the
  `Message`'s items are the message fields directly.

**Fields available on the `Message` (top level):** `message_id`, `date`, `chat`, `document`,
`from`, `text`, `photo`, … — the full list is `Message::relations()` (`Objects/Message.php:41-60`)
plus whatever the payload contains (the class is a `Collection`; unknown keys survive as raw
values).

**Accessor paths, exactly:**

| Path | Returns |
|---|---|
| `$msg['document']` | **raw `array`** for the document (`Collection::offsetGet`, `vendor/api/illuminate/support/Collection.php:1561`) |
| `$msg['document']['file_id']` | `string` from a raw array — **works by accident** (`ARCHITECTURE.md:102-121`) |
| `$msg->getDocument()` | `Document` object via `BaseObject::__call` (`BaseObject.php:118-138`) → `get()` (`:36-46`) → `new static($items['document'])` |
| `$msg->getDocument()->getFileId()` | `string` — **works, different machinery** |
| `$msg['document']['file_name']` / `['file_size']` | present on a real Bot API response; the fake supplies them (`tests/Fakes/FakeTelegramClient.php:63-67`) |

**A-04 shape:** with **no** `document` key at all, `$msg['document']` hits
`Collection::offsetGet`, which does `return $this->items[$key];` on a missing key → **PHP 8
Warning "Undefined array key"**, evaluates to `null`, then `['file_id']` on `null` → **another
warning**, evaluates to `null`, then `(string) null` → `''`. Re-confirmed against
`tests/RED-BASELINE.md:53-86`. **Nothing throws.** This is the exact defect SND-03 must stop:
the seam must check `isset()` before casting, and an absent key is an
`InvalidResponseException` **after** the upload is known to have happened → orphan + throw.

**A-03 shape:** `Api::getFile()` at `Api.php:647-652` → `new File($response->getDecodedBody())`.
`File` (`Objects/File.php`) declares only `getFileId()`, `getFileSize()`, `getFilePath()`.
When Telegram reports the file is gone, `result.file_path` is **`null`** — accessor path
`$file['file_path']` or `$file->getFilePath()`; both yield `null`. v1 concatenates it into a
URL (`telegramStorage.php:25`) → `'https://api.telegram.org/file/botTOKEN/'` + `''`. Also
`getFileSize()` is `(Optional)` and may be absent.

### Exception classes the SDK throws (so the seam can catch `\Throwable` and rethrow)

All under `vendor/api/irazasyed/telegram-bot-sdk/src/Exceptions/`:

| Class | Extends | Thrown when |
|---|---|---|
| `TelegramSDKException` | `\Exception` | base; also thrown by `Api::__construct` for a missing token (`Api.php:97-100`), by `InputFile::open()` for unreadable files, and by `GuzzleHttpClient::send()` when the request fails with no response |
| `TelegramResponseException` | `TelegramSDKException` | created by `TelegramResponse::decodeBody()` (`TelegramResponse.php:154-176`) whenever `decodedBody['ok'] === false` (`:140-143`, `:170-174`) |
| `TelegramOtherException` | `TelegramSDKException` | the `previousException` inside a `TelegramResponseException` (`TelegramResponseException.php:69`) |
| `TelegramUndefinedPropertyException` | `\Exception` (**not** the SDK base) | declared but not thrown in the paths this library uses |

Plus, from the HTTP layer, unwrapped: `GuzzleHttp\Exception\…` — but `GuzzleHttpClient::send()`
(`HttpClients/GuzzleHttpClient.php:92-106`) converts a `RequestException` **with** a response
into a `TelegramResponse` (so `TelegramResponseException` wins), and one **without** a response
into `TelegramSDKException`.

**Seam contract (D-13):**

```php
try {
    $message = $this->api->sendDocument(['chat_id' => $this->channel, 'document' => $path]);
    // …validate…
} catch (InvalidResponseException $e) {
    throw $e;                        // library type, already correct
} catch (\Throwable $e) {
    throw new StorageException('telegram upload failed', 0, $e);   // NEVER re-expose $e's class
}
```

- `catch (\Throwable)` — not `catch (\Exception)` — because a PHP `Error` (e.g.
  `Call to undefined function array_get()` if the Illuminate helper autoload ever breaks) must
  also convert. That is exactly the Phase-3-safety D-13 buys.
- Chaining with `$previous: $e` **does** retain the SDK type in the trace. That is acceptable
  (it is diagnostic, not part of the contract). If the requirement is read strictly, chain
  with `null` and copy only the message — but then debugging loses the cause. **Recommend
  chaining**, and state the interpretation in the plan.
- **The token must not appear in the rethrown message.** `TelegramResponseException`'s message
  is the API `description` (`TelegramResponseException.php:47`), which does not contain the
  token — but `$e->getMessage()` from a Guzzle connect error can contain the full URL. Scrub
  or replace the message; never `sprintf('%s', $e->getMessage())` blindly.

### The seam interface (library-owned, no SDK types)

```php
interface TelegramGateway
{
    /** @throws InvalidResponseException|StorageException */
    public function upload(string $channel, string $path): UploadedFile;   // file_id, byte_size
    /** @throws NotFoundException|StorageException */
    public function locate(string $fileId): LocatedFile;                   // file_path, byte_size
    public function download(string $filePath): string;                    // the bytes
}
```

`UploadedFile`/`LocatedFile` are library value objects with `string $fileId`,
`int $byteSize`, `string $filePath`. `C-03` (`02-CONTEXT.md` / `CONCERNS.md:22`) is verified
through `FakeTelegramClient::$capturedSendParams` — assert `$params['chat_id']` equals the
constructor-supplied channel and **never** `'@my_activity'`. That is a one-line assertion and
it is the whole of C-03's proof.

### `get()`'s byte fetch (Claude's discretion, `02-CONTEXT.md:135-136`)

Today the only HTTP path available is Guzzle 6 via the vendored SDK. **Do not build the
download on top of `Api`** — there is no `downloadFile()` in this SDK version. Options:

1. `file_get_contents('https://api.telegram.org/file/bot'.$token.'/'.$filePath)` — works, but
   the token is in a URI that a warning or exception message could echo. Requires
   `allow_url_fopen` (default on, but not guaranteed).
2. Guzzle 6 `Client` already in the vendor tree — heavier, needs `bootstrapFiles` reachability.
3. **Recommended for testability:** a third library interface
   `ByteFetcher { fetch(string $url): string }` with a Guzzle implementation and a
   `FakeByteFetcher` in `tests/Fakes/`. Then `get()` is fully testable with zero network, and
   Phase 3 swaps the implementation, not the contract. This is also the only way SND-01's
   "returns the newer content" assertion can compare real bytes.

---

## PHPStan level 5 + `src/`

### Change needed to `phpstan.neon`

```neon
parameters:
    level: 5
    paths:
        - src            # ← the only addition
        - tests/Support
        - tests/Fakes
        - tests/Regression
    bootstrapFiles:
        - vendor/api/autoload.php    # ← KEEP; tests/Fakes imports SDK types
    excludePaths:
        - vendor/*
```

That is the whole change. Probed with a scratch project at `level: 5` (no bleedingEdge): PHPStan
2.3.4 raised **no error** on any of the constructs a fresh `src/` naturally produces —

- `return json_decode($json, true);` in a method declared `: array`
- `return $d['file_id'];` where `$d` is `mixed` and the return is `: string`
- `flock($fh, LOCK_SH)` with no `false` guard on `$fh`
- `foreach` over `array<string,mixed>`

Consequence: **level 5 is not a safety net for this phase.** Do not let a plan claim
"PHPStan proves the guards exist". The guards are proven by tests. If the repo later wants
real analysis, level 6+ or `bleedingEdge`'s stricter checks are Phase 4/5.

`tests/Support` is in `paths` today and will be empty after the harness deletion — remove that
line in 02-04 or PHPStan errors with "path does not exist" (verify: PHPStan 2 does error on a
missing configured path; if uncertain, keep the directory or drop the entry in the same commit).

`Confidence: MEDIUM` on the exact PHPStan behaviour when a configured path disappears —
verification step: run `composer stan` immediately after deleting the harness.

---

## Code Examples

### Writer (D-09), complete

```php
private function commit(array $rows): void
{
    $dir = $this->directory;
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new StorageException(sprintf('metadata directory is not writable: %s', $dir));
    }

    $tmp = tempnam($dir, '.store-');
    if ($tmp === false || realpath(dirname($tmp)) !== realpath($dir)) {
        if ($tmp !== false) {
            @unlink($tmp);
        }
        throw new StorageException('could not create a temporary metadata file');
    }

    $json = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $fh = fopen($tmp, 'wb');
    if ($fh === false) {
        @unlink($tmp);
        throw new StorageException('could not open the temporary metadata file');
    }

    $written = 0;
    $length = strlen($json);
    while ($written < $length) {
        $n = fwrite($fh, substr($json, $written));
        if ($n === false || $n === 0) {
            fclose($fh);
            @unlink($tmp);
            throw new StorageException('short write to the metadata file');
        }
        $written += $n;
    }

    if (!fflush($fh) || !fsync($fh)) {
        fclose($fh);
        @unlink($tmp);
        throw new StorageException('could not flush the metadata file to disk');
    }
    fclose($fh);

    if (!rename($tmp, $this->path())) {
        @unlink($tmp);
        throw new StorageException('could not atomically replace the metadata file');
    }
}
```

### Reader

```php
/** @return array<string, array<string, mixed>> */
private function load(): array
{
    $path = $this->path();
    $fh = @fopen($path, 'rb');
    if ($fh === false) {
        return [];                       // no file yet == empty store, not an error
    }

    try {
        if (!flock($fh, LOCK_SH)) {
            throw new StorageException('could not lock the metadata file for reading');
        }

        $raw = stream_get_contents($fh);
        flock($fh, LOCK_UN);
    } finally {
        fclose($fh);
    }

    if ($raw === false || $raw === '') {
        throw new InvalidResponseException('the metadata file is empty');
    }

    try {
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (\JsonException $e) {
        throw new InvalidResponseException('the metadata file is not valid JSON', 0, $e);
    }

    if (!is_array($decoded)) {
        throw new InvalidResponseException('the metadata file does not contain an object');
    }

    /** @var array<string, array<string, mixed>> $decoded */
    return $decoded;
}
```

### `Durability` enum (D-11)

```php
enum Durability: string
{
    case Durable = 'durable';        // survives process death; writes are not atomic-per-key
    case CacheBacked = 'cache-backed'; // may be evicted; persistence depends on the cache's config
    case Volatile = 'volatile';      // lost on restart, by design
}
```

`DUR-04` says "reports its durability class so callers can **warn**". The enum's `name` is the
string a caller logs; do not add a `description()` method — that is a Phase 5 presentation
concern.

---

## State of the Art

- **Atomic file replacement on POSIX**: `write-temp → fsync → rename(2)` is the standard
  pattern (SQLite's journal, `dpkg`'s `.dpkg-tmp`, `git`'s ref updates). The key property is
  that `rename` within one filesystem atomically replaces the directory entry; a reader either
  sees the whole old file or the whole new one. This is what makes an O(n) whole-file rewrite
  acceptable at the workload size in `PROJECT.md:8-9`.
- **Modern PHP credential wrappers** (e.g. Symfony's `SensitiveParameter` attribute, PHP 8.2's
  `#[\SensitiveParameter]`) solve the *stack-trace* leak. **PHP 8.1 does not have that
  attribute** — it is 8.2+. So the Phase-2 answer must remain "type + `__debugInfo` +
  `reveal()`", and the plan should note that 8.2 would let exception frames also redact
  automatically. Do not use `#[\SensitiveParameter]` here; the floor is 8.1 (`composer.json:7`).
- **`flock` semantics**: advisory, per-inode, per-open-file-description on Linux. `rename`
  does not invalidate an existing lock on the *old* inode — probed above. Modern advice is
  "don't use `flock` for what `rename` already guarantees", which is why the writer takes no
  lock in the recommended design.

---

## Open Questions

1. **Namespace name.** `TelegramStorage\` vs `Ivanf\TelegramStorage\` — ROADMAP defers the
   final choice to 04-02 but PSR-4 needs one now. `composer.json:2` says
   `ivanf/telegram-storage`; the test namespace is already `TelegramStorage\Tests\`
   (`composer.json:18-21`), so `TelegramStorage\` is the consistent pick. **Recommend
   `TelegramStorage\`; confirm with the user if the package name suggests otherwise.**
2. **Token format regex for API-05.** The Bot API token is documented as
   `<bot_id>:<35 url-safe chars>` but the exact character class and length have changed over
   time. A too-strict regex rejects valid tokens; a too-loose one lets garbage through.
   **Recommendation:** reject `''`, whitespace-only, and any string without exactly one `:` —
   assert "no `:` at all" and "empty" are rejected; do **not** assert a 35-char suffix. This
   is a `Confidence: MEDIUM` item to settle at plan time by reading
   `https://core.telegram.org/bots/api#authorizing-your-bot` rather than guessing.
3. **Where `replayOrphans()` lives** — client or store (`02-CONTEXT.md:139`). **Recommend the
   client**, because a replay needs both the store *and* the gateway (it must re-validate the
   `file_id` is still live). A store-only `replayOrphans()` cannot detect a dead Telegram file
   and would silently reintroduce A-03 in the recovery path.
4. **`get()` return type for binary content.** `string` is the obvious answer (bytes). Note
   that this makes `get()` load the whole file into memory — acceptable at the ≤50 MB Bot API
   limit, but worth a `@throws` note and a plan decision about a future `stream()`.
5. **Does the root `.gitignore` ignore `vendor/`?** — **Answered:** yes, `/vendor/` is ignored
   (see § Test-harness mechanics, "Autoloading `src/`"). No longer an open question; recorded
   there because it changes the plan's `dump-autoload` step from "commit the autoloader" to
   "run it locally, verify with a `class_exists` probe".
6. **`tests/Unit/` vs `tests/Contract/` naming.** No existing convention. `tests/Unit/` is the
   safe default; `phpunit.xml.dist:12-15` picks up anything under `tests/`.

---

## Sources

### Read in full (this session)

- `.planning/phases/02-core-soundness/02-CONTEXT.md` — D-01..D-18 (binding)
- `.planning/ROADMAP.md:49-75` (§ Phase 2), `:158-167` (risk register)
- `.planning/REQUIREMENTS.md:12-59` (the 16 in-scope requirement texts)
- `.planning/STATE.md`, `.planning/PROJECT.md`
- `tests/RED-BASELINE.md` (all 117 lines), all seven `tests/Regression/*.php`
- `tests/Fakes/FakeTelegramClient.php`, `tests/Fakes/InMemoryStore.php`,
  `tests/Support/LegacyStorageHarness.php`, `tests/bootstrap.php`
- `.planning/codebase/{ARCHITECTURE,CONVENTIONS,STACK,CONCERNS}.md`
- `.planning/research/AUDIT-v1.md`
- `.planning/phases/01-baseline-harness/01-baseline-harness-VERIFICATION.md`
- `telegramStorage.php`, `composer.json`, `phpunit.xml.dist`, `phpunit-red.xml.dist`, `phpstan.neon`

### Vendored SDK, read for the seam

- `vendor/api/irazasyed/telegram-bot-sdk/src/Api.php:88-124` (`__construct`), `:423-426`
  (`sendDocument`), `:647-652` (`getFile`), `:946-959` (`post`), `:972-994` (`uploadFile`)
- `…/src/Objects/BaseObject.php:22-27, 36-46, 95-98, 118-138`
- `…/src/Objects/Message.php:41-60`, `…/src/Objects/File.php`, `…/src/Objects/Document.php`
- `…/src/TelegramResponse.php:140-176`, `…/src/Exceptions/*.php`,
  `…/src/HttpClients/GuzzleHttpClient.php:92-106`, `…/src/FileUpload/InputFile.php`
- `vendor/api/illuminate/support/Collection.php:1561` (`offsetGet`)

### Empirical probes (commands run, output quoted inline)

- `php -v`, `php -m`, `php -r '…extension_loaded/class_exists/PDO::getAvailableDrivers…'`
- `php -r '…ReflectionFunction signatures for tempnam/rename/flock/fflush/fsync/…'`
- `php -r 'tempnam() in same dir / nonexistent dir'` → mode `100600`, notice + `/tmp` fallback
- `fflush → fsync → rename` sequence in `/tmp/probe2`, plus `fsync` on `rb` / directory / `STDOUT`
- `flock` `LOCK_SH` vs `LOCK_EX|LOCK_NB`, and `rename` over a locked open handle
- `CredentialedUrl` probe: `json_encode`, `var_dump`, `print_r`, `var_export`, `serialize`
  (with and without `__serialize`), `get_object_vars`, private-access `Error`, Reflection
- PHPStan 2.3.4 level 5 against `src/`-shaped code (scratch project)
- `vendor/bin/phpunit -c phpunit-red.xml.dist` → `Tests: 14, Assertions: 32, Warnings: 2, Deprecations: 7`, exit 0
- `vendor/bin/phpstan analyse -c phpstan.neon` → `[OK] No errors`
- `vendor/bin/phpunit --version`, `vendor/bin/phpstan --version`, `composer --version`
- `vendor/composer/autoload_psr4.php`, `autoload_classmap.php:1178`, `autoload_files.php`

---

*Phase: 02-core-soundness*
*Researched: 2026-10-29*
