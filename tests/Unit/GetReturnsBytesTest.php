<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\CredentialedUrl;
use TelegramStorage\Exception\TokenExposureNotAcknowledgedException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\FakeByteFetcher;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;

/**
 * API-01 and SND-04 at the retrieval boundary: get() hands back bytes and never a URL, and
 * the credentialed path is gated behind an explicit acknowledgement.
 *
 * TOKEN is the probe string every no-leak assertion uses — unchanged from the v1
 * characterization test it replaces, as the plan requires. The client is constructed with a
 * token of the valid shape (one ':', non-empty on both sides) that CONTAINS the probe, so the
 * construction path exercises API-05's rule while every `assertStringContainsString(TOKEN, …)`
 * assertion still has the probe to find.
 */
final class GetReturnsBytesTest extends TestCase
{
    private const TOKEN = 'SECRET_BOT_TOKEN_abc123';

    /** A token with the required shape that carries the probe string as its secret part. */
    private const VALID_TOKEN = '123456789:' . self::TOKEN;

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-get-bytes-' . bin2hex(random_bytes(6));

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

    private function fixturePath(): string
    {
        return __DIR__ . '/../Fixtures/payload.txt';
    }

    private function client(bool $allowTokenExposure = false): TelegramStorage
    {
        return new TelegramStorage(
            self::VALID_TOKEN,
            '@my_activity',
            new JsonFileStore($this->directory),
            $this->gateway,
            $this->byteFetcher,
            $allowTokenExposure,
        );
    }

    #[Test]
    public function testPutPathThenGetReturnsThoseBytes(): void
    {
        $fixture = $this->fixturePath();
        $fixtureBytes = (string) file_get_contents($fixture);
        $this->byteFetcher->bytes = $fixtureBytes;

        $client = $this->client();
        $client->put('k1', $fixture);

        $bytes = $client->get('k1');

        self::assertSame($fixtureBytes, $bytes, 'get() must return exactly the stored bytes');
        // filter_var() yields the input when it IS a URL, and false when it is not, so the
        // no-URL claim is that the bytes never parse as one.
        self::assertFalse(filter_var($bytes, FILTER_VALIDATE_URL), 'get() must never return a URL');
    }

    #[Test]
    public function testGetUrlWithoutAcknowledgementThrows(): void
    {
        $client = $this->client(allowTokenExposure: false);

        try {
            $client->getUrl('k1');
            self::fail('getUrl() must refuse without the constructor acknowledgement');
        } catch (TokenExposureNotAcknowledgedException $e) {
            self::assertStringContainsString('allowTokenExposure', $e->getMessage());
        }

        self::assertSame(0, $this->gateway->callCount, 'the gate must throw before any gateway call');
    }

    #[Test]
    public function testGetUrlWithAcknowledgementReturnsCredentialedUrl(): void
    {
        $fixture = $this->fixturePath();
        $client = $this->client(allowTokenExposure: true);
        $client->put('k1', $fixture);

        $url = $client->getUrl('k1');

        self::assertInstanceOf(CredentialedUrl::class, $url);
        self::assertStringNotContainsString(self::TOKEN, (string) json_encode(['url' => $url]));

        // Positive control: without this the no-leak assertion could pass against a URL that
        // never carried a token at all.
        self::assertStringContainsString(self::TOKEN, $url->reveal());
    }
}
