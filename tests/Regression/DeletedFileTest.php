<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Regression;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\FakeByteFetcher;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;

/**
 * A-03, flipped: a file the provider reports as gone is a typed not-found.
 *
 * v1 concatenated a null file_path into the URL, producing the bare API root and returning it as
 * success. The caller received a truthy value for a file that no longer existed.
 *
 * RED-BASELINE's A-03 sentence has two halves — a typed not-found AND that the result is never a
 * bare-root URL. The exception type proves the first; the second is kept as a message assertion,
 * because a not-found that names the credentialed URL in its message would be the A-02 leak
 * re-entering through the error path.
 *
 * The false/'' half and the getUrl() half are owned by LivenessTest.
 */
final class DeletedFileTest extends TestCase
{
    private const TOKEN = '123456789:secret';

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-deleted-file-' . bin2hex(random_bytes(6));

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

    #[Test]
    public function testMissingTelegramFileThrowsNotFound(): void
    {
        $this->byteFetcher->bytes = 'bytes';

        $client = new TelegramStorage(
            self::TOKEN,
            '@my_activity',
            new JsonFileStore($this->directory),
            $this->gateway,
            $this->byteFetcher,
        );

        // The upload still happens; what changed is the read's failure mode.
        $client->put('a.png', __DIR__ . '/../Fixtures/payload.txt');

        $this->gateway->filePathIsNull = true;

        try {
            $client->get('a.png');
            self::fail('a gone file must not be returned as a success value');
        } catch (NotFoundException $e) {
            // The second half of A-03's inversion: no credentialed URL in the message.
            self::assertStringNotContainsString('/bot', $e->getMessage());
        }
    }
}
