<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\FakeByteFetcher;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;

/**
 * API-02: put() accepts a path, an open stream, or a literal body, under a caller-chosen key,
 * and rejects every path-shaped edge loudly with the input named.
 *
 * The rejection for a non-existent path is not here — see KeyContractTest's note. A string with
 * no marker that names no existing file is CONTENT (that is what makes 'chapter 1/2 notes'
 * work), so "non-existent path" is only distinguishable as a path when it is absolute.
 */
final class PutContractTest extends TestCase
{
    private const TOKEN = '123456789:' . 'SECRET_BOT_TOKEN_abc123';

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-put-' . bin2hex(random_bytes(6));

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

    private function client(): TelegramStorage
    {
        return new TelegramStorage(
            self::TOKEN,
            '@my_activity',
            new JsonFileStore($this->directory),
            $this->gateway,
            $this->byteFetcher,
        );
    }

    private function fixturePath(): string
    {
        return __DIR__ . '/../Fixtures/payload.txt';
    }

    /** Assert the exception message names the offending path-shaped input. */
    private function expectMessageNaming(string $input): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($input, '/') . '/');
    }

    #[Test]
    public function testAcceptsAPath(): void
    {
        $fixture = $this->fixturePath();
        $this->byteFetcher->bytes = (string) file_get_contents($fixture);

        $this->client()->put('k1', $fixture);

        $recorded = $this->gateway->capturedSendParams[0]['document'];

        self::assertSame('payload.txt', $recorded, 'the label is the bare filename sendDocument presents');
        self::assertStringEndsWith('payload.txt', $recorded);
    }

    #[Test]
    public function testAcceptsAnOpenStream(): void
    {
        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            self::fail('could not open a temp stream');
        }

        fwrite($stream, 'stream bytes');
        rewind($stream);

        $this->byteFetcher->bytes = 'stream bytes';
        $this->client()->put('k-stream', $stream);
        fclose($stream);

        self::assertSame('stream bytes', $this->gateway->capturedSendParams[0]['contents']);
    }

    #[Test]
    public function testAcceptsALiteralStringBody(): void
    {
        $this->client()->put('k-plain', 'plain body without path markers');

        self::assertSame('plain body without path markers', $this->gateway->capturedSendParams[0]['contents']);
    }

    /**
     * The edge the docs must not misroute to a nonexistent putRaw(): a body carrying '/' but no
     * path marker is content, because it is neither absolute nor an existing file.
     */
    #[Test]
    public function testAcceptsALiteralBodyThatContainsASlash(): void
    {
        $body = 'chapter 1/2 notes';

        $this->client()->put('k-slash', $body);

        self::assertSame($body, $this->gateway->capturedSendParams[0]['contents']);
    }

    #[Test]
    public function testKeyIsTheOnlyIdentity(): void
    {
        $this->client()->put('k-a', 'content A');
        $this->client()->put('k-b', 'content B');

        $store = new JsonFileStore($this->directory);

        self::assertTrue($store->has('k-a'));
        self::assertTrue($store->has('k-b'));
        self::assertNotSame(
            $store->get('k-a')->fileId,
            $store->get('k-b')->fileId,
            'two keys over two bodies must resolve to two distinct uploads',
        );
    }

    #[Test]
    public function testRequiredParameterCountIsTwo(): void
    {
        self::assertSame(2, (new ReflectionMethod(TelegramStorage::class, 'put'))->getNumberOfRequiredParameters());
    }

    #[Test]
    public function testRejectsEmptyBody(): void
    {
        // '' is valid CONTENT (KeyContractTest::testEmptyBodyRoundTrips proves that), so this
        // test pins that an *empty key* is what put() refuses — the message class, not the
        // input, because '' is trivially contained in any message.
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageMatches('/empty|whitespace|key/i');

        $this->client()->put('', 'body');
    }

    #[Test]
    public function testRejectsAUrlBody(): void
    {
        $input = 'http://host/a.png';
        $this->expectMessageNaming($input);

        $this->client()->put('k-url', $input);
    }

    #[Test]
    public function testRejectsATildePath(): void
    {
        $input = '~/img.png';
        $this->expectMessageNaming('~');

        $this->client()->put('k-tilde', $input);
    }

    #[Test]
    public function testRejectsAWindowsSeparatorPath(): void
    {
        $input = 'C:' . '\\img\\photo.jpg';
        $this->expectMessageNaming($input);

        $this->client()->put('k-win', $input);
    }

    #[Test]
    public function testRejectsATrailingSeparatorPath(): void
    {
        $input = '/var/www/a/b/';
        $this->expectMessageNaming($input);

        $this->client()->put('k-trailing', $input);
    }

    #[Test]
    public function testRejectsADirectoryPath(): void
    {
        $input = __DIR__;
        $this->expectMessageNaming($input);

        $this->client()->put('k-dir', $input);
    }

    #[Test]
    public function testRejectsANonExistentAbsolutePath(): void
    {
        $input = '/var/www/' . bin2hex(random_bytes(8)) . '/missing.png';
        $this->expectMessageNaming($input);

        $this->client()->put('k-missing', $input);
    }
}
