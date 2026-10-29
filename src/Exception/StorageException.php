<?php

declare(strict_types=1);

namespace TelegramStorage\Exception;

use RuntimeException;

/**
 * Base type for every failure this library reports.
 *
 * D-12: this is the one class a caller needs to catch. Phase 4 adds siblings
 * (TooLarge, Auth, RateLimit, Transport) under this base rather than re-rooting it.
 *
 * D-13: no SDK or transport exception type is ever wrapped into a new type here —
 * the original is chained as $previous so diagnosis survives the swap in Phase 3.
 */
class StorageException extends RuntimeException
{
}
