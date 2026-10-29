<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Durability;
use TelegramStorage\Metadata\CacheBackedStore;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\Tests\Fakes\ArrayCache;
use TelegramStorage\Tests\Fakes\InMemoryStore;

/**
 * DUR-04: durability is reported as a class, and the classes are distinct.
 *
 * The last assertion is the one a boolean isDurable() could not satisfy: a cache-backed
 * store is not durable, and saying so is the whole reason D-11 chose an enum.
 */
final class DurabilityReportingTest extends TestCase
{
    #[Test]
    public function testTheThreeCasesAreDistinct(): void
    {
        self::assertNotSame(Durability::Durable, Durability::CacheBacked);
        self::assertNotSame(Durability::Durable, Durability::Volatile);
        self::assertNotSame(Durability::CacheBacked, Durability::Volatile);
    }

    #[Test]
    public function testEachBackendReportsItsOwnClass(): void
    {
        $directory = sys_get_temp_dir() . '/ts-durability-report-' . bin2hex(random_bytes(6));

        self::assertSame(Durability::Durable, (new JsonFileStore($directory))->durability());
        self::assertSame(Durability::CacheBacked, (new CacheBackedStore(new ArrayCache()))->durability());
        self::assertSame(Durability::Volatile, (new InMemoryStore())->durability());

        @rmdir($directory);
    }

    #[Test]
    public function testCacheBackedIsObservablyNotDurable(): void
    {
        $store = new CacheBackedStore(new ArrayCache());

        self::assertNotSame(
            Durability::Durable,
            $store->durability(),
            'a boolean isDurable() could not express this distinction, which is why D-11 chose an enum',
        );
    }
}
