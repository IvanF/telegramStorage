<?php

declare(strict_types=1);

namespace TelegramStorage\Telegram;

/**
 * What the gateway reports when asked where an uploaded file lives now. No SDK types (D-13).
 */
final class LocatedFile
{
    public function __construct(
        public readonly string $fileId,
        public readonly string $filePath,
        public readonly int $byteSize,
    ) {
    }
}
