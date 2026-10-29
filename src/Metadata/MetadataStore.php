<?php

declare(strict_types=1);

namespace TelegramStorage\Metadata;

use TelegramStorage\Durability;
use TelegramStorage\Exception\InvalidResponseException;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;

/**
 * The key -> record index a client keeps between process runs.
 *
 * D-11: implementations are siblings, not a hierarchy. The difference between them is
 * reported as data by durability(), never as a base class.
 *
 * D-16: ORPHAN_PREFIX is owned here so that no implementation (and no caller) can
 * redefine it. Callers address only their own keyspace; the recovery log is written
 * exclusively through putOrphan()/orphans()/forgetOrphan().
 */
interface MetadataStore
{
    /** Reserved keyspace for recovery records. Callers may not write under this prefix. */
    public const ORPHAN_PREFIX = '__orphan__:';

    /**
     * Store a record under a caller-chosen key, replacing any previous value.
     *
     * @throws StorageException when the backend fails, or when $key begins with
     *                          ORPHAN_PREFIX (forging a recovery entry, D-16)
     */
    public function put(string $key, Record $record): void;

    /**
     * @throws NotFoundException        when the key is absent
     * @throws InvalidResponseException when the key is present but its stored
     *                                  payload is malformed
     * @throws StorageException         when the backend fails
     */
    public function get(string $key): Record;

    /**
     * Presence test that does not decode the record.
     *
     * @throws StorageException when the backend fails
     */
    public function has(string $key): bool;

    /** The durability class of this backend, so callers can warn (DUR-04). */
    public function durability(): Durability;

    /**
     * Record an upload whose pointer could not be written.
     *
     * D-16 / P-13: a separate method rather than one method plus a boolean flag — a flag is
     * exactly what a later refactor flips. $key must begin with ORPHAN_PREFIX.
     *
     * @throws StorageException when the backend fails, or when $key lacks the prefix
     */
    public function putOrphan(string $key, OrphanRecord $orphan): void;

    /**
     * Every recovery record currently held, keyed by the full prefixed key.
     *
     * @return array<string, OrphanRecord>
     *
     * @throws StorageException
     */
    public function orphans(): array;

    /**
     * Drop a recovery record, typically after a successful replay.
     *
     * @throws StorageException
     */
    public function forgetOrphan(string $key): void;
}
