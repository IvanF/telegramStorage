<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\FakeByteFetcher;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;

/**
 * SND-02: a file the provider has dropped is a typed not-found on every retrieval path, and
 * never a success value.
 *
 * A-03's mechanism was that a null file_path concatenated into the bare API root, so the caller
 * fetched nothing and was told it worked. The assertions here are the inverse: the failure is
 * typed, `''` is impossible, and the stored pointer is untouched.
 *
 * The false/'' and getUrl() halves of RED-BASELINE's A-03 sentence are owned here; the typed
 * not-found half is also asserted at the regression level by
 * DeletedFileTest::testMissingTelegramFileThrowsNotFound.
 */
final class LivenessTest extends TestCase
{
    private const TOKEN = '123456789:secret';

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-liveness-' . bin2hex(random_bytes(6));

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
            self::TOKEN,
            '@my_activity',
            new JsonFileStore($this->directory),
            $this->gateway,
            $this->byteFetcher,
            $allowTokenExposure,
        );
    }

    private function storeWithKey(string $key = 'k1'): void
    {
        $this->client()->put($key, __DIR__ . '/../Fixtures/payload.txt');
    }

    #[Test]
    public function testGetThrowsNotFoundWhenTheRemoteFileIsGone(): void
    {
        $this->byteFetcher->bytes = 'bytes';
        $this->storeWithKey();

        $this->gateway->filePathIsNull = true;

        $this->expectException(NotFoundException::class);

        $this->client()->get('k1');
    }

    #[Test]
    public function testGetOrNullReturnsNullAndDoesNotThrow(): void
    {
        $this->byteFetcher->bytes = 'bytes';
        $this->storeWithKey();

        $before = (new JsonFileStore($this->directory))->get('k1');

        $this->gateway->filePathIsNull = true;

        self::assertNull($this->client()->getOrNull('k1'));

        // A failed read must not mutate metadata.
        $store = new JsonFileStore($this->directory);
        self::assertTrue($store->has('k1'));
        self::assertSame($before->fileId, $store->get('k1')->fileId);
    }

    #[Test]
    public function testTheGoneFileNeverYieldsAFalseOrEmptyValue(): void
    {
        $this->byteFetcher->bytes = 'bytes';
        $this->storeWithKey();

        $this->gateway->filePathIsNull = true;

        $value = $this->client()->getOrNull('k1');

        self::assertNull($value, 'the only silent form is null');
        self::assertNotSame('', $value, "'' is the A-03/A-04 success-value signature and must be impossible");
        self::assertFalse($value === false, 'false is never a return value');
    }

    /** The retrieval pair: neither verb delegates to the other's failure mode (02-01's block). */
    #[Test]
    public function testGetUrlAlsoThrowsNotFoundWhenTheRemoteFileIsGone(): void
    {
        $this->byteFetcher->bytes = 'bytes';
        $this->storeWithKey();

        $this->gateway->filePathIsNull = true;

        $this->expectException(NotFoundException::class);

        $this->client(allowTokenExposure: true)->getUrl('k1');
    }
}
