# Phase 5: Verification & release - Discussion Log

> **Audit trail only.** Do not use as input to planning, research, or execution agents.
> Decisions are captured in CONTEXT.md — this log preserves the alternatives considered.

**Date:** 2026-12-04
**Phase:** 05-verification-release
**Areas discussed:** CI platform, coverage driver, coverage floor, demo script, release strategy

---

## CI platform

| Option | Description | Selected |
|--------|-------------|----------|
| GitHub Actions | `.github/workflows/ci.yml`, matrix over PHP versions | ✓ |
| GitLab CI | `.gitlab-ci.yml` | |
| CircleCI | Config YAML + Docker executors | |
| No CI (local only) | Run checks manually before tag | |

**Selected:** GitHub Actions — repo is on GitHub, Actions supports matrix builds natively, no extra account or integration needed.

**Notes:** Matrix over PHP 8.1 (the floor, per PROJECT.md) and current stable (8.4 at research time). Each job runs lint, static analysis, tests; a separate coverage job installs pcov via pecl.

---

## Coverage driver

| Option | Description | Selected |
|--------|-------------|----------|
| `pcov` via pecl in CI | Fast coverage driver, installed in container | ✓ |
| `xdebug` via pecl in CI | Slower, heavier, needs pcov disabled | |
| No coverage | Skip TST-04; coverage floor unenforced | |

**Selected:** `pcov` via `pecl install pcov` in the CI container.

**Notes:** `pcov` is not installed on the reference host and PECL is not writable there, so CI must install it. PHPUnit 10.5 emits `--coverage-clover` when a driver is present.

---

## Coverage floor

| Option | Description | Selected |
|--------|-------------|----------|
| 80% line coverage over `src/` | Achievable without local measurement; adjustable after first CI run | ✓ |
| 90% line coverage | May be too aggressive without baseline | |
| 100% line coverage | Unrealistic for a library with edge cases | |

**Selected:** 80% line coverage over `src/`.

**Notes:** Floor enforced in CI by parsing `coverage.clover` and failing the job below 0.80. Reported as part of the CI job output.

---

## Coverage report format

| Option | Description | Selected |
|--------|-------------|----------|
| `--coverage-clover=coverage.clover` | XML, easy to parse with grep/XPath | ✓ |
| `--coverage-html` | HTML report, harder to gate on | |
| `--coverage-text` | Text summary, no machine-parseable rate | |

**Selected:** Clover XML.

---

## Demo script (`engine.php`)

| Option | Description | Selected |
|--------|-------------|----------|
| Env vars + `sys_get_temp_dir()` | No `~`, no committed token, runs from clean checkout | ✓ |
| Hardcoded token + `~/img.png` | v1 style; broken (C-02) | |
| Config file | Extra file to manage; over-engineered | |

**Selected:** Env vars (`TELEGRAM_STORAGE_TOKEN`, `TELEGRAM_STORAGE_CHANNEL`) + `sys_get_temp_dir()` store path.

---

## Release strategy

| Option | Description | Selected |
|--------|-------------|----------|
| Single `v2.0.0` tag on green commit | Major version signals API break; DOC-03 is migration | ✓ |
| Pre-release tags (alpha, beta) | Extra ceremony for a rebuild with no dependents | |
| No tag; just merge to master | Doesn't satisfy success criterion 6 | |

**Selected:** Single `v2.0.0` tag.

**Notes:** Gate R-08 requires all Critical audit findings closed — they are (Phases 2 and 3). `CHANGELOG.md` compiled from commit messages; release checklist executed before tagging.

---

## Claude's Discretion

- Exact coverage floor percentage (set at 80%, revisable after first CI measurement)
- PHP version for "current stable" in matrix (8.4 at research time; verify at CI setup)
- Whether `CHANGELOG.md` includes per-phase summaries or just commit lists
- Release checklist format (inline in plan vs. separate file)

---

## Deferred Ideas

- Coverage badge in README
- Nightly coverage trend
- Multi-platform (Windows/macOS) CI matrix
- GPG-signed annotated tag
