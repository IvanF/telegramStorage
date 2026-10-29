# Phase 2: Core soundness - Context

**Gathered:** 2026-10-29
**Status:** Ready for planning

<domain>
## Phase Boundary

The Core Value holds: **a file saved under a key always comes back as that exact file, or fails
loudly.** A metadata pointer survives a process restart. No code path hands a caller the bot
token by accident. No library call writes to stdout.

This phase delivers a new `src/` implementation that replaces `telegramStorage.php` entirely,
closes audit findings A-01, A-02, A-03, A-04, B-01, B-02, B-04, C-02 and C-03, and flips the
seven characterization tests in `tests/Regression/` from asserting v1's wrong behaviour to
asserting the correct one.

**In scope:** `MetadataStore` interface + three implementations; key/`put`/`get`/`getUrl`
contract; response validation and liveness checking; typed exceptions for the not-found and
invalid-response cases; orphan recovery path; path normalisation; removal of debug output;
deletion of `tests/Support/LegacyStorageHarness.php`.

**Out of scope (other phases):** replacing the EOL dependency stack and the SDK adapter
(Phase 3); `strict_types` / PSR-12 / namespace finalisation / `LICENSE` / the full exception
hierarchy / size limits (Phase 4); CI, README, migration guide, release (Phase 5). Tab
indentation stays in this phase — the PSR-12 reformat is deliberately deferred to 04-02 so this
phase's diff remains attributable (`CONVENTIONS.md:13-15`).

</domain>

<decisions>
## Implementation Decisions

### Key semantics (area A)

- **D-01:** The key is **caller-supplied only**. The library performs no key derivation from a
  basename, a path, or a content hash. `put()` takes an explicit key.
  — **Reversibility:** costly — adding derivation later means changing `put()`'s signature or
  adding a second entry point, which touches every call site and every test.
- **D-02:** Content-hash keying is a **documented recipe, not library logic**:
  `put(hash_file('sha256', $path), $path)` is the one-liner recommended in the docblock/README.
  — **Reversibility:** reversible — prose, not code.
- **D-03:** SND-01's phrase *"locks in a content hash in the key"* is **intentionally not
  implemented literally.** It cannot coexist with API-02 (*"the key is passed explicitly"*) or
  with success criterion 1 (*"saving different content under the same key returns the newer
  content"*). Intent is honoured — last-write-wins under one caller-chosen key, and A-01's
  basename-collision class is eliminated outright because no basename logic remains.
  — **Reversibility:** costly — if a later reviewer insists on literal compliance, `put()`
  gains a derived-key form and every dependent signature shifts.
- **D-04:** Path handling lives **inside `put()`**, which accepts path | stream | string
  content. Tilde, Windows separators, trailing separators, URLs and empty input are validated
  there and raise typed exceptions.
  — **Reversibility:** costly — extracting it into a separate resolver later changes the
  public surface callers already use.

### `getUrl()` token policy (area B)

- **D-05:** `getUrl()` returns a **`CredentialedUrl` value object** whose only accessor is
  `reveal(): string`. `json_encode()` of it must yield `{}` and `var_dump()` must not print the
  token. The type itself is the safety mechanism.
  — **Reversibility:** one-way — `CredentialedUrl` becomes a published return type; replacing
  it with a plain `string` is a breaking change to a tagged release.
- **D-06:** `getUrl()` **throws `TokenExposureNotAcknowledgedException`** unless the client was
  constructed with `allowTokenExposure: true`. Accidental use is a locked door; deliberate use
  is one explicit constructor flag. This is the mechanism that makes SND-04 provable —
  `GetFileTest::testJsonEncodeOfResultLeaksToken` inverts against an unconstructible leak.
  — **Reversibility:** costly — removing the flag loosens a security guarantee that tests and
  docs will reference.
- **D-07:** No token-free Telegram URL is possible: the Bot API file URL is structurally
  `https://api.telegram.org/file/bot<TOKEN>/<file_path>`, confirmed at
  `vendor/api/irazasyed/telegram-bot-sdk/src/Api.php:636` and
  `vendor/api/irazasyed/telegram-bot-sdk/src/Objects/File.php:11`. This is why the
  value-object-plus-flag approach is the only way to satisfy API-01's *"does not embed the
  token"* branch without dropping the cheap path.

### Durable store (area C)

- **D-08:** Stored record per key is **rich, without a content hash**: `file_id`, `byte_size`,
  `created_at`, `chat_id`. The hash is omitted deliberately — the key already carries content
  identity, and hashing in `put()` costs a full extra file read, defeating streaming uploads.
  — **Reversibility:** costly — adding a column later needs a schema migration in both the
  SQLite and JSON backends.
- **D-09:** The zero-extension JSON-file store writes via **`tempnam()` in the same directory →
  full JSON write → `fflush()` → atomic `rename(2)`**; readers take a shared `flock`.
  `rename(2)` is atomic on POSIX, so a reader never observes a half-written file. O(n) per
  write is acceptable for the cache-file/sitemap workload in `PROJECT.md`.
  — **Reversibility:** reversible — internal to one implementation, behind the interface.
- **D-10:** `file_put_contents(..., LOCK_EX)` is **rejected**: it is not atomic against a crash
  mid-write, and a truncated JSON file takes *every* key with it — B-01 rebuilt.
- **D-11:** Durability is reported by a **`Durability` enum accessor on the client**
  (`Durable` | `CacheBacked` | `Volatile`), not an `isDurable(): bool`. DUR-04 asks for a
  *class*, and a boolean cannot distinguish "SQLite, durable" from "JSON file, durable but O(n)
  writes" from "Redis with persistence off".
  — **Reversibility:** costly — an enum added to the public surface cannot gain or lose cases
  without a breaking change.

### Failure taxonomy (area D)

- **D-12:** Phase 2 ships **exactly three** exception types: `StorageException` (base, extends
  `\RuntimeException`), `NotFoundException`, `InvalidResponseException`. Phase 4 adds
  `TooLarge`, `Auth`, `RateLimit` and `Transport` as siblings under the same base (plan 04-01).
  — **Reversibility:** costly — `StorageException` becomes the type every caller catches;
  re-rooting it breaks published `catch` blocks.
- **D-13:** **No SDK exception type is ever wrapped or re-exposed.** The SDK seam catches
  `\Throwable` and rethrows into a library type. This is what makes Phase 3's SDK swap safe —
  the three names above survive it even though the vendored client does not.
- **D-14:** A missing key surfaces as a **thrown `NotFoundException` from `get()`**;
  `getOrNull()` is the explicit non-throwing form. Rationale: "fail loudly" is the Core Value,
  and an absent key is exceptional in a put-then-get contract.
  — **Reversibility:** one-way — `get()`'s throw behaviour is the most caller-visible signature
  in the library; flipping it breaks every consumer's error handling.

### Orphan recovery (area E)

- **D-15:** An upload **cannot be rolled back** — Telegram provides no removal from channel
  history. SND-05's "rolled back" branch is therefore unimplementable; only "recorded in a
  recovery log" applies.
- **D-16:** The recovery record lives in the **same store under a reserved key prefix**
  (`__orphan__:<key>`), holding `file_id`, `byte_size`, `chat_id`, `failed_at`, `reason`. The
  `MetadataStore` interface owns the prefix and **rejects caller keys that begin with it**,
  which closes the keyspace-forgery hazard. `replayOrphans()` re-attempts the write.
  — **Reversibility:** costly — changing where orphans live invalidates any recovery tooling
  built against the reserved prefix.
- **D-17:** A PSR-3 logger is **rejected** for this purpose: it adds a runtime dependency to a
  currently dependency-free library, and its default (`NullLogger`) silently discards —
  recreating exactly the silent-orphan failure SND-05 forbids.
- **D-18:** On metadata-write failure `put()` **throws `MetadataWriteFailedException` after the
  orphan row is durably written**, and the exception carries the `file_id` so the caller can
  salvage it. Recording-then-throwing keeps both the caller and the store informed; "succeed
  quietly" would be the A-04 defect wearing a hat.
  — **Reversibility:** costly — callers gain a new mandatory catch clause.

### Claude's Discretion

- The internal column/file layout of the SQLite store, index definitions, and whether
  `Durability` is resolved lazily or at construct.
- The exact transport used by `get()`'s byte fetch (Guzzle today, swappable in Phase 3) — the
  seam just has to exist and must not leak SDK types (D-13).
- Whether `replayOrphans()` lives on the client or the store.
- Test-fixture shape for the JSON store's crash simulation.

</decisions>

<canonical_refs>
## Canonical References

**Downstream agents MUST read these before planning or implementing.**

### Phase scope and requirements

- `.planning/ROADMAP.md` § "Phase 2: Core soundness" — goal, the 16 requirements in scope, and
  the seven success criteria that define done.
- `.planning/REQUIREMENTS.md` — verbatim text of SND-01..05, DUR-01..05, API-01..05, API-07.
  Note the SND-01 vs API-02 wording conflict resolved by D-01/D-03.
- `.planning/PROJECT.md` § Core Value, § Constraints, § Key Decisions — the durable-SQLite
  decision, the `get()`-returns-bytes decision, and the "explicit token-exposure
  acknowledgement" wording that D-05/D-06 implement.

### Defect definitions

- `.planning/research/AUDIT-v1.md` § A (A-01..A-04) and § B (B-01, B-02, B-04) — the findings
  this phase closes, with probe output.
- `.planning/codebase/CONCERNS.md` — the 24-finding → `file:line` anchor index. Also §
  "Behavioural quirks to preserve as test fixtures": the `Message`-extends-`Collection` fact,
  and the two path probes (`~`, trailing slash).
- `tests/RED-BASELINE.md` — **the definition of done for this phase.** § "How Phase 2 flips
  these" gives the inverted assertion for each of the seven tests, one sentence each. Also §
  "Correction to the audit: A-04 is worse than recorded" — a missing `document` key does *not*
  throw; it writes an empty-string pointer and reports success.

### Codebase reality

- `.planning/codebase/ARCHITECTURE.md` — v1 call graph, the SDK object model, and § "Store
  lifecycle". Read § "SDK object model" before writing the SDK seam.
- `.planning/codebase/CONVENTIONS.md` — § "Conventions Phase 2+ must establish". Note items 1–4
  (namespace, `strict_types`, PSR-12) are **Phase 4's**, not this phase's; items 5–7 (no
  `echo`, no closing `?>`, `require_once __DIR__`) are this phase's.
- `.planning/codebase/STACK.md` § "Runtime extensions" — `pdo_sqlite` and `ext-memcached` are
  both absent on the reference host.

### Phase 1 hand-off

- `.planning/phases/01-baseline-harness/01-baseline-harness-VERIFICATION.md` § "Notes for Phase
  2" — the mechanical do-not-forget list.
- `tests/Support/README.md` — states in its own words that `LegacyStorageHarness.php` **must be
  deleted by plan 02-04** and is not a starting point.

</canonical_refs>

<code_context>
## Existing Code Insights

### Reusable Assets

- `tests/Fakes/FakeTelegramClient.php` — already returns real `Message`/`File` objects and has
  the `omitDocumentKey` (A-04) and `filePathIsNull` (A-03) seams. The new implementation's tests
  reuse it as-is; do not fork it.
- `tests/Fakes/InMemoryStore.php` — has `restart()`, `flush()`, `failNextSet` and a `connects`
  counter. `failNextSet` is the trigger for the orphan-recovery path (D-18).
- `composer.json` / `phpunit.xml.dist` / `phpstan.neon` — all working today: PHPUnit 10.5,
  PHPStan level 5, PHP 8.1. `phpstan.neon` currently analyses `tests/` only; the new `src/`
  must be added to its `paths` in this phase.
- `phpunit-red.xml.dist` + `composer test:regression` — the existing entry point for the seven
  characterization tests.

### Established Patterns

- Tests use `#[Test]` attributes (PHPUnit 10 style), `final class`, `declare(strict_types=1)`,
  4-space indent, PSR-4 `TelegramStorage\Tests\` under `tests/`. New library code should follow
  the same shape for tests; library source keeps tabs this phase (deferred to 04-02).
- Characterization-then-flip: each regression test asserts v1's *wrong* behaviour and is
  inverted to the correct assertion. The inversion is the diff that proves the fix.
- `phpstan.neon`'s `bootstrapFiles: vendor/api/autoload.php` exists only to reach the vendored
  SDK; Phase 3 removes it (plan 03-01), so **do not add new dependencies on that autoloader**.

### Integration Points

- `composer.json` currently autoloads via `classmap: ["telegramStorage.php"]`. Adding `src/`
  with a PSR-4 map happens here; removing the `classmap` entry happens in Phase 4 (04-03).
- The SDK boundary: `FakeTelegramClient` reproduces `Api::sendDocument()`'s `Message` return and
  `Api::getFile()`'s `File` return. The new SDK seam must sit *outside* those types (D-13).
- `phpunit.xml.dist`'s `failOnWarning="false"` and `failOnDeprecation="false"` are deliberate for
  Phase 1. The 7 deprecations originate in `vendor/api/illuminate/support/Collection.php`;
  flipping them is **plan 03-01's** job, not this phase's.

### Environment facts (probed 2026-10-29 on the reference host)

| Primitive | Available |
|---|---|
| `PHP 8.1.2`, PHPUnit 10.5.66, PHPStan 2.x | yes |
| `PDO` | present, but **`PDO::getAvailableDrivers()` → `[]`** — no driver at all |
| `pdo_sqlite` / `SQLite3` class | **absent** |
| `class Redis` / `class Memcached` / `redis-server` binary | **absent** |
| `flock`, `rename`, `tempnam`, `fflush`, `fsync`, `file_put_contents`, `ext-json` | **yes** |

**Consequence for planning:** the JSON-file store (D-09) is the *only* backend that can execute
on this machine. SQLite is the "works where available" path, not the default that runs here.
The JSON store is therefore the primary test target and its correctness carries the Core Value
on the reference host — not the SQLite implementation.

</code_context>

<specifics>
## Specific Ideas

- The `CredentialedUrl` object's `__debugInfo()` should return `['url' => '[redacted]']` so a
  `var_dump()` in a stack trace cannot print the token (D-05).
- `getOrNull()` returning `null` for a miss, alongside a throwing `get()`, gives PHP callers the
  ergonomic path without making silence the default (D-14).
- Reserved orphan prefix `__orphan__:` must be rejected as a caller key by the interface, so a
  caller cannot forge or corrupt the recovery log (D-16).
- `replayOrphans()` is named as such in the requirements discussion; if the planner prefers a
  different name, it must still be discoverable from the orphan record's shape.

</specifics>

<deferred>
## Deferred Ideas

- **Content-hash-derived keys as a first-class library feature** — rejected for this phase (D-02)
  because it collides with API-02. If v3 wants a convenience API, it belongs in its own phase.
- **Proxying bytes through the library so no URL ever escapes** — considered as B4 and rejected;
  the library would take on HTTP transfer duty and double bandwidth. A streaming proxy is a new
  capability, not a soundness fix.
- **Append-only JSONL store with compaction** — genuinely more robust than whole-file rewrite
  (C-γ option b), rejected for cost/benefit this phase. Revisit if the key count outgrows O(n)
  writes.
- **PSR-3 logger integration** — rejected for orphan records (D-17); may still be a legitimate
  Phase 4/5 observability addition for other failure paths.
- **`putFile()` deriving a sha256 key and returning it** — A-α option 2, rejected in favour of a
  single `put()`. Worth remembering if callers complain about having to hash manually.
- **Chunked upload, TTL/GC for orphaned channel files, channel quota awareness** — already
  tracked as v3 in `REQUIREMENTS.md` § "v3 (tracked, not planned)".

</deferred>

---

*Phase: 02-core-soundness*
*Context gathered: 2026-10-29*
