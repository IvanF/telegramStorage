<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Regression;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\FakeByteFetcher;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;

/**
 * A-01, flipped: identity is the caller's key, and nothing is derived from the path.
 *
 * v1 derived the key from the basename, so two files sharing a basename shared one pointer and
 * the later save silently won for both paths. These two tests are the one-line diff from that
 * collision: one key keeps the newer content, and distinct keys keep distinct content.
 *
 * Builds over exactly one store — JsonFileStore — and never the in-memory fake, which is what
 * lets 02-04 delete the v1 harness and 02-03 retire the fake's transitional all() view.
 */
final class KeyIdentityTest extends TestCase
{
    private const TOKEN = '123456789:SECRET_BOT_TOKEN_abc123';

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-key-identity-' . bin2hex(random_bytes(6));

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

    /** The last-write-wins half of A-01's inversion. */
    #[Test]
    public function testDifferentContentUnderOneKeyReturnsTheNewerContent(): void
    {
        $firstBytes = 'content of the first file';
        $secondBytes = 'content of the second file';

        $client = $this->client();

        $this->byteFetcher->bytes = $firstBytes;
        $client->put('photo', $firstBytes);

        $this->byteFetcher->bytes = $secondBytes;
        $client->put('photo', $secondBytes);

        self::assertSame($secondBytes, $client->get('photo'), 'the newer content wins under one key');
        self::assertNotSame($firstBytes, $client->get('photo'));
    }

    /** The "each distinct content gets its own key" half — the direct inversion of A-01. */
    #[Test]
    public function testDistinctKeysKeepDistinctContent(): void
    {
        $firstBytes = 'first body for key-a';
        $secondBytes = 'second body for key-b';

        // Two real files, so the two uploads get distinct file ids and therefore distinct
        // fetch paths — which is what a shared-basename collision would have destroyed.
        $firstPath = $this->directory . '/first-body.txt';
        $secondPath = $this->directory . '/second-body.txt';
        file_put_contents($firstPath, $firstBytes);
        file_put_contents($secondPath, $secondBytes);

        $client = $this->client();

        $client->put('key-a', $firstPath);
        $client->put('key-b', $secondPath);

        // Each uploaded file id resolves to its own bytes at the byte-fetch seam.
        $this->byteFetcher->bytesByPath = [
            'documents/FAKE_FILE_1' => $firstBytes,
            'documents/FAKE_FILE_2' => $secondBytes,
        ];

        self::assertSame($firstBytes, $client->get('key-a'));
        self::assertSame($secondBytes, $client->get('key-b'));
        self::assertNotSame($client->get('key-a'), $client->get('key-b'));
    }
}
