# Summary: 01-03 — Characterization tests and red baseline

**Status**: Complete
**Date**: 2026-02-14
**Files created**: `tests/Regression/` (7 classes), `phpunit-red.xml.dist`,
`tests/RED-BASELINE.md`, `phpstan.neon` (paths updated)
**Source files modified**: none — verified `git diff --name-only` is empty

## Result

```
vendor/bin/phpunit -c phpunit-red.xml.dist
Tests: 14, Assertions: 32, Warnings: 2, Deprecations: 7.   exit 0
```

7 test classes, 14 tests. All green — by design (characterization convention, see below).

## Verification performed

| Check | Result |
|---|---|
| `composer lint` | exit 0 |
| `composer stan` (level 5) | `[OK] No errors` |
| `composer test` | 14 tests, exit 0 |
| `composer test:regression` | 14 tests, exit 0 |
| `composer check` (lint+stan+test) | exit 0 |
| 7 test classes present | 7/7 |
| All 7 named methods match `CONCERNS.md` | 7/7 |
| `git diff --stat -- telegramStorage.php engine.php` | empty |
| `git diff --name-only` (any tracked file) | empty |

## The convention chosen, and why

**Characterization tests, not a red suite.** Each test asserts v1's *actual, wrong*
behaviour and names the defect in the method name. When Phase 2 fixes a defect, the test must
be flipped to the correct assertion — a one-line diff that cannot be faked.

Rejected alternative: a genuinely failing suite. It blocks CI indefinitely and trains the
team to ignore red. Rationale recorded at the top of `tests/RED-BASELINE.md` and in the
plan, as the plan required.

## Correction to the audit: A-04 is worse than recorded

The audit predicted a PHP 8 `Error` on a missing `document` key. **It does not throw.**
Measured:

```
returned:        ''                                    ← saveFile() reports success
store contents:  {"32d3ca5e23f4ccf1e4c8660c40e75f33":""}
subsequent get:  false
```

`Collection::offsetGet` raises an *undefined array key* **warning** → evaluates to `null` →
cast to `""` → written as the pointer. So the upload succeeds, the pointer is dead, the file
is permanently unretrievable, and **nothing throws**. Strictly worse than a crash: silent
data loss with a success return value.

`ResponseValidationTest` asserts the measured behaviour, not the predicted one.
`tests/RED-BASELINE.md` records the correction; `AUDIT-v1.md` should be read alongside it.

## Deviations from the plan, and why

1. **`failOnWarning` changed `true` → `false`** in both configs. A-04's assertion *requires*
   the undefined-key warning to occur; with `failOnWarning="true"` the suite would report the
   defect as a configuration problem. Recorded in `RED-BASELINE.md` under the A-04 section.
2. **`phpstan.neon` paths gained `tests/Regression`** — the plan's `stan` script mentioned
   the directory but the config's `paths` did not include it, so the tests were unanalysed.
3. **`DeletedFileTest` uses `assertStringEndsWith('/botTOKEN/')`** rather than a substring
   check on the token alone — the point is that the URL has *no path component at all*.
4. **`KeyIdentityTest` has a second test** (`testPathAndBasenameProduceSameKey`) beyond the
   single method named in `CONCERNS.md`, because A-01 has two distinct collision surfaces
   (basename and path-vs-bare-name).

## Expected noise, accounted for

- **2 warnings** — both from `ResponseValidationTest`, i.e. the A-04 defect itself.
- **7 deprecations** — all from `vendor/api/illuminate/support/Collection.php` (lines 1477,
  1508, 1529, 1550, 1561, 1573, 1588): `ArrayAccess` offset signatures predating PHP 8. This
  is Illuminate 5.4.36 on PHP 8.1, and it is Phase 3's `PKG-02` to fix. **Plan 03-01 flips
  `failOnDeprecation` to `true`** once the dependency swap lands.

No deprecation originates from project code.

## Handoff to Phase 2

Phase 2's definition of done is now mechanical: **flip these 7 assertions and watch the
diff.** The per-test inversion is written out in `tests/RED-BASELINE.md` § "How Phase 2
flips these", one sentence each.

Plan 02-04 must also **delete `tests/Support/LegacyStorageHarness.php`** — its own README
says so, and a harness that mirrors v1 line for line is exactly what gets mistaken for the
new implementation.
