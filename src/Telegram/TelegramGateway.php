<?php

declare(strict_types=1);

namespace TelegramStorage\Telegram;

use TelegramStorage\Exception\InvalidResponseException;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;

/**
 * The upload/locate seam, owned by this library rather than by the vendored SDK.
 *
 * D-13: no SDK type crosses this interface in either direction. That is what makes Phase 3's
 * SDK swap safe — the contract survives, the implementation does not.
 */
interface TelegramGateway
{
    /**
     * @param string $contents the bytes to upload — already resolved by PathInput, so the
     *                         gateway never touches a caller-supplied path
     * @param string $label    the filename part sendDocument presents
     *
     * @throws InvalidResponseException when the response is missing a field the library requires
     * @throws StorageException         on any transport or provider failure
     */
    public function upload(string $channel, string $contents, string $label): UploadedFile;

    /**
     * @throws NotFoundException when the provider reports the file is gone
     * @throws StorageException  on any transport or provider failure
     */
    public function locate(string $fileId): LocatedFile;

    /**
     * @throws NotFoundException
     * @throws StorageException
     */
    public function download(string $filePath): string;
}
