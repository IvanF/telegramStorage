# telegramStorage

## What This Is

A small PHP library that uses a Telegram channel as a blob store: files are uploaded to a
bot-owned channel via the Telegram Bot API, and a local metadata store maps a filename to
the resulting `file_id` so the file can be fetched back later. It targets cache files,
site images, and sitemaps — content that is large, numerous, and cheaper to keep on
Telegram than on local disk.

## Core Value

**A file saved under a key must always come back as that exact file, or fail loudly.**
Everything else — speed, backend choice, chunking — is negotiable. v1 violates this in
four distinct ways (soundness bugs A-01, A-03, A-04, B-01), which is why v2 exists.

## Requirements

### Validated

- ✓ Upload a local file to a Telegram channel via `sendDocument` — v1, works when the
  backend and channel are configured (confirmed: SDK access path `['document']['file_id']`
  returns the id on the vendored SDK v2.2.0).
- ✓ Fetch a Telegram file URL by `file_id` via `getFile` + `getFilePath` — v1, works
  (confirmed: `['file_path']` returns `documents/a.png`).
- ✓ Deduplicate uploads by key — v1, but unsound (see A-01: key is basename only).

### Active

- [ ] v2: close the four correctness bugs so the Core Value holds
- [ ] v2: make the metadata store durable (no unrecoverable pointer loss)
- [ ] v2: a real package — `composer.json`, PSR-4, no committed `vendor/`
- [ ] v2: test suite that fails if any of A-01/A-03/A-04/B-01 regresses
- [ ] v2: documented, enforced size limit — or chunked upload

### Out of Scope

- **Web UI / HTTP API** — this is a library, not a service. Consumers wrap it.
- **Encryption at rest before upload** — Telegram channels are private but not E2E;
  encrypting would break `file_id` dedupe and is a separate product decision.
- **Multi-channel sharding / quota management** — the Bot API does not expose quota,
  so any balancing would be guesswork. Deferred to v3.
- **Supporting MongoDB** — `readme.md` promises it; it was never implemented. v2 either
  implements a driver interface with Redis+SQLite or drops the claim. MongoDB is out.

## Context

- **Origin:** 2018 proof-of-concept, last commit `4d98e85` (2018-06-09). Never upgraded.
- **Size:** 3 hand-written files, 82 + 13 LOC. 314 of 317 tracked files are `vendor/`.
- **Audit:** `.planning/research/AUDIT-v1.md` — 24 findings, all probe-backed.
- **Environment probed:** PHP 8.1.2, Composer 2.2.6. `ext-memcached` **absent**; no
  `memcached`/`redis-server` binary present. So v1 cannot run on a stock install.
- **Headline defect:** the metadata pointer lives *only* in volatile Memcached with no
  expiry and no fallback (B-01). Restart or eviction orphans every uploaded file
  permanently — the bytes stay on Telegram, the keys are unrecoverable.
- **Second headline:** identity is `md5(basename(path))` (A-01). Editing a file in place,
  or uploading two files that share a basename, silently returns the wrong content.
- **Shipped example is broken:** `engine.php:6` uses `~/img.png`; PHP does not expand `~`
  (probed: `is_file("~/img.png") === false`).
- **Dependencies are EOL and vulnerable:** Guzzle 6.3.3, Illuminate 5.4.36, SDK 2.2.0.
  Illuminate 5.4 needs Laravel global helpers (`array_get`, `snake_case`) that the SDK
  calls directly in `BaseObject::__call`.

## Constraints

- **Runtime**: PHP 8.1+ for v2. Rationale: v1's vendored SDK is 5.5-era and unmaintainable;
  the SDK must be replaced, which frees the floor. Typed properties and enums in v2.
- **Dependency**: Telegram Bot API. Bot must be an admin of the target channel to read
  back `getFile` results. Bot API limit differs by method — must be read at runtime,
  not assumed (v1's README hardcodes 20 MB, which is the legacy figure).
- **Backward compatibility**: NOT required. v1 has no known dependents and no tests; a
  clean break to a namespaced API is cheaper than shimming the old signature. The old
  `TelegramStorage` class is removed, not deprecated.
- **Security**: the bot token must never appear in a returned value, a log line, or an
  exception message. v1 leaks it in the returned URL (A-02).
- **Compliance**: v1 has no LICENSE while redistributing BSD-3-Clause and MIT code.

## Key Decisions

| Decision | Rationale | Outcome |
|----------|-----------|---------|
| Findings are recorded in `.planning/`, not in a `docs/` folder | Keeps audit + roadmap + requirements in one versioned place GSD can consume | — Pending |
| **Durable default backend = SQLite** (`pdo_sqlite`), announced + checked at construct | No daemon, in-process, transactional — a Redis default would repeat B-02, the very failure that makes v1 unrunnable. **Caveat: not `ext-memcached`-shaped, but still an extension** — see risk entry below. Redis stays an optional driver; a bundled pure-PHP JSON-file store stays as the zero-extension fallback | ⚠️ Revisit |
| **`get()` returns bytes; `getUrl()` is opt-in** | Honours v1's own docblock promise (A-02) and removes the token leak; the cheap one-hop path stays available behind an explicit acknowledgement | ✓ Good |
| v2 is a clean break, not a shim | No dependents, no tests, no published package — a shim would preserve a wrong contract | — Pending |
| `vendor/` is untracked in v2 | 314 tracked files, no reproducible build, no CVE patching path | — Pending |

---
*Last updated: 2026-02-14 after AUDIT-v1*
