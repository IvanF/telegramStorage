<?php

declare(strict_types=1);

namespace TelegramStorage\Metadata;

use TelegramStorage\Durability;
use TelegramStorage\Exception\StorageException;

/**
 * Chooses a backend by name, with no silent downgrade.
 *
 * T-02-07: an unavailable backend must fail loudly, naming both what was asked for and what
 * is missing. A fallback from sqlite to json would rebuild B-02 in a new shape — the caller
 * would believe the pointer is safe when it is in a weaker store than it requested.
 *
 * The extension detector is injectable so the selection logic is testable on a host that
 * has none of these extensions (the reference host has neither pdo_sqlite nor redis nor
 * memcached), which is what makes DUR-05 provable here rather than merely asserted.
 */
final class BackendSelector
{
    /** @var callable(string): bool */
    private readonly mixed $extensionLoaded;

    /**
     * @param (callable(string): bool)|null $extensionLoaded defaults to extension_loaded
     */
    public function __construct(?callable $extensionLoaded = null)
    {
        $this->extensionLoaded = $extensionLoaded ?? static fn (string $extension): bool => extension_loaded($extension);
    }

    /**
     * @throws StorageException when the backend is unknown, unavailable, or needs a cache
     */
    public function select(string $backend, string $directory, ?CacheInterface $cache = null): MetadataStore
    {
        return match ($backend) {
            'json' => new JsonFileStore($directory),
            'sqlite' => $this->sqlite($backend, $directory),
            'cache' => $this->cache($backend, $cache),
            default => throw new StorageException(sprintf(
                'unknown metadata backend "%s"; expected one of "sqlite", "json", "cache"',
                $backend,
            )),
        };
    }

    /**
     * Pick the strongest backend the host can actually run, and say which one that was.
     *
     * DUR-04 asks for the durability class to be announceable, so the decision and the class
     * are returned together: the caller can warn without having to interrogate the store.
     *
     * @return array{store: MetadataStore, durability: Durability}
     */
    public function selectDefault(string $directory): array
    {
        $store = $this->sqliteAvailable() ? new SqliteStore($directory . '/store.sqlite') : new JsonFileStore($directory);

        return ['store' => $store, 'durability' => $store->durability()];
    }

    private function sqliteAvailable(): bool
    {
        return ($this->extensionLoaded)('pdo_sqlite');
    }

    private function sqlite(string $backend, string $directory): MetadataStore
    {
        if (!$this->sqliteAvailable()) {
            throw new StorageException(sprintf(
                'metadata backend "%s" is unavailable: the "pdo_sqlite" extension is not loaded',
                $backend,
            ));
        }

        return new SqliteStore($directory . '/store.sqlite');
    }

    private function cache(string $backend, ?CacheInterface $cache): MetadataStore
    {
        if ($cache === null) {
            throw new StorageException(sprintf(
                'metadata backend "%s" requires a CacheInterface instance',
                $backend,
            ));
        }

        return new CacheBackedStore($cache);
    }
}
