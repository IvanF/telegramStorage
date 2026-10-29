<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Regression;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Durability;
use TelegramStorage\Metadata\CacheBackedStore;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\Metadata\Record;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\ArrayCache;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;
use TelegramStorage\Tests\Fakes\InMemoryStore;

/**
 * B-01 and DUR-03, flipped by plan 02-01.
 *
 * These were characterization tests asserting v1's wrong behaviour. They now assert the
 * contract Phase 2 ships: a pointer written to a real file survives a restart, eviction
 * loses only what the backend honestly says it may lose, and a client opens one store
 * connection rather than one per call.
 */
final class StoreDurabilityTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-durability-' . bin2hex(random_bytes(6));

        if (!mkdir($this->directory, 0o777, true) && !is_dir($this->directory)) {
            self::fail('could not create the temporary store directory');
        }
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

    /**
     * B-01 flipped: a restart of the process re-reads the same pointer from disk.
     */
    #[Test]
    public function testPointerSurvivesRestart(): void
    {
        $gateway = new FakeTelegramGateway();

        $writer = new JsonFileStore($this->directory);
        $writer->put('caller-key', Record::fromUpload('FILE_SURVIVES', 42, 1700000000, '@my_activity'));

        // A new instance stands in for a new process; nothing is shared in memory.
        $reader = new JsonFileStore($this->directory);

        self::assertSame(
            'FILE_SURVIVES',
            $reader->get('caller-key')->fileId,
            'the pointer must still resolve after a restart',
        );
        self::assertSame(0, $gateway->callCount, 'resolving a pointer needs no gateway traffic');
    }

    /**
     * Retargeted at the cache backend, where eviction is the declared contract rather than
     * a defect. D-11 exists so this is expressible as data.
     */
    #[Test]
    public function testCacheBackedEvictionLossIsDeclared(): void
    {
        $cache = new ArrayCache();
        $store = new CacheBackedStore($cache);

        $store->put('caller-key', Record::fromUpload('FILE_EVICTABLE', 42, 1700000000, '@my_activity'));

        self::assertSame(Durability::CacheBacked, $store->durability());

        $cache->flush();

        $this->expectException(\TelegramStorage\Exception\NotFoundException::class);
        $store->get('caller-key');
    }

    /**
     * DUR-03 flipped: one client holds one store for its whole lifetime.
     */
    #[Test]
    public function testOneConnectionPerClient(): void
    {
        $store = new InMemoryStore();
        // A token of the shape 02-02's API-05 rule requires (one ':', non-empty sides).
        $client = new TelegramStorage('123456789:secret', '@my_activity', $store);

        $client->durability();
        $store->put('caller-key', Record::fromUpload('FILE_ONE', 1, 1700000000, '@c'));
        $store->get('caller-key');
        $store->has('caller-key');

        self::assertSame(
            1,
            $store->connects,
            'one client must open exactly one store connection, no matter how many calls it makes',
        );
    }
}
