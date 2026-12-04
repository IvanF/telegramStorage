# Changelog

All notable changes to telegramStorage v2.

## [2.0.0] — 2026-12-04

### Phase 1: Baseline & harness
- Codebase mapped: call graph, SDK object model, store lifecycle, all `file:line` anchors
- PHPUnit harness stood up with fake Telegram client and in-memory store; no external services
- Characterization tests written — one per Critical finding, all red against v1

### Phase 2: Core soundness
- `MetadataStore` interface + SQLite durable default + zero-extension JSON fallback + cache-backed impl; one connection per client; backend selection fails at construct
- Key derivation from content hash; `put()`/`get()` contract; `getUrl()` token policy
- Response validation + Telegram-file-liveness check + typed not-found
- Write-failure recovery path; all debug output removed; tilde/Windows/URL path handling

### Phase 3: Dependency replacement
- Maintained Telegram client chosen and pinned; vendored EOL SDK deleted
- SDK isolated behind a thin `TelegramGateway` adapter so the client is swappable
- `composer.json` + PSR-4 autoload + autoload discipline; `vendor/` untracked

### Phase 4: Packaging & API hardening
- `FileTooLargeException` + `SizeLimit` value object; pre-flight size enforcement in `put()` before upload
- Strict types, PSR-12 pass, namespace + PSR-4 finalization
- GPLv3 `LICENSE` present and declared in `composer.json`; v1 global `TelegramStorage` class removed

### Phase 5: Verification & release
- CI workflow: lint + static analysis + tests on PHP 8.1 and current stable, green on master
- Coverage floor ≥ 80% enforced by CI via `pcov` + clover report, reported in CI output
- README rewritten: purpose, enforced limit, bot-as-channel-admin requirement, quickstart from clean checkout, v1→v2 migration
- Demo (`engine.php`) runs from clean checkout with no `~` paths and no committed token
- `CHANGELOG.md` compiled; `git tag v2.0.0` on the green Phase 5 commit

## [Unreleased]

### Added
### Changed
### Deprecated
### Removed
### Fixed
### Security

## Release checklist

- [ ] `composer lint` exits 0
- [ ] `composer stan` outputs `[OK] No errors`
- [ ] `composer test` exits 0, all tests green (Phase 1 red tests are green)
- [ ] Every SND-* and DUR-* requirement has at least one test
- [ ] All Critical audit findings closed: A-01, A-02, A-03, A-04, B-01, B-02
- [ ] README documents enforced limit, bot-as-channel-admin requirement, quickstart from clean checkout, v1→v2 break
- [ ] Demo runs from clean checkout with no `~` paths and no committed token
- [ ] Coverage ≥ 80% enforced and reported by CI
- [ ] `git tag v2.0.0` applied on the green HEAD commit
