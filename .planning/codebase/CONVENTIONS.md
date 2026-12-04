# Conventions — telegramStorage v1

This file exists so Phases 2 and 4 know what "match the existing style" means. The honest
answer is: **there is no style**. What follows is the inventory of what is actually there,
plus the standards Phase 4 will impose.

## What is actually there

### Indentation

**Tabs.** `telegramStorage.php:11` onward, and `engine.php:2-12`.

This directly conflicts with PSR-12 (4 spaces), which plan 04-02 enforces. That is a
deliberate, planned break — do not "fix" indentation opportunistically in Phase 2; the
reformat is scoped to 04-02 so the diff stays attributable.

### Encoding and language

UTF-8 with Cyrillic source comments: `telegramStorage.php:2`
(`//Подключаем библиотеку`), `:17` (`//Устанавливаем токен, полученный у BotFather`),
`engine.php:2` (`//клиентское приложение`), `:4` (`//Подключаем библиотеку`).

Phase 2+ writes English comments. Public-API docblocks stay English; this is a one-way
transition, not a merge of both languages.

### Naming

Inconsistent, and not consistently inconsistent:

| Item | Location | Style |
|---|---|---|
| `Class` with capital C | `telegramStorage.php:10` | non-PSR-12 keyword casing |
| `memcachedSet` / `memcachedGet` | `:48`, `:59` | camelCase |
| `createMemcached_server` | `:69` | snake suffix on a camel start |
| `getFileId` / `prepareFileName` | `:41`, `:75` | camelCase, private |

Backend name is baked into method names (`memcached*`), so the class cannot be retargeted at
Redis or SQLite without renaming private methods — despite `readme.md:5` promising exactly
that.

Also misleading: `prepareFileName()` takes a *path* and returns a *basename* (inverted name),
`getFileId()` is private yet contains side-effect output, and `getFile($localpath)` takes a
virtual key rather than a path (parameter name is wrong).

### Declarations

- No `declare(strict_types=1)` in either file.
- No return type declarations, no parameter type hints, no typed properties.
- Properties at `:11-13` are `private $telegram = null;` / `private $chat_id = '@my_activity';`
  / `private $token = null;` — untyped, with redundant `= null`.

### Closing tags

`?>` present at `telegramStorage.php:82` and `engine.php:13`, each followed by a newline.
In a pure-PHP file this emits trailing bytes into the output buffer. Combined with the `echo`
statements at `:43` and `:50`, any `include` of this library can corrupt a consumer's output.

### Includes

`telegramStorage.php:2` and `engine.php:4` use `include('vendor/api/autoload.php')`:

- **CWD-relative, not `__DIR__`-relative** — works only when the process CWD is the package
  root.
- **`include`, not `require_once`** — a second include re-declares the global
  `TelegramStorage` class and fatals.

### Size and structure

Three hand-written files, 95 LOC total (`telegramStorage.php` 82, `engine.php` 13,
`readme.md` 5). One class, one demo script, no separate abstraction layers.

## Tooling: none present

Verified absent by search across the repository (excluding `vendor/`):

| Tool / file | Status |
|---|---|
| `.php-cs-fixer.php` / `.php-cs-fixer.dist.php` | absent |
| `phpcs.xml` / `phpcs.xml.dist` | absent |
| `phpstan.neon` / `phpstan.neon.dist` | absent |
| `.editorconfig` | absent |
| `phpunit.xml` / `phpunit.xml.dist` | absent |
| `tests/` directory | absent |
| `.github/workflows/` | absent |
| `.travis.yml` | absent |
| root `.gitignore` | absent |

`phpcs`, `phpstan`, `phpunit` are not installed on the host either.

A repository with no formatter, no static analysis, and no test runner has no enforceable
convention — only habit. That is why every rule below has to be introduced rather than
discovered.

## Version control hygiene

The only `.gitignore` is `.mimocode/.gitignore`, and its contents are:

```
node_modules
package.json
package-lock.json
bun.lock
.gitignore
.cron-lock
scheduled_tasks.json
```

It ignores **Node** artifacts in a **PHP** repository, and it even lists `.gitignore` itself.
There is no root `.gitignore`. This is why `vendor/` (314 files, 2.2 MB) is tracked.

## Conventions Phase 2+ must establish

Four decisions, all locked in by Phase 4 (plans 04-02, 04-03):

1. **Namespace + PSR-4.** Replace the global `TelegramStorage` class with a namespaced
   PSR-4 class. `composer.json` maps one namespace root to `src/`. The global class is
   removed, not aliased (`PKG-03`).
2. **`declare(strict_types=1)`** in every source file, with typed properties, parameter
   types, and return types (`PKG-05`).
3. **PSR-12 via exactly one pinned formatter**, configured in the repo, run by CI as a
   check (not an auto-fix). One formatter — not a formatter plus a linter plus a style guide
   that disagree (`PKG-06`).
4. **English docblocks on public API only.** Private methods get a docblock only when the
   *why* is non-obvious. No comment restating the signature.

Additionally, from Phase 2 itself:

5. No `echo`/`print`/`var_dump` outside tests and the demo (`API-07`).
6. No closing `?>` in pure-PHP files (`PKG-06`).
7. Autoloading via `require_once __DIR__ . '/../vendor/autoload.php'` — never a CWD-relative
   `include` (`API-06`).
