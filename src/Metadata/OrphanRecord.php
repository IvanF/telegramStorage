<?php

declare(strict_types=1);

namespace TelegramStorage\Metadata;

use TelegramStorage\Exception\InvalidResponseException;

/**
 * The recovery record for an upload whose pointer could not be written.
 *
 * D-15: an upload cannot be rolled back — Telegram offers no removal from channel history —
 * so the only honest response to a lost pointer is to record the file_id where it can be
 * found again. D-16 keeps that record in the same store under a reserved key prefix.
 *
 * toRecord() reconstructs the exact write that was lost, so replayOrphans() can retry it
 * without guessing.
 */
final class OrphanRecord
{
    public function __construct(
        public readonly string $fileId,
        public readonly int $byteSize,
        public readonly string $chatId,
        public readonly int $failedAt,
        public readonly string $reason,
    ) {
    }

    public static function fromRecord(Record $record, string $reason, int $failedAt): self
    {
        return new self($record->fileId, $record->byteSize, $record->chatId, $failedAt, $reason);
    }

    /**
     * The record a replay should have written.
     *
     * created_at is not known for a lost pointer, so the failure time stands in: it is the
     * only timestamp the library actually observed.
     */
    public function toRecord(): Record
    {
        return new Record($this->fileId, $this->byteSize, $this->failedAt, $this->chatId);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws InvalidResponseException when a field is absent or of the wrong type
     */
    public static function fromArray(array $data): self
    {
        foreach (['file_id', 'byte_size', 'chat_id', 'failed_at', 'reason'] as $field) {
            if (!array_key_exists($field, $data)) {
                throw new InvalidResponseException(sprintf('orphan record is missing the "%s" field', $field));
            }
        }

        if (!is_string($data['file_id'])) {
            throw new InvalidResponseException('orphan record field "file_id" is not a string');
        }

        if (!is_int($data['byte_size'])) {
            throw new InvalidResponseException('orphan record field "byte_size" is not an integer');
        }

        if (!is_string($data['chat_id'])) {
            throw new InvalidResponseException('orphan record field "chat_id" is not a string');
        }

        if (!is_int($data['failed_at'])) {
            throw new InvalidResponseException('orphan record field "failed_at" is not an integer');
        }

        if (!is_string($data['reason'])) {
            throw new InvalidResponseException('orphan record field "reason" is not a string');
        }

        return new self(
            $data['file_id'],
            $data['byte_size'],
            $data['chat_id'],
            $data['failed_at'],
            $data['reason'],
        );
    }

    /**
     * @return array{file_id: string, byte_size: int, chat_id: string, failed_at: int, reason: string}
     */
    public function toArray(): array
    {
        return [
            'file_id' => $this->fileId,
            'byte_size' => $this->byteSize,
            'chat_id' => $this->chatId,
            'failed_at' => $this->failedAt,
            'reason' => $this->reason,
        ];
    }
}
