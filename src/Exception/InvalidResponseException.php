<?php

declare(strict_types=1);

namespace TelegramStorage\Exception;

/**
 * Something answered, but not with what the contract requires.
 *
 * Two cases reach this in Phase 2: a stored record that exists but is malformed (P-12 —
 * deliberately distinct from NotFoundException), and a gateway response missing a field
 * the library needs (A-04, from 02-03).
 *
 * D-13: the original failure is chained as $previous, never re-typed.
 */
final class InvalidResponseException extends StorageException
{
}
