<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Fakes;

/**
 * Gateway double that records what the client asked it to do.
 *
 * Deliberately free of SDK imports: the library owns the TelegramGateway interface (02-03),
 * and this fake implements that library type, not the vendored SDK's — so the tests never
 * couple to the client Phase 3 replaces.
 *
 * In this plan it exists only so StoreDurabilityTest can assert "the file was really
 * uploaded once". 02-03 gives it the upload/locate/download bodies.
 */
final class FakeTelegramGateway
{
    /** @var list<array<string, mixed>> */
    public array $capturedSendParams = [];

    /** @var list<array<string, mixed>> */
    public array $capturedGetParams = [];

    public int $callCount = 0;

    /** When set, the next send attempt throws it instead of succeeding. */
    public ?\Throwable $failNextSend = null;

    /** When true, locate() reports the file as gone (A-03). */
    public bool $filePathIsNull = false;
}
