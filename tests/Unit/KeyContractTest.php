<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\Metadata\MetadataStore;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\FakeByteFetcher;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;

/**
 * D-01/D-02: the key is the caller's, and the library derives nothing.
 *
 * SND-01's last-write-wins is stated here at the unit level; KeyIdentityTest states the same
 * claim at the regression level.
 */
final class KeyContractTest extends TestCase
{
    private const TOKEN = '123456789:' . 'SECRET_BOT_TOKEN_abc123';

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-key-' . bin2hex(random_bytes(6));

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

    /** SND-01: two saves under one key, the second body wins. */
    #[Test]
    public function testSameKeyTwiceKeepsTheNewerContent(): void
    {
        $firstBytes = 'content A';
        $secondBytes = 'content B';

        $client = $this->client();
        $this->byteFetcher->bytes = $firstBytes;
        $client->put('K', $firstBytes);

        $this->byteFetcher->bytes = $secondBytes;
        $client->put('K', $secondBytes);

        self::assertNotSame($firstBytes, $secondBytes);
        self::assertSame($secondBytes, $client->get('K'), 'the newer body must win under one key');
        self::assertNotSame($firstBytes, $client->get('K'));
    }

    /**
     * Nothing in the library derives a key: two different keys over bodies that share a
     * basename stay two distinct store entries. Under v1's md5(basename()) they would collide.
     */
    #[Test]
    public function testTheLibraryNeverDerivesAKey(): void
    {
        $client = $this->client();

        $pathOne = $this->directory . '/one/same-name.txt';
        $pathTwo = $this->directory . '/two/same-name.txt';

        foreach ([dirname($pathOne), dirname($pathTwo)] as $dir) {
            if (!is_dir($dir)) {
                mkdir($dir, 0o777, true);
            }
        }

        file_put_contents($pathOne, 'first body');
        file_put_contents($pathTwo, 'second body');

        $this->byteFetcher->bytes = 'first body';
        $client->put('key-one', $pathOne);
        $this->byteFetcher->bytes = 'second body';
        $client->put('key-two', $pathTwo);

        $store = new JsonFileStore($this->directory);

        self::assertTrue($store->has('key-one'));
        self::assertTrue($store->has('key-two'));
        self::assertNotSame(
            $store->get('key-one')->fileId,
            $store->get('key-two')->fileId,
            'a shared basename must not collapse two keys',
        );
    }

    /** '' is valid content — which is exactly why getOrNull() cannot be the default. */
    #[Test]
    public function testEmptyBodyRoundTrips(): void
    {
        $client = $this->client();
        $this->byteFetcher->bytes = '';

        $client->put('k-empty', '');

        self::assertSame('', $client->get('k-empty'));
    }

    #[Test]
    public function testReservedPrefixKeyIsRejected(): void
    {
        $client = $this->client();

        $this->expectException(StorageException::class);

        $client->put(MetadataStore::ORPHAN_PREFIX . 'x', 'body');
    }
}
