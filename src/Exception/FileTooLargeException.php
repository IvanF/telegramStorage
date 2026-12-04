<?php

declare(strict_types=1);

namespace TelegramStorage\Exception;

/**
 * A caller-supplied body exceeds the configured per-file size limit.
 *
 * SIZ-02: the message names the file, its size in bytes, and the limit — never
 * the bot token. This is the one concrete exception subclass Phase 4 adds;
 * auth/rate-limit/transport remain `StorageException` (D-02), and
 * `StorageException` itself is not re-rooted (D-01).
 */
final class FileTooLargeException extends StorageException
{
    public function __construct(
        private readonly string $sourceFile,
        private readonly int $size,
        private readonly int $limit,
    ) {
        parent::__construct(
            sprintf('file "%s" is %d bytes, over the %d-byte limit', $sourceFile, $size, $limit),
        );
    }

    public function file(): string
    {
        return $this->sourceFile;
    }

    public function size(): int
    {
        return $this->size;
    }

    public function limit(): int
    {
        return $this->limit;
    }
}
