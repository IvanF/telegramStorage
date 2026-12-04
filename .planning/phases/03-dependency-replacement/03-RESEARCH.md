# RESEARCH — Phase 3: Dependency replacement

**Phase:** 3
**Goal:** No EOL or vulnerable dependency remains, and the code no longer depends on Laravel 5.4 global helpers through a vendored tree.
**Requirements:** PKG-02 (no EOL/vulnerable dep), PKG-01 partial (vendor untracked, composer.json+lock define the tree, .gitignore excludes vendor/), API-06 (autoloader via require_once __DIR__, safe to include twice + from any CWD).
**Depends on:** Phase 2 (done).

---

## 1. The EOL/vulnerable stack (what Phase 3 removes)

The vendored SDK lives under `vendor/api/`. It is a **separate, nested autoloader tree** (its own `autoload.php`), NOT part of the root `vendor/`. The tree:

| Dir | Package | Version | Status |
|---|---|---|---|
| `vendor/api/irazasyed/telegram-bot-sdk` | `irazasyed/telegram-bot-sdk` | **2.0.0** (`src/Api.php:26 const VERSION = '2.0.0'`) | EOL (v1-era, `php >=5.5`, drags Guzzle 6 + illuminate 5.4) |
| `vendor/api/guzzlehttp/guzzle` | `guzzlehttp/guzzle` | **6.3.3** (`src/.../const VERSION = '6.3.3'`) | EOL (Guzzle 6; maintained is 7.x) |
| `vendor/api/guzzlehttp/promises` | `guzzlehttp/promises` | 1.x | EOL (Guzzle 6-era) |
| `vendor/api/guzzlehttp/psr7` | `guzzlehttp/psr7` | 1.x | EOL (Guzzle 6-era) |
| `vendor/api/illuminate/support` | `illuminate/support` | 5.4.* (Laravel 5.4) | EOL (Laravel 5.4; **requires `ext-mbstring`**) |
| `vendor/api/illuminate/contracts` | `illuminate/contracts` | 5.4.* | EOL (Laravel 5.4) |
| `vendor/api/doctrine/inflector` | `doctrine/inflector` | 1.x | EOL (old doctrine/inflector) |
| `vendor/api/paragonie/random_compat` | `paragonie/random_compat` | 1.4/2.0 | EOL (polyfill, superseded by `random/...`) |
| `vendor/api/psr/http-message` | `psr/http-message` | 1.x | EOL (PSR-7, superseded by 2.x) |

**Evidence — the EOL deps are the transitive requirements of the vendored SDK:**
- `vendor/api/irazasyed/telegram-bot-sdk/composer.json`:
  ```
  "require": { "php": ">=5.5.0", "guzzlehttp/guzzle": "~6.0", "illuminate/support": "~5.0" }
  ```
  → the SDK itself requires **Guzzle 6** and **illuminate/support 5.x** — the two EOL trees.
- `vendor/api/guzzlehttp/guzzle/composer.json`: `"require": { "php": ">=5.5", "guzzlehttp/psr7": "^1.4", "guzzlehttp/promises": "^1.0" }` — Guzzle 6.3.3.
- `vendor/api/illuminate/support/composer.json`: `"require": { "php": ">=5.6.4", "ext-mbstring": "*", "doctrine/inflector": "~1.1", "illuminate/contracts": "5.4.*", "paragonie/random_compat": "~1.4|~2.0" }` — **hard-depends on `ext-mbstring`** (the Laravel 5.4 support package).
- `vendor/api/doctrine/inflector/composer.json` (EOL), `vendor/api/paragonie/random_compat/composer.json` (EOL), `vendor/api/psr/http-message/composer.json` (1.x) — all EOL.

**Every EOL/vulnerable dep is a transitive requirement of the vendored SDK** — none is a root-level require. The root `composer.json` (`ivanf/telegram-storage`) itself is already clean (`php >=8.1`, `psr-4`, no runtime deps). The EOL stack lives entirely under `vendor/api/`, and it is the thing Phase 3 deletes.

## 2. How the library couples to the vendored tree

The v2 `src/` tree (PSR-4, `TelegramStorage\`) couples to the SDK through **exactly one seam**:

- `src/Telegram/SdkTelegramGateway.php:10` — `use Telegram\Bot\Api;`
- `src/Telegram/SdkTelegramGateway.php:83` — `return $this->api ??= new Api($this->token);`
  (The D-13 "one file in src/ permitted to touch the vendored SDK".)

The **only** other couplings:
- `telegramStorage.php:3` — `use Telegram\Bot\Api;` (v1 legacy global class, the classmap entry)
- `telegramStorage.php:17` — `$this->telegram = new Api($this->token);` (v1 legacy)
- `telegramStorage.php:70` — `$mem_var = new Memcached();` (v1 legacy, `ext-memcached`)
- `tests/Fakes/FakeTelegramClient.php:7` — `use Telegram\Bot\Objects\File;`
- `tests/Fakes/FakeTelegramClient.php:8` — `use Telegram\Bot\Objects\Message;`
  (The test fake stands in for `\Telegram\Bot\Ap`. Reproduces the exact return types v1 depends on.)

**The direct Laravel-helper coupling in the library is near-zero.** Grep across `src/`, `telegramStorage.php`, `tests/`:
- `array_get(` / `snake_case(` / `camel_case(` / `collect(` / `str_slug(` — **0** matches.
- `value(` / `app(` — **only a docblock mention** (`src/TelegramStorage.php:299` "…never the value (T-02-13, T-02-11)"), not a real call.

So the real coupling is **indirect**: the v2 `src/` → `SdkTelegramGateway` → `Telegram\Bot\Api` → which internally calls `illuminate/support` helpers. Dropping `vendor/api/` (and swapping the SDK) removes that. SC #3 ("the library never calls array_get/snake_case/any Laravel global helper") is satisfied the moment `vendor/api/` is gone and the SDK is swapped — no direct helper call to remove.

## 3. The two autoloader trees (API-06 / C-04)

The library is loaded from **two separate autoloader trees** today:

1. **Root autoloader** — `vendor/autoload.php` (composer-generated). Loads the v2 `src/` tree (PSR-4, `TelegramStorage\`). This is the "honest contract" tree Phase 2 built.
2. **Legacy SDK autoloader** — `vendor/api/autoload.php` (the vendored SDK's own autoloader). Loads the `Telegram\Bot\` namespace (the vendored SDK).

**Probe — the vendored SDK is NOT reachable from the root autoloader alone:**
```
$ php -r 'require "vendor/autoload.php"; var_dump(class_exists("Telegram\Bot\Api"));'
bool(false)
```
→ `class_exists("Telegram\Bot\Api")` is **false** from the root autoloader. It only resolves once `vendor/api/autoload.php` is also required. The two trees are coupled: the v2 `SdkTelegramGateway` (which `use Telegram\Bot\Api`) needs BOTH autoloader trees.

**Where the legacy autoloader is required:**
- `tests/bootstrap.php:8` — `require_once $legacyAutoload;` where `$legacyAutoload = __DIR__ . '/../vendor/api/autoload.php';`
- `tests/bootstrap.php:4` — `require_once __DIR__ . '/../vendor/autoload.php';` (the root autoloader)
- `telegramStorage.php:2` — `include('vendor/api/autoload.php');` — the **CWD-relative** `include()` (the C-04/C-04 quirk, API-06). This is the v1 legacy file's include; it is the "autoloader loaded via require_once __DIR__" that Phase 3 must make safe.

**API-06 / C-04 — "autoloader loaded via require_once __DIR__; safe to include twice and from any CWD":**
- The v1 `telegramStorage.php:2` `include('vendor/api/autoload.php')` is CWD-relative — it breaks from an unrelated CWD and is not idempotent (a second include of the same file fatals). Phase 3 must convert this to a `require_once __DIR__` / composer autoloader that is (a) CWD-independent and (b) idempotent (safe to include twice, no double-fatal).
- `phpstan.neon` `bootstrapFiles: vendor/api/autoload.php` (the P-05 line) keeps the SDK analysable **only** because the legacy autoloader is required. Phase 3 (03-01) removes it when it replaces the vendored SDK.

## 4. The no-ext-memcached requirement (SC #4)

**Reference-host extension probe (`php -m`, `extension_loaded`):**

| Extension | Status |
|---|---|
| `memcached` | **ABSENT** (SC #4 — the durable default backend must NOT require it) |
| `pdo_sqlite` | **ABSENT** (the durable default must NOT require it) |
| `sqlite3` | ABSENT |
| `mysqli` | ABSENT |
| `pgsql` | ABSENT |
| `mbstring` | **PRESENT** (so the vendored `illuminate/support`'s `ext-mbstring` hard-dep is satisfied) |
| `pdo` | **PRESENT** |
| `curl` | **PRESENT** |
| `openssl` | **PRESENT** |
| `json` | **PRESENT** |
| `fileinfo` | **PRESENT** |

Full `php -m`: `calendar Core ctype curl date dom exif FFI fileinfo filter ftp gd gettext hash iconv imap intl json libxml mbstring mongodb openssl pcntl pcre PDO Phar posix readline Reflection session shmop SimpleXML sockets sodium SPL standard sysvmsg sysvsem sysvshm tokenizer xml xmlreader xmlwriter xsl Zend OPcache zip zlib`

**Findings:**
- `ext-memcached` (real name `memcached`) is **ABSENT** — confirmed on the reference host. The durable default backend (Phase 2's durable store) must NOT require it, and it does not (the v2 store is SQLite/file-backed, not memcached-backed). SC #4 holds.
- `ext-mbstring` (real name `mbstring`) is **PRESENT** — so the vendored `illuminate/support`'s hard `ext-mbstring` dep is satisfied on this host, which is why the vendored tree currently loads.
- `ext-pdo_sqlite` (real name `pdo_sqlite`) is **ABSENT** but `pdo` is **PRESENT** — the durable default must work with `pdo` but NOT `pdo_sqlite`.

## 5. The maintained-Telegram-client landscape (03-01)

The current vendored client is `irazasyed/telegram-bot-sdk` v2.0.0 (which internally uses Guzzle 6.3.3 + illuminate/support 5.4). The maintained options for replacing it:

**Option A — keep `irazasyed/telegram-bot-sdk` at a maintained version (e.g., v3.x).**
- Keeps the SDK, drops the EOL Guzzle 6 + illuminate 5.4 it drags in.
- **But:** even the maintained version still depends on Guzzle + illuminate/support (Laravel). So the tree would STILL carry illuminate/support (Laravel) — not clean. The `array_get`/`snake_case`/etc. helpers would still be reachable.
- Cost: the whole "no longer depends on Laravel 5.4 global helpers through a vendored tree" goal is only partially met.

**Option B — drop the SDK and wrap a maintained Guzzle 7.x / PSR-18 (PSR-7) stack directly (the thin adapter).**
- Replace the EOL Guzzle 6.3.3 with Guzzle 7.x (maintained). No illuminate/support, no Laravel helpers.
- The v2 `src/` tree ALREADY has the `TelegramGateway` interface (D-13 seam) + `SdkTelegramGateway` (the ONE file touching the SDK). Phase 3 swaps `SdkTelegramGateway` for a maintained-client implementation and deletes `vendor/api/`.
- **Cleanest** for SC #3 (no Laravel helpers) and SC #1 (no EOL deps).

**Option C — a maintained PSR-18/PSR-7 HTTP client (e.g., `guzzlehttp/guzzle` 7.x).**
- Equivalent to Option B but via the PSR-18/PSR-7 interfaces. Same cleanliness as B.

**Decision point (03-01):** which client to pin. The thin-adapter seam (`TelegramGateway`) is already built (Phase 2, D-13), so the swap is: reimplement `TelegramGateway` (`upload`/`locate`/`download`) against a maintained client (Guzzle 7.x / PSR-18) instead of `Telegram\Bot\Api`, then delete `vendor/api/`. This is the cleanest for SC #1 (no EOL) and SC #3 (no Laravel helpers).

## 6. Open questions / decision points for the planner

1. **Which maintained client to pin (03-01).** Recommendation: **Option B** — drop the SDK, wrap a maintained Guzzle 7.x / PSR-18 (PSR-7) stack directly behind the existing `TelegramGateway` seam, delete `vendor/api/`. This is the cleanest for SC #1 (no EOL) and SC #3 (no Laravel helpers). The seam is already built (Phase 2, D-13), so the swap is a reimplementation of `upload`/`locate`/`download` against the maintained client.
2. **The autoloading discipline (03-03 / API-06 / C-04).** Convert the v1 `telegramStorage.php:2` `include('vendor/api/autoload.php')` to a `require_once __DIR__` / composer autoloader that is CWD-independent and idempotent (safe to include twice). Remove the `vendor/api/autoload.php` require from `tests/bootstrap.php:8`. Remove the `phpstan.neon` `bootstrapFiles: vendor/api/autoload.php` (P-05 line) in the same change.
3. **The no-ext-memcached (SC #4).** The durable default backend must NOT require `ext-memcached` (confirmed ABSENT) or `ext-pdo_sqlite` (confirmed ABSENT). It works with `pdo` (PRESENT) but not `pdo_sqlite`.
4. **SC #2 (no vendor/ tracked in git; fresh `composer install` reproduces from `composer.lock`).** Untrack `vendor/` from git, add to `.gitignore`, and make a fresh `composer install` reproduce the build.
