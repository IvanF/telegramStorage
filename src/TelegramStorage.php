<?php

declare(strict_types=1);

namespace TelegramStorage;

use TelegramStorage\Exception\InvalidResponseException;
use TelegramStorage\Exception\MetadataWriteFailedException;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Exception\TokenExposureNotAcknowledgedException;
use TelegramStorage\Metadata\MetadataStore;
use TelegramStorage\Metadata\OrphanRecord;
use TelegramStorage\Metadata\Record;
use TelegramStorage\SizeLimit;
use TelegramStorage\Telegram\ByteFetcher;
use TelegramStorage\Telegram\TelegramGateway;
use TelegramStorage\Telegram\UploadedFile;

/**
 * A Telegram channel used as a blob store, with a metadata pointer index.
 *
 * DUR-03: the store is injected and held in one readonly property. The client never
 * constructs a store and never re-resolves it per call, which is what makes "one connection
 * per client" an assertable property rather than an intention.
 *
 * D-01/D-02: the key is the caller's. The library performs no derivation whatsoever — no
 * content hash, no basename of a key, no canonicalisation. Content-hash keying is a
 * documented recipe for callers, not library logic.
 */
final class TelegramStorage
{
    private readonly MetadataStore $store;
    private readonly SizeLimit $sizeLimit;

    public function __construct(
        private readonly string $token,
        private readonly string $channel,
        MetadataStore $store,
        private readonly ?TelegramGateway $gateway = null,
        private readonly ?ByteFetcher $byteFetcher = null,
        private readonly bool $allowTokenExposure = false,
        ?SizeLimit $sizeLimit = null,
    ) {
        self::validateToken($this->token);

        if (trim($this->channel) === '') {
            throw new StorageException('the channel must be a non-empty string');
        }

        $this->store = $store;
        $this->sizeLimit = $sizeLimit ?? SizeLimit::fromEnv();
    }

    /**
     * The durability class of the injected store.
     *
     * A delegate, not a recomputation: calling it twice cannot open a second connection.
     */
    public function durability(): Durability
    {
        return $this->store->durability();
    }

    /**
     * Store a body under a caller-chosen key.
     *
     * The key is the identity: saving twice under one key makes the second body win (SND-01),
     * and nothing about the body influences the key. To key by content, hash at the call site
     * (D-02's documented recipe):
     *
     *     $client->put(hash_file('sha256', $path), $path);
     *
     * The steps below are in execution order on purpose, because the ordering is the contract:
     * the upload is the point of no return (D-15 — the Bot API offers no delete-from-history),
     * so everything after it must leave the caller and the store informed.
     *
     * @param string|resource|\SplFileInfo $body a path, an open stream, or a literal body
     *
     * @throws InvalidResponseException     when the upload response carries no file id (SND-03)
     * @throws MetadataWriteFailedException when the pointer could not be written (D-18)
     * @throws StorageException             when the key is unusable, the body is unsafe, or the
     *                                      upload fails
     */
    public function put(string $key, mixed $body): UploadedFile
    {
        // 1. key
        if ($key === '') {
            throw new StorageException('the key must be a non-empty string');
        }

        if (str_starts_with($key, MetadataStore::ORPHAN_PREFIX)) {
            throw new StorageException(sprintf(
                'keys beginning with "%s" are reserved for the recovery log and cannot be written by a caller',
                MetadataStore::ORPHAN_PREFIX,
            ));
        }

        // 2. body
        $gateway = $this->requireGateway();
        $resolved = PathInput::resolve($body);

        // 2.5. size limit — enforced before any upload reaches the gateway (SIZ-01)
        $this->sizeLimit->assertFits($resolved->label, strlen($resolved->contents));

        // 3. upload — past this point nothing can be undone
        $uploaded = $gateway->upload($this->channel, $resolved->contents, $resolved->label);

        // 4. validate BEFORE touching the primary keyspace (SND-03 / T-02-16)
        if ($uploaded->fileId === '') {
            $this->recordOrphan($key, $uploaded, 'invalid upload response: no document.file_id');

            throw new InvalidResponseException(
                sprintf('the upload response carried no document.file_id, so key "%s" was not recorded', $key),
            );
        }

        // 5. write the pointer, recording an orphan if that fails (D-18's record-then-throw)
        try {
            $this->store->put($key, Record::fromUpload(
                $uploaded->fileId,
                $uploaded->byteSize,
                time(),
                $this->channel,
            ));
        } catch (StorageException $e) {
            $this->recordOrphan($key, $uploaded, 'metadata write failed: ' . $e->getMessage());

            throw new MetadataWriteFailedException(
                sprintf('the upload succeeded but its metadata could not be written for key "%s"', $key),
                $uploaded->fileId,
                $e,
            );
        }

        // 6.
        return $uploaded;
    }

    /**
     * Re-attempt the pointer write for every recorded orphan.
     *
     * D-20 puts this on the client rather than the store because it needs the gateway: each
     * orphan is re-validated with locate() before anything is written, so a file the provider
     * has since dropped keeps its orphan row and is counted as failed (T-02-21). Single pass,
     * no retry loop — retry policy is a later phase's concern.
     *
     * @return int the number of orphans successfully replayed
     *
     * @throws StorageException when the store itself fails while reading or writing
     */
    public function replayOrphans(): int
    {
        $gateway = $this->requireGateway();
        $replayed = 0;

        foreach ($this->store->orphans() as $prefixedKey => $orphan) {
            // An orphan with no file id cannot be replayed, and must not be written blind.
            if ($orphan->fileId === '') {
                continue;
            }

            try {
                $located = $gateway->locate($orphan->fileId);
            } catch (NotFoundException | StorageException) {
                // Gone, or unreachable: keep the row, write nothing.
                continue;
            }

            $key = substr($prefixedKey, strlen(MetadataStore::ORPHAN_PREFIX));

            $this->store->put($key, new Record(
                $located->fileId,
                $orphan->byteSize,
                $orphan->failedAt,
                $orphan->chatId,
            ));

            $this->store->forgetOrphan($prefixedKey);
            $replayed++;
        }

        return $replayed;
    }

    /**
     * The recovery log, keyed by the prefixed key.
     *
     * @return array<string, OrphanRecord>
     *
     * @throws StorageException
     */
    public function orphans(): array
    {
        return $this->store->orphans();
    }

    /**
     * Record an upload whose pointer could not be written.
     *
     * Deliberately best-effort-fatal: if the recovery write itself fails, the StorageException
     * propagates with the original failure chained, because the caller still must not see
     * success. Never written through store->put() — the prefix is the store's to own (D-16).
     *
     * @throws StorageException
     */
    private function recordOrphan(string $key, UploadedFile $uploaded, string $reason): void
    {
        $this->store->putOrphan(
            MetadataStore::ORPHAN_PREFIX . $key,
            new OrphanRecord(
                $uploaded->fileId,
                $uploaded->byteSize,
                $this->channel,
                time(),
                $reason,
            ),
        );
    }

    /**
     * The stored body's bytes. Never a URL (D-05 / API-01).
     *
     * `''` is valid content, so a miss cannot be signalled by an empty string — it throws
     * (D-14). getOrNull() is the explicit non-throwing form.
     *
     * Ordering matters for the failure TYPE: locate() runs before the fetch, so when the
     * provider has dropped the file the gateway's NotFoundException wins and the failure type is
     * the same whether or not the fetcher would also have noticed (SND-02).
     *
     * @throws NotFoundException when the key is absent or the provider reports the file gone
     * @throws StorageException  on any store or transport failure
     */
    public function get(string $key): string
    {
        $record = $this->store->get($key);
        $located = $this->requireGateway()->locate($record->fileId);

        return $this->requireByteFetcher()->fetch($located->filePath);
    }

    /**
     * The explicit silent form (D-14): null on a miss, everything else rethrown.
     *
     * @throws StorageException on any failure other than an absent key
     */
    public function getOrNull(string $key): ?string
    {
        try {
            return $this->get($key);
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * The credentialed URL for a stored key.
     *
     * D-06: reachable only with an explicit constructor acknowledgement, and the throw happens
     * before any store or gateway work — so a caller who forgot the flag cannot even discover
     * whether the key exists.
     *
     * @throws TokenExposureNotAcknowledgedException without the constructor flag
     * @throws NotFoundException                     when the key is absent
     * @throws StorageException                      on any other failure
     */
    public function getUrl(string $key): CredentialedUrl
    {
        if (!$this->allowTokenExposure) {
            throw new TokenExposureNotAcknowledgedException(
                'getUrl() requires allowTokenExposure: true at construction, because the returned '
                . 'URL carries the bot token',
            );
        }

        $record = $this->store->get($key);
        $located = $this->requireGateway()->locate($record->fileId);

        return new CredentialedUrl(
            'https://api.telegram.org/file/bot' . $this->token . '/' . $located->filePath,
        );
    }

    private function requireGateway(): TelegramGateway
    {
        if ($this->gateway === null) {
            throw new StorageException('no Telegram Gateway is configured');
        }

        return $this->gateway;
    }

    private function requireByteFetcher(): ByteFetcher
    {
        if ($this->byteFetcher === null) {
            throw new StorageException('no byte fetcher is configured');
        }

        return $this->byteFetcher;
    }

    /**
     * The whole token rule: non-empty, and exactly one ':', with both sides non-empty.
     *
     * Deliberately no length or character-class assertion — a too-strict rule rejects valid
     * tokens. The message names the required shape, never the value (T-02-13, T-02-11).
     *
     * @throws StorageException
     */
    private static function validateToken(string $token): void
    {
        if (trim($token) === '') {
            throw new StorageException('the bot token must not be empty');
        }

        if (substr_count($token, ':') !== 1) {
            throw new StorageException('the bot token must contain exactly one ":" separating its two parts');
        }

        [$id, $secret] = explode(':', $token, 2);

        if ($id === '' || $secret === '') {
            throw new StorageException('both parts of the bot token, either side of the ":", must be non-empty');
        }
    }
}
