# telegramStorage

A PHP library that uses a Telegram channel as a blob store. Files are uploaded to a
bot-owned channel via the Telegram Bot API `sendDocument` method, and a local metadata
store maps a caller-chosen key to the resulting `file_id` so the file can be fetched back
later. Targets cache files, site images, and sitemaps — content that is large, numerous,
and cheaper to keep on Telegram than on local disk.

## Requirements

- PHP 8.1+
- Composer
- A Telegram bot that is an **administrator** of the target channel (needed to read back
  `getFile` results)

## Enforced size limit

The effective per-file upload limit is read from the `TELEGRAM_STORAGE_SIZE_LIMIT`
environment variable and defaults to **50 MiB** (the current Bot API `sendDocument` limit).
Files over the limit are rejected **locally, before any upload reaches Telegram**, with a
typed `FileTooLargeException` naming the file, its size, and the limit. The limit can be
overridden without code changes:

```
TELEGRAM_STORAGE_SIZE_LIMIT=10485760 php engine.php   # 10 MiB limit
```

Chunked upload for files above the limit is not supported in v2 — such files are refused,
not chunked. Chunking is planned for v3.

## Quickstart (clean checkout)

```bash
# 1. Clone the repository
git clone <repository-url>
cd telegram-storage

# 2. Install dependencies
composer install --no-interaction --prefer-dist

# 3. Configure the bot token and target channel
export TELEGRAM_STORAGE_TOKEN="<BOT_TOKEN>"
export TELEGRAM_STORAGE_CHANNEL="@my_channel"

# 4. Run the demo
php engine.php
```

No `~` paths, no committed token, no network secrets — the token and channel come
exclusively from environment variables, and the metadata store lives under the system temp
directory.

## Migration from v1

| Area | v1 behavior | v2 behavior |
|------|-------------|-------------|
| **Packaging** | 3 hand-written files + 314 committed `vendor/` files; no `composer.json` | Real Composer package (`ivanf/telegram-storage`), PSR-4 autoload, `vendor/` untracked |
| **API surface** | Global `TelegramStorage` class | Namespaced `TelegramStorage\TelegramStorage`; global class removed, not aliased |
| **`get()` returns** | Token-bearing URL (`.../bot<TOKEN>/...`) | File bytes; `getUrl()` is opt-in with explicit token-exposure acknowledgement |
| **Size limit** | None enforced; silent `Request Entity Too Large` from Telegram | 50 MiB default, enforced before upload, `TELEGRAM_STORAGE_SIZE_LIMIT` override |
| **Metadata store** | Memcached only, volatile, connection-per-call | JSON file (zero-extension fallback) or SQLite (durable default); one connection per client |
| **Token validation** | None; empty token committed to the repo | Constructor rejects empty/malformed token before any I/O |
| **Debug output** | `echo` on every call from inside the library (corrupts consumer output) | None outside tests and the demo |
| **Errors** | Raw SDK exceptions propagate unchanged | Typed library exception hierarchy (`StorageException` + subclasses) |

Chunked upload for files above the limit is deferred to v3 — v2 enforces and documents
the limit instead.
