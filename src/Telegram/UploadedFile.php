<?php

declare(strict_types=1);

namespace TelegramStorage\Telegram;

/**
 * What the gateway reports after a successful upload. No SDK types (D-13).
 */
final class UploadedFile
{
    public function __construct(
        public readonly string $fileId,
        public readonly int $byteSize,
    ) {
    }
}
