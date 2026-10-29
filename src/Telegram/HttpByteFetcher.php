<?php

declare(strict_types=1);

namespace TelegramStorage\Telegram;

use RuntimeException;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;

/**
 * The only class that composes the credentialed fetch URI.
 *
 * The second and last composition site is TelegramStorage::getUrl()'s returned value; no other
 * site exists and none may be added (success criterion 7).
 *
 * The transport leak is closed at the warning, not by hoping. file_get_contents() on a
 * credentialed URI emits a warning whose text contains the full URI — token included — so the
 * call runs under a local error handler that throws a hand-written message and discards the
 * warning text entirely. error_get_last() is NOT used as a fallback: it is NULL once a handler
 * has swallowed the warning, so a "fallback" built on it would be a silent no-op that looks
 * like a scrub.
 */
final class HttpByteFetcher implements ByteFetcher
{
    public function __construct(private readonly string $token)
    {
    }

    public function fetch(string $filePath): string
    {
        // Injection tail (T-02-12): a traversal-shaped path never reaches the URI builder.
        if (str_contains($filePath, '..')) {
            throw new StorageException('the file path is not a valid provider-relative path');
        }

        if ($filePath === '') {
            throw new NotFoundException('the provider path is empty, so there is nothing to fetch');
        }

        $uri = 'https://api.telegram.org/file/bot' . $this->token . '/' . $filePath;

        // The handler signature discards $str deliberately: that string is where the token
        // lives on a transport failure.
        set_error_handler(static function (int $no, string $str): bool {
            throw new RuntimeException('byte fetch failed');
        });

        try {
            $bytes = file_get_contents($uri);
        } catch (RuntimeException $e) {
            throw new StorageException('the download failed', 0, $e);
        } catch (\Throwable $e) {
            // Anything else escaping the transport must not reach a caller with a message that
            // could carry the URI. The literal message is the scrub, same as above.
            throw new StorageException('the download failed', 0, $e);
        } finally {
            restore_error_handler();
        }

        if ($bytes === false || $bytes === '') {
            throw new NotFoundException('the provider returned no bytes for this file');
        }

        return $bytes;
    }
}
