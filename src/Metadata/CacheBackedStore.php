<?php

declare(strict_types=1);

namespace TelegramStorage\Metadata;

use TelegramStorage\Durability;
use TelegramStorage\Exception\InvalidResponseException;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;

/**
 * A metadata backend over an injected CacheInterface.
 *
 * D-11's tradeoff, stated plainly: a cache may evict, and an evicted pointer is an
 * unreachable file. That is not a defect of this class — it is the contract
 * Durability::CacheBacked announces, and durability() reports it so callers can warn. A
 * caller who needs the pointer to survive must not choose this backend.
 *
 * Each record is stored as a JSON string under the caller's key; the recovery log is one
 * JSON blob under ORPHAN_PREFIX . '__index'.
 */
final class CacheBackedStore implements MetadataStore
{
    private const ORPHAN_INDEX = self::ORPHAN_PREFIX . '__index';

    public function __construct(private readonly CacheInterface $cache)
    {
    }

    public function put(string $key, Record $record): void
    {
        if (str_starts_with($key, self::ORPHAN_PREFIX)) {
            throw new StorageException(sprintf(
                'keys beginning with "%s" are reserved for the recovery log and cannot be written by a caller',
                self::ORPHAN_PREFIX,
            ));
        }

        $this->cache->set($key, json_encode($record->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function get(string $key): Record
    {
        $payload = $this->cache->get($key);

        if ($payload === null) {
            // Indistinguishable from eviction, by design: that is what CacheBacked means.
            throw new NotFoundException(sprintf('no record stored under key "%s"', $key));
        }

        return Record::fromArray($this->decode($key, $payload));
    }

    public function has(string $key): bool
    {
        return $this->cache->get($key) !== null;
    }

    public function durability(): Durability
    {
        return Durability::CacheBacked;
    }

    public function putOrphan(string $key, OrphanRecord $orphan): void
    {
        if (!str_starts_with($key, self::ORPHAN_PREFIX)) {
            throw new StorageException(sprintf('an orphan key must begin with "%s"', self::ORPHAN_PREFIX));
        }

        $index = $this->readOrphanIndex();
        $index[$key] = $orphan->toArray();
        $this->writeOrphanIndex($index);
    }

    /**
     * @return array<string, OrphanRecord>
     */
    public function orphans(): array
    {
        $orphans = [];

        foreach ($this->readOrphanIndex() as $key => $payload) {
            if (!is_array($payload)) {
                throw new InvalidResponseException(sprintf('the orphan record under key "%s" is not an object', $key));
            }

            $orphans[$key] = OrphanRecord::fromArray($payload);
        }

        return $orphans;
    }

    public function forgetOrphan(string $key): void
    {
        $index = $this->readOrphanIndex();

        if (!array_key_exists($key, $index)) {
            return;
        }

        unset($index[$key]);
        $this->writeOrphanIndex($index);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $key, string $payload): array
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidResponseException(sprintf('the cached record under key "%s" is not valid JSON', $key), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new InvalidResponseException(sprintf('the cached record under key "%s" is not an object', $key));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function readOrphanIndex(): array
    {
        $payload = $this->cache->get(self::ORPHAN_INDEX);

        if ($payload === null) {
            return [];
        }

        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidResponseException('the cached orphan index is not valid JSON', 0, $e);
        }

        if (!is_array($decoded)) {
            throw new InvalidResponseException('the cached orphan index is not an object');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, array<string, mixed>> $index
     */
    private function writeOrphanIndex(array $index): void
    {
        $this->cache->set(self::ORPHAN_INDEX, json_encode($index, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
