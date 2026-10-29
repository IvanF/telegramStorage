<?php

declare(strict_types=1);

namespace TelegramStorage;

/**
 * How much a store's contents can be trusted to outlive the process.
 *
 * D-11: a boolean cannot distinguish "SQLite, durable" from "JSON file, durable but
 * O(n) writes" from "Redis with persistence off", so this is an enum rather than
 * isDurable(): bool. The case `name` is the string a caller logs.
 */
enum Durability: string
{
    /** Survives process death. Individual writes are not atomic per key. */
    case Durable = 'durable';

    /** May be evicted; persistence depends on the cache's own configuration. */
    case CacheBacked = 'cache-backed';

    /** Lost on restart, by design. */
    case Volatile = 'volatile';
}
