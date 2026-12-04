# Roadmap: telegramStorage v2

## Overview

v1 is a 2018 proof-of-concept with four soundness bugs, a volatile-only metadata store,
1.9 MB of committed EOL dependencies, and zero tests. v2 is a clean rebuild, not a patch
series. The journey: **establish a verifiable baseline** (map + harness so nothing
regresses) → **rebuild the core around a durable store and an honest contract**
(soundness) → **replace the EOL dependency stack and package it properly** (supply chain)
→ **harden limits, errors and security** → **prove it and ship** (CI, docs, release).

The ordering is deliberate: the audit's Critical findings (A-01, A-02, A-03, A-04, B-01,
B-02) are all *soundness* failures. Building CI or docs first would certify a library that
can silently return the wrong file. Soundness is phase 2, before anything else is built on
top of it.

## Phases

- [x] **Phase 1: Baseline & harness** — map the codebase, lock the audit findings into failing tests (completed 2026-10-29)
- [x] **Phase 2: Core soundness** — durable store + honest contract (closes all Critical) (completed 2026-10-29)
- [x] **Phase 3: Dependency replacement** — drop vendored EOL stack, modernize the SDK boundary
- [x] **Phase 4: Packaging & API hardening** — real package, typed exceptions, limits, security
- [x] **Phase 5: Verification & release** — CI, docs, migration guide, tag v2.0.0 (completed 2026-12-04)

## Phase Details

### Phase 1: Baseline & harness

**Goal**: A trustworthy starting point — the existing behaviour is mapped, and the audit's
findings exist as executable, currently-failing tests rather than prose.
**Depends on**: Nothing (first phase)
**Requirements**: TST-01 (partial — the failing half)
**Success Criteria** (what must be TRUE):

  1. `.planning/codebase/` describes the real architecture, including the vendored SDK's
     object model and the `Message`-extends-`Collection` quirk that A-04 depends on.
  2. A test harness (PHPUnit) runs on PHP 8.1 and can fake both the Telegram API and the
     metadata store — no network, no `ext-memcached` required.
  3. Each of A-01, A-03, A-04, B-01, B-04, C-02 has a test that **fails** against v1's
     logic and will pass against v2's. The failures are the definition of done for Phase 2.
  4. `php -l` and a static analyser both run clean on the v1 sources, so Phase 2's diff is
     attributable.
**Plans**: 3 plans

- [x] 01-01: Map codebase — call graph, SDK object model, store lifecycle, all `file:line` anchors
- [x] 01-02: Stand up PHPUnit + fake Telegram client + in-memory store; no external services
- [x] 01-03: Write the characterization tests — one per Critical finding, all red

### Phase 2: Core soundness

**Goal**: The Core Value holds. A key always resolves to the content that was saved under
it, or fails loudly. The pointer survives a restart.
**Depends on**: Phase 1
**Requirements**: SND-01, SND-02, SND-03, SND-04, SND-05, DUR-01, DUR-02, DUR-03, DUR-04,
DUR-05, API-01, API-02, API-03, API-04, API-05, API-07
**Success Criteria** (what must be TRUE):

  1. Saving different content under the same key returns the newer content — the Phase 1
     test for A-01 goes green.
  2. A key whose Telegram file was deleted returns a typed not-found — A-03 test green.
  3. A missing `document.file_id` in the response raises and writes nothing — A-04 green.
  4. Killing and recreating the store leaves every previously saved key resolvable —
     B-01 restart test green.
  5. `get()` returns bytes; the alternative URL path never returns the raw token — SND-04
     assertion holds.
  6. Grepping the library for `echo|print|var_dump` outside tests returns nothing.
  7. A failed metadata write after a successful upload leaves a recorded recovery entry,
     never a silent orphan.
**Plans**: 4/4 plans executed

- [x] 02-01-PLAN.md
- [x] 02-02-PLAN.md
- [x] 02-03-PLAN.md
- [x] 02-04-PLAN.md

**Wave 1**

- [x] 02-01: `MetadataStore` interface + SQLite durable default + zero-extension fallback + cache-backed impl; one connection per client; backend selection fails at construct

**Wave 2** *(blocked on Wave 1 completion)*

- [x] 02-02: Key derivation from content hash; `put()`/`get()` contract; `getUrl()` token policy

**Wave 3** *(blocked on Wave 2 completion)*

- [x] 02-03: Response validation + Telegram-file-liveness check + typed not-found

**Wave 4** *(blocked on Wave 3 completion)*

- [x] 02-04: Write-failure recovery path; remove all debug output; tilde/Windows/URL path handling

### Phase 3: Dependency replacement

**Goal**: No EOL or vulnerable dependency remains, and the code no longer depends on
Laravel 5.4 global helpers through a vendored tree.
**Depends on**: Phase 2
**Requirements**: PKG-02, PKG-01 (partial), API-06
**Success Criteria** (what must be TRUE):

  1. `composer audit` reports no advisories, and no declared dependency is marked EOL.
  2. No `vendor/` directory is tracked in git; a fresh `composer install` reproduces the
     build from `composer.lock`.
  3. The library never calls `array_get`/`snake_case`/any Laravel global helper.
  4. The library installs and its tests pass on a machine with **no** `ext-memcached`
     (durable default backend must not require it).
  5. Loading the library from an unrelated CWD works, and double-include does not fatal.

**Plans**: 3 plans

- [x] 03-01: Choose and pin a maintained Telegram client; delete `vendor/api/`
- [x] 03-02: Isolate the SDK behind a thin adapter so the client is swappable
- [x] 03-03: `composer.json` + PSR-4 + autoload discipline; untrack vendor

### Phase 4: Packaging & API hardening

**Goal**: A library a stranger can adopt: correct types, predictable failures, honest
limits, no security traps.
**Depends on**: Phase 3
**Requirements**: SIZ-01, SIZ-02, API-08, PKG-03, PKG-04, PKG-05, PKG-06
**Success Criteria** (what must be TRUE):

  1. Uploading an oversized file fails locally, before any network call, naming the file,
     its size, and the limit.
  2. Every failure mode maps to a distinct exception in one hierarchy — a caller can
     branch on auth vs not-found vs too-large vs rate-limit vs transport without parsing
     strings.
  3. `declare(strict_types=1)` throughout; typed properties; no closing `?>`; PSR-12 clean.
  4. `LICENSE` present and declared; the global `TelegramStorage` class is gone in favour
     of a namespaced PSR-4 class.
  5. The constructor refuses an empty token and a missing channel *before* any I/O.

**Plans**: 3 plans

- [x] 04-01: Exception hierarchy + limit enforcement with pre-flight size check
- [x] 04-02: Strict types, PSR-12 pass, namespace + PSR-4 finalization
- [x] 04-03: LICENSE, composer metadata, removal of the v1 global class

### Phase 5: Verification & release

**Goal**: v2.0.0 is shippable — verified in CI on the supported PHP range, documented
truthfully, with a migration path for the (hypothetical) v1 user.
**Depends on**: Phase 4
**Requirements**: TST-01, TST-02, TST-03, TST-04, DOC-01, DOC-02, DOC-03
**Success Criteria** (what must be TRUE):

  1. CI runs lint + static analysis + tests on PHP 8.1 and current stable, green on master.
  2. Coverage ≥ the floor set in this phase, enforced by CI, and reported.
  3. Every SND-* and DUR-* requirement has at least one test; the Phase 1 red tests are green.
  4. README documents the enforced limit, the bot-as-channel-admin requirement, a
     quickstart that runs from a clean checkout, and the v1→v2 break.
  5. The demo runs from a clean checkout with no `~` paths and no committed token.
  6. `git tag v2.0.0` exists on a green commit.

**Plans**: 3 plans

- [x] 05-01: CI workflow (lint, static analysis, tests, coverage, matrix)
- [x] 05-02: README rewrite + runnable demo + v1→v2 migration section
- [x] 05-03: Release checklist, version tag, changelog

## Release Strategy

**Single release: v2.0.0.** No pre-release ceremony — this is a rebuild of an unmaintained
PoC with no dependents, so a `2.0.0` tag on the Phase 5 commit is the whole plan. The
major version communicates the API break; `DOC-03` is the migration story.

**Gate: v2.0.0 cannot be tagged while any Critical finding in
`.planning/research/AUDIT-v1.md` is open.** That is A-01, A-02, A-03, A-04, B-01, B-02 —
all closed by Phases 2 and 3.

**Known limitation carried into v2 (documented, not fixed):** files above the Bot API
limit are rejected, not chunked. `SIZ-01`/`SIZ-02` make this an explicit, enforced, tested
refusal rather than v1's silent server-side failure. Chunking is the first item in v3.

## Risk Register

| Risk | Phase | Mitigation |
|---|---|---|
| Fake-Telegram harness drifts from real API behaviour | 1 | Adapter from 03-02 keeps the fake behind one seam; add one opt-in live smoke test that is skipped by default |
| **SQLite default still needs an extension (`pdo_sqlite`), which is absent on the reference machine** — verified: `php -m` lists `PDO` but not `pdo_sqlite`; `new PDO('sqlite::memory:')` → `could not find driver` | 2 | (a) ship a bundled pure-PHP JSON-file store that needs zero extensions, usable as the ultimate fallback; (b) `DUR-04` announces the durability class at construct so callers detect it *before* the first upload, not after; (c) PREREQUISITE `composer require-dev ext-pdo_sqlite` + CI matrix includes it missing, so the fallback path is exercised |
| Durable default backend adds a runtime requirement | 2 | Same as above; `DUR-04` lets callers detect durability class |
| Replacing the SDK changes `Message` semantics the tests were written against | 3 | Phase 1 tests assert on *library* behaviour, not SDK internals — this is why 01-01 must document the `Collection` quirk first |
| Telegram limits change again (20 MB → 50 MB already happened) | 4 | `SIZ-01` reads the limit from config with a documented default — never a hardcoded literal |
| v1 has unknown real users; the break silently kills them | 5 | `DOC-03` migration section; semver major tag is the signal |

---
*Created: 2026-02-14 from `.planning/research/AUDIT-v1.md`*
