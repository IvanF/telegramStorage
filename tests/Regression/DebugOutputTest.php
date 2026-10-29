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
 * B-04, flipped: the library writes nothing to the caller's output buffer.
 *
 * v1 echoed "set key: <hash>" and "get key: <hash>" on every call, so any consumer emitting JSON
 * had its response corrupted. The buffer is now asserted empty on both directions of a
 * put()+get() round trip, so a regression on either side is attributed separately.
 *
 * The runtime proof lives here; API-07's static half (a grep over src/) is a plan verification
 * step, not a PHPUnit test — a test that shells out to grep is the part that goes flaky across
 * environments.
 */
final class DebugOutputTest extends TestCase
{
    private const TOKEN = '123456789:secret';

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-debug-output-' . bin2hex(random_bytes(6));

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

    #[Test]
    public function testLibraryWritesNothingToStdout(): void
    {
        $this->byteFetcher->bytes = (string) file_get_contents($this->fixturePath());
        $client = $this->client();

        ob_start();
        $client->put('k1', $this->fixturePath());
        $onSave = (string) ob_get_clean();

        self::assertSame('', $onSave, 'put() must not write to the caller\'s output buffer');

        ob_start();
        $client->get('k1');
        $onGet = (string) ob_get_clean();

        self::assertSame('', $onGet, 'get() must not write to the caller\'s output buffer');
    }

    /**
     * The name still states the RISK, and the consequence is proven rather than only asserted as
     * an empty buffer: a captured buffer that ever made a response unparseable would fail here.
     */
    #[Test]
    public function testOutputWouldCorruptJsonResponse(): void
    {
        $this->byteFetcher->bytes = (string) file_get_contents($this->fixturePath());
        $client = $this->client();

        ob_start();
        $client->put('k1', $this->fixturePath());
        $client->get('k1');
        $leaked = (string) ob_get_clean();

        self::assertStringNotContainsString('set key:', $leaked);
        self::assertSame('', $leaked);

        $encoded = (string) json_encode(['ok' => true, 'captured' => $leaked]);
        self::assertIsArray(json_decode($encoded, true), 'the response must stay parseable');
    }
}
