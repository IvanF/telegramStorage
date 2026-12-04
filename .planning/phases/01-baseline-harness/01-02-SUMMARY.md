# Summary: 01-02 — Test harness

**Status**: Complete
**Date**: 2026-02-14
**Files created**: `composer.json`, `composer.lock`, `phpunit.xml.dist`, `phpstan.neon`,
`.gitignore`, `tests/bootstrap.php`, `tests/Fakes/{FakeTelegramClient,InMemoryStore}.php`,
`tests/Support/{LegacyStorageHarness.php,README.md}`
**Source files modified**: none

## What was produced

A runnable test rig with no external services.

- `composer.json` — PHP ≥8.1, PHPUnit 10.5, PHPStan 2.x; `classmap` autoload for the
  global `TelegramStorage` class, PSR-4 for `TelegramStorage\Tests\`.
- `phpunit.xml.dist` — PHPUnit **10.x** schema (`<source>`, not `<coverage>`).
- `phpstan.neon` — level 5, with `bootstrapFiles: vendor/api/autoload.php` so the vendored
  SDK's classes resolve.
- `FakeTelegramClient` — returns real `Message` / `File` objects, with `omitDocumentKey`
  (A-04) and `filePathIsNull` (A-03) seams, plus `capturedSendParams` for C-03.
- `InMemoryStore` — `set`/`get` plus `restart()`, `flush()`, `failNextSet`, and a `connects`
  counter (B-01, DUR-03).
- `LegacyStorageHarness` — v1's logic transcribed bug-for-bug with a loud "do not copy"
  warning and a deletion date (plan 02-04).

## Verification performed

| Check | Command | Result |
|---|---|---|
| Manifest valid | `composer validate --no-check-publish` | `./composer.json is valid` |
| Lock committed | `ls composer.lock` | present, 62870 bytes |
| PHPUnit runs | `vendor/bin/phpunit --version` | `PHPUnit 10.5.66` |
| Empty suite green | `composer test` | `No tests executed!`, exit 0 |
| No schema warning | (same run) | no validation warning printed |
| Lint | `composer lint` | 6 files, `No syntax errors` |
| Static analysis | `composer stan` | `[OK] No errors` at level 5 |
| Vendored tree intact | `git ls-files vendor/api \| wc -l` | **314** (unchanged) |
| Source untouched | `git diff --stat -- telegramStorage.php engine.php` | empty |
| No LICENSE created | `ls LICENSE` | *No such file* — E-04 stays open |

`git status --short` shows only new untracked paths — no modification to any tracked file.

## Deviations from the plan, and why

1. **Added `phpstan.neon`** (not in `files_modified`). The plan's `composer stan` script
   could not work without it: PHPStan's autoloader discovery does not traverse
   `vendor/api/`, so `Telegram\Bot\Objects\Message` was reported as `class.notFound` — 6
   errors. Fixed with `bootstrapFiles: vendor/api/autoload.php`. `scanDirectories` alone did
   **not** work (tried both the `src/` and package-root forms).
2. **Tightened `failOnWarning`/`failOnNotice`** but kept `failOnDeprecation="false"`. The
   vendored Illuminate 5.4 tree emits deprecations on PHP 8.1; letting those fail the suite
   now would make Phase 1 red for a Phase-3 reason. **Phase 3 flips this** (`PKG-02`).
3. **`beStrictAboutOutputDuringTests="false"`** is load-bearing, not cosmetic —
   `DebugOutputTest` in plan 01-03 deliberately asserts on `echo` output (B-04).
4. **`composer.json` declares `"license": "MIT"` as an intent marker**, not a decision. No
   `LICENSE` file was created. Phase 4 (plan 04-03) must confirm or change it.

## Two decisions embedded here that later phases must honour

- **`autoload.classmap` for `telegramStorage.php`, not PSR-4.** v1 is a global class with no
  namespace; PSR-4 cannot express it. Phase 4 (04-02) converts to PSR-4 and removes the
  classmap entry.
- **`/vendor/` added to `.gitignore` while `vendor/api/*` remains tracked.** This is
  intentional and harmless — git ignore rules do not affect already-tracked files — and it
  stops this plan's own `composer install` from staging a fresh vendor tree. Untracking 314
  files is `PKG-01` / plan 03-03, deliberately not done here.

## Handoff to plan 01-03

Test author can now write:

```php
new LegacyStorageHarness(new FakeTelegramClient(), new InMemoryStore(), 'TOKEN')
```

…and drive v1's logic with no network and no `ext-memcached`. The one addition plan 01-03 is
permitted to make to the harness is `lastKeyUsed()` — it already exists, so no edit is needed.
