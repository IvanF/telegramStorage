<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Fakes;

use TelegramStorage\Durability;
use TelegramStorage\Exception\InvalidResponseException;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Metadata\MetadataStore;
use TelegramStorage\Metadata\OrphanRecord;
use TelegramStorage\Metadata\Record;

/**
 * In-memory MetadataStore.
 *
 * Retrofitted in place (02-CONTEXT.md: "reuse it as-is; do not fork it") from the fake that
 * stood in for the Memcached surface v1 uses. It keeps its connection counter so DUR-03 is
 * observable, and its restart()/flush() so the eviction and restart defects stay
 * demonstrable.
 *
 * The one unavoidable collision is MetadataStore::get(): Record versus this class's
 * original get(): string|false, which LegacyStorageHarness reached through its
 * getFileId(). The interface method now owns get(); the string view the v1 harness needs is
 * legacyGet(), and legacySet() was deliberately not added — set() stays exactly as it was
 * because it is the $failNextSet seam.
 */
final class InMemoryStore implements MetadataStore
{
    /** @var array<string,string> */
    private array $items = [];

    /** Every operation opens a fresh connection in v1; this counts those attempts. */
    public int $connects = 0;

    /** When true, the next set() reports failure and then clears the flag. */
    public bool $failNextSet = false;

    /**
     * When true, the next put() throws and then clears the flag.
     *
     * Distinct from $failNextSet, which is the legacy harness seam. putOrphan() is deliberately
     * unaffected: if the recovery write also failed there would be nothing to record, and the
     * record-then-throw contract could not be driven at all.
     */
    public bool $failNextPut = false;

    public function __construct()
    {
        $this->connect();
    }

    public function put(string $key, Record $record): void
    {
        if (str_starts_with($key, self::ORPHAN_PREFIX)) {
            throw new StorageException(sprintf(
                'keys beginning with "%s" are reserved for the recovery log and cannot be written by a caller',
                self::ORPHAN_PREFIX,
            ));
        }

        if ($this->failNextPut) {
            $this->failNextPut = false;

            throw new StorageException('simulated metadata write failure');
        }

        $this->storePayload($key, $record->toArray());
    }

    public function get(string $key): Record
    {
        $payload = $this->fetchPayload($key);

        if ($payload === null) {
            throw new NotFoundException(sprintf('no record stored under key "%s"', $key));
        }

        return $this->decode($key, $payload);
    }

    public function has(string $key): bool
    {
        return isset($this->items[$key]);
    }

    public function durability(): Durability
    {
        return Durability::Volatile;
    }

    public function putOrphan(string $key, OrphanRecord $orphan): void
    {
        if (!str_starts_with($key, self::ORPHAN_PREFIX)) {
            throw new StorageException(sprintf(
                'an orphan key must begin with "%s"',
                self::ORPHAN_PREFIX,
            ));
        }

        $this->storePayload($key, $orphan->toArray());
    }

    /**
     * @return array<string, OrphanRecord>
     */
    public function orphans(): array
    {
        $orphans = [];

        foreach ($this->items as $key => $payload) {
            if (!str_starts_with($key, self::ORPHAN_PREFIX)) {
                continue;
            }

            $orphans[$key] = OrphanRecord::fromArray($this->decodeArray($key, $payload));
        }

        return $orphans;
    }

    public function forgetOrphan(string $key): void
    {
        unset($this->items[$key]);
    }

    /**
     * The v1 string view: whatever set() last stored, or false when absent.
     *
     * Kept for tests/Support/LegacyStorageHarness.php, which mirrors v1 line for line until
     * 02-04 deletes it. v1 stores a bare file_id (or '' when the response had no document),
     * not a JSON record — so this reads the raw payload and never decodes.
     */
    public function legacyGet(string $key): string|false
    {
        return $this->items[$key] ?? false;
    }

    /**
     * The $failNextSet seam, unchanged from v1's fake.
     */
    public function set(string $key, string $value): bool
    {
        if ($this->failNextSet) {
            $this->failNextSet = false;

            return false;
        }

        $this->items[$key] = $value;

        return true;
    }

    /** Simulates a store restart: all pointers are gone, the files are not. */
    public function restart(): void
    {
        $this->items = [];
    }

    /** Simulates LRU eviction: same observable effect as a restart. */
    public function flush(): void
    {
        $this->items = [];
    }

    /**
     * @return array<string,string> key => file id, the shape ResponseValidationTest asserts
     *
     * @deprecated transitional: its one remaining consumer is removed by 02-03 Task 4. Do
     *             not migrate this to array<string,Record>; after 02-03 no consumer is left.
     */
    public function all(): array
    {
        $view = [];

        foreach ($this->items as $key => $payload) {
            $decoded = json_decode($payload, true);
            $view[$key] = is_array($decoded) && is_string($decoded['file_id'] ?? null) ? $decoded['file_id'] : '';
        }

        return $view;
    }

    /**
     * The connection seam. Called once, from the constructor: DUR-03's contract is one
     * connection per client, so the count must not move on individual operations.
     */
    private function connect(): void
    {
        $this->connects++;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function storePayload(string $key, array $payload): void
    {
        $this->set($key, json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function fetchPayload(string $key): ?string
    {
        return $this->items[$key] ?? null;
    }

    private function decode(string $key, string $payload): Record
    {
        return Record::fromArray($this->decodeArray($key, $payload));
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeArray(string $key, string $payload): array
    {
        $decoded = json_decode($payload, true);

        if (!is_array($decoded)) {
            throw new InvalidResponseException(sprintf('the stored record under key "%s" is not an object', $key));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
