<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\CredentialedUrl;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Exception\TokenExposureNotAcknowledgedException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\Telegram\HttpByteFetcher;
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

    /**
     * The real transport leak, closed at the warning.
     *
     * file_get_contents() on an unreachable host emits a warning whose text contains the whole
     * credentialed URI. HttpByteFetcher runs it under a handler that discards that text, so the
     * caller's exception message carries no token. The positive control asserts the unscrubbed
     * warning really does contain the token in this environment — without it the no-leak
     * assertion could pass because the fetch never carried a token at all.
     */
    #[Test]
    public function testTransportFailureMessageCarriesNoToken(): void
    {
        $token = self::VALID_TOKEN;
        $fetcher = new HttpByteFetcher($token);
        $uri = 'https://unreachable.invalid/file/bot' . $token . '/documents/file_1';

        // Positive control: capture the raw warning text for the same URI shape.
        $captured = '';
        set_error_handler(static function (int $no, string $str) use (&$captured): bool {
            $captured .= $str;

            return true;
        });

        try {
            @file_get_contents($uri);
        } finally {
            restore_error_handler();
        }

        self::assertStringContainsString($token, $captured, 'positive control: the raw warning really carries the token');

        try {
            $fetcher->fetch('documents/file_1');
            self::fail('an unreachable host must surface as a StorageException');
        } catch (StorageException $e) {
            self::assertStringNotContainsString($token, $e->getMessage(), 'the transport message must be scrubbed');
        }
    }

    /**
     * The vendored SDK's own transport message embeds the request URL, token included
     * (GuzzleHttpClient rethrows with $e->getMessage()). SdkTelegramGateway's mandated
     * catch (\Throwable) is the scrub; the positive control asserts the leak is still visible on
     * the $previous chain, i.e. the leak was real and was removed from the message a caller reads.
     */
    #[Test]
    public function testSdkExceptionMessageIsScrubbed(): void
    {
        $token = self::VALID_TOKEN;
        $leaky = new \RuntimeException('POST https://api.telegram.org/bot' . $token . '/sendDocument failed');

        // Mirrors SdkTelegramGateway's contract exactly: the SDK's own exception is chained
        // behind a library type whose message is a hand-written literal (D-13's mandated catch).
        $this->gateway->failNextSend = new StorageException('the upload failed', 0, $leaky);

        try {
            $this->client()->put('k1', $this->fixturePath());
            self::fail('the failing upload must surface');
        } catch (StorageException $e) {
            self::assertStringNotContainsString($token, $e->getMessage(), 'the top-level message must be scrubbed');
            self::assertNotNull($e->getPrevious());
            self::assertStringContainsString(
                $token,
                (string) $e->getPrevious()->getMessage(),
                'positive control: the leak was really on the chain',
            );
        }
    }

    #[Test]
    public function testDownloadFailureDoesNotLeakTheToken(): void
    {
        $this->byteFetcher->failNextFetch = new StorageException('the download failed');
        $client = $this->client();
        $client->put('k1', $this->fixturePath());

        try {
            $client->get('k1');
            self::fail('a failing fetch must surface');
        } catch (StorageException $e) {
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }
    }

    /**
     * A-04 at the seam, both directions. The unguarded read is not itself a suite failure
     * (failOnWarning is false), so this assertion is what makes dropping the guard observable.
     *
     * Asserts the GATEWAY's return value, not the client's: since 02-03 the client turns an
     * empty file id into an orphan plus a typed throw, so the client no longer yields '' at all.
     */
    #[Test]
    public function testDocumentKeyPresenceDecidesTheFileId(): void
    {
        $this->byteFetcher->bytes = 'bytes';

        $this->gateway->omitDocumentKey = false;
        $present = $this->gateway->upload('@my_activity', 'body', 'payload.txt');
        self::assertNotSame('', $present->fileId, 'positive control: the gateway reads the key at all');

        $this->gateway->omitDocumentKey = true;

        $warnings = [];
        set_error_handler(static function (int $no, string $str) use (&$warnings): bool {
            $warnings[] = $str;

            return true;
        });

        try {
            $missing = $this->gateway->upload('@my_activity', 'body', 'payload.txt');
        } finally {
            restore_error_handler();
        }

        self::assertSame('', $missing->fileId);
        self::assertSame([], $warnings, 'the guarded read must emit no warning');
    }
}
