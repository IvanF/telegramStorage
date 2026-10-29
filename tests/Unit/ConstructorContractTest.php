<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\FakeByteFetcher;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;

/**
 * API-04 (channel required) and API-05 (token validated before any network call).
 *
 * The token rule is exactly-one-colon with both sides non-empty, and nothing else. Two accept
 * methods prove the absence of a length rule: a one-character suffix and a 35-character suffix
 * both pass. A hardcoded 35 bound in src/ would be exactly the over-strict rule to avoid.
 */
final class ConstructorContractTest extends TestCase
{
    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-ctor-' . bin2hex(random_bytes(6));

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

    private function make(string $token, string $channel): TelegramStorage
    {
        return new TelegramStorage(
            $token,
            $channel,
            new JsonFileStore($this->directory),
            $this->gateway,
            $this->byteFetcher,
        );
    }

    #[Test]
    public function testChannelIsRequired(): void
    {
        $required = (new ReflectionMethod(TelegramStorage::class, '__construct'))->getNumberOfRequiredParameters();

        self::assertGreaterThanOrEqual(3, $required, 'token, channel and store are all required');

        $this->expectException(\ArgumentCountError::class);

        // @phpstan-ignore-next-line deliberately too few arguments
        new TelegramStorage('123456789:' . str_repeat('A', 35));
    }

    #[Test]
    public function testRejectsEmptyChannel(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageMatches('/channel/i');

        $this->make('123456789:secret', '');
    }

    #[Test]
    public function testRejectsBlankChannel(): void
    {
        $this->expectException(StorageException::class);

        $this->make('123456789:secret', '   ');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedTokens(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
            'no colon at all' => ['not-a-token'],
            'two colons' => ['a:b:c'],
        ];
    }

    #[Test]
    #[DataProvider('malformedTokens')]
    public function testRejectsMalformedTokens(string $token): void
    {
        try {
            $this->make($token, '@my_activity');
            self::fail('a malformed token must be rejected at construct');
        } catch (StorageException $e) {
            self::assertStringNotContainsString($token === '' ? "\0" : $token, $e->getMessage());
        }

        self::assertSame(0, $this->gateway->callCount, 'nothing may touch the network at construct');
    }

    /** No length rule: a one-character suffix is a valid token. */
    #[Test]
    public function testAcceptsWellFormedToken(): void
    {
        self::assertInstanceOf(TelegramStorage::class, $this->make('1:x', '@my_activity'));
    }

    /** The token the constructor must NOT length-check. */
    #[Test]
    public function testAcceptsALongSuffixToken(): void
    {
        $token = '123456789:' . str_repeat('A', 35);

        self::assertInstanceOf(TelegramStorage::class, $this->make($token, '@my_activity'));
    }

    #[Test]
    public function testMessageDoesNotContainTheToken(): void
    {
        $token = 'SECRET_LEAK_PROBE_VALUE';

        try {
            $this->make('no-colon-' . $token, '@my_activity');
            self::fail('the malformed token must be rejected');
        } catch (StorageException $e) {
            self::assertStringNotContainsString($token, $e->getMessage());
        }
    }

    /** C-03's one assertion: the channel is the constructor argument, never a hardcoded handle. */
    #[Test]
    public function testChannelIsSentAsChatId(): void
    {
        $channel = '-1001234567890';
        $this->byteFetcher->bytes = 'body';

        $this->make('123456789:secret', $channel)->put('k1', 'body');

        self::assertSame($channel, $this->gateway->capturedSendParams[0]['chat_id']);
        self::assertStringNotContainsString('@my_activity', (string) json_encode($this->gateway->capturedSendParams));
    }
}
