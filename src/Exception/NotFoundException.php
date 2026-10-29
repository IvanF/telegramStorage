<?php

declare(strict_types=1);

namespace TelegramStorage\Exception;

/**
 * The requested key does not exist in the store.
 *
 * D-14: a missing key is exceptional in a put-then-get contract, so get() throws this
 * rather than returning a sentinel. getOrNull() is the explicit non-throwing form.
 */
final class NotFoundException extends StorageException
{
}
