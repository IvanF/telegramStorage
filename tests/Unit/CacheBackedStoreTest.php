<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use TelegramStorage\Durability;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Metadata\CacheBackedStore;
use TelegramStorage\Metadata\MetadataStore;
use TelegramStorage\Metadata\Record;
use TelegramStorage\Tests\Fakes\ArrayCache;

/**
 * The cache backend's contract, plus the tradeoff it advertises.
 *
 * testInheritsTheEvictionTradeoff exists to *document* that tradeoff, not to report a bug:
 * D-11 introduced Durability::CacheBacked precisely so a caller can be told, in the type
 * system, that this store may lose the pointer.
 */
final class CacheBackedStoreTest extends MetadataStoreContractTestCase
{
    private ?ArrayCache $cache = null;

    protected function setUp(): void
    {
        $this->cache = new ArrayCache();
    }

    protected function tearDown(): void
    {
        $this->cache = null;
    }

    protected function makeStore(): MetadataStore
    {
        return new CacheBackedStore($this->cache ??= new ArrayCache());
    }

    #[Test]
    public function testInheritsTheEvictionTradeoff(): void
    {
        $cache = new ArrayCache();
        $store = new CacheBackedStore($cache);

        $store->put('caller-key', Record::fromUpload('FILE_EVICTABLE', 42, 1700000000, '@my_activity'));

        self::assertSame(Durability::CacheBacked, $store->durability());

        $cache->flush();

        $this->expectException(NotFoundException::class);
        $store->get('caller-key');
    }
}
