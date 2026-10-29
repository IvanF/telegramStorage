<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Fakes;

use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Telegram\ByteFetcher;

/**
 * Byte-fetch double. Counts calls so a test can prove the fetch happened (or did not), and
 * lets a test supply the exact bytes a download should return.
 */
final class FakeByteFetcher implements ByteFetcher
{
    public int $fetchCount = 0;

    /** When set, fetch() throws it instead of returning bytes. */
    public ?\Throwable $failNextFetch = null;

    /** @var array<string, string> per-file-path bytes, so distinct keys can resolve distinctly */
    public array $bytesByPath = [];

    public function __construct(public ?string $bytes = null)
    {
    }

    public function fetch(string $filePath): string
    {
        $this->fetchCount++;

        if ($this->failNextFetch !== null) {
            $throwable = $this->failNextFetch;
            $this->failNextFetch = null;

            throw $throwable;
        }

        if (array_key_exists($filePath, $this->bytesByPath)) {
            return $this->bytesByPath[$filePath];
        }

        if ($this->bytes === null) {
            throw new NotFoundException(sprintf('no bytes configured for "%s"', $filePath));
        }

        return $this->bytes;
    }
}
