<?php

declare(strict_types=1);

namespace TelegramStorage\Metadata;

use TelegramStorage\Durability;
use TelegramStorage\Exception\InvalidResponseException;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;

/**
 * The zero-extension metadata backend: one JSON object in one fixed file.
 *
 * Keys are never part of a filename — the file is always `<directory>/store.json` and keys
 * exist only as JSON object members, so a key containing `..`, `/` or a NUL byte cannot
 * reach the filesystem (T-02-02).
 *
 * Writing follows D-09: tempnam() in the same directory, full write, fflush(), fsync(),
 * then rename(2). D-10 rejects file_put_contents() with an exclusive lock because a crash
 * mid-write truncates the file and takes every key with it; rename(2) is atomic on POSIX,
 * so a reader sees either the whole old file or the whole new one.
 *
 * Deliberately not final, and commit()/load() are protected: the crash simulation in
 * JsonFileStoreTest forces a failure just before the rename by subclassing, and 02-03
 * needs the same seam for a store that fails only the primary put(). No pcntl required.
 */
class JsonFileStore implements MetadataStore
{
    public function __construct(private readonly string $directory)
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0o777, true) && !is_dir($this->directory)) {
            throw new StorageException(sprintf('metadata directory could not be created: %s', $this->directory));
        }

        if (!is_dir($this->directory) || !is_writable($this->directory)) {
            throw new StorageException(sprintf('metadata directory is not writable: %s', $this->directory));
        }
    }

    public function put(string $key, Record $record): void
    {
        if (str_starts_with($key, self::ORPHAN_PREFIX)) {
            throw new StorageException(sprintf(
                'keys beginning with "%s" are reserved for the recovery log and cannot be written by a caller',
                self::ORPHAN_PREFIX,
            ));
        }

        $rows = $this->load();
        $rows[$key] = $record->toArray();
        $this->commit($rows);
    }

    public function get(string $key): Record
    {
        $rows = $this->load();

        if (!array_key_exists($key, $rows)) {
            throw new NotFoundException(sprintf('no record stored under key "%s"', $key));
        }

        $payload = $rows[$key];

        // The store file is untrusted input: load() can only prove the top level is an
        // object, so an individual member may still be a scalar or a list.
        if (!is_array($payload)) {
            throw new InvalidResponseException(sprintf('the stored record under key "%s" is not an object', $key));
        }

        return Record::fromArray($payload);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->load());
    }

    public function durability(): Durability
    {
        return Durability::Durable;
    }

    public function putOrphan(string $key, OrphanRecord $orphan): void
    {
        if (!str_starts_with($key, self::ORPHAN_PREFIX)) {
            throw new StorageException(sprintf('an orphan key must begin with "%s"', self::ORPHAN_PREFIX));
        }

        $rows = $this->load();
        $rows[$key] = $orphan->toArray();
        $this->commit($rows);
    }

    /**
     * @return array<string, OrphanRecord>
     */
    public function orphans(): array
    {
        $orphans = [];

        foreach ($this->load() as $key => $payload) {
            if (!str_starts_with((string) $key, self::ORPHAN_PREFIX)) {
                continue;
            }

            if (!is_array($payload)) {
                throw new InvalidResponseException(sprintf('the orphan record under key "%s" is not an object', $key));
            }

            $orphans[$key] = OrphanRecord::fromArray($payload);
        }

        return $orphans;
    }

    public function forgetOrphan(string $key): void
    {
        $rows = $this->load();

        if (!array_key_exists($key, $rows)) {
            return;
        }

        unset($rows[$key]);
        $this->commit($rows);
    }

    private function path(): string
    {
        return $this->directory . '/store.json';
    }

    /**
     * D-09 writer. No lock is taken on the target path: atomicity comes from rename(2),
     * and an exclusive lock there would serialise writers for no gain while risking a
     * deadlock against a reader that upgraded its shared lock.
     *
     * @param array<string, array<string, mixed>> $rows
     *
     * @throws StorageException
     */
    protected function commit(array $rows): void
    {
        $dir = $this->directory;

        // Re-asserted here, not just in the constructor: tempnam() silently falls back to
        // the system temp directory when $dir is unusable, emitting a notice that
        // failOnNotice="true" turns into a suite failure (P-10).
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new StorageException(sprintf('metadata directory is not writable: %s', $dir));
        }

        $tmp = tempnam($dir, '.store-');

        // The realpath check is not optional: a tempnam() fallback to /tmp makes the
        // rename below a cross-device copy+delete, which is not atomic.
        if ($tmp === false || realpath(dirname($tmp)) !== realpath($dir)) {
            if ($tmp !== false) {
                @unlink($tmp);
            }

            throw new StorageException('could not create a temporary metadata file');
        }

        // JSON_FORCE_OBJECT is load-bearing, not cosmetic. A PHP array whose keys happen to be
        // "0", "1", "2", … in order IS a list, so plain json_encode emits "[…]" and the caller's
        // keys are lost — the store would then be unreadable, since a list is rejected on load.
        // A caller key is any string, including a numeric one, so the map must always encode as
        // a JSON object.
        $json = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT);
        $fh = fopen($tmp, 'wb');

        if ($fh === false) {
            @unlink($tmp);

            throw new StorageException('could not open the temporary metadata file');
        }

        $written = 0;
        $length = strlen($json);

        while ($written < $length) {
            $n = fwrite($fh, substr($json, $written));

            // Both false and 0 are failures: a short write would silently truncate.
            if ($n === false || $n === 0) {
                fclose($fh);
                @unlink($tmp);

                throw new StorageException('short write to the metadata file');
            }

            $written += $n;
        }

        if (!fflush($fh) || !fsync($fh)) {
            fclose($fh);
            @unlink($tmp);

            throw new StorageException('could not flush the metadata file to disk');
        }

        fclose($fh);

        if (!rename($tmp, $this->path())) {
            @unlink($tmp);

            throw new StorageException('could not atomically replace the metadata file');
        }
    }

    /**
     * D-09 reader.
     *
     * Reading an inode that a concurrent writer renamed away is correct and is exactly the
     * atomicity property — the old inode is intact, rename does not truncate it. Do not
     * "fix" this with stat()/clearstatcache() around the read; that reintroduces the
     * read-then-reopen race.
     *
     * @return array<string, mixed> map of caller key -> decoded JSON member. The top level
     *                              is proven to be an object, but individual members are
     *                              whatever the file contains, so callers must still narrow
     *                              before treating a member as a record.
     *
     * @throws InvalidResponseException
     * @throws StorageException
     */
    protected function load(): array
    {
        $path = $this->path();
        $fh = @fopen($path, 'rb');

        if ($fh === false) {
            // No file yet means an empty store, not an error.
            return [];
        }

        try {
            if (!flock($fh, LOCK_SH)) {
                throw new StorageException('could not lock the metadata file for reading');
            }

            $raw = stream_get_contents($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }

        if ($raw === false || $raw === '') {
            throw new InvalidResponseException('the metadata file is empty');
        }

        try {
            // Decode as objects first, purely to answer "was the top level a JSON object or a
            // JSON list?". Associative decoding cannot answer that: both "[1,2]" and
            // {"0":…, "1":…} become PHP arrays, and a caller key may legitimately be the
            // string "0", so no key-sequence heuristic is sound here (T-02-04).
            $shape = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidResponseException('the metadata file is not valid JSON', 0, $e);
        }

        if (!$shape instanceof \stdClass) {
            throw new InvalidResponseException('the metadata file does not contain an object');
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidResponseException('the metadata file is not valid JSON', 0, $e);
        }

        if (!is_array($decoded)) {
            throw new InvalidResponseException('the metadata file does not contain an object');
        }

        /** @var array<string, array<string, mixed>> $decoded */
        return $decoded;
    }
}
