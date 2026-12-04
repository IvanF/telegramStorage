# Summary: 01-01 — Codebase map

**Status**: Complete
**Date**: 2026-02-14
**Files created**: `.planning/codebase/{ARCHITECTURE,STACK,CONVENTIONS,CONCERNS}.md`
**Source files modified**: none

## What was produced

Four documents mapping v1 well enough to plan Phase 2 without re-opening `vendor/`.

- **ARCHITECTURE.md** — entry points, both public call chains with line anchors, private
  method inventory, the SDK object model, store lifecycle, configuration surface.
- **STACK.md** — 9-package inventory parsed from `installed.json`, packaging state,
  PHP floor, runtime extensions, Phase 3 obligations.
- **CONVENTIONS.md** — what is actually there (tabs, Cyrillic comments, no types, closing
  tags), the verified absence of every tool, and the 7 conventions Phase 2+ must establish.
- **CONCERNS.md** — 24/24 audit findings indexed with anchor + proving test + closing phase.

## Verification performed

| Check | Result |
|---|---|
| Four files exist | 4/4 |
| `Api.php:993` cited in ARCHITECTURE.md | 1 occurrence |
| `BaseObject extends Collection` cited | 1 occurrence |
| All 24 audit IDs present in CONCERNS.md | 24/24 |
| All 7 test method names present verbatim | 7/7 |
| md5 fixture `d41d8cd9…` present | yes |
| md5 fixture `d10c88f8…` present | yes |
| `git status --short` | only `?? .planning/` — no source touched |

## Corrections made during mapping

Two line numbers were wrong in the phase plan and were corrected against source:

| Claim | Plan said | Actual |
|---|---|---|
| `BaseObject extends Collection` | `BaseObject.php:11` | **`BaseObject.php:10`** |
| `getRawResult()` definition | `BaseObject.php:96` | **`BaseObject.php:95`** |
| `__call()` definition | `BaseObject.php:120` | **`BaseObject.php:118`** |
| `snake_case()` call | `:120` region | **`BaseObject.php:123`** |

Also corrected: `illuminate/support` declares **only** `ext-mbstring`, not `ext-xml` as
assumed. `ext-json` and `ext-xml` are used at runtime but **undeclared by the manifest** —
now recorded as their own finding in STACK.md.

## Key findings the map makes explicit

1. **`$tData['document']['file_id']` works by accident.** `sendDocument` returns a
   `Message`, which extends `Collection`; `offsetGet` returns the raw array at `document`.
   Only the top level is a `Message`. Documented as an accident, not an API guarantee.
2. **The Laravel-helper coupling is the real Phase 3 constraint.** `getRawResult()` calls
   global `array_get()` and `__call()` calls global `snake_case()`, both from
   `illuminate/support/helpers.php` loaded by Composer's `autoload_files.php:13`. Both were
   removed in Laravel 6. The vendored stack cannot be swapped piecemeal.
3. **Configuration is fully hardcoded** — channel, memcached host, and TTL have no
   override path. The constructor takes only `$token`.
4. **Three probe-backed fixtures** pinned for plan 01-03: empty-basename → `md5("")`,
   `~/img.png` ≡ `img.png` → same key, and `is_file("~/img.png") === false`.

## Handoff to plan 01-02

- `STACK.md` confirms `ext-memcached` **absent** → the harness must fake the store entirely.
- `ARCHITECTURE.md` pins the exact SDK return types the fakes must mimic.
- No blocker. Plan 01-02 can proceed.
