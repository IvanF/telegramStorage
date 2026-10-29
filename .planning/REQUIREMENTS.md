# Requirements: telegramStorage v2

**Defined:** 2026-02-14
**Core Value:** A file saved under a key must always come back as that exact file, or fail loudly.
**Source of findings:** `.planning/research/AUDIT-v1.md` (IDs A-01 … E-08)

Each requirement cites the audit finding it closes. A requirement with no citation is
net-new scope and must justify itself in the roadmap phase.

## v2 Requirements

### Soundness (Core Value — blocks release)

- [x] **SND-01**: A save under key K, followed by a save of *different content* under
      key K, makes a subsequent get of K return the second content — never the first.
      Locks in a content hash in the key. *(closes A-01)*
- [x] **SND-02**: A get of a key whose Telegram file has been deleted returns a typed
      `NotFound` result, not a URL pointing at the API root. *(closes A-03)*
- [x] **SND-03**: A save whose `sendDocument` response lacks `document.file_id` raises a
      typed exception and performs no metadata write. *(closes A-04)*
- [x] **SND-04**: No code path returns a value containing the bot token. *(closes A-02, C-01)*
- [x] **SND-05**: A failed metadata write after a successful upload is either rolled back
      or recorded in a recovery log; it is never a silent orphan. *(closes B-01, B-02)*

### Durability

- [x] **DUR-01**: The key → `file_id` mapping survives a process restart and a store
      restart without loss. Default backend must be durable. *(closes B-01)*
- [x] **DUR-02**: Store access is behind a `MetadataStore` interface with at least two
      implementations: a durable default and a cache-backed one. *(closes B-01, E-07)*
- [x] **DUR-03**: One store connection per client instance, not per call. *(closes B-01)*
- [x] **DUR-04**: The store reports its durability class so callers can warn. *(new)*
- [x] **DUR-05**: A zero-extension fallback store exists and is exercised in CI, so the
      library is usable where `pdo_sqlite` is absent (verified absent on the reference
      machine). Backend selection fails loudly at construct, never after an upload.
      *(closes B-02 properly — the extension dependency just moves, it does not vanish)*

### API and contract

- [x] **API-01**: `get()` returns file bytes (per the promise in v1's own docblock). A
      separate `getUrl()`/`stream()` exists for callers that want to avoid the second hop,
      and it returns a URL that does not embed the token — or documents that it does and
      marks it as such in the type. *(closes A-02)*
- [x] **API-02**: `put()` accepts a path or a stream, and the key is passed explicitly —
      not derived from a basename behind the caller's back. *(closes A-01, C-02)*
- [ ] **API-03**: Path handling uses `basename()`/`SplFileInfo`; `~`, Windows separators,
      trailing separators, URLs, and empty input are handled or rejected explicitly.
      *(closes C-02)*
- [x] **API-04**: `channel` is a required constructor argument with no default.
      *(closes C-03)*
- [x] **API-05**: Constructor rejects an empty/malformed token with a typed exception
      before any network call. *(closes C-01)*
- [ ] **API-06**: An autoloader is loaded via `require_once __DIR__`; the library is safe
      to include twice and from any CWD. *(closes C-04)*
- [ ] **API-07**: No `echo`/`print`/`var_dump` anywhere outside tests and the demo.
      *(closes B-04)*
- [ ] **API-08**: All failures surface as one library exception hierarchy that
      distinguishes auth, not-found, too-large, rate-limit, and transport failures.
      *(closes B-05)*

### Size handling

- [ ] **SIZ-01**: The effective per-file limit is read from config, defaulting to the
      current Bot API limit, and is enforced **before** upload. *(closes B-03)*
- [ ] **SIZ-02**: A file over the limit raises `FileTooLarge` naming the file, its size,
      and the limit. *(closes B-03)*

### Packaging

- [ ] **PKG-01**: `vendor/` is untracked; `composer.json` + `composer.lock` define the
      tree; `.gitignore` excludes `vendor/`. *(closes D-01, D-03, E-03)*
- [ ] **PKG-02**: No dependency is EOL or has a known unpatched advisory. *(closes D-02)*
- [ ] **PKG-03**: PSR-4 autoloading under a namespace; `TelegramStorage` global class is
      removed. *(closes D-03, E-07)*
- [ ] **PKG-04**: `LICENSE` file present and declared in `composer.json`. *(closes E-04)*
- [ ] **PKG-05**: PHP 8.1+ floor, `declare(strict_types=1)`, typed properties and returns.
      *(closes E-06)*
- [ ] **PKG-06**: PSR-12 clean under a pinned formatter; no closing `?>`.
      *(closes E-05, E-06)*

### Verification

- [x] **TST-01**: Unit tests cover every SND-* requirement, with the Telegram API and the
      store both faked. *(closes E-01)*
- [ ] **TST-02**: A test proves the store survives a simulated restart. *(closes B-01)*
- [ ] **TST-03**: CI runs lint + static analysis + tests on the PHP floor and the current
      stable. *(closes E-02)*
- [ ] **TST-04**: A coverage floor is enforced and reported. *(new)*

### Documentation

- [ ] **DOC-01**: README states what the library does, the exact Telegram limits it
      enforces, the bot-as-channel-admin requirement, and a working quickstart.
      *(closes E-08)*
- [ ] **DOC-02**: The demo script runs from a clean checkout and uses no `~` paths.
      *(closes C-02, E-08)*
- [ ] **DOC-03**: A migration section documents the v1 → v2 break. *(new)*

## Out of Scope (v2)

| Feature | Reason |
|---|---|
| Chunked upload for >limit files | Real feature with real complexity (split, index, atomic join). v2 *enforces and documents* the limit instead; chunking is v3. |
| MongoDB backend | Never implemented; the README promise is removed, not honoured. |
| Encryption before upload | Breaks `file_id` dedupe; separate product decision. |
| Multi-channel sharding | Bot API exposes no quota; balancing would be guesswork. |
| Web service / HTTP endpoint | Library, not a service. |
| Backward-compatible shim for `TelegramStorage` | No dependents; a shim would preserve a wrong contract. |

## v3 (tracked, not planned)

- Chunked upload for arbitrarily large files
- TTL / garbage collection for orphaned channel files
- Channel quota awareness
