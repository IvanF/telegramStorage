<?php

declare(strict_types=1);

namespace TelegramStorage\Metadata;

use TelegramStorage\Exception\InvalidResponseException;

/**
 * What the library remembers about one stored file.
 *
 * D-08: deliberately no content hash. The key already carries content identity, and
 * hashing inside put() would cost a full extra read of the file, defeating streaming
 * uploads.
 *
 * The four fields are the whole on-disk format: toArray() writes them explicitly rather
 * than via get_object_vars(), so adding a property later cannot silently widen it.
 */
final class Record
{
    public function __construct(
        public readonly string $fileId,
        public readonly int $byteSize,
        public readonly int $createdAt,
        public readonly string $chatId,
    ) {
    }

    public static function fromUpload(string $fileId, int $byteSize, int $createdAt, string $chatId): self
    {
        return new self($fileId, $byteSize, $createdAt, $chatId);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws InvalidResponseException when a field is absent or of the wrong type. This is
     *                                  never a NotFoundException: a key that exists with a
     *                                  malformed record is a different failure from a key
     *                                  that does not exist (P-12).
     */
    public static function fromArray(array $data): self
    {
        foreach (['file_id', 'byte_size', 'created_at', 'chat_id'] as $field) {
            if (!array_key_exists($field, $data)) {
                throw new InvalidResponseException(sprintf('stored record is missing the "%s" field', $field));
            }
        }

        if (!is_string($data['file_id'])) {
            throw new InvalidResponseException('stored record field "file_id" is not a string');
        }

        if (!is_int($data['byte_size'])) {
            throw new InvalidResponseException('stored record field "byte_size" is not an integer');
        }

        if (!is_int($data['created_at'])) {
            throw new InvalidResponseException('stored record field "created_at" is not an integer');
        }

        if (!is_string($data['chat_id'])) {
            throw new InvalidResponseException('stored record field "chat_id" is not a string');
        }

        return new self($data['file_id'], $data['byte_size'], $data['created_at'], $data['chat_id']);
    }

    /**
     * @return array{file_id: string, byte_size: int, created_at: int, chat_id: string}
     */
    public function toArray(): array
    {
        return [
            'file_id' => $this->fileId,
            'byte_size' => $this->byteSize,
            'created_at' => $this->createdAt,
            'chat_id' => $this->chatId,
        ];
    }
}
