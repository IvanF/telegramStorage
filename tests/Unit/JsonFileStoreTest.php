<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use TelegramStorage\Exception\InvalidResponseException;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\Metadata\MetadataStore;
use TelegramStorage\Metadata\OrphanRecord;
use TelegramStorage\Metadata\Record;

/**
 * The reference backend's contract, plus the edge cases the shared contract cannot cover:
 * distinguishing a malformed store from an empty one, surviving a crash mid-write, and
 * resolving every key through a freshly constructed second instance (DUR-01, in-process).
 */
final class JsonFileStoreTest extends MetadataStoreContractTestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-json-store-' . bin2hex(random_bytes(6));

        if (!mkdir($this->directory, 0o777, true) && !is_dir($this->directory)) {
            self::fail('could not create the temporary store directory');
        }
    }

    protected function tearDown(): void
    {
        $this->flushDirectory();
    }

    protected function makeStore(): MetadataStore
    {
        return new JsonFileStore($this->directory);
    }

    private function flushDirectory(): void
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

    /** Writes raw bytes to the store file as a fixture, bypassing the library's writer. */
    private function writeRawStore(string $contents): void
    {
        file_put_contents($this->directory . '/store.json', $contents);
    }

    private function storeFile(): string
    {
        return $this->directory . '/store.json';
    }

    #[Test]
    public function testEmptyFileIsInvalidRatherThanEmpty(): void
    {
        $this->writeRawStore('');

        $store = new JsonFileStore($this->directory);

        $this->expectException(InvalidResponseException::class);
        $store->get('anything');
    }

    #[Test]
    public function testTruncatedJsonIsInvalid(): void
    {
        $this->writeRawStore('{');

        $store = new JsonFileStore($this->directory);

        $this->expectException(InvalidResponseException::class);
        $store->get('anything');
    }

    #[Test]
    public function testJsonListIsInvalid(): void
    {
        $this->writeRawStore('[1,2]');

        $store = new JsonFileStore($this->directory);

        $this->expectException(InvalidResponseException::class);
        $store->get('anything');
    }

    #[Test]
    public function testJsonScalarIsInvalid(): void
    {
        $this->writeRawStore('"x"');

        $store = new JsonFileStore($this->directory);

        $this->expectException(InvalidResponseException::class);
        $store->get('anything');
    }

    /**
     * P-12: an absent key and a malformed record must stay distinguishable in the type
     * system, or the A-04 "empty pointer read as success" bug relocates into the store.
     */
    #[Test]
    public function testRecordMissingFileIdIsInvalidNotNotFound(): void
    {
        $this->writeRawStore(json_encode([
            'present-key' => ['byte_size' => 1, 'created_at' => 1700000000, 'chat_id' => '@c'],
        ], JSON_THROW_ON_ERROR));

        $store = new JsonFileStore($this->directory);

        $this->expectException(InvalidResponseException::class);
        $store->get('present-key');
    }

    /** DUR-01, in-process half: no shared memory between the two instances. */
    #[Test]
    public function testSecondInstanceOnSamePathResolvesEveryKey(): void
    {
        $first = new JsonFileStore($this->directory);
        $first->put('k1', Record::fromUpload('FILE_ONE', 10, 1700000000, '@c'));
        $first->put('k2', Record::fromUpload('FILE_TWO', 20, 1700000001, '@c'));

        $second = new JsonFileStore($this->directory);

        self::assertSame('FILE_ONE', $second->get('k1')->fileId);
        self::assertSame('FILE_TWO', $second->get('k2')->fileId);
    }

    /**
     * Regression (#code-review): a caller key may be any string, including a numeric one.
     *
     * A PHP array whose keys are "0", "1", "2", … in order IS a list, so plain json_encode would
     * emit a JSON list at write time and the store could never read it back — the write would
     * succeed and the entire store would then be unreadable. commit() forces object encoding for
     * exactly this case.
     */
    #[Test]
    public function testNumericStringKeysRoundTripThroughAReopenedStore(): void
    {
        $store = new JsonFileStore($this->directory);
        $store->put('0', Record::fromUpload('FILE_ZERO', 1, 1700000000, '@c'));
        $store->put('1', Record::fromUpload('FILE_ONE', 2, 1700000001, '@c'));
        $store->put('named', Record::fromUpload('FILE_NAMED', 3, 1700000002, '@c'));

        $reopened = new JsonFileStore($this->directory);

        self::assertSame('FILE_ZERO', $reopened->get('0')->fileId);
        self::assertSame('FILE_ONE', $reopened->get('1')->fileId);
        self::assertSame('FILE_NAMED', $reopened->get('named')->fileId);
    }

    /**
     * D-10's rejection of an exclusive-lock write, stated as its actual consequence: a
     * crash during one write must leave the store byte-identical and every *other* key
     * readable.
     */    #[Test]
    public function testForcedRenameFailureLeavesPreviousFileIntact(): void
    {
        $store = new JsonFileStore($this->directory);
        $store->put('survivor', Record::fromUpload('FILE_SURVIVOR', 10, 1700000000, '@c'));

        $before = file_get_contents($this->storeFile());

        $crashing = new class ($this->directory) extends JsonFileStore {
            protected function commit(array $rows): void
            {
                // Stand in for a process that dies after the upload but before rename(2).
                throw new StorageException('simulated crash before the atomic rename');
            }
        };

        try {
            $crashing->put('doomed', Record::fromUpload('FILE_DOOMED', 20, 1700000000, '@c'));
            self::fail('the forced failure did not surface');
        } catch (StorageException $e) {
            self::assertStringContainsString('simulated crash', $e->getMessage());
        }

        self::assertSame($before, file_get_contents($this->storeFile()), 'the store file must be untouched');

        $reopened = new JsonFileStore($this->directory);
        self::assertSame('FILE_SURVIVOR', $reopened->get('survivor')->fileId, 'every prior key stays readable');
        self::assertFalse($reopened->has('doomed'), 'the failed write must not appear');
    }

    /**
     * T-02-01, first direction: a caller cannot forge a recovery entry through put().
     */
    #[Test]
    public function testReservedPrefixIsRejectedOnPut(): void
    {
        $store = new JsonFileStore($this->directory);

        $this->expectException(StorageException::class);

        $store->put(MetadataStore::ORPHAN_PREFIX . 'forged', Record::fromUpload('X', 1, 1700000000, '@c'));
    }

    /**
     * T-02-01, second direction (P-13): the prefix is two-way, not one-way. putOrphan()
     * must refuse a key that is missing the prefix, so the two paths cannot be confused.
     */
    #[Test]
    public function testPutOrphanRequiresTheReservedPrefix(): void
    {
        $store = new JsonFileStore($this->directory);

        $this->expectException(StorageException::class);

        $store->putOrphan('unprefixed-key', OrphanRecord::fromRecord(
            Record::fromUpload('X', 1, 1700000000, '@c'),
            'metadata write failed',
            1700000001,
        ));
    }

    #[Test]
    public function testOrphanRoundTripsAndCanBeForgotten(): void
    {
        $store = new JsonFileStore($this->directory);
        $key = MetadataStore::ORPHAN_PREFIX . 'caller-key';
        $orphan = OrphanRecord::fromRecord(
            Record::fromUpload('FILE_LOST', 42, 1700000000, '@c'),
            'metadata write failed',
            1700000001,
        );

        $store->putOrphan($key, $orphan);

        $orphans = (new JsonFileStore($this->directory))->orphans();
        self::assertArrayHasKey($key, $orphans);
        self::assertSame('FILE_LOST', $orphans[$key]->fileId);
        self::assertFalse($store->has('caller-key'), 'an orphan must not land in the caller keyspace');

        $store->forgetOrphan($key);

        self::assertArrayNotHasKey($key, (new JsonFileStore($this->directory))->orphans());
    }
}
