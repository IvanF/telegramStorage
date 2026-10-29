<?php

declare(strict_types=1);

namespace TelegramStorage;

use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Exception\TokenExposureNotAcknowledgedException;
use TelegramStorage\Metadata\MetadataStore;
use TelegramStorage\Metadata\Record;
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

    public function __construct(
        private readonly string $token,
        private readonly string $channel,
        MetadataStore $store,
        private readonly ?TelegramGateway $gateway = null,
        private readonly ?ByteFetcher $byteFetcher = null,
        private readonly bool $allowTokenExposure = false,
    ) {
        self::validateToken($this->token);

        if (trim($this->channel) === '') {
            throw new StorageException('the channel must be a non-empty string');
        }

        $this->store = $store;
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
     * @param string|resource|\SplFileInfo $body a path, an open stream, or a literal body
     *
     * @throws StorageException when the key is unusable, the body carries a path marker that
     *                          is unsafe, or the upload fails
     */
    public function put(string $key, mixed $body): UploadedFile
    {
        if ($key === '') {
            throw new StorageException('the key must be a non-empty string');
        }

        $gateway = $this->requireGateway();
        $resolved = PathInput::resolve($body);

        $uploaded = $gateway->upload($this->channel, $resolved->contents, $resolved->label);

        $this->store->put($key, Record::fromUpload(
            $uploaded->fileId,
            $uploaded->byteSize,
            time(),
            $this->channel,
        ));

        return $uploaded;
    }

    /**
     * The stored body's bytes. Never a URL (D-05 / API-01).
     *
     * `''` is valid content, so a miss cannot be signalled by an empty string — it throws
     * (D-14). getOrNull() is the explicit non-throwing form.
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
