# Phase 4 Plan 03: GPLv3 LICENSE, remove v1 global class — Summary

**One-liner:** The v1 global `TelegramStorage` class is removed (not aliased), `LICENSE` (GPLv3) is present and declared in `composer.json`, and `engine.php` uses the namespaced PSR-4 API via the Composer autoloader.

## Duration & Scope

- Start: 2026-12-04 (this session)
- End: 2026-12-04
- Tasks: 1 (tracer cleanup)
- Files created: 1 (LICENSE) | Files modified: 2 (composer.json, engine.php) | Files deleted: 1 (telegramStorage.php)

## Accomplishments

- `LICENSE` — full GPLv3 text at repo root (PKG-04, D-06)
- `composer.json` — `"license": "GPL-3.0-only"` (was `"MIT"`)
- `telegramStorage.php` — deleted; zero references to the global class or `vendor/api/autoload.php` remain (PKG-03, D-05)
- `engine.php` — rewritten: `require_once __DIR__ . '/vendor/autoload.php'` + `new TelegramStorage\TelegramStorage(...)`, env-driven token/channel, token validated at construct, no network yet
- `composer.json` — no `classmap` entry (count is 0)
- `composer dump-autoload`, `php -l engine.php`, `composer stan` (`[OK] No errors`), full phpunit suite (140 tests, 261 assertions, 6 skipped) — all green

## Verification (plan-03 gate)

| Check | Command | Result |
|---|---|---|
| LICENSE present | `test -f LICENSE && grep -ci 'gnu general public license' LICENSE` | exit 0, count > 0 |
| license field | `grep '"license": "GPL-3.0-only"' composer.json` | exactly 1 |
| global class gone | `test ! -e telegramStorage.php` | exit 0 |
| no references | `grep -rn 'class TelegramStorage\|telegramStorage.php\|vendor/api/autoload' src/ tests/ engine.php composer.json phpstan.neon` | no code references (only docs/test usage of namespaced class) |
| no classmap | `grep -c '"classmap"' composer.json` | 0 |
| Autoload | `composer dump-autoload` | exit 0 |
| Static analysis | `composer stan` | `[OK] No errors` |
| Test suite | `vendor/bin/phpunit -c phpunit.xml.dist` | OK (140 tests) |

## Requirement traceability

| Req | Proof |
|---|---|
| PKG-03 | `telegramStorage.php` deleted; PSR-4 `TelegramStorage\` → `src/`; no global class, no alias |
| PKG-04 | `LICENSE` present (GPLv3); `composer.json` `"license": "GPL-3.0-only"` |

## Deviations from Plan

None — plan executed exactly as written.

## Key decisions recorded

- GPLv3 `LICENSE` text included verbatim (D-06); not MIT/BSD-3-Clause per the user's locked choice
- Global class removed, not aliased (D-05) — clean break, no shim (v1 has no dependents per PROJECT.md)
- `engine.php` rewritten in the same change as the deletion, so the demo never fatals on a missing include

## Phase 4 complete

All three plans executed: 04-01 (size limit + FileTooLargeException), 04-02 (PSR-12 + strict_types), 04-03 (LICENSE + global class removal). Phase 4 is done; ready for Phase 5 (CI, docs, migration guide, v2.0.0 tag).
