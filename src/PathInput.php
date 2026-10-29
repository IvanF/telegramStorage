<?php

declare(strict_types=1);

namespace TelegramStorage;

use SplFileInfo;
use TelegramStorage\Exception\StorageException;

/**
 * Resolves put()'s second argument into uploadable bytes plus a display label.
 *
 * D-04 keeps the whole body decision inside put(): there is no putRaw() and no second entry
 * point.
 *
 * **How a string is told apart from a path.** A string is treated as a PATH when it is
 * absolute (begins with '/') or names an existing file; every other string is CONTENT. That
 * single rule is what makes all of the following true at once:
 *   ''                    content (an empty body is valid content)
 *   'chapter 1/2 notes'   content — it carries a '/' but is neither absolute nor a file
 *   '/var/www/a/b/'       path-shaped, rejected: trailing separator
 *   '/var/www/missing'    path-shaped, rejected: does not exist
 *   '~/img.png'           rejected: a '~' is never expanded (C-02's second half)
 *   'http://host/a.png'   rejected: a URL is not a local body (CWE-918, T-02-12)
 *   'C:\img\photo.jpg'    rejected: basename() does not split a Windows separator
 *
 * The rejections are deliberate:
 *   '://'  fetching a caller-supplied URL is exactly the injection T-02-12 forbids.
 *   '~'    rejected, NOT expanded: expansion silently resolves against the wrong home.
 *   '\\'   a Windows separator is reinterpreted by no primitive here, so guessing would be
 *          worse than refusing.
 *   '/'    a trailing separator is the class that produced an empty identity string in v1.
 *
 * The label is produced by exactly one basename() call. It is a display name for
 * sendDocument, not an identity — D-01 makes the caller's key the identity — so the
 * trailing-separator rule means the only inputs reaching basename() are already
 * separator-free existing files. A hand-rolled path-component split would be C-02 re-entering
 * by hand, so this file uses basename() and nothing else.
 */
final class PathInput
{
    /**
     * @param string|resource|SplFileInfo $body
     *
     * @throws StorageException when the input carries a path marker that makes it unsafe, or
     *                          names a path that does not exist or is not a regular file
     */
    public static function resolve(mixed $body, ?string $mimeHint = null): ResolvedBody
    {
        if (is_resource($body)) {
            $contents = stream_get_contents($body);

            if ($contents === false) {
                throw new StorageException('could not read the supplied stream body');
            }

            return new ResolvedBody($contents, 'body');
        }

        if ($body instanceof SplFileInfo) {
            return self::fromPath($body->getPathname());
        }

        if (!is_string($body)) {
            throw new StorageException('the body must be a path, an open stream, or a string');
        }

        // Marker checks run before the path/content decision: these cannot be content, so they
        // are rejected even when a file with that literal name happens to exist.
        if (str_contains($body, '://')) {
            throw new StorageException(sprintf('a URL is not a local body: "%s"', $body));
        }

        if (str_starts_with($body, '~')) {
            throw new StorageException(sprintf(
                'a "~" path is rejected rather than expanded; pass an absolute path: "%s"',
                $body,
            ));
        }

        if (str_contains($body, '\\')) {
            throw new StorageException(sprintf(
                'a Windows separator is rejected rather than reinterpreted; pass "/" separators: "%s"',
                $body,
            ));
        }

        if ($body !== '' && str_ends_with($body, '/')) {
            throw new StorageException(sprintf('a trailing separator is not a file: "%s"', $body));
        }

        // Path-shaped: absolute, or an existing file. Everything else is literal content.
        if ($body !== '' && (str_starts_with($body, '/') || is_file($body))) {
            return self::fromPath($body);
        }

        return new ResolvedBody($body, 'body');
    }

    /**
     * @throws StorageException
     */
    private static function fromPath(string $path): ResolvedBody
    {
        if (str_contains($path, '\\')) {
            throw new StorageException(sprintf('a Windows separator is rejected: "%s"', $path));
        }

        if ($path === '' || str_ends_with($path, '/')) {
            throw new StorageException(sprintf('a trailing separator is not a file: "%s"', $path));
        }

        if (is_dir($path)) {
            throw new StorageException(sprintf('the path is a directory, not a file: "%s"', $path));
        }

        if (!is_file($path)) {
            throw new StorageException(sprintf('the path does not exist: "%s"', $path));
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new StorageException(sprintf('could not read the file: "%s"', $path));
        }

        return new ResolvedBody($contents, basename($path));
    }
}
