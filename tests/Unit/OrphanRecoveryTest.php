<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Exception\InvalidResponseException;
use TelegramStorage\Exception\MetadataWriteFailedException;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\Metadata\MetadataStore;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\FakeByteFetcher;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;
use TelegramStorage\Tests\Fakes\InMemoryStore;

/**
 * SND-03 and SND-05: an unreadable response, or a failed pointer write, never becomes a silent
 * success — an orphan is recorded and the caller gets a typed throw.
 *
 * Named ResponseBehaviorTest deliberately: the inverted *characterization* keeps the name
 * ResponseValidationTest in tests/Regression/, so --filter cannot silently pick up both.
 */
final class OrphanRecoveryTest extends TestCase
{
    private const TOKEN = '123456789:secret';

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-orphan-' . bin2hex(random_bytes(6));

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

    private function client(?MetadataStore $store = null): TelegramStorage
    {
        return new TelegramStorage(
            self::TOKEN,
            '@my_activity',
            $store ?? new JsonFileStore($this->directory),
            $this->gateway,
            $this->byteFetcher,
        );
    }

    private function fixturePath(): string
    {
        return __DIR__ . '/../Fixtures/payload.txt';
    }

    /**
     * The tracer: upload succeeds, the response is unreadable, so no pointer is written, an
     * orphan is recorded, and the caller gets a typed throw. Healing the gateway lets a replay
     * write the real pointer.
     */
    #[Test]
    public function testUnreadableResponseRecordsAnOrphanAndThrows(): void
    {
        $store = new JsonFileStore($this->directory);
        $client = $this->client($store);

        $this->gateway->omitDocumentKey = true;

        $thrown = null;

        try {
            $client->put('k1', $this->fixturePath());
            self::fail('an unreadable response must not be reported as success');
        } catch (InvalidResponseException $e) {
            $thrown = $e;
        }

        self::assertNotNull($thrown);
        self::assertCount(1, $this->gateway->capturedSendParams, 'the upload did happen, exactly once');

        // The primary keyspace has no entry. JsonFileStore has no bulk accessor, so this is
        // expressed on the methods it does have.
        self::assertFalse($store->has('k1'));

        try {
            $store->get('k1');
            self::fail('the primary keyspace must be empty for this key');
        } catch (NotFoundException) {
            // expected
        }

        $orphans = $client->orphans();
        self::assertArrayHasKey(MetadataStore::ORPHAN_PREFIX . 'k1', $orphans);
        self::assertStringContainsString('document.file_id', $orphans[MetadataStore::ORPHAN_PREFIX . 'k1']->reason);

        // An A-04 orphan carries no file id, so it is recorded but cannot be replayed — there is
        // nothing to point at. Replay must therefore be a no-op rather than writing a blind row.
        self::assertSame('', $orphans[MetadataStore::ORPHAN_PREFIX . 'k1']->fileId);
        self::assertSame(0, $client->replayOrphans());
        self::assertArrayHasKey(MetadataStore::ORPHAN_PREFIX . 'k1', $client->orphans());
    }

    /**
     * D-18's record-then-throw, driven by the store's own failure seam: put() fails, but
     * putOrphan() still succeeds — that asymmetry is what makes recovery possible at all.
     */
    #[Test]
    public function testStoreFailureThrowsAfterRecordingTheOrphan(): void
    {
        $store = new InMemoryStore();
        $store->failNextPut = true;

        $client = $this->client($store);

        try {
            $client->put('k2', $this->fixturePath());
            self::fail('a failed pointer write must not be reported as success');
        } catch (MetadataWriteFailedException $e) {
            self::assertCount(1, $this->gateway->capturedSendParams);
            self::assertSame('FAKE_FILE_1', $e->getFileId());
            self::assertStringContainsString('k2', $e->getMessage());
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }

        self::assertArrayHasKey(
            MetadataStore::ORPHAN_PREFIX . 'k2',
            $client->orphans(),
            'the orphan must be recorded BEFORE the throw',
        );
        self::assertFalse($store->has('k2'));
    }

    /**
     * The recovery log must be as durable as the primary store, or SND-05 would hold only in
     * memory. The failing put() is a narrow override so putOrphan() still writes through the
     * real atomic path.
     */
    #[Test]
    public function testOrphanSurvivesWhenTheRecoveryWriteIsTheOnlyWrite(): void
    {
        $failingStore = new class ($this->directory) extends JsonFileStore {
            public function put(string $key, \TelegramStorage\Metadata\Record $record): void
            {
                throw new StorageException('simulated metadata write failure');
            }
        };

        $client = $this->client($failingStore);

        try {
            $client->put('k3', $this->fixturePath());
            self::fail('the failed write must surface');
        } catch (MetadataWriteFailedException) {
            // expected
        }

        // A second, plain instance on the same path: the orphan is on disk, not in memory.
        $reader = new JsonFileStore($this->directory);
        $orphans = $reader->orphans();

        self::assertArrayHasKey(MetadataStore::ORPHAN_PREFIX . 'k3', $orphans);
        self::assertFalse($reader->has('k3'), 'no primary pointer was written');
    }

    /** T-02-21 / D-20: a dead file_id keeps its orphan row and writes nothing. */
    #[Test]
    public function testReplayKeepsTheOrphanWhenTheFileIsGone(): void
    {
        $store = new JsonFileStore($this->directory);
        $client = $this->client($store);

        $this->gateway->omitDocumentKey = true;

        try {
            $client->put('k4', $this->fixturePath());
        } catch (InvalidResponseException) {
            // expected — the orphan is recorded
        }

        $this->gateway->omitDocumentKey = false;
        $this->gateway->failNextLocate = true;

        self::assertSame(0, $client->replayOrphans(), 'a gone file must not be counted as replayed');
        self::assertArrayHasKey(MetadataStore::ORPHAN_PREFIX . 'k4', $client->orphans());
        self::assertFalse($store->has('k4'), 'no pointer may be written for a dead file');
    }

    /** A replay is single-pass: calling it again on a healed store is a no-op returning 0. */
    #[Test]
    public function testSecondReplayIsANoOp(): void
    {
        $store = new InMemoryStore();
        $store->failNextPut = true;

        $client = $this->client($store);

        try {
            $client->put('k5', $this->fixturePath());
        } catch (MetadataWriteFailedException) {
            // expected — the upload succeeded, so this orphan HAS a file id and is replayable
        }

        self::assertArrayHasKey(MetadataStore::ORPHAN_PREFIX . 'k5', $client->orphans());
        self::assertSame(1, $client->replayOrphans(), 'the healed store accepts the pointer');
        self::assertSame(0, $client->replayOrphans(), 'a second replay has nothing left to do');
        self::assertSame([], $client->orphans());
    }
}
