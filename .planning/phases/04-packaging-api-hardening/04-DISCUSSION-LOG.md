# Phase 4: Packaging & API hardening - Discussion Log

> **Audit trail only.** Do not use as input to planning, research, or execution agents.
> Decisions are captured in CONTEXT.md — this log preserves the alternatives considered.

**Date:** 2026-12-03T20:35:04.551Z
**Phase:** 04-packaging-api-hardening
**Areas discussed:** exception hierarchy, exception attachment, size limit source, namespace, license

---

## Exception hierarchy

| Option | Description | Selected |
|--------|-------------|----------|
| Separate classes per failure type | Each of TooLarge/Auth/RateLimit/Transport gets its own class under `StorageException` | |
| One exception with `$kind`/`$code` | `StorageException` with a kind/code property; distinguished by code, not class catch | |
| Hybrid | Base classes by category + concrete subclasses only where caller branches; rest map to existing types | ✓ |

**User's choice:** Option 3 — Hybrid approach.
**Notes:** Phase 2 already has `StorageException`, `NotFoundException`, `InvalidResponseException`. Phase 4 adds 2–3 concrete subclasses only where caller actually branches; auth/rate-limit/transport map to existing types.

---

## Exception attachment to existing hierarchy

| Option | Description | Selected |
|--------|-------------|----------|
| Four new direct subclasses | TooLarge/Auth/RateLimit/Transport all extend `StorageException` directly | |
| Intermediate abstract categories | `ClientException`/`ServerException` etc. between `StorageException` and concrete types | |
| 2–3 concrete subclasses only | Only where caller branches; rest map to existing types | ✓ |

**User's choice:** Option 3 — 2–3 concrete subclasses only where caller branches.
**Notes:** Builds on Phase 2's D-12 (exception base) and D-13 (no SDK exception re-exposure).

---

## Size limit source

| Option | Description | Selected |
|--------|-------------|----------|
| Constructor parameter | `$sizeLimit` passed at client construction | |
| Config array | Second constructor argument or options object | |
| Environment variable | `TELEGRAM_STORAGE_SIZE_LIMIT`, defaulting to Bot API limit | ✓ |

**User's choice:** Option 3 — environment variable.
**Notes:** Limit enforced before upload; over-limit raises `FileTooLarge` naming file, size, and limit (SIZ-01/SIZ-02).

---

## Namespace for PSR-4 class

| Option | Description | Selected |
|--------|-------------|----------|
| `TelegramStorage\` | Project-namespaced, self-documenting | ✓ |
| `Ivanf\TelegramStorage\` | Vendor prefix + package | |
| `Ts\` | Short prefix for import convenience | |

**User's choice:** Option 1 — `TelegramStorage\`.
**Notes:** Global `TelegramStorage` class removed, not aliased (PKG-03).

---

## License

| Option | Description | Selected |
|--------|-------------|----------|
| MIT | Permissive, widely understood | |
| BSD-3-Clause | Matches some redistributed v1 code | |
| Other / free text | User-specified license | ✓ |

**User's choice:** GPLv3 — copyleft license.
**Notes:** `LICENSE` file present and declared in `composer.json` (PKG-04).

---

## Claude's Discretion

- Exact names of the 2–3 concrete exception subclasses (decided at planning time).
- Whether `FileTooLarge` is one of the concrete subclasses or mapped to `StorageException` with a `$kind`.
- The env-var prefix and exact Bot API default constant value.
- Whether `LICENSE` text is copied verbatim from gnu.org or tailored.

---

## Deferred Ideas

- None — discussion stayed within Phase 4 scope.
