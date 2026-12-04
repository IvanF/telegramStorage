<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Exception\FileTooLargeException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\SizeLimit;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\FakeByteFetcher;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;

/**
 * SIZ-02: over-limit bodies fail locally before any network call, naming the file,
 * its size, and the limit; under-limit bodies upload normally.
 */
final class SizeLimitEnforcementTest extends TestCase
{
    private const TOKEN = '123456789:' . 'SECRET_BOT_TOKEN_abc123';

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-sizelimit-' . bin2hex(random_bytes(6));

        if (!mkdir($this->directory, 0o777, true) && !is_dir($this->directory)) {
            self::fail('could not create the temporary store directory');
        }

        $this->gateway = new FakeTelegramGateway();
        $this->byteFetcher = new FakeByteFetcher();
    }

    protected function tearDown(): void
    {
        if ($this->directory === '' || !is_dir($this->directory)) {
            return;
        }

        foreach (glob($this->directory . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        @rmdir($this->directory);
    }

    private function client(?SizeLimit $sizeLimit = null): TelegramStorage
    {
        return new TelegramStorage(
            self::TOKEN,
            '@my_activity',
            new JsonFileStore($this->directory),
            $this->gateway,
            $this->byteFetcher,
            false,
            $sizeLimit,
        );
    }

    #[Test]
    public function testOverLimitBodyIsRejectedBeforeUpload(): void
    {
        $body = str_repeat('x', 1024);
        $limit = SizeLimit::fromBytes(512);

        $this->expectException(FileTooLargeException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote('body', '/') . '/');
        $this->expectExceptionMessageMatches('/1024/');
        $this->expectExceptionMessageMatches('/512/');

        $this->client($limit)->put('k1', $body);

        self::assertSame(0, $this->gateway->callCount, 'nothing may be uploaded over the limit');
    }

    #[Test]
    public function testExceptionMessageExcludesTheToken(): void
    {
        $body = str_repeat('x', 1024);
        $limit = SizeLimit::fromBytes(512);

        try {
            $this->client($limit)->put('k1', $body);
            self::fail('an over-limit body must throw');
        } catch (FileTooLargeException $e) {
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }

        self::assertSame(0, $this->gateway->callCount);
    }

    #[Test]
    public function testUnderLimitBodyUploadsNormally(): void
    {
        $body = 'small body';
        $limit = SizeLimit::fromBytes(1024);

        $this->client($limit)->put('k1', $body);

        self::assertSame(1, $this->gateway->callCount);
        self::assertSame($body, $this->gateway->capturedSendParams[0]['contents']);
    }

    #[Test]
    public function testExactLimitIsAccepted(): void
    {
        $body = str_repeat('x', 256);
        $limit = SizeLimit::fromBytes(256);

        $this->client($limit)->put('k1', $body);

        self::assertSame(1, $this->gateway->callCount);
    }
}
