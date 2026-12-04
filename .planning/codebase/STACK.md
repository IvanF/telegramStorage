# Stack — telegramStorage v1

Neutral inventory. Severity judgements live in `CONCERNS.md`; this file only records what is
installed, what is declared, and what is missing.

## Package inventory

Derived by parsing `vendor/api/composer/installed.json` (the `packages` array), not
transcribed by hand.

| Package | Version | Declared `require` (excl. `php`) |
|---|---|---|
| doctrine/inflector | v1.1.0 | — (transitive) |
| guzzlehttp/guzzle | 6.3.3 | `guzzlehttp/promises ^1.0`, `guzzlehttp/psr7 ^1.4` |
| guzzlehttp/promises | v1.3.1 | — (transitive) |
| guzzlehttp/psr7 | 1.4.2 | `psr/http-message ~1.0` |
| illuminate/contracts | v5.4.36 | — (transitive) |
| illuminate/support | v5.4.36 | `doctrine/inflector ~1.1`, `ext-mbstring *`, `illuminate/contracts 5.4.*`, `paragonie/random_compat ~1.4\|~2.0` |
| irazasyed/telegram-bot-sdk | v2.2.0 | `guzzlehttp/guzzle ~6.0`, `illuminate/support ~5.0` |
| paragonie/random_compat | v2.0.12 | — (transitive) |
| psr/http-message | 1.0.1 | — (transitive) |

Nine packages. One root (`irazasyed/telegram-bot-sdk`), eight transitive.

## Packaging state

- **No root `composer.json`.** Verified: `ls composer.json` → *No such file or directory*.
  The tree is a hand-copied `vendor/` with a generated autoloader, not a Composer package.
- **`vendor/` is tracked.** `git ls-files vendor | wc -l` → **314**.
  `git ls-files | wc -l` → **317**. So 314 of 317 tracked files are dependencies.
- **Disk size:** `du -sh vendor` → **2.2M**.
- No `composer.lock` in source form — only the generated `vendor/api/composer/installed.json`.
- No root `LICENSE`, no root `.gitignore` (the sole `.gitignore` is `.mimocode/.gitignore`,
  which ignores Node artifacts and is irrelevant to a PHP repo).

## Declared PHP floor

`vendor/api/irazasyed/telegram-bot-sdk/composer.json` declares `"php": ">=5.5.0"`.
`vendor/api/illuminate/support/composer.json:17` declares `"php": ">=5.6.4"`.
The effective floor is therefore **5.6.4**, not 5.5.

The reference machine runs **PHP 8.1.2**. The code as written uses no 8.x-only syntax, but
PHP 8.1 emits deprecations from the vendored Illuminate 5.4 tree (dynamic properties,
`array_get`/`snake_case` helpers slated for removal in Laravel 6).

## Runtime extensions

### Required by the application code

| Extension | Declared? | Present on reference host? |
|---|---|---|
| `ext-memcached` | **No — undeclared** | **NO** |

`telegramStorage.php:70` calls `new Memcached()`. Nothing in the repo states this
requirement, so there is no early, clear failure — the error surfaces only when the class is
first instantiated.

### Required by the vendored dependency tree

Per `vendor/api/illuminate/support/composer.json:16-22`, only `ext-mbstring` is declared.
`ext-json` and `ext-xml` are used at runtime but **not** declared by the manifest.

| Extension | Declared by deps? | Present on reference host? |
|---|---|---|
| `ext-mbstring` | yes | yes |
| `ext-json` | **no** | yes |
| `ext-xml` | **no** | yes |

That they are present is an accident of the host image, not a stated constraint.

### Host extension probe (for the record)

```
memcached    NO        ← blocks the library entirely
mbstring     yes
json         yes
xml          yes
pdo_sqlite   NO        ← relevant to Phase 2's durable default
curl         yes
openssl      yes
```

`pdo_sqlite` is absent. Phase 2 chose SQLite as the durable default (`PROJECT.md` Key
Decisions), so `DUR-05` exists precisely because that extension cannot be assumed.

## Phase 3 obligations recorded here

Left open by this inventory, closed by `PKG-01`/`PKG-02`/`PKG-03`:

1. Add a root `composer.json` with PSR-4 autoloading and a declared PHP floor.
2. Remove `vendor/` from git and pin the tree via a committed `composer.lock`.
3. Replace `irazasyed/telegram-bot-sdk` v2.2.0 and the `illuminate/*` v5.4.36 tree with a
   maintained client that does not require Laravel-5-era global helpers.
4. Declare `ext-memcached` (or drop it) so a missing extension fails at install time.
