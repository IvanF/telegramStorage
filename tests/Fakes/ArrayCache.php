<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Fakes;

use TelegramStorage\Metadata\CacheInterface;

/**
 * Array-backed CacheInterface, with flush() as the eviction seam.
 *
 * The cache is the one backend a test can evict on demand without a daemon, which is what
 * makes Durability::CacheBacked's tradeoff demonstrable rather than merely documented.
 */
final class ArrayCache implements CacheInterface
{
    /** @var array<string, string> */
    private array $items = [];

    public function get(string $key): ?string
    {
        return $this->items[$key] ?? null;
    }

    public function set(string $key, string $value): void
    {
        $this->items[$key] = $value;
    }

    public function delete(string $key): void
    {
        unset($this->items[$key]);
    }

    /** Simulates eviction: everything cached is gone. */
    public function flush(): void
    {
        $this->items = [];
    }
}
