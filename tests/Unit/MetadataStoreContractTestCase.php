<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Durability;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Metadata\MetadataStore;
use TelegramStorage\Metadata\Record;

/**
 * The contract every MetadataStore backend must satisfy identically.
 *
 * DUR-02's proof is that all backends are measured against one shared base rather than
 * each having its own idea of correct. A backend that cannot execute on this host
 * (SqliteStore, without pdo_sqlite) still inherits this class, so the first green run on a
 * host that has the extension executes the same assertions unchanged.
 */
abstract class MetadataStoreContractTestCase extends TestCase
{
    abstract protected function makeStore(): MetadataStore;

    private function record(string $fileId = 'FILE_ID_1', int $byteSize = 1234): Record
    {
        return Record::fromUpload($fileId, $byteSize, 1700000000, '@my_activity');
    }

    #[Test]
    public function testRoundTripsARecord(): void
    {
        $store = $this->makeStore();
        $record = $this->record();

        $store->put('caller-key', $record);

        $loaded = $store->get('caller-key');

        self::assertSame($record->fileId, $loaded->fileId);
        self::assertSame($record->byteSize, $loaded->byteSize);
        self::assertSame($record->createdAt, $loaded->createdAt);
        self::assertSame($record->chatId, $loaded->chatId);
        self::assertSame($record->toArray(), $loaded->toArray());
    }

    #[Test]
    public function testOverwritingAKeyReturnsTheNewerRecord(): void
    {
        $store = $this->makeStore();

        $store->put('caller-key', $this->record('FILE_ID_OLD', 10));
        $store->put('caller-key', $this->record('FILE_ID_NEW', 20));

        $loaded = $store->get('caller-key');

        self::assertSame('FILE_ID_NEW', $loaded->fileId);
        self::assertSame(20, $loaded->byteSize);
    }

    #[Test]
    public function testGetOnAbsentKeyThrowsNotFound(): void
    {
        $store = $this->makeStore();

        $this->expectException(NotFoundException::class);

        $store->get('never-written');
    }

    #[Test]
    public function testHasReflectsWrites(): void
    {
        $store = $this->makeStore();

        self::assertFalse($store->has('caller-key'), 'an unwritten key is absent');

        $store->put('caller-key', $this->record());

        self::assertTrue($store->has('caller-key'));
    }

    #[Test]
    public function testDurabilityReturnsADurabilityCase(): void
    {
        self::assertInstanceOf(Durability::class, $this->makeStore()->durability());
    }

    #[Test]
    public function testPutRejectsTheReservedOrphanPrefix(): void
    {
        $store = $this->makeStore();

        $this->expectException(StorageException::class);

        $store->put(MetadataStore::ORPHAN_PREFIX . 'forged', $this->record());
    }
}
