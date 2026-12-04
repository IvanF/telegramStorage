# Audit: telegramStorage v1 (defects, gaps, logic errors)

**Audited:** 2026-02-14 (commit `4d98e85`, branch `master`)
**Method:** manual review + empirical probes against the vendored SDK, PHP 8.1.2, Composer 2.2.6
**Scope:** `telegramStorage.php` (82 LOC), `engine.php` (13 LOC), `readme.md`, vendored deps.

Every finding below is backed by a probe that was actually executed, or by a
`file:line` citation. Findings are ordered by severity, not by file position.

---

## Summary

The v1 is a **2018 proof-of-concept** (last commit 2018-06-09) that has never been
upgraded. It ships 3 hand-written files and 314 vendored files. It has:

- **no tests, no CI, no composer.json, no .gitignore, no license**
- **1.9 MB of dependencies committed into the repo** (`vendor/` is tracked)
- a dependency tree that is **EOL and known-vulnerable** (Guzzle 6.3.3, Illuminate 5.4)
- **three latent correctness bugs** that make the "cache" return wrong data
- an **API that cannot express the library's one job** (chunking for >20 MB is claimed
  as an implicit limitation; nothing in the code handles it)

The single most important structural error: **`saveFile()` is a cache, not a store.**
Metadata lives only in Memcached. When Memcached evicts or restarts, the `file_id`
pointer is gone forever — the file is still on Telegram, but the library can never
find it again. This is a data-loss bug, not a performance issue.

---

## A. Critical — correctness (silent wrong results)

### A-01 · Filename is the only identity: content change is silently invisible
`telegramStorage.php:33-38`, `:75-79`

`saveFile()` derives the cache key from **`md5(basename($localpath))`** only. Two files
with the same basename but different content map to the same key.

Probe:

```
/var/www/a/b/photo.jpg   -> name="photo.jpg"   md5=72acded3acd45e4c8b6ed680854b8ab1
```

Consequence: upload `photo.jpg` (version 1), then `photo.jpg` (version 2) from a different
directory → second upload **overwrites the pointer**, and every subsequent `getFile()` for
*either* path returns version 2. Conversely, if the user edits `photo.jpg` in place and calls
`getFile()`, the library returns the **stale Telegram URL with no way to detect it**.
There is no ETag, no mtime, no size, no content hash. The cache is permanently incoherent
with the filesystem it claims to mirror.

**Impact:** silent data corruption for the documented use case ("cache files or regular
images for web site"). Correctness bug, not a feature gap.

### A-02 · `getFile()` returns an expiring URL, not file content
`telegramStorage.php:20-30`

The method is documented (`:6-8`) as `Input: file_name / Output: file_content`. It actually
returns `https://api.telegram.org/file/bot<TOKEN>/<file_path>`.

Two defects in one:

1. **Contract mismatch.** The docblock promises content; the code returns a URL. Every
   caller must make a *second* HTTP request to fetch bytes, which also means the caller
   could not have known about that requirement from the API surface.
2. **The token is a live credential, leaked.** The URL embeds the bot token. It is short
   (~1 h) but it is written by `engine.php:9` via `echo` into any output buffer — logs,
   HTML, error pages. Any caller that passes this URL to a template, cache or log has
   published the bot token of the entire storage channel.

### A-03 · `getFile()` trusts the metadata pointer; no existence check
`telegramStorage.php:23-29`

`getFileId()` returns a string if Memcached still holds it. The code does **not** handle
the case where Telegram has since rejected/deleted the file — `getFile` returns the
`File` object and `.file_path` is then `null` for `undefined` server-side states. The URL
becomes `.../bot<TOKEN>/` — a request to the bare API root, which returns a non-file
response. The method returns that non-empty string as "success".

### A-04 · `saveFile()` discards the `sendDocument` response shape
`telegramStorage.php:35-36`

Probe confirms the access path itself works with this SDK version:

```
$tData['document']['file_id']  -> string(11) "BQACAgIAAxk"
```

but `sendDocument()` returns a **`Message` object** (`vendor/api/irazasyed/telegram-bot-sdk/src/Api.php:423` →
`uploadFile()` → `Api.php:993: return new Message(...)`). The code relies on
`Collection::offsetGet` on that object. It happens to work today because `Message`
extends `Collection`, but:
- `$tData['document']` returns a raw array (only the top level is a `Message`).
- If Telegram ever returns no `document` key, this is an undefined-index **Error** on
  PHP 8, and the file is uploaded but the pointer is never saved — silent orphan + no
  error to the caller.
- `.file_id` is not checked for presence before `memcachedSet`.

---

## B. Critical — reliability / data loss

### B-01 · Metadata is stored only in Memcached = unrecoverable pointer loss
`telegramStorage.php:48-57`, `:69-73`

`memcachedSet()` creates a **new `Memcached` instance on every call** (`:69-73`) and
never sets an expiration. Two distinct problems:

1. **No durability.** Memcached is a volatile cache, documented as such. Storing the
   *only* mapping from filename → `file_id` in it means a restart, eviction, or LRU
   pressure permanently orphans every uploaded file. The bytes remain on Telegram
   forever; the keys are gone. `readme.md:5` states "Redis, Memcached or MongoDB are
   used as metadata storage" — only Memcached is implemented, and nothing in the code
   warns that it is non-durable.
2. **Connection-per-call.** A new TCP connection is opened per get and per set
   (`:49`, `:60`). Under any concurrency this is a thundering-herd of connects, and it
   makes the `addServer()` call degenerate.

### B-02 · The extension is not a declared dependency
`telegramStorage.php:70`

`new Memcached()` requires `ext-memcached`. There is no `composer.json` anywhere in the
tree (`composer` binary was probed; no root manifest exists), so nothing states this
requirement and nothing fails early with a clear message.

Probe on this machine: `class_exists('Memcached') === false`, and no `memcached` or
`redis-server` binary is installed.

=> **The library cannot run at all on a stock PHP 8 install**, and it fails with
`Error: Class "Memcached" not found` at first use, deep inside `memcachedSet`, *after*
the file has already been uploaded to Telegram. That is the worst possible failure
ordering: side effect committed, bookkeeping lost.

### B-03 · `saveFile()` has no size guard and no chunking
`telegramStorage.php:32-39`; `readme.md:2`

`readme.md:2` states the 20 MB limit as a fact of life. The code passes the path
straight to `sendDocument` with no `filesize()` check (Telegram Bot API limit for bots is
now 50 MB for `sendDocument`, and 20 MB is the *legacy* limit; either way the code
enforces nothing). A >limit file raises `TelegramResponseException("Request Entity Too
Large")` — the caller gets a raw 3rd-party exception with no context about which file
or which limit. There is no chunked upload path, so the stated core limitation is
permanent by design rather than handled.

### B-04 · `echo` debugging left in a library
`telegramStorage.php:43`, `:50`

`echo 'get key: ' . $key . "\r\n";` and `echo 'set key: ...'` execute on **every call**,
from inside a class. Any application that includes this library gets unsolicited stdout
writes — corrupting JSON API responses, headers-already-sent errors, HTML output, CLI
output redirection, and phpunit output. This is a correctness bug for every consumer.

### B-05 · No error handling anywhere
Throughout `telegramStorage.php`

`getFile` and `saveFile` call the SDK directly. The SDK throws
`TelegramResponseException` on any `ok:false` (probe confirmed: a fake token produces
`TelegramResponseException: Unauthorized`). Nothing is caught. Network failures
(Guzzle `ConnectException`), rate limits (`429` with `retry_after`), and transient 5xx
all propagate unchanged to the caller, which has no way to distinguish "bad token" from
"rate limited" from "channel not found" from "file deleted".

---

## C. High — security

### C-01 · Bot token travels through function arguments and is never validated
`telegramStorage.php:15-18`, `engine.php:3-5`

`engine.php:3` ships `$apikey = '';` — an empty key is the documented getting-started
state, and it is committed to the repo. There is no check that the token is non-empty,
no format check, and the token is stored in a plain `private $token` on the object
where any `var_dump`/`print_r` of the object (or a stack trace) exposes it.

### C-02 · Path is interpolated into a credential-bearing URL without validation
`telegramStorage.php:25`, `:75-79`

`prepareFileName()` splits on `/` only. It does not handle:
- Windows separators (`C:\img\photo.jpg` → name = `"C:\img\photo.jpg"`)
- Trailing separator (`/var/www/a/b/` → name = `""`, key = `md5("")` = `d41d8cd98f00b204e9800998ecf8427e`)
- URL paths (`http://host/a.png` → `a.png`) — so a remote URL and a local file collide on key
- Empty input

`engine.php:6` uses `$localpath = "~/img.png"`. **PHP does not expand `~`.** Probe:

```
is_file("~/img.png") -> false
```

So the shipped example cannot work. It resolves to the literal relative path `~/img.png`,
`prepareFileName` returns `"img.png"`, and the key collides with any real `img.png`
anywhere in the filesystem (see A-01).

### C-03 · Channel is a hardcoded public identifier
`telegramStorage.php:12`

`private $chat_id = '@my_activity';` — every install that forgets to override the
constructor default writes to (or reads from) the same third-party public channel. There
is no way to override it: the constructor takes only `$token` (`:15`). This is both a
privacy issue (files uploaded to someone else's channel) and a functional blocker.

### C-04 · `include` of a relative path from CWD
`telegramStorage.php:2`, `engine.php:4`

`include('vendor/api/autoload.php')` resolves against `include_path`/CWD, not against
`__DIR__`. The library only works when the caller's CWD happens to be the package root.
Used from a web app it fails to load; used via CLI from another directory it fails to
load. This also means the file can be loaded twice (`include`, not `require_once`) —
the class re-declaration is a fatal error.

---

## D. High — dependency and supply-chain

### D-01 · `vendor/` is committed (1.9 MB, 314 files)
`git ls-files vendor | wc -l` → **314 of 317 tracked files**

Consequences: no reproducible install, no upgrade path, review noise (the init commit
`dd9ba75` is 36 428 inserted lines of which ~36 100 are vendor), no dependency scanning,
no ability to patch a CVE without committing vendor diffs.

### D-02 · Dependency tree is EOL and vulnerable
Probed from `vendor/api/composer/installed.json`:

| Package | Vendored version | Status |
|---|---|---|
| `guzzlehttp/guzzle` | **6.3.3** | 6.x EOL; multiple advisories in ≤6.3.x / ≤6.5 |
| `illuminate/support` | **v5.4.36** | EOL since 2018; `array_get`, `snake_case` helpers removed in Laravel 6 |
| `illuminate/contracts` | **v5.4.36** | EOL |
| `irazasyed/telegram-bot-sdk` | **v2.2.0** | superseded by 3.x; requires `php >=5.5` |
| `guzzlehttp/psr7` | 1.4.2 | superseded by 2.x |
| `paragonie/random_compat` | v2.0.12 | unnecessary on PHP 7+ |
| `doctrine/inflector` | v1.1.0 | pulled transitively by Illuminate |

`vendor/api/irazasyed/telegram-bot-sdk/composer.json` declares `"php": ">=5.5.0"` — but
`illuminate/support` 5.4 calls `array_get`/`snake_case`, global helpers that **do not
exist** without Laravel's `helpers.php` being autoloaded. `BaseObject::__call`
(`vendor/api/irazasyed/telegram-bot-sdk/src/Objects/BaseObject.php:120`) calls
`snake_case(...)` directly. This is fragile in the vendored state and will break outright
on any modern PHP-only autoload.

### D-03 · No `composer.json` in the repo root
The artifact is a hand-copied `vendor/` tree with an autoloader, not a Composer package.
There is no way to consume it as `require ivanf/telegram-storage`, no version constraint,
no `composer.lock` in source form (only `installed.json`).

---

## E. Medium — quality and hygiene

### E-01 · No tests. Zero. `grep -r "phpunit\|test" ` finds nothing outside vendor.
No PHPUnit dependency, no `tests/`, no fixtures. The three bugs in §A are all
catchable by a unit test with a mocked Memcached and a stubbed SDK.

### E-02 · No CI
No `.github/workflows`, no `.travis.yml`, no linter config. Both probe-confirmed green
checks (`php -l` passes on both files) are all the verification that exists.

### E-03 · No `.gitignore`
`.mimocode/.gitignore` exists but ignores **node** artifacts (`node_modules`,
`package.json`, `bun.lock`) in a **PHP** repo, and there is no root `.gitignore`
(probe: `ls -a | grep -i ignore` at root → nothing). `vendor/` is tracked as a result.

### E-04 · No `LICENSE`
`readme.md` makes no license statement; `LICENSE` is absent at root. The vendored
`irazasyed` package is BSD-3-Clause and `illuminate` is MIT — redistributing them without
a license file for the wrapper is a compliance gap.

### E-05 · Dangling `?>` closing tags
`telegramStorage.php:82`, `engine.php:13`

Closing `?>` in a pure-PHP file emits trailing whitespace into the output buffer and is
a PSR-12 violation. Combined with B-04, any `include` of this library can corrupt output.

### E-06 · PSR-12 violations throughout
Tabs for indentation (`:11`), `Class TelegramStorage` with non-PSR-12 casing, no
`declare(strict_types=1)`, no return type declarations, `private` used with no typed
properties, `sizeof()` instead of `count()`, `if/else` single returns instead of returns,
`prepareFileName` as a manual string split instead of `basename()`.

### E-07 · Naming and API surface are misleading
- `memcachedSet`/`memcachedGet`/`createMemcached_server` — camelCase, snake_case, and a
  backend name baked into the method names. The `readme` promises Redis/MongoDB too.
- `getFileId()` is `private` but contains the `echo` (B-04).
- `prepareFileName()` takes a *path* and returns a *basename* — name inverted.
- `engine.php` is not an engine; it is a usage demo that is not runnable (C-02).
- `getFile`/`saveFile` are not symmetric: `getFile` needs a filename that the user
  supplies, `saveFile` takes a path. The "localpath" name in `getFile($localpath)`
  (`:20`) is wrong — it is a virtual key, not a path.

### E-08 · `readme.md` (5 lines) does not match reality
Claims Redis/Memcached/MongoDB support (only Memcached), claims any file ≤20 MB works
(nothing enforces it), and contains **no install instructions, no usage example, no
configuration reference**, no mention that the bot must be an admin of the channel, and
no mention of the token handling. `engine.php` is the only "documentation" and it is
broken.

---

## F. Summary table

| ID | Severity | Finding | Type |
|---|---|---|---|
| A-01 | Critical | Filename-only identity → silent stale/wrong file | Logic |
| A-02 | Critical | `getFile` returns token-bearing URL, not content | Logic + Security |
| A-03 | Critical | No handling of deleted/invalid Telegram files | Logic |
| A-04 | Critical | `sendDocument` response not validated | Logic |
| B-01 | Critical | Pointer lives only in volatile Memcached | Architecture |
| B-02 | Critical | `ext-memcached` undeclared, fails after upload | Dependency |
| B-03 | High | No size guard, no chunking despite stated limit | Gap |
| B-04 | High | `echo` debug in library corrupts consumer output | Logic |
| B-05 | High | No error handling / typed exceptions | Gap |
| C-01 | High | Empty token committed; no validation | Security |
| C-02 | High | Path handling fails on `~`, Windows, trailing `/`, URLs | Logic |
| C-03 | High | Hardcoded foreign `@my_activity` channel, not overridable | Security |
| C-04 | Medium | `include` instead of `require_once __DIR__` | Logic |
| D-01 | High | `vendor/` committed (314 files) | Supply chain |
| D-02 | High | EOL + vulnerable deps | Supply chain |
| D-03 | High | No `composer.json` | Packaging |
| E-01 | High | No tests | Quality |
| E-02 | Medium | No CI | Quality |
| E-03 | Medium | No root `.gitignore` (wrong one in `.mimocode/`) | Hygiene |
| E-04 | Medium | No LICENSE | Compliance |
| E-05 | Low | Trailing `?>` | Hygiene |
| E-06 | Low | PSR-12 violations | Style |
| E-07 | Low | Misleading naming/API | Design |
| E-08 | Medium | README does not describe the software | Docs |

---

## G. What v2 must decide (open questions, not yet answered)

These are genuine forks in the road. v2 cannot be planned without a decision:

1. **Storage backend.** Memcached-only is not durable enough for the only copy of the
   mapping (B-01). Options: SQLite (zero-config, durable), Redis (durable via AOF),
   pluggable interface. `readme.md` already promises "Redis, Memcached or MongoDB".
2. **Does "get" return bytes or a URL?** A-02 says the current contract is a lie.
   Returning bytes costs a second hop but honours the documented contract; returning a
   signed/proxied URL keeps it cheap but needs an expiry story and must not leak the token.
3. **>limit files.** Chunking (split/join with an index in metadata) is the only way to
   honour "any kind of data files". Otherwise the limit becomes an explicit, documented,
   *enforced* refusal.
4. **PHP floor.** PHP 7.4+ permits typed properties and `declare(strict_types=1)`;
   PHP 8.1+ permits readonly and enums. The vendored SDK (5.5-era) forces the floor up if
   kept, so this decision also decides D-02.
5. **Package name / autoloading.** PSR-4 namespace + `composer.json`, or keep it a
   drop-in script?
