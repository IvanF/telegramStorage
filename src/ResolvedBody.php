<?php

declare(strict_types=1);

namespace TelegramStorage;

/**
 * The resolved pair PathInput returns: the bytes to upload, plus the display label that
 * sendDocument uses as its filename part.
 *
 * The label is a display name only. D-01 makes the caller's key the identity, so nothing in
 * the library derives identity from this value.
 */
final class ResolvedBody
{
    public function __construct(
        public readonly string $contents,
        public readonly string $label,
    ) {
    }
}
