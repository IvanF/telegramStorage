<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Regression;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Exception\InvalidResponseException;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\Metadata\MetadataStore;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\FakeByteFetcher;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;

/**
 * A-04, flipped: an unvalidated sendDocument response is now detected.
 *
 * v1's failure mode (measured, and not what the audit first assumed): with no `document` key,
 * Collection::offsetGet raises a warning, evaluates to null, the null is cast to "" and stored
 * as the pointer — the caller is told "" is success while the file becomes unreachable.
 *
 * Now the upload's file id is validated BEFORE the primary keyspace is touched. Nothing is
 * written, an orphan is recorded so the upload is not lost, and the caller gets a typed throw.
 *
 * The client is built over a plain JsonFileStore — never a store whose put() throws. The property
 * under test is "validation stops the write", not "the write fails"; a failing put() would produce
 * the same observable for the wrong reason.
 */
final class ResponseValidationTest extends TestCase
{
    private const TOKEN = '123456789:secret';

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-response-validation-' . bin2hex(random_bytes(6));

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
    public function testMissingDocumentKeyRaisesAndWritesNoPointer(): void
    {
        $store = new JsonFileStore($this->directory);
        $client = new TelegramStorage(
            self::TOKEN,
            '@my_activity',
            $store,
            $this->gateway,
            $this->byteFetcher,
        );

        $this->gateway->omitDocumentKey = true;

        // try/catch rather than expectException: the "nothing was written" assertions after it
        // would never run under expectException, which stops the method.
        $thrown = null;

        try {
            $client->put('a.png', __DIR__ . '/../Fixtures/payload.txt');
        } catch (InvalidResponseException $e) {
            $thrown = $e;
        }

        self::assertNotNull($thrown, 'a response with no document.file_id must not be reported as success');
        self::assertCount(1, $this->gateway->capturedSendParams, 'the file was uploaded');

        // The direct inversion of v1's written empty pointer: the key is not there at all.
        self::assertFalse($store->has('a.png'));

        try {
            $store->get('a.png');
            self::fail('the primary keyspace must have no entry for this key');
        } catch (NotFoundException) {
            // expected
        }

        // ...and the upload is not lost: it is recorded for replay (SND-05).
        self::assertArrayHasKey(MetadataStore::ORPHAN_PREFIX . 'a.png', $client->orphans());
    }
}
