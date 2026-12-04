# Phase 5: Verification & release - Context

**Gathered:** 2026-12-04
**Status:** Ready for planning

<domain>
## Phase Boundary

**Goal (from ROADMAP.md):** v2.0.0 is shippable — verified in CI on the supported PHP range,
documented truthfully, with a migration path for the (hypothetical) v1 user.

**In scope:**
- CI workflow: lint + static analysis + tests on PHP 8.1 and current stable, green on master
  (TST-03, success criterion 1)
- Coverage floor ≥ 80% line coverage over `src/`, enforced by CI and reported (TST-04,
  success criterion 2)
- Every SND-* and DUR-* requirement has at least one test; Phase 1 red tests are green
  (success criterion 3) — verified via the existing suite plus any gaps filled here
- README rewrite: what the library does, enforced limit, bot-as-channel-admin requirement,
  quickstart from clean checkout, v1→v2 break (DOC-01, success criterion 4)
- Demo (`engine.php`) runs from clean checkout, no `~` paths, no committed token (DOC-02,
  success criterion 5)
- Migration section documents v1 → v2 break (DOC-03, success criterion 4)
- Release checklist, `CHANGELOG.md`, `git tag v2.0.0` on a green commit (success criterion 6)

**Out of scope (other phases):** EOL dependency swap (Phase 3); exception hierarchy + size
limit (Phase 4); chunked upload, MongoDB, encryption, sharding, web service (v3);
backward-compat shim for `TelegramStorage` global class.

</domain>

<decisions>
## Implementation Decisions

### CI platform (area: ci)

- **R-01/R-02:** GitHub Actions workflow at `.github/workflows/ci.yml`, matrix over PHP 8.1
  and PHP 8.4 (current stable). Each job runs `composer lint`, `composer stan`,
  `composer test`, plus a coverage job with `pcov` installed via `pecl` enforcing the 80%
  floor.
  — **Reversibility:** reversible — the workflow file can be edited or removed.

### Coverage driver and floor (area: coverage)

- **R-02:** `pcov` installed via `pecl` in the CI container (not available on the reference
  host). Coverage collected via `phpunit --coverage-clover=coverage.clover`, floor checked
  with a simple XPath/grep over `coverage.clover` against `src/`. Floor set at 80% line
  coverage.
  — **Reversibility:** reversible — floor and driver can change in a later commit.

### Coverage configuration (area: coverage)

- **R-02:** `<coverage>` section added to `phpunit.xml.dist` including `src/` with the
  `TelegramStorage\` namespace prefix, process isolation off.
  — **Reversibility:** reversible.

### Demo script (area: demo)

- **R-05:** `engine.php` reads `TELEGRAM_STORAGE_TOKEN` and `TELEGRAM_STORAGE_CHANNEL` from
  `getenv()`, uses `sys_get_temp_dir()` for the store path (no `~`), no hardcoded token,
  no closing `?>`.
  — **Reversibility:** reversible.

### README (area: docs)

- **R-04:** `readme.md` rewritten with library purpose, enforced size limit (50 MiB default,
  `TELEGRAM_STORAGE_SIZE_LIMIT` override), bot-as-channel-admin requirement, quickstart
  from clean checkout, and v1→v2 migration section.
  — **Reversibility:** reversible.

### Release (area: release)

- **R-06/R-07:** Single `v2.0.0` tag on the green Phase 5 commit. `CHANGELOG.md` compiled
  from commit messages. Release checklist covers the R-08 gate (all Critical audit findings
  closed) before tagging.
  — **Reversibility:** one-way — a tagged release is published history; retagging requires
  a new major version.

</decisions>

<canonical_refs>
## Canonical References

**Downstream agents MUST read these before planning or implementing.**

- `.planning/ROADMAP.md` § "Phase 5: Verification & release" — goal, requirements, success
  criteria, release strategy, risk register
- `.planning/REQUIREMENTS.md` — TST-01..04, DOC-01..03 verbatim
- `.planning/research/AUDIT-v1.md` — Critical findings A-01, A-02, A-03, A-04, B-01, B-02
  (R-08 gate)
- `.planning/PROJECT.md` — Core Value, constraints, key decisions
- `.planning/codebase/CONVENTIONS.md` — PSR-12, `strict_types`, no closing `?>`,
  `require_once __DIR__` autoloading
- `.planning/phases/04-packaging-api-hardening/04-RESEARCH.md` — Phase 4 locked decisions
  (D-01..D-06) carried forward
- `.planning/phases/04-packaging-api-hardening/04-CONTEXT.md` — Phase 4 implementation
  context

</canonical_refs>

<code_context>
## Existing Code Insights

### Reusable Assets

- `composer.json` — `lint`, `stan`, `test`, `check` scripts already defined; `license:
  GPL-3.0-only` declared; PSR-4 autoload under `TelegramStorage\`
- `phpunit.xml.dist` — 140 tests, 6 skipped, all passing; no `<coverage>` section yet
- `phpstan.neon` — level 5 over `src/`, `tests/Fakes`, `tests/Regression`; bleeding-edge
  config included; `[OK] No errors`
- `src/` — namespaced, `declare(strict_types=1)`, typed properties/returns, no closing
  `?>`; `SizeLimit`, `TelegramStorage`, exception hierarchy, metadata stores all complete
- `tests/` — 140 tests covering SND-*, DUR-*, API-*, SIZ-*, PKG-* requirements; fakes for
  gateway, byte fetcher, store; no `~` paths; no committed tokens

### Established Patterns

- Commit style: `feat(04-01): ...`, `fix(02): ...`, `docs(04): ...` (conventional commits
  with phase prefix)
- Tests use `#[Test]` attribute, `FakeTelegramGateway` with `callCount`, env-var save/restore
  in `setUp`/`tearDown`
- Store directories under `sys_get_temp_dir()` with random hex suffixes, cleaned in
  `tearDown`

### Integration Points

- `composer.json` scripts map to CI steps: `lint` → `php -l` over non-vendor PHP files,
  `stan` → `phpstan analyse`, `test` → `phpunit -c phpunit.xml.dist`
- `.gitignore` already excludes `/vendor/`, `/build/`, `.phpunit.cache/`
- No `.github/` directory exists yet — CI workflow is new in this phase

</code_context>

<specifics>
## Specific Ideas

- `pcov` via `pecl install pcov` in CI `setup-php` step; `--coverage-clover` for report
- Coverage floor check: `grep -o 'line-rate="[0-9.]*"' coverage.clover | head -1` compared
  against 0.80 threshold
- `CHANGELOG.md` entries grouped by phase (01..05) with conventional-commit summaries
- Release checklist as a Markdown task list in plan 05-03, executed before `git tag`

</specifics>

<deferred>
## Deferred Ideas

- Coverage badge in README (requires shields.io endpoint; cosmetic only)
- Nightly coverage trend report (nice-to-have, not a gate)
- Multi-platform matrix (Windows/macOS) — library is PHP-only; Linux matrix is sufficient
- GPG-signed tag — not required for an untagged PoC rebuild with no prior releases

</deferred>

---
*Phase: 05-verification-release*
*Context gathered: 2026-12-04*
