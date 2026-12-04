<?php

declare(strict_types=1);

namespace TelegramStorage;

use TelegramStorage\Exception\FileTooLargeException;
use TelegramStorage\Exception\StorageException;

/**
 * The effective per-file upload limit: read from the environment, validated once,
 * and enforced before any upload reaches the Telegram gateway.
 *
 * SIZ-01: the limit comes from `TELEGRAM_STORAGE_SIZE_LIMIT`, defaulting to the
 * current Bot API `sendDocument` limit (50 MiB). A bad limit fails loudly at
 * construct, never after an upload.
 */
final class SizeLimit
{
    public const DEFAULT_LIMIT = 50 * 1024 * 1024;

    private readonly int $bytes;

    private function __construct(int $bytes)
    {
        $this->bytes = $bytes;
    }

    /**
     * Reads `TELEGRAM_STORAGE_SIZE_LIMIT`, defaulting to {@see DEFAULT_LIMIT}.
     *
     * @throws StorageException when the env value is present but not a positive integer
     */
    public static function fromEnv(): self
    {
        $raw = getenv('TELEGRAM_STORAGE_SIZE_LIMIT');

        if ($raw === false || $raw === '') {
            return new self(self::DEFAULT_LIMIT);
        }

        $bytes = (int) trim($raw);

        if ($bytes <= 0) {
            throw new StorageException(sprintf(
                'TELEGRAM_STORAGE_SIZE_LIMIT must be a positive integer, got "%s"',
                $raw,
            ));
        }

        return new self($bytes);
    }

    public static function fromBytes(int $bytes): self
    {
        return new self($bytes);
    }

    public function bytes(): int
    {
        return $this->bytes;
    }

    /**
     * @throws FileTooLargeException when $size exceeds the limit
     */
    public function assertFits(string $file, int $size): void
    {
        if ($size > $this->bytes) {
            throw new FileTooLargeException($file, $size, $this->bytes);
        }
    }
}
