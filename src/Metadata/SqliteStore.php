<?php

declare(strict_types=1);

namespace TelegramStorage\Metadata;

use PDO;
use PDOException;
use TelegramStorage\Durability;
use TelegramStorage\Exception\InvalidResponseException;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;

/**
 * The durable default backend, over SQLite.
 *
 * DUR-02 is proved structurally: this class must be loadable and must declare the
 * MetadataStore interface on a host with no pdo_sqlite, because that is the only form of
 * the proof the reference host can execute. The constructor therefore probes
 * PDO::getAvailableDrivers() rather than class_exists('PDO'), and throws a StorageException
 * naming the missing extension instead of failing later on first use.
 *
 * The full contract suite is inherited from MetadataStoreContractTestCase and gated on the
 * extension, so the first green run on a pdo_sqlite host executes it unchanged.
 *
 * T-02-06: the only interpolated identifiers are the literal DDL below. Every value binds
 * through PDOStatement::execute() — no caller string is ever interpolated into SQL.
 */
final class SqliteStore implements MetadataStore
{
    private const DDL = [
        'CREATE TABLE IF NOT EXISTS metadata (key TEXT PRIMARY KEY, payload TEXT NOT NULL)',
        'CREATE TABLE IF NOT EXISTS orphans (key TEXT PRIMARY KEY, payload TEXT NOT NULL)',
    ];

    private readonly PDO $pdo;

    /**
     * @throws StorageException when pdo_sqlite is not loaded, or the connection fails
     */
    public function __construct(string $path)
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new StorageException('sqlite backend unavailable: pdo_sqlite is not loaded');
        }

        try {
            $this->pdo = new PDO('sqlite:' . $path);
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            foreach (self::DDL as $statement) {
                $this->pdo->exec($statement);
            }
        } catch (PDOException $e) {
            // D-13's spirit: no third-party exception type escapes to a caller.
            throw new StorageException('could not open the sqlite metadata store', 0, $e);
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

        $this->writeRow('metadata', $key, $record->toArray());
    }

    public function get(string $key): Record
    {
        $payload = $this->readRow('metadata', $key);

        if ($payload === null) {
            throw new NotFoundException(sprintf('no record stored under key "%s"', $key));
        }

        return Record::fromArray($this->decode($key, $payload));
    }

    public function has(string $key): bool
    {
        try {
            $statement = $this->pdo->prepare('SELECT 1 FROM metadata WHERE key = :key');
            $statement->execute(['key' => $key]);

            return $statement->fetchColumn() !== false;
        } catch (PDOException $e) {
            throw new StorageException('could not read from the sqlite metadata store', 0, $e);
        }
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

        $this->writeRow('orphans', $key, $orphan->toArray());
    }

    /**
     * @return array<string, OrphanRecord>
     */
    public function orphans(): array
    {
        try {
            $statement = $this->pdo->prepare('SELECT key, payload FROM orphans');
            $statement->execute();
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            throw new StorageException('could not read the sqlite orphan log', 0, $e);
        }

        $orphans = [];

        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['key'] ?? null) || !is_string($row['payload'] ?? null)) {
                throw new InvalidResponseException('the sqlite orphan log contains a malformed row');
            }

            $orphans[$row['key']] = OrphanRecord::fromArray($this->decode($row['key'], $row['payload']));
        }

        return $orphans;
    }

    public function forgetOrphan(string $key): void
    {
        try {
            $statement = $this->pdo->prepare('DELETE FROM orphans WHERE key = :key');
            $statement->execute(['key' => $key]);
        } catch (PDOException $e) {
            throw new StorageException('could not delete from the sqlite orphan log', 0, $e);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeRow(string $table, string $key, array $payload): void
    {
        try {
            $statement = $this->pdo->prepare(
                sprintf('INSERT OR REPLACE INTO %s (key, payload) VALUES (:key, :payload)', $table),
            );
            $statement->execute([
                'key' => $key,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ]);
        } catch (PDOException $e) {
            throw new StorageException('could not write to the sqlite metadata store', 0, $e);
        }
    }

    private function readRow(string $table, string $key): ?string
    {
        try {
            $statement = $this->pdo->prepare(sprintf('SELECT payload FROM %s WHERE key = :key', $table));
            $statement->execute(['key' => $key]);
            $payload = $statement->fetchColumn();
        } catch (PDOException $e) {
            throw new StorageException('could not read from the sqlite metadata store', 0, $e);
        }

        return is_string($payload) ? $payload : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $key, string $payload): array
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidResponseException(sprintf('the stored record under key "%s" is not valid JSON', $key), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new InvalidResponseException(sprintf('the stored record under key "%s" is not an object', $key));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
