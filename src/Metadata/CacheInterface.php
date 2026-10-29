<?php

declare(strict_types=1);

namespace TelegramStorage\Metadata;

/**
 * The minimum cache seam CacheBackedStore needs.
 *
 * D-17 rejects adding a runtime dependency, and the same reasoning applies to PSR-16's
 * package, so this is a library-owned interface rather than a PSR-16 implementation. The
 * method names deliberately do not mirror PSR-16's return types (PSR-16's set() returns
 * bool), so a future adapter has to be written explicitly rather than accidentally
 * satisfying the wrong contract.
 */
interface CacheInterface
{
    public function get(string $key): ?string;

    public function set(string $key, string $value): void;

    public function delete(string $key): void;
}
