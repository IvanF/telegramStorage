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
 * A-02, flipped: retrieval returns the file's BYTES and contains no credential.
 *
 * v1 promised file content and returned a token-bearing URL. Both clauses live in
 * testReturnsBytesNotUrl: the bytes match exactly AND the returned string carries no token. A
 * get() that appended the bot URL to the bytes would pass a byte-equality check against a
 * fixture ending in that URL, and would pass filter_var (which only asks whether the WHOLE value
 * parses as a URL) — the substring assertion is the clause that actually holds the retrieval
 * path to "no credential".
 *
 * TOKEN is unchanged from the characterization test this replaces; it is the probe string.
 */
final class GetFileTest extends TestCase
{
    private const TOKEN = 'SECRET_BOT_TOKEN_abc123';

    private const VALID_TOKEN = '123456789:' . self::TOKEN;

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-getfile-' . bin2hex(random_bytes(6));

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
    public function testReturnsBytesNotUrl(): void
    {
        $fixtureBytes = (string) file_get_contents(__DIR__ . '/../Fixtures/payload.txt');
        $this->byteFetcher->bytes = $fixtureBytes;

        $client = $this->client();
        $client->put('k1', __DIR__ . '/../Fixtures/payload.txt');

        $result = $client->get('k1');

        self::assertSame($fixtureBytes, $result, 'get() returns the file contents');
        self::assertFalse(filter_var($result, FILTER_VALIDATE_URL), 'get() must never return a URL');
        self::assertStringNotContainsString(self::TOKEN, $result, 'the returned bytes carry no credential');
    }

    /**
     * Renamed from the v1 characterization — a test whose name said the token leaks while
     * asserting that it does not is a lie in the test list. This path is about the SERIALISATION
     * of getUrl()'s return value, which is a different path from get()'s bytes.
     */
    #[Test]
    public function testJsonEncodeOfResultDoesNotLeakToken(): void
    {
        $client = $this->client(allowTokenExposure: true);
        $client->put('k1', __DIR__ . '/../Fixtures/payload.txt');

        $url = $client->getUrl('k1');

        self::assertStringNotContainsString(self::TOKEN, (string) json_encode(['url' => $url]));
        self::assertSame('{}', (string) json_encode($url));

        // Positive control: the credential really is in there, behind reveal().
        self::assertStringContainsString(self::TOKEN, $url->reveal());
    }
}
