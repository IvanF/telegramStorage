<?php

declare(strict_types=1);

namespace TelegramStorage\Telegram;

use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;

/**
 * The download seam.
 *
 * It takes the provider-relative file PATH, not a URL, so the credentialed URI is composed
 * in exactly one class (HttpByteFetcher) and an injected URI cannot reach the transport
 * (T-02-12).
 */
interface ByteFetcher
{
    /**
     * @throws NotFoundException when the provider reports the file is gone
     * @throws StorageException  on any transport failure; the message never carries the token
     */
    public function fetch(string $filePath): string;
}
