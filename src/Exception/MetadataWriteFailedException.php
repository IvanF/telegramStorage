<?php

declare(strict_types=1);

namespace TelegramStorage\Exception;

/**
 * The upload succeeded but the pointer could not be written.
 *
 * D-18: the orphan row is durably recorded first, then this is thrown, so both the caller and
 * the store are informed. "Succeed quietly" would be the A-04 defect wearing a hat.
 *
 * getFileId() is the salvage path: the caller learns which uploaded file is now unindexed and
 * can act on it. It is nullable because an unreadable response may never have yielded an id.
 */
final class MetadataWriteFailedException extends StorageException
{
    public function __construct(
        string $message,
        private readonly ?string $fileId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** The uploaded file id, when the response yielded one, so a caller can salvage it. */
    public function getFileId(): ?string
    {
        return $this->fileId;
    }
}
