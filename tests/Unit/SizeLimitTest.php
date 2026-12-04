<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Exception\FileTooLargeException;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\SizeLimit;

/**
 * SIZ-01: `SizeLimit::fromEnv()` reads `TELEGRAM_STORAGE_SIZE_LIMIT`, defaults to
 * 50 MiB, and rejects non-positive values.
 */
final class SizeLimitTest extends TestCase
{
    private string $previousLimit = '';

    protected function setUp(): void
    {
        $this->previousLimit = getenv('TELEGRAM_STORAGE_SIZE_LIMIT') ?: '';
        putenv('TELEGRAM_STORAGE_SIZE_LIMIT');
    }

    protected function tearDown(): void
    {
        if ($this->previousLimit === '') {
            putenv('TELEGRAM_STORAGE_SIZE_LIMIT');
        } else {
            putenv(sprintf('TELEGRAM_STORAGE_SIZE_LIMIT=%s', $this->previousLimit));
        }
    }

    #[Test]
    public function testDefaultsTo50MiBWhenUnset(): void
    {
        self::assertSame(SizeLimit::DEFAULT_LIMIT, SizeLimit::fromEnv()->bytes());
    }

    #[Test]
    public function testHonorsEnvironmentOverride(): void
    {
        putenv('TELEGRAM_STORAGE_SIZE_LIMIT=4096');

        self::assertSame(4096, SizeLimit::fromEnv()->bytes());
    }

    #[Test]
    public function testRejectsZeroLimit(): void
    {
        putenv('TELEGRAM_STORAGE_SIZE_LIMIT=0');

        $this->expectException(StorageException::class);
        $this->expectExceptionMessageMatches('/positive integer/');

        SizeLimit::fromEnv();
    }

    #[Test]
    public function testRejectsNegativeLimit(): void
    {
        putenv('TELEGRAM_STORAGE_SIZE_LIMIT=-100');

        $this->expectException(StorageException::class);

        SizeLimit::fromEnv();
    }

    #[Test]
    public function testAssertFitsPassesAtBoundary(): void
    {
        $limit = SizeLimit::fromBytes(100);

        $limit->assertFits('file.txt', 100);

        self::assertTrue(true);
    }

    #[Test]
    public function testAssertFitsFailsOneByteOver(): void
    {
        $limit = SizeLimit::fromBytes(100);

        $this->expectException(FileTooLargeException::class);
        $this->expectExceptionMessageMatches('/file "file.txt" is 101 bytes, over the 100-byte limit/');

        $limit->assertFits('file.txt', 101);
    }

    #[Test]
    public function testBytesReturnsConfiguredLimit(): void
    {
        self::assertSame(777, SizeLimit::fromBytes(777)->bytes());
    }
}
