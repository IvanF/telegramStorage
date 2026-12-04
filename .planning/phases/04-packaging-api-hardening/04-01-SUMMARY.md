# Phase 4 Plan 01: Pre-flight size limit and FileTooLargeException — Summary

**One-liner:** Over-limit uploads are refused locally before any network call, with a typed `FileTooLargeException` naming the file, its size, and the limit.

## Duration & Scope

- Start: 2026-12-04 (this session)
- End: 2026-12-04
- Tasks: 2 (tracer + boundary/env-var)
- Files created: 4 | Files modified: 1

## Accomplishments

- `src/Exception/FileTooLargeException.php` — new concrete exception subclass extending `StorageException`; readonly `sourceFile`/`size`/`limit`; message names file + size + limit, never the token (SIZ-02)
- `src/SizeLimit.php` — value object reading `TELEGRAM_STORAGE_SIZE_LIMIT` with a 50 MiB default (`DEFAULT_LIMIT = 50 * 1024 * 1024`); `fromEnv()` rejects non-positive values (SIZ-01)
- `src/TelegramStorage.php` — constructor accepts optional `SizeLimit` (default `SizeLimit::fromEnv()`); `put()` calls `$this->sizeLimit->assertFits()` after `PathInput::resolve()` and **before** `$gateway->upload()`, so over-limit bodies never reach the network (`callCount === 0`)
- `tests/Unit/SizeLimitTest.php` — default/override/zero/negative/boundary/one-byte-over coverage (7 tests)
- `tests/Unit/SizeLimitEnforcementTest.php` — pre-flight rejection, under-limit pass, exact-limit boundary, token-exclusion from message (4 tests)

## Verification (plan-01 gate)

| Check | Command | Result |
|---|---|---|
| Unit tests (new) | `vendor/bin/phpunit -c phpunit.xml.dist --filter SizeLimitTest` | OK (7 tests) |
| Unit tests (new) | `vendor/bin/phpunit -c phpunit.xml.dist --filter SizeLimitEnforcementTest` | OK (4 tests) |
| Full suite | `vendor/bin/phpunit -c phpunit.xml.dist` | OK (140 tests, 6 skipped — pdo_sqlite absent) |
| Lint | `composer lint` | No syntax errors |
| Static analysis | `composer stan` | `[OK] No errors` |
| D-03 (no SDK catch) | `grep -rn 'catch (\\Telegram\\\|catch (\\Guzzle\\' src/` | No output |

## Requirement traceability

| Req | Proof |
|---|---|
| SIZ-01 | `SizeLimit::fromEnv()` default 50 MiB; env override; enforced in `put()` before upload |
| SIZ-02 | `FileTooLargeException` names file/size/limit; `callCount === 0` proves pre-flight |
| API-08 | `FileTooLargeException` is the too-large member of the `StorageException` hierarchy |

## Deviations from Plan

None — plan executed exactly as written.

## Key decisions recorded

- `FileTooLargeException` is the single concrete subclass (SIZ-02 mandates the name); auth/rate-limit/transport remain `StorageException` per D-02, no `$kind` property added (keeps `StorageException` stable per D-01)
- Limit enforced after `PathInput::resolve()` (byte count known) and before `$gateway->upload()` (pre-flight, no network)
- Default 50 MiB = `50 * 1024 * 1024`, matching AUDIT-v1 §B-03 ("50 MB for `sendDocument`")

## Next

Ready for plan `04-02` (PSR-12 formatter pin + strict_types sweep over `src/`).
