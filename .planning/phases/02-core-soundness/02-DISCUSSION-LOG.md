# Phase 2: Core soundness - Discussion Log

> **Audit trail only.** Do not use as input to planning, research, or execution agents.
> Decisions are captured in CONTEXT.md — this log preserves the alternatives considered.

**Date:** 2026-10-29
**Phase:** 02-core-soundness
**Areas discussed:** Key semantics, `getUrl()` token policy, Durable store, Failure taxonomy, Orphan recovery

---

## Areas offered but not selected

Five gray areas were presented; the user selected two (`B`, `D`) and I then continued through
the remaining three (`C`, `A`, `E`) because each one gates a mandatory success criterion. The
initial selection was:

| Area | Selected initially |
|---|---|
| A. Key semantics | |
| B. `getUrl()` token policy | ✓ |
| C. Durable store schema + fallback shape | |
| D. Failure taxonomy in Phase 2 | ✓ |
| E. Orphan recovery | |

---

## B. `getUrl()` token policy

Established before asking: the Bot API file URL is structurally
`https://api.telegram.org/file/bot<TOKEN>/<file_path>` (`vendor/api/irazasyed/telegram-bot-sdk/src/Api.php:636`,
`.../Objects/File.php:11`). A token-free Telegram URL does not exist, so API-01's "does not embed
the token" branch is only reachable by not returning a Telegram URL at all.

| Option | Description | Selected |
|--------|-------------|----------|
| B1 | `CredentialedUrl` value object + `allowTokenExposure` constructor flag (throws otherwise) | ✓ |
| B2 | `CredentialedUrl` value object, no flag | |
| B3 | Omit `getUrl()` entirely, bytes only | |
| B4 | Proxy bytes through the library, no URL escapes | |

**User's choice:** B1
**Notes:** B3 was rejected because it makes the second hop mandatory for everyone — the exact
cost A-02 cites as the reason v1 took the shortcut. B4 was rejected as a new capability (HTTP
transfer duty, doubled bandwidth) rather than a soundness fix. B1 makes SND-04 provable:
`GetFileTest::testJsonEncodeOfResultLeaksToken` inverts against a leak that is not constructible.

---

## D. Failure taxonomy in Phase 2

Tension named up front: Phase 3 replaces the SDK between this phase and Phase 4's API-08 work, so
any exception wrapping an SDK type created now is discarded in Phase 3.

| Option | Description | Selected |
|--------|-------------|----------|
| D1 | Minimal three: base, `NotFound`, `InvalidResponse`; full tree in Phase 4 | ✓ |
| D2 | Full seven-class hierarchy now | |
| D3 | Only the two named in requirements, no shared base | |
| D4 | Reuse SPL types (`\OutOfBoundsException`, `\UnexpectedValueException`) | |

**User's choice:** D1
**Notes:** D2 was rejected as untested speculation — `RateLimit`/`Transport` have no Phase 2
trigger, and the SDK swap would force re-cutting `Transport` anyway. D3 was rejected because it
gives callers no common catch type and then breaks them in Phase 4.

### D-δ follow-up: how a missing key surfaces

| Option | Description | Selected |
|--------|-------------|----------|
| a | `get()` throws `NotFoundException`; `getOrNull()` is the non-throwing form | ✓ |
| b | `get()` returns `null`; `getOrFail()` throws | |
| c | `get()` throws; no non-throwing form | |

**User's choice:** a
**Notes:** SND-02's wording ("returns a typed `NotFound` *result*") reads as (b), but the Core
Value's "or fail loudly" reads as (a). (a) chosen because an absent key is exceptional in a
put-then-get contract, and `getOrNull()` preserves PHP's ergonomic path without making silence
the default.

---

## C. Durable store: schema, fallback shape, durability reporting

Presented alongside a probed environment table: `PDO::getAvailableDrivers()` returns `[]` — not
merely `pdo_sqlite` missing, but **no driver at all**; `SQLite3`, `Redis` and `Memcached` classes
all absent; `flock`/`rename`/`tempnam`/`fsync` available. This inverted the framing: the JSON
fallback is the only backend that can execute on the reference host.

### C-α: what is stored per key

| Option | Description | Selected |
|--------|-------------|----------|
| 1 | Minimal — key → `file_id` only | |
| 2 | Rich, no hash — `file_id`, `byte_size`, `created_at`, `chat_id` | ✓ |
| 3 | Rich, with `sha256` | |

**User's choice:** 2
**Notes:** `sha256` omitted deliberately — the key already carries content identity, and hashing
inside `put()` costs a full extra file read, defeating streaming uploads.

### C-γ: JSON store write path

| Option | Description | Selected |
|--------|-------------|----------|
| a | `tempnam()` same-dir → full JSON write → `fflush()` → atomic `rename(2)`; shared `flock` for readers | ✓ |
| b | Append-only JSONL + periodic compaction | |
| c | `file_put_contents(..., LOCK_EX)` | |

**User's choice:** a
**Notes:** (b) is genuinely more robust and was noted as a deferred idea. (c) was explicitly
called out as not recommended: `LOCK_EX` is not atomic against a crash mid-write, and a truncated
JSON file loses every key — B-01 rebuilt.

### C-δ: durability reporting

| Option | Description | Selected |
|--------|-------------|----------|
| i | `Durability` enum accessor on the client (`Durable` \| `CacheBacked` \| `Volatile`) | ✓ |
| ii | `isDurable(): bool` on `MetadataStore` | |
| iii | enum on the interface | |

**User's choice:** i
**Notes:** DUR-04 asks for a *class*, not a boolean; a bool cannot distinguish SQLite from a
durable-but-O(n) JSON file from Redis with persistence off.

---

## A. Key semantics

The contradiction was stated explicitly: SND-01 ("locks in a content hash in the key"), API-02
("the key is passed explicitly") and success criterion 1 ("saving different content under the same
key returns the newer content") cannot all be literal.

| Option | Description | Selected |
|--------|-------------|----------|
| 1 | Caller supplies the key only; content hash is a documented one-line recipe | ✓ |
| 2 | `put($key, ...)` + `putFile($path)` deriving sha256 and returning the key | |
| 3 | Key is always the content hash | |
| 4 | Caller key + hash suffix, with an index from bare key → hashed row | |

**User's choice:** 1
**Notes:** Option 3 was rejected as a direct violation of API-02 that also makes success criterion
1 untestable. Option 2 is defensible and was recorded as a deferred idea, but costs a `putFile()`
that must return the key — an API wart needing specification now. Option 1 eliminates A-01's
entire defect class rather than patching one instance: no basename logic remains to collide.

### A-β: where path handling lives

| Option | Description | Selected |
|--------|-------------|----------|
| a | Inside `put()` — accepts path \| stream \| string content | ✓ |
| b | Separate resolver; `put()` takes key + stream only | |

**User's choice:** a

---

## E. Orphan recovery

Physics stated first: an upload cannot be rolled back — Telegram offers no removal from channel
history — so SND-05's "rolled back" branch is unimplementable and only "recorded in a recovery
log" applies. The `failNextSet` seam in `tests/Fakes/InMemoryStore.php:23` already exists to
trigger the case.

### E-α: where the record lives

| Option | Description | Selected |
|--------|-------------|----------|
| 1 | Same store, reserved key prefix `__orphan__:` | ✓ |
| 2 | Separate file at a configured path | |
| 3 | Injected PSR-3 logger | |
| 4 | Throw only, no record | |

**User's choice:** 1
**Notes:** (3) rejected because it adds a runtime dependency to a currently dependency-free
library, and its default `NullLogger` silently discards — recreating the silent-orphan failure
SND-05 forbids. (2) is more conventional and was noted as an alternative, but needs its own
durability argument and a new constructor parameter. (1) reuses the store already open, so there
is one durability mechanism instead of two. Keyspace-forgery hazard closed by having the
interface own the prefix and reject caller keys beginning with it.

### E-β: what `put()` does on metadata-write failure

| Option | Description | Selected |
|--------|-------------|----------|
| a | Throws `MetadataWriteFailedException` after the orphan row is durably written; carries `file_id` | ✓ |
| b | Returns a `PutResult` value object | |
| c | Throws only if the orphan record also fails | |

**User's choice:** a
**Notes:** (c) rejected as the A-04 defect wearing a hat — "succeeds quietly" after a partial
failure is precisely the silent loss Phase 1 pinned as a test.

---

## Claude's Discretion

- SQLite internal column/file layout, indexes, and whether `Durability` is resolved lazily or at
  construct.
- The transport `get()` uses for its byte fetch (Guzzle today, swappable in Phase 3), provided the
  seam does not leak SDK types (D-13).
- Whether `replayOrphans()` lives on the client or the store.
- Test-fixture shape for simulating a JSON-store crash.

## Deferred Ideas

- Content-hash-derived keys as a first-class library convenience API.
- Streaming byte proxy so no URL ever escapes the library (B4).
- Append-only JSONL store with compaction (C-γ b).
- PSR-3 logger integration for other failure paths (not orphan records).
- `putFile()` deriving and returning a sha256 key (A-α 2).
- Already tracked as v3: chunked upload, TTL/GC for orphaned channel files, channel quota.
