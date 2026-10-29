<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Fakes;

use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Telegram\LocatedFile;
use TelegramStorage\Telegram\TelegramGateway;
use TelegramStorage\Telegram\UploadedFile;

/**
 * Gateway double that records what the client asked it to do.
 *
 * Deliberately free of SDK imports: the library owns TelegramGateway, and this fake
 * implements that library type rather than the vendored SDK's, so the tests never couple to
 * the client Phase 3 replaces.
 *
 * $omitDocumentKey and $filePathIsNull let 02-03 drive A-04 (a response with no document key)
 * and A-03 (a file the provider reports as gone) without touching the SDK fake.
 */
final class FakeTelegramGateway implements TelegramGateway
{
    /** @var list<array<string, mixed>> */
    public array $capturedSendParams = [];

    /** @var list<array<string, mixed>> */
    public array $capturedGetParams = [];

    public int $callCount = 0;

    /** When set, the next upload attempt throws it instead of succeeding. */
    public ?\Throwable $failNextSend = null;

    /** A-04: the response carries no 'document' key at all. */
    public bool $omitDocumentKey = false;

    /** A-03: the provider reports the file is gone. */
    public bool $filePathIsNull = false;

    /** Fail the next locate() once, for the replay-failure path. */
    public bool $failNextLocate = false;

    /** Bytes download() hands back. */
    public string $bytes = '';

    private int $nextFileId = 1;

    public function upload(string $channel, string $contents, string $label): UploadedFile
    {
        $this->callCount++;
        $this->capturedSendParams[] = [
            'chat_id' => $channel,
            'document' => $label,
            'contents' => $contents,
        ];

        if ($this->failNextSend !== null) {
            $throwable = $this->failNextSend;
            $this->failNextSend = null;

            throw $throwable;
        }

        if ($this->omitDocumentKey) {
            // A-04 at the seam: the gateway reports what it saw, which is nothing. Turning this
            // into an exception is 02-03's policy, deliberately not duplicated here.
            return new UploadedFile('', strlen($contents));
        }

        return new UploadedFile('FAKE_FILE_' . $this->nextFileId++, strlen($contents));
    }

    public function locate(string $fileId): LocatedFile
    {
        $this->callCount++;
        $this->capturedGetParams[] = ['file_id' => $fileId];

        if ($this->failNextLocate) {
            $this->failNextLocate = false;

            throw new NotFoundException('the provider reports the file is gone');
        }

        if ($this->filePathIsNull) {
            throw new NotFoundException('the provider reports no file path for this file id');
        }

        return new LocatedFile($fileId, 'documents/' . $fileId, strlen($this->bytes));
    }

    public function download(string $filePath): string
    {
        $this->callCount++;

        if ($this->filePathIsNull) {
            throw new NotFoundException('the provider reports the file is gone');
        }

        return $this->bytes;
    }
}
