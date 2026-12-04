# Phase 4: Packaging & API hardening - Context

**Gathered:** 2026-12-03T20:35:04.551Z
**Status:** Ready for planning

<domain>
## Phase Boundary

**Goal (from ROADMAP.md):** A library a stranger can adopt: correct types, predictable failures,
honest limits, no security traps.

**In scope:**
- Exception hierarchy: `TooLarge`, `Auth`, `RateLimit`, `Transport` failure types surfaced as library
  exceptions (API-08) — built on Phase 2's `StorageException`/`NotFoundException`/`InvalidResponseException`
- Pre-flight size limit read from config, enforced before upload, naming file + size + limit on failure (SIZ-01/SIZ-02)
- `declare(strict_types=1)` throughout; typed properties/returns; no closing `?>`; PSR-12 clean (PKG-05/PKG-06)
- `LICENSE` present and declared in `composer.json`; global `TelegramStorage` class removed in favour of namespaced PSR-4 class (PKG-03/PKG-04)
- Constructor refuses empty token and missing channel before any I/O (API-04/API-05)
- Autoloader loaded via `require_once __DIR__`; safe to include twice and from any CWD (API-06)

**Out of scope (other phases):** EOL dependency swap (done in Phase 3); CI, README, migration guide, release (Phase 5); chunked upload, MongoDB, encryption, multi-channel sharding (v3). Tab indentation stays as-is in Phase 2 sources — PSR-12 reformat is scoped to plan 04-02 so Phase 2's diff remains attributable (CONVENTIONS.md:13-15).

</domain>

<decisions>
## Implementation Decisions

### Exception hierarchy (area: exceptions)

- **D-01:** Hybrid approach — base classes by failure category plus concrete subclasses only where
  the caller actually branches on the failure type; remaining failure modes map to existing Phase 2
  types (`StorageException`, `NotFoundException`, `InvalidResponseException`).
  — **Reversibility:** costly — `StorageException` becomes the type every caller catches; re-rooting it breaks published `catch` blocks.
- **D-02:** Phase 4 adds 2–3 concrete subclasses under `StorageException` only where caller branching is real; auth/rate-limit/transport failures map to existing types rather than getting dedicated classes.
  — **Reversibility:** costly — adding a published exception class is a breaking change to any consumer's `catch` chain.
- **D-03:** No SDK exception type is ever wrapped or re-exposed (carried from Phase 2, D-13). The SDK seam catches `\Throwable` and rethrows into library types, so Phase 3's SDK swap is safe.
  — **Reversibility:** one-way — this is a published contract that downstream consumers rely on.

### Size limit source (area: size-limit)

- **D-04:** Effective per-file limit read from the `TELEGRAM_STORAGE_SIZE_LIMIT` environment variable,
  defaulting to the current Bot API limit; enforced **before** any upload. Over-limit files raise
  `FileTooLarge` naming the file, its size, and the limit (SIZ-01/SIZ-02).
  — **Reversibility:** reversible — an env var can be changed without touching code.

### Namespace (area: namespace)

- **D-05:** PSR-4 namespace `TelegramStorage\`; global `TelegramStorage` class removed, not aliased (PKG-03).
  — **Reversibility:** one-way — removing the global class is a breaking change to any v1 consumer.

### License (area: license)

- **D-06:** GPLv3 `LICENSE` file present and declared in `composer.json` (PKG-04).
  — **Reversibility:** costly — changing the license of a tagged release requires re-licensing all prior versions.

### Claude's Discretion

- Exact names of the 2–3 concrete exception subclasses (decided at planning time).
- Whether `FileTooLarge` is one of the 2–3 concrete subclasses or mapped to `StorageException` with a `$kind`.
- The env-var prefix and exact Bot API default constant value.
- Whether `LICENSE` text is copied verbatim from gnu.org or tailored.

</decisions>

<canonical_refs>
## Canonical References

**Downstream agents MUST read these before planning or implementing.**

### Phase scope and requirements

- `.planning/ROADMAP.md` § "Phase 4: Packaging & API hardening" — goal, requirements in scope, success criteria.
- `.planning/REQUIREMENTS.md` — verbatim text of API-06, API-08, SIZ-01, SIZ-02, PKG-03..06, TST-02..04, DOC-01..03.
- `.planning/PROJECT.md` § Core Value, § Constraints, § Key Decisions — durable-SQLite decision, `get()`-returns-bytes, token exposure acknowledgement, PHP 8.1+ floor, no backward compat.

### Prior phase decisions (locked, carried forward)

- `.planning/phases/02-core-soundness/02-CONTEXT.md` — D-12 (three exception types in Phase 2; Phase 4 adds TooLarge/Auth/RateLimit/Transport as siblings), D-13 (no SDK exception type re-exposed), PSR-12 reformat scoped to 04-02, D-05/D-06 (`CredentialedUrl` token policy).
- `.planning/phases/03-dependency-replacement/03-RESEARCH.md` — vendored SDK replaced; `vendor/api/` deleted; autoload discipline cleaned up; thin `TelegramGateway` seam already exists.

### Codebase reality

- `.planning/codebase/CONVENTIONS.md` § "Conventions Phase 2+ must establish" — items 1–4 (namespace, `strict_types`, PSR-12) are Phase 4's; items 5–7 (no `echo`, no closing `?>`, `require_once __DIR__`) are Phase 2's.
- `.planning/codebase/STACK.md` § "Phase 3 obligations recorded here" — root `composer.json`, PSR-4, untracked `vendor/`, maintained client replace EOL stack (all done in Phase 3).

### Phase 3 hand-off

- Phase 3 verification — vendored EOL stack removed; `composer install` reproduces from `composer.lock`; no `vendor/` tracked in git.

</canonical_refs>

<code_context>
## Existing Code Insights

### Reusable Assets

- Phase 2 `StorageException` / `NotFoundException` / `InvalidResponseException` — the existing exception base to extend in plan 04-01.
- The `TelegramGateway` seam (interface + implementation) built in Phase 2 — already isolates the SDK behind one seam (D-13).
- `composer.json` / `phpunit.xml.dist` / `phpstan.neon` — working today: PHPUnit 10.5, PHPStan level 5, PHP 8.1.

### Established Patterns

- Phase 2 sources use **tab indentation** — PSR-12 (4 spaces) reformat is deliberately scoped to plan 04-02.
- No `declare(strict_types=1)` in Phase 2 sources — added in plan 04-02.
- Closing `?>` tags present in `telegramStorage.php` and `engine.php` — removed in plan 04-02.
- CWD-relative `include('vendor/api/autoload.php')` — replaced by `require_once __DIR__` composer autoloader in plan 04-01 (API-06).

### Integration Points

- `composer.json` currently autoloads via `classmap: ["telegramStorage.php"]` — PSR-4 map to `src/` added in plan 04-02; `classmap` entry removed in plan 04-03.
- Phase 3's Guzzle 7 client replaces `irazasyed/telegram-bot-sdk` — no EOL deps remain; `ext-mbstring` no longer needed via illuminate.

</code_context>

<specifics>
## Specific Ideas

- GPLv3 as the license — copyleft, matches the user's explicit choice over MIT/BSD-3-Clause.
- `TelegramStorage\` namespace — self-documenting, project-scoped.
- `TELEGRAM_STORAGE_SIZE_LIMIT` env var — deployable without code changes, defaults to Bot API limit.

</specifics>

<deferred>
## Deferred Ideas

- None — discussion stayed within Phase 4 scope.

</deferred>

---

*Phase: 04-packaging-api-hardening*
*Context gathered: 2026-12-03T20:35:04.551Z*
