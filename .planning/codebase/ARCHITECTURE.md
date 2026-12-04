# Architecture — telegramStorage v1

Mapped from source at commit `4d98e85`, 2026-02-14. Every SDK line reference below was
re-read from `vendor/` during mapping, not recalled.

## Entry points

`engine.php` is the only executable file. It is **a demo, not an engine**, and it does not
run as shipped.

`engine.php:6` sets `$localpath = "~/img.png"`. PHP does not expand `~` — probed:
`is_file("~/img.png") === false`. The literal relative path `~/img.png` is passed through,
`prepareFileName()` returns `"img.png"`, and the call proceeds against whatever file the
process CWD happens to contain, or fails inside `sendDocument`.

`engine.php:3` also commits `$apikey = '';` — an empty token is the documented
getting-started state.

## Call graph

Two public methods on the global `TelegramStorage` class (`telegramStorage.php:10`).

### `saveFile($localpath)` — `:32-39`

```
saveFile('/a/b/photo.jpg')
  └─ prepareFileName('/a/b/photo.jpg')      :75-79   explode('/') + last element → "photo.jpg"
  └─ md5("photo.jpg")                        :34     → "72acded3acd45e4c8b6ed680854b8ab1"
  └─ $telegram->sendDocument([               :35
        'chat_id' => '@my_activity',
        'document' => '/a/b/photo.jpg'])
  └─ $tData['document']['file_id']           :36     see "SDK object model" below
  └─ memcachedSet($key, $file_id)            :37
       └─ createMemcached_server()           :69-73  NEW Memcached + addServer('127.0.0.1',11211)
       └─ echo 'set key: ' . $key            :50     ← writes to the consumer's stdout
```

### `getFile($localpath)` — `:20-30`

```
getFile('/a/b/photo.jpg')
  └─ prepareFileName(...)                    :21     → "photo.jpg"
  └─ getFileId("photo.jpg")                  :41-46
       └─ md5(...)                           :42
       └─ echo 'get key: ' . $key            :43     ← writes to the consumer's stdout
       └─ memcachedGet($key)                 :59-67
            └─ createMemcached_server()       :69-73  another NEW Memcached
  └─ $telegram->getFile(['chat_id','file_id'])  :24
  └─ 'https://api.telegram.org/file/bot' . $this->token . '/' . $answer['file_path']  :25
```

The return value is a **URL containing the bot token**, not file content — despite the
docblock at `:5-8` promising `Output: file_content`. (Audit A-02.)

## Private-method inventory

| Method | Lines | Notes |
|---|---|---|
| `getFileId($file_name)` | `:41-46` | Reads the cache; contains `echo` at `:43` |
| `memcachedSet($key,$val)` | `:48-57` | Calls `createMemcached_server()`; no TTL argument |
| `memcachedGet($key)` | `:59-67` | Calls `createMemcached_server()` again |
| `createMemcached_server()` | `:69-73` | Constructs a **new** `Memcached` on every invocation; hardcodes `127.0.0.1:11211` |
| `prepareFileName($localpath)` | `:75-79` | `explode('/')`, takes `sizeof($match)-1`; no Windows, trailing-slash, or URL handling |

## SDK object model — why the current code does not crash

This section is the part Phase 2 depends on. It documents an **accident of an inheritance
chain**, not a designed API.

### `sendDocument` returns a `Message`, not an array

`Api::sendDocument()` (`vendor/api/irazasyed/telegram-bot-sdk/src/Api.php:423`) delegates to
`uploadFile('sendDocument', $params)`, which ends at `Api.php:993` with:

```php
return new Message($response->getDecodedBody());
```

So `$tData` at `telegramStorage.php:35` is a `Telegram\Bot\Objects\Message`.

### `Message` → `BaseObject` → Laravel `Collection`

`Message extends BaseObject` and, at `vendor/api/irazasyed/telegram-bot-sdk/src/Objects/BaseObject.php:10`:

```php
abstract class BaseObject extends Collection
```

Its constructor (`BaseObject.php:22-27`) calls `getRawResult($data)`, defined at
`BaseObject.php:95-98`:

```php
public function getRawResult($data)
{
    return array_get($data, 'result', $data);
}
```

That **strips the `{"ok":true,"result":…}` envelope**, so the object's items are the message
fields directly: `message_id`, `date`, `chat`, `document`, …

### Consequence: `$tData['document']['file_id']` works by accident

`$tData['document']` dispatches to `Collection::offsetGet`
(`vendor/api/illuminate/support/Collection.php:1561`):

```php
public function offsetGet($key)
{
    return $this->items[$key];
}
```

It returns the **raw PHP array** stored at `document` — only the top level was ever converted
to a `Message`. `['file_id']` then applies to that plain array.

**This is why audit A-04's code path does not crash today.** It is not an API guarantee:
there is no accessor, no type declaration, and no test. `->getDocument()->getFileId()` is the
documented route (`BaseObject::__call` at `:118-138` maps `getDocument` via `snake_case()`),
and it also works — which means a future refactor may switch between the two paths silently.

### `getFile` has the same shape

`Api::getFile()` (`Api.php:647-652`) returns `new File($response->getDecodedBody())`, also
`BaseObject`-derived. So `$answer['file_path']` at `telegramStorage.php:25` is likewise
`Collection::offsetGet` on a `File` object.

### The Laravel-helper coupling

`BaseObject::getRawResult` (`:97`) calls the **global** `array_get()`, and
`BaseObject::__call` (`:123`) calls the **global** `snake_case()`. Both are Laravel helpers
provided by `vendor/api/illuminate/support/helpers.php`, loaded only because Composer's
generated `autoload_files.php:13` includes it.

`getStatus()` at `BaseObject.php:107` uses `array_get()` too.

Both helpers were **removed in Laravel 6**, and the vendored `illuminate/support` is
**v5.4.36**. This is the concrete reason the vendored stack cannot be swapped piecemeal in
Phase 3: the Telegram SDK is not usable without a Laravel-5-era global helper set.

## Store lifecycle

Per `saveFile()` call: one new `Memcached` client, one `addServer`, one `set`.
Per `getFile()` call: one new `Memcached` client, one `addServer`, one `get`.

There is **no connection reuse** (audit DUR-03), **no TTL** argument, and **no key prefix or
namespace**. Every value shares the global Memcached keyspace with every other application on
that server.

Durability: Memcached is volatile by design. The mapping filename → `file_id` is the *only*
record of where a file lives, so a restart or eviction orphans the file permanently
(audit B-01).

## Configuration surface

Everything is hardcoded:

| Setting | Location | Value |
|---|---|---|
| `chat_id` | `telegramStorage.php:12` | `'@my_activity'` — a public channel, not overridable |
| Memcached host/port | `:71` | `127.0.0.1:11211` |
| Memcached TTL | — | not set |
| Size limit | — | nowhere; neither enforced nor documented in code |
| Token | `:15-18` | constructor argument, unvalidated |

The constructor signature is `__construct($token = null)` — `$chat_id` has no setter and no
constructor parameter, so a consumer **cannot** redirect storage away from `@my_activity`
without editing the file (audit C-03).
