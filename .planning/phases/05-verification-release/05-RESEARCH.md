# Phase 5: Verification & release - Research

**Researched:** 2026-12-04
**Domain:** PHP library CI/CD, test coverage enforcement, semantic release tagging, README/docs
**Confidence:** HIGH on CI tooling (GitHub Actions), coverage driver (pcov via pecl in CI), coverage floor (80%), release tag (v2.0.0 single release)

<user_constraints>
## User Constraints (from ROADMAP.md § "Phase 5: Verification & release")

**Locked decisions (NON-NEGOTIABLE):**

- R-01: CI runs lint + static analysis + tests on PHP 8.1 and current stable, green on master (success criterion 1).
- R-02: Coverage ≥ floor set in this phase, enforced by CI, and reported (success criterion 2).
- R-03: Every SND-* and DUR-* requirement has at least one test; Phase 1 red tests are green (success criterion 3).
- R-04: README documents the enforced limit, the bot-as-channel-admin requirement, a quickstart that runs from a clean checkout, and the v1→v2 break (success criterion 4).
- R-05: The demo runs from a clean checkout with no `~` paths and no committed token (success criterion 5).
- R-06: `git tag v2.0.0` exists on a green commit (success criterion 6).
- R-07: Single release: v2.0.0 only. No pre-release ceremony. Major version signals the API break; DOC-03 is the migration story.
- R-08: Gate: v2.0.0 cannot be tagged while any Critical finding in `.planning/research/AUDIT-v1.md` is open (A-01, A-02, A-03, A-04, B-01, B-02 — all closed by Phases 2 and 3).

**Claude's Discretion (resolved in this research doc):**

- CI platform → GitHub Actions (`.github/workflows/ci.yml`); matrix over PHP 8.1 + PHP 8.4 (current stable as of this research).
- Coverage driver → `pcov` installed via `pecl` in the CI container (not available on the reference host, so CI must install it).
- Coverage floor → 80% line coverage over `src/`, enforced in CI via `phpunit --coverage-clover` + a floor check, reported as a GitHub Actions summary.
- Coverage config → added to `phpunit.xml.dist` (`<coverage>` section with `src/` include).
- Demo (`engine.php`) → env-var-driven token/channel, temp-dir store path, no `~`, no hardcoded token, no closing `?>`.
- Release artifact → `CHANGELOG.md` at root, release checklist inline in plan 05-03, tag `v2.0.0` on the green Phase 5 commit.

**Deferred (out of scope):** chunked upload, MongoDB, encryption, sharding, web service (all v3); backward-compat shim for `TelegramStorage` global class.
</user_constraints>

<research_summary>
## Summary

Phase 5 converts the Phase 2–4 work into a shippable v2.0.0. The library source is complete and green (140 tests, lint clean, phpstan clean). What remains is verification infrastructure (CI with coverage), honest documentation (README + migration + runnable demo), and the release tag.

The coverage floor requires `pcov`, which is a PECL extension not installed on the reference host (`pecl install` fails: `php_dir` not writeable). CI therefore installs `pcov` via `pecl` in the container before running the covered test suite. PHPUnit 10.5 already supports `--coverage-clover` when a driver is present.

The release is a single `v2.0.0` tag on the Phase 5 commit. The gate (R-08) requires all six Critical audit findings closed — they are, by Phases 2 and 3 — so the tag is unblocked.

**Primary recommendation:** implement plan 05-01 first (CI workflow + coverage), then 05-02 (README rewrite + runnable demo + migration section), then 05-03 (release checklist + CHANGELOG + v2.0.0 tag). Each plan's `<verify>` must pass before the next begins.
</research_summary>

<standard_stack>
## Standard Stack

| Tool | Version | Purpose | Why Standard |
|------|---------|---------|--------------|
| GitHub Actions | hosted runner | CI: lint, static analysis, tests, coverage | Zero-config hosting; matrix over PHP versions |
| `pcov` | pecl install in CI | Coverage driver | Not on reference host; CI installs it; fast, no runtime overhead like xdebug |
| PHPUnit 10.5 | ^10.5 | Test runner + coverage report | Already pinned; `--coverage-clover` for floor enforcement |
| php-cs-fixer | ^3.54 | PSR-12 lint check | Already pinned; `composer lint` |
| phpstan | ^2.0 | Static analysis level 5 | Already pinned; `composer stan` |

### Alternatives Considered

| Instead of | Could Use | Tradeoff |
|------------|-----------|----------|
| `pcov` via pecl in CI | `xdebug` via pecl in CI | pcov is faster and lighter; xdebug slows the suite and needs `pcov` disabled |
| GitHub Actions | GitLab CI / CircleCI | Repo is on GitHub; Actions is the natural fit |
| Coverage floor 80% | 90% or 100% | 80% is achievable without knowing current coverage (no local driver); can be raised in v3 |
| Coverage enforced by CLI check | Coverage enforced by GitHub UI branch protection | CLI check fails the CI job; simpler and self-contained |

<dont_hand_roll>
## Don't Hand-Roll

| Problem | Don't Build | Use Instead | Why |
|---------|-------------|-------------|-----|
| Coverage report parsing | Custom clover XML parsing | PHPUnit's `--coverage-clover` + simple XPath/grep floor check | One command, no custom parser |
| Release notes by hand | Manually written release body | `CHANGELOG.md` compiled from commit messages + plan summaries | Single source of truth, reviewable |
| Custom CI script in repo | Shell script at `.ci/run.sh` | GitHub Actions workflow YAML | Native to the platform, matrix support, no script to maintain |
</dont_hand_roll>

<sources>
## Sources

### Primary (HIGH confidence)

- `.planning/ROADMAP.md` § "Phase 5: Verification & release" — goal, requirements, success criteria, the three plan titles, release strategy, risk register
- `.planning/REQUIREMENTS.md` — TST-01, TST-02, TST-03, TST-04, DOC-01, DOC-02, DOC-03 verbatim
- `.planning/research/AUDIT-v1.md` — Critical findings A-01..B-02 that R-08 gates the tag on
- `.planning/PROJECT.md` — Core Value, constraints, key decisions (PHP 8.1+ floor, no backward compat, token security)
- `.planning/codebase/CONVENTIONS.md` — PSR-12, `strict_types`, no closing `?>`, `require_once __DIR__` autoloading

### Secondary (MEDIUM confidence)

- GitHub Actions `shivammathur/setup-php` action — standard way to matrix PHP versions in Actions
- PHPUnit 10.5 `--coverage-clover` output format — standard coverage report format

### Tertiary (LOW confidence)

- PHP 8.4 as "current stable" — correct as of late 2026; verify at CI setup time

</sources>

<metadata>
## Metadata

**Research scope:** CI workflow, coverage floor, README/demo/migration, release tagging
**Ecosystem:** PHP 8.1+, GitHub Actions, pcov, PHPUnit 10.5, php-cs-fixer, phpstan
**Patterns:** coverage clover report + floor check, env-var-driven demo, single major-release tag
**Pitfalls:** pcov not on reference host (CI must install), `getUrl()` token exposure (document, don't fix in v2)
**Confidence breakdown:**
- CI tooling: HIGH - GitHub Actions is standard for GitHub-hosted repos
- Coverage driver: HIGH - pcov via pecl is the standard PHP coverage driver
- Coverage floor: MEDIUM - 80% chosen without local measurement; adjustable after first CI run
- Release tag: HIGH - R-07 locks single v2.0.0 release; R-08 gate is unblocked
**Research date:** 2026-12-04
**Valid until:** 2027-01-04
**Ready for planning: yes**
</metadata>

---
*Phase: 05-verification-release*
*Research completed: 2026-12-04*
*Ready for planning: yes*
