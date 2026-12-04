# Phase 4: Packaging & API hardening - Research

**Researched:** 2026-12-04
**Domain:** PHP 8.1 library packaging, typed exception hierarchy, pre-flight size enforcement
**Confidence:** HIGH on exception naming, size-limit default, formatter choice; the choices below are locked by CONTEXT.md/DISCUSSION-LOG.md.

<user_constraints>
## User Constraints (from CONTEXT.md)

**Locked decisions (NON-NEGOTIABLE):**

- D-01: Hybrid exception hierarchy — `StorageException` is the one class a caller catches; Phase 4 adds concrete subclasses only where caller branching is real. Re-rooting `StorageException` is costly (published `catch` chains).
- D-02: 2–3 concrete subclasses under `StorageException` only where caller branching is real; auth/rate-limit/transport map to existing types.
- D-03: No SDK exception type is ever wrapped or re-exposed.
- D-04: Size limit read from `TELEGRAM_STORAGE_SIZE_LIMIT` env var, defaulting to the Bot API limit; enforced before upload; `FileTooLarge` names file + size + limit (SIZ-01/SIZ-02).
- D-05: Namespace `TelegramStorage\`; global `TelegramStorage` class removed, not aliased.
- D-06: GPLv3 `LICENSE` present and declared in `composer.json`.

**Claude's Discretion (resolved in this research doc):**

- Exact names of concrete exception subclasses → `FileTooLargeException` is the one concrete subclass, mandated verbatim by SIZ-02 ("raises `FileTooLarge`"). Auth/rate-limit/transport remain `StorageException` with distinct messages (D-02); no `$kind` property is added, keeping `StorageException` stable (D-01).
- Env-var prefix → `TELEGRAM_STORAGE_SIZE_LIMIT` (locked by D-04).
- Bot API default constant → 50 MiB (52,428,800 bytes), the current `sendDocument` limit; AUDIT-v1 §B-03 confirms "50 MB for `sendDocument`" and the ROADMAP risk register notes "20 MB → 50 MB already happened".
- LICENSE text → GPLv3, included verbatim from gnu.org (D-06).

**Deferred (out of scope):** chunked upload, CI, README, migration guide (Phase 5); MongoDB, encryption, sharding (v3).
</user_constraints>

<research_summary>
## Summary

Researched the failure-type surface the Phase 4 exception hierarchy must expose (API-08) and the size-limit enforcement point (SIZ-01/SIZ-02). The codebase already carries Phase 2/3's soundness work: `StorageException`/`NotFoundException`/`InvalidResponseException` exist, the `TelegramGateway` seam isolates Guzzle, and `src/` is namespaced with `declare(strict_types=1)`. Phase 4 therefore adds one concrete exception (`FileTooLargeException`), a `SizeLimit` value object reading `TELEGRAM_STORAGE_SIZE_LIMIT` (default 50 MiB), a pre-flight check in `TelegramStorage::put()` that rejects over-limit bodies before the gateway is called, PSR-12 tooling (pinned `friendsofphp/php-cs-fixer`), the GPLv3 `LICENSE`, and removal of the v1 global `telegramStorage.php`.

**Primary recommendation:** implement plan 04-01 first (exception + size limit), then 04-02 (formatter-enforced PSR-12 pass over `src/`), then 04-03 (LICENSE, composer `license: GPL-3.0-only`, delete `telegramStorage.php`, fix `engine.php`).
</research_summary>

<standard_stack>
## Standard Stack

| Library | Version | Purpose | Why Standard |
|---------|---------|---------|--------------|
| friendsofphp/php-cs-fixer | ^3.54 | PSR-12 formatting check | The pinned PHP formatter; run in dry-run/diff mode as a CI check, never auto-fix |
| phpstan/phpstan | ^2.0 | Static analysis (level 5) | Already pinned; level 5 over `src/` |
| phpunit/phpunit | ^10.5 | Test runner | Already pinned |

### Alternatives Considered

| Instead of | Could Use | Tradeoff |
|------------|-----------|----------|
| Separate exception class per failure type | One class per type (TooLarge/Auth/RateLimit/Transport) | Rejected (D-02): only `FileTooLarge` is branched on by callers; the rest map to `StorageException` |
| `$kind` property on `StorageException` | Distinguish failures by code | Rejected: re-roots the published base (D-01, costly); messages distinguish instead |
| Composer `license: MIT` | Keep current value | Rejected: D-06 locks GPLv3 |
</standard_stack>

<dont_hand_roll>
## Don't Hand-Roll

| Problem | Don't Build | Use Instead | Why |
|---------|-------------|-------------|-----|
| Exception hierarchy for auth/rate-limit/transport | Custom exception per type | `StorageException` with descriptive message | D-02 locks this; adding published classes is a breaking change to consumers' `catch` chains |
| Size-limit parsing | Hand-rolled `getenv` + `intval` in `put()` | `SizeLimit` value object with `fromEnv()` | Centralizes validation, default, and the `FileTooLarge` raise |
| PHP formatting | Ad-hoc style rules | `friendsofphp/php-cs-fixer` PSR-12 | One pinned formatter (CONVENTIONS.md §3) |
</dont_hand_roll>

<sources>
## Sources

### Primary (HIGH confidence)
- `.planning/ROADMAP.md` § "Phase 4: Packaging & API hardening" — goal, requirements, success criteria, the three plan titles
- `.planning/phases/04-packaging-api-hardening/04-CONTEXT.md` — locked decisions D-01..D-06, in/out of scope
- `.planning/phases/04-packaging-api-hardening/04-DISCUSSION-LOG.md` — user's choices (hybrid hierarchy, env-var limit, `TelegramStorage\` namespace, GPLv3)
- `.planning/REQUIREMENTS.md` — API-08, SIZ-01, SIZ-02, PKG-03..06 verbatim
- `.planning/research/AUDIT-v1.md` §B-03 (50 MB `sendDocument` limit), §E-04 (no LICENSE), §E-05/E-06 (closing tags, PSR-12)

### Secondary (MEDIUM confidence)
- Telegram Bot API `sendDocument` limit documented as 50 MB (AUDIT-v1 §B-03 probes this)

### Tertiary (LOW confidence)
- None

</sources>

<metadata>
## Metadata

**Research scope:** exception hierarchy, size-limit enforcement, PSR-12 tooling, license, global-class removal
**Ecosystem:** PHP 8.1, php-cs-fixer, phpstan, phpunit
**Patterns:** value object, pre-flight guard, hybrid exception hierarchy
**Pitfalls:** published `catch` chains, token leakage in exception messages
**Confidence breakdown:**
- Exception naming: HIGH - SIZ-02 mandates `FileTooLarge`
- Size-limit default: HIGH - AUDIT-v1 §B-03, ROADMAP risk register
- Formatter choice: HIGH - CONVENTIONS.md pins one formatter
- License text: HIGH - D-06 locks GPLv3
**Research date:** 2026-12-04
**Valid until:** 2027-01-04
**Ready for planning: yes**
</metadata>

---
*Phase: 04-packaging-api-hardening*
*Research completed: 2026-12-04*
*Ready for planning: yes*
