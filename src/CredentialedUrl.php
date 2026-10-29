<?php

declare(strict_types=1);

namespace TelegramStorage;

/**
 * A URL that carries the bot token.
 *
 * D-05: getUrl() returns this value object rather than a string, so the fact that the value
 * is a live credential is expressed in the type system rather than in prose. reveal() is the
 * only accessor that yields the URL — accidental logging therefore becomes a type error
 * rather than a review mistake.
 *
 * The six serialisation paths that a caller realistically hits are closed:
 *   json_encode($u)                  -> {}          (private property)
 *   json_encode(['url' => $u])       -> {"url":{}}  (private property)
 *   debug-dumping the object         -> [redacted]  (__debugInfo)
 *   the same as a returned string    -> [redacted]  (__debugInfo)
 *   get_object_vars($u)              -> []          (private property)
 *   serialize($u)                    -> [redacted]  (__serialize)
 *
 * There is deliberately NO __toString(). A missing cast throws \Error, which is the safe
 * failure; a __toString() returning '[redacted]' would produce a plausible-looking string
 * that a caller could log believing it was the URL.
 *
 * There is deliberately NO __set_state(), so an exported representation is not even reconstible
 * by this class.
 *
 * Honest limitation: PHP's object-export facility publishes the URL verbatim and cannot be
 * intercepted. SND-04 is scoped to the six paths above; that escape is documented, not closed.
 * See CredentialedUrlTest::testVarExportLeaksAndIsDocumentedAsOutOfScope.
 */
final class CredentialedUrl
{
    private const REDACTED = '[redacted]';

    private readonly string $url;

    public function __construct(string $url)
    {
        $this->url = $url;
    }

    /** The only way to obtain the credential. */
    public function reveal(): string
    {
        return $this->url;
    }

    /**
     * @return array{url: string}
     */
    public function __debugInfo(): array
    {
        return ['url' => self::REDACTED];
    }

    /**
     * A round-tripped instance is deliberately useless: a caller who serialises a credential
     * should get garbage, not a working token.
     *
     * @return array{url: string}
     */
    public function __serialize(): array
    {
        return ['url' => self::REDACTED];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->url = self::REDACTED;
    }
}
