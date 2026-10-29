<?php

declare(strict_types=1);

namespace TelegramStorage\Telegram;

use TelegramStorage\Exception\InvalidResponseException;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;
use Telegram\Bot\Api;
use Throwable;

/**
 * The one file in src/ permitted to touch the vendored SDK (D-13).
 *
 * Every public method catches \Throwable and rethrows a library type with a hand-written
 * message. A PHP \Error converts too, which \Exception would miss. The original is chained as
 * $previous for diagnosis; the SDK class name never reaches a message, and neither does the
 * token — the vendored transport's own exception text embeds the request URL, token included,
 * so that catch IS the scrub.
 *
 * The SDK client is built lazily inside upload()/locate(), never in the constructor, so
 * constructing this gateway performs no I/O and cannot reorder token validation.
 */
final class SdkTelegramGateway implements TelegramGateway
{
    private ?Api $api = null;

    public function __construct(private readonly string $token)
    {
    }

    public function upload(string $channel, string $contents, string $label): UploadedFile
    {
        try {
            $message = $this->api()->sendDocument([
                'chat_id' => $channel,
                'document' => $contents,
            ]);

            // A-04: every read of ['document'] carries its own isset() guard. A bare read is
            // the v1 defect rebuilt at the seam. Reporting '' here is deliberate — turning it
            // into an exception is the client's single policy, not the gateway's.
            $fileId = isset($message['document']['file_id']) ? (string) $message['document']['file_id'] : '';
            $byteSize = isset($message['document']['file_size']) ? (int) $message['document']['file_size'] : strlen($contents);

            return new UploadedFile($fileId, $byteSize);
        } catch (InvalidResponseException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new StorageException('the upload failed', 0, $e);
        }
    }

    public function locate(string $fileId): LocatedFile
    {
        try {
            $file = $this->api()->getFile(['file_id' => $fileId]);

            if (!isset($file['file_path']) || (string) $file['file_path'] === '') {
                // A-03: the provider reports the file is gone. That is an absence, not a
                // malformed response.
                throw new NotFoundException('the provider reports no file path for this file');
            }

            $byteSize = isset($file['file_size']) ? (int) $file['file_size'] : 0;

            return new LocatedFile($fileId, (string) $file['file_path'], $byteSize);
        } catch (NotFoundException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new StorageException('could not locate the file', 0, $e);
        }
    }

    public function download(string $filePath): string
    {
        throw new StorageException('the SDK gateway does not fetch bytes; use HttpByteFetcher');
    }

    private function api(): Api
    {
        return $this->api ??= new Api($this->token);
    }
}
